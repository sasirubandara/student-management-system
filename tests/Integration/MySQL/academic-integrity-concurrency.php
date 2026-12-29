<?php

declare(strict_types=1);

use App\Http\Controllers\StudentEnrollmentController;
use App\Models\AcademicClass;
use App\Models\AcademicYear;
use App\Models\AuditLog;
use App\Models\Student;
use App\Models\StudentEnrollment;
use App\Models\StudentPromotion;
use App\Models\User;
use App\Services\AuditLogger;
use App\Services\NotificationService;
use App\Services\StudentEnrollments\ActiveEnrollmentGuard;
use App\Services\StudentPromotions\StudentPromotionService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Symfony\Component\Process\Process;

final class AcademicRaceFailure extends RuntimeException {}

final class AcademicRaceRollback extends RuntimeException {}

function verifyRace(bool $condition, string $message): void
{
    if (! $condition) {
        throw new AcademicRaceFailure($message);
    }
}

function awaitAcademicLock(Process $worker, string $table): void
{
    $holder = (int) DB::selectOne('SELECT CONNECTION_ID() AS id')->id;
    $deadline = microtime(true) + 12;

    while (microtime(true) < $deadline) {
        verifyRace($worker->isRunning(), 'Contender exited before lock contention.');

        if (preg_match('/^CONNECTION=(\d+)$/m', $worker->getOutput(), $match)) {
            $contender = (int) $match[1];
            verifyRace($holder !== $contender, 'Expected independent connections.');

            foreach (DB::select('SHOW FULL PROCESSLIST') as $row) {
                $fields = array_change_key_case((array) $row);

                if ((int) $fields['id'] !== $contender || (int) $fields['time'] < 1) {
                    continue;
                }

                $sql = strtolower(str_replace(chr(96), '', (string) $fields['info']));

                if (str_contains($sql, 'from '.$table.' ') && str_contains($sql, 'for update')) {
                    echo "PASS: Observed independent lock wait on {$table}.\n";

                    return;
                }
            }
        }

        usleep(50000);
    }

    throw new AcademicRaceFailure('Timed out waiting for the expected locking read.');
}

function enrollmentWrite(string $operation, int $studentId, int $classId, int $actorId, int $sourceId): void
{
    $actor = User::findOrFail($actorId);
    Auth::setUser($actor);

    if ($operation === 'promote') {
        app(StudentPromotionService::class)->promote(
            StudentEnrollment::findOrFail($sourceId),
            AcademicClass::findOrFail($classId),
            StudentPromotion::TYPE_ADVANCED,
            '2027-06-01',
            null,
            $actor
        );

        return;
    }

    $request = Request::create('/', 'POST', [
        'student_id' => $studentId,
        'academic_class_id' => $classId,
        'enrollment_date' => '2027-06-01',
        'status' => $operation === 'completed' ? StudentEnrollment::STATUS_COMPLETED : StudentEnrollment::STATUS_ACTIVE,
        'notes' => null,
    ]);
    $request->setUserResolver(fn () => $actor);
    $request->setLaravelSession(app('session.store'));
    app('redirect')->setSession(app('session.store'));
    $controller = app(StudentEnrollmentController::class);

    if ($operation === 'activate') {
        $controller->update(
            $request,
            StudentEnrollment::findOrFail($sourceId),
            app(AuditLogger::class),
            app(ActiveEnrollmentGuard::class)
        );

        return;
    }

    $controller->store(
        $request,
        app(AuditLogger::class),
        app(NotificationService::class),
        app(ActiveEnrollmentGuard::class)
    );
}

function runAcademicContender(array $args): void
{
    [$operation, $student, $class, $actor, $source] = $args;
    verifyRace(in_array($operation, ['active', 'completed', 'activate', 'promote'], true), 'Invalid operation.');
    verifyRace(ctype_digit($student) && ctype_digit($class) && ctype_digit($actor) && ctype_digit($source), 'Invalid fixture IDs.');

    $id = DB::selectOne('SELECT CONNECTION_ID() AS id')->id;
    echo "CONNECTION={$id}\n";
    fflush(STDOUT);

    try {
        // Model a caller with a repeatable-read snapshot established before the
        // parent commits. The application must revalidate with locking reads.
        DB::transaction(function () use ($operation, $student, $class, $actor, $source): void {
            Student::findOrFail((int) $student);
            enrollmentWrite($operation, (int) $student, (int) $class, (int) $actor, (int) $source);
        });

        echo "COMMITTED\n";
    } catch (ValidationException $exception) {
        $keys = array_keys($exception->errors());
        verifyRace(count($keys) === 1, 'Unexpected validation response.');
        echo 'REJECTED:'.$keys[0]."\n";
    }
}

function runAcademicRace(string $scenario): void
{
    $promoting = str_starts_with($scenario, 'promotion-') || in_array($scenario, ['source-class-first', 'year-first'], true);
    $classFirst = in_array($scenario, ['source-class-first', 'activation-class-first'], true);
    $yearFirst = $scenario === 'year-first';
    $rollback = str_ends_with($scenario, '-rollback');
    $duplicate = str_starts_with($scenario, 'duplicate-');

    $fixtureSuffix = bin2hex(random_bytes(6));
    $student = Student::factory()->create([
        'student_number' => 'RACE-'.$fixtureSuffix,
        'status' => Student::STATUS_ACTIVE,
    ]);
    $parent = User::factory()->create(['role' => User::ROLE_ADMIN, 'is_active' => true]);
    $contender = User::factory()->create(['role' => User::ROLE_ADMIN, 'is_active' => true]);
    $sourceClass = AcademicClass::factory()->create(['code' => 'SRC-'.$fixtureSuffix, 'academic_year' => 2026, 'grade_level' => 9]);
    $destination = AcademicClass::factory()->create(['code' => 'DST-'.$fixtureSuffix, 'academic_year' => 2027, 'grade_level' => 10]);
    $year = AcademicYear::query()->firstOrCreate(['year' => 2027], [
        'name' => 'Synthetic academic year',
        'start_date' => '2027-01-01',
        'end_date' => '2027-12-31',
    ]);
    // Each year-first scenario runs last; this row belongs to the disposable CI database.
    $source = ($promoting || $scenario === 'activation-class-first')
        ? StudentEnrollment::factory()->create([
            'student_id' => $student->id,
            'academic_class_id' => $sourceClass->id,
            'enrollment_date' => '2026-01-01',
            'status' => $promoting ? StudentEnrollment::STATUS_ACTIVE : StudentEnrollment::STATUS_COMPLETED,
        ])
        : null;

    $operation = $promoting ? 'promote' : ($duplicate ? 'completed' : 'active');

    if ($scenario === 'activation-class-first') {
        $operation = 'activate';
    }

    $workerClass = $duplicate ? $sourceClass : $destination;
    $worker = new Process([
        PHP_BINARY, __FILE__, 'worker', $operation, (string) $student->id,
        (string) $workerClass->id, (string) $contender->id, (string) ($source?->id ?? 0),
    ]);
    $worker->setTimeout(35);
    $parentAuditId = null;
    $event = $promoting ? 'student.promotion.created' : 'enrollment.created';

    try {
        if ($classFirst || $yearFirst) {
            DB::transaction(function () use ($classFirst, $yearFirst, $sourceClass, $year, $worker): void {
                if ($classFirst) {
                    $locked = AcademicClass::query()->whereKey($sourceClass->id)->lockForUpdate()->firstOrFail();
                    $locked->update(['status' => AcademicClass::STATUS_INACTIVE]);
                } elseif ($yearFirst) {
                    $locked = AcademicYear::query()->whereKey($year->id)->lockForUpdate()->firstOrFail();
                    $locked->update(['end_date' => '2027-03-31']);
                }

                $worker->start();
                awaitAcademicLock($worker, $classFirst ? 'academic_classes' : 'academic_years');
            });
        } else {
            AuditLog::created(function (AuditLog $entry) use ($parent, $event, $worker, $rollback, &$parentAuditId): void {
                if ($entry->event !== $event || $entry->user_id !== $parent->id) {
                    return;
                }

                verifyRace(DB::transactionLevel() > 0, 'Audit was written outside the transaction.');
                $parentAuditId = $entry->id;
                $worker->start();
                awaitAcademicLock($worker, 'students');

                if ($rollback) {
                    throw new AcademicRaceRollback;
                }
            });

            try {
                enrollmentWrite($operation, $student->id, $promoting ? $destination->id : $sourceClass->id, $parent->id, $source?->id ?? 0);
                verifyRace(! $rollback, 'Expected forced rollback.');
            } catch (AcademicRaceRollback) {
                verifyRace($rollback, 'Unexpected rollback.');
            }

            verifyRace($parentAuditId !== null, 'Parent audit checkpoint missing.');
            verifyRace(AuditLog::query()->whereKey($parentAuditId)->exists() === ! $rollback, 'Parent audit transaction outcome mismatch.');
        }

        $expected = match ($scenario) {
            'duplicate-commit' => 'REJECTED:student_id',
            'active-commit', 'activation-class-first' => 'REJECTED:status',
            'promotion-commit', 'source-class-first' => 'REJECTED:source_enrollment_id',
            'year-first' => 'REJECTED:promotion_date',
            default => 'COMMITTED',
        };

        verifyRace($worker->isStarted() && $worker->wait() === 0 && str_ends_with(trim($worker->getOutput()), $expected), 'Unexpected contender result.');

        $enrollments = StudentEnrollment::query()->where('student_id', $student->id)->get();
        $promotions = StudentPromotion::query()->where('student_id', $student->id)->get();
        $audits = AuditLog::query()->whereIn('user_id', [$parent->id, $contender->id])->where('event', $event)->get();

        if ($classFirst || $yearFirst) {
            verifyRace($enrollments->count() === 1 && $promotions->isEmpty() && $audits->isEmpty(), 'Rejected operation committed records or audit.');
            verifyRace($source->refresh()->status === ($promoting ? StudentEnrollment::STATUS_ACTIVE : StudentEnrollment::STATUS_COMPLETED), 'Rejected operation changed original status.');
        } else {
            verifyRace($audits->count() === 1 && $audits->sole()->user_id === ($rollback ? $contender->id : $parent->id), 'Expected exactly one committed audit by the winning actor.');

            if ($promoting) {
                verifyRace($enrollments->count() === 2 && $promotions->count() === 1, 'Invalid committed promotion record counts.');
                $promotion = $promotions->sole();
                verifyRace($source->refresh()->status === StudentEnrollment::STATUS_COMPLETED && $promotion->source_enrollment_id === $source->id, 'Source enrollment history was not preserved.');
                verifyRace($promotion->destinationEnrollment->status === StudentEnrollment::STATUS_ACTIVE && $promotion->destinationEnrollment->academic_class_id === $destination->id && $audits->sole()->auditable_id === $promotion->id, 'Incorrect destination or promotion audit.');
            } else {
                verifyRace($enrollments->count() === 1 && $promotions->isEmpty(), 'Duplicate enrollment committed.');
                verifyRace($enrollments->sole()->academic_class_id === $sourceClass->id && $enrollments->sole()->status === ($duplicate ? StudentEnrollment::STATUS_COMPLETED : StudentEnrollment::STATUS_ACTIVE) && $audits->sole()->auditable_id === $enrollments->sole()->id, 'Incorrect winning enrollment or audit.');
            }
        }

        echo "PASS: {$scenario} committed data and audit integrity verified.\n";
    } finally {
        if ($worker->isRunning()) {
            $worker->stop(1);
        }
    }
}

$action = $argv[1] ?? '';
$args = array_slice($argv, 2);
$argv[1] = 'postmigration';
require __DIR__.'/verify-environment.php';

try {
    verifyRace(getenv('RUN_ACADEMIC_INTEGRITY_RACES') === '1', 'Missing academic test opt-in.');
    $tables = DB::selectOne(
        "SELECT COUNT(*) AS total FROM information_schema.tables
         WHERE table_schema = DATABASE()
         AND table_name IN ('students', 'student_enrollments', 'student_promotions', 'academic_classes', 'academic_years', 'audit_logs', 'users')
         AND engine = 'InnoDB'"
    );
    verifyRace((int) $tables->total === 7, 'Expected seven InnoDB academic integrity tables.');
    DB::statement('SET SESSION innodb_lock_wait_timeout = 18');
    DB::statement('SET SESSION TRANSACTION ISOLATION LEVEL REPEATABLE READ');

    if ($action === 'worker') {
        verifyRace(count($args) === 5, 'Invalid worker arguments.');
        runAcademicContender($args);
    } else {
        verifyRace(in_array($action, ['duplicate-commit', 'duplicate-rollback', 'active-commit', 'promotion-commit', 'promotion-rollback', 'source-class-first', 'activation-class-first', 'year-first'], true), 'Invalid scenario.');
        runAcademicRace($action);
    }
} catch (Throwable $exception) {
    $reason = $exception instanceof AcademicRaceFailure ? $exception->getMessage() : $exception::class;
    fwrite(STDERR, "FAIL: {$action}: {$reason}\n");
    exit(1);
}

<?php

declare(strict_types=1);

use App\Models\AcademicClass;
use App\Models\AcademicTerm;
use App\Models\AcademicYear;
use App\Models\Examination;
use App\Models\TeachingAssignment;
use App\Models\User;
use App\Services\AcademicCalendar\AcademicTermService;
use App\Services\AuditLogger;
use App\Services\Examinations\ExaminationSchedulingService;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

require dirname(__DIR__, 3).'/vendor/autoload.php';

$app = require dirname(__DIR__, 3).'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

function coordinationFail(string $message): never
{
    fwrite(STDERR, "FAIL: {$message}\n");
    exit(1);
}

function coordinationFile(string $name): string
{
    $directory = realpath(getenv('MYSQL_LOCK_TEST_DIR') ?: '');
    $runner = realpath(getenv('RUNNER_TEMP') ?: '');

    if (
        ! is_string($directory)
        || ! is_string($runner)
        || ! str_starts_with($directory, $runner.'/')
    ) {
        coordinationFail('Unsafe coordination directory.');
    }

    return $directory.'/'.$name;
}

function coordinationSignal(string $name, string $value): void
{
    if (file_put_contents(coordinationFile($name), $value) === false) {
        coordinationFail("Cannot write {$name}.");
    }
}

function coordinationWait(string $name): void
{
    $deadline = microtime(true) + 15;

    while (! is_file(coordinationFile($name))) {
        if (microtime(true) >= $deadline) {
            coordinationFail("Timed out waiting for {$name}.");
        }

        usleep(50_000);
    }
}

try {
    $mode = $argv[1] ?? '';

    if (! in_array($mode, ['seed', 'term', 'exam', 'verify'], true)) {
        coordinationFail('Unknown coordination mode.');
    }

    if (
        PHP_OS_FAMILY !== 'Linux'
        || getenv('CI') !== 'true'
        || getenv('RUN_MYSQL_SCHEDULING_INTEGRATION') !== '1'
        || config('app.env') !== 'testing'
        || config('database.default') !== 'mysql'
    ) {
        coordinationFail('Dedicated Linux MySQL CI required.');
    }

    $config = config('database.connections.mysql');

    if (
        ($config['driver'] ?? null) !== 'mysql'
        || ($config['host'] ?? null) !== '127.0.0.1'
        || (int) ($config['port'] ?? 0) !== 3306
        || ($config['database'] ?? null) !== 'scheduling_integration_ci'
        || ($config['username'] ?? null) !== 'scheduling_ci'
        || ! empty($config['url'])
        || ! empty($config['unix_socket'])
    ) {
        coordinationFail('Unexpected MySQL configuration.');
    }

    $identity = DB::selectOne(
        'SELECT DATABASE() AS database_name,
                CONNECTION_ID() AS connection_id'
    );

    if ($identity?->database_name !== 'scheduling_integration_ci') {
        coordinationFail('Unexpected connected database.');
    }

    if ($mode === 'seed') {
        $year = AcademicYear::factory()->create([
            'year' => 2044,
            'name' => 'MySQL Coordination 2044',
            'start_date' => '2044-01-01',
            'end_date' => '2044-12-31',
        ]);

        $term = AcademicTerm::factory()->create([
            'academic_year_id' => $year->id,
            'name' => 'Term 1',
            'term_number' => 1,
            'start_date' => '2044-01-01',
            'end_date' => '2044-04-30',
        ]);

        $class = AcademicClass::factory()->create([
            'academic_year' => 2044,
            'status' => AcademicClass::STATUS_ACTIVE,
        ]);

        // Factory callback attaches the subject to the class.
        $assignment = TeachingAssignment::factory()->create([
            'academic_class_id' => $class->id,
        ]);

        $admin = User::factory()->create([
            'role' => User::ROLE_ADMIN,
            'is_active' => true,
        ]);

        coordinationSignal(
            'coordination-fixture.json',
            json_encode([
                'term_id' => $term->id,
                'assignment_id' => $assignment->id,
                'admin_id' => $admin->id,
            ], JSON_THROW_ON_ERROR)
        );

        echo "PASS: Related-record coordination fixture created.\n";
        exit(0);
    }

    $fixture = json_decode(
        file_get_contents(coordinationFile('coordination-fixture.json')),
        true,
        512,
        JSON_THROW_ON_ERROR
    );

    if (in_array($mode, ['term', 'exam'], true)) {
        $admin = User::findOrFail($fixture['admin_id']);

        coordinationSignal(
            "{$mode}-connection",
            (string) $identity->connection_id
        );

        coordinationSignal("{$mode}-ready", 'ready');
        coordinationWait('start-coordination');

        coordinationSignal("{$mode}-attempting", 'ready');

        try {
            if ($mode === 'term') {
                $term = AcademicTerm::findOrFail($fixture['term_id']);

                app(AcademicTermService::class)->update(
                    $term,
                    [
                        'name' => 'Term 1',
                        'term_number' => 1,
                        'start_date' => '2044-01-01',
                        'end_date' => '2044-01-31',
                    ],
                    function (
                        AcademicTerm $updated,
                        array $changedFields
                    ) use ($admin): void {
                        app(AuditLogger::class)->record(
                            event: 'academic_term.updated',
                            auditable: $updated,
                            properties: [
                                'academic_year_id' => $updated->academic_year_id,
                                'changed_fields' => $changedFields,
                            ],
                            actor: $admin
                        );
                    }
                );

                coordinationSignal('term-result', 'updated');
            } else {
                $attributes = [
                    'academic_term_id' => $fixture['term_id'],
                    'teaching_assignment_id' => $fixture['assignment_id'],
                    'exam_date' => '2044-02-10',
                    'start_time' => '09:00',
                    'end_time' => '11:00',
                ];

                $examination = app(
                    ExaminationSchedulingService::class
                )->run(
                    $attributes,
                    function () use (
                        $attributes,
                        $admin
                    ): Examination {
                        $examination = Examination::create([
                            ...$attributes,
                            'start_time' => '09:00:00',
                            'end_time' => '11:00:00',
                            'title' => 'Term Coordination Examination',
                            'exam_type' => Examination::TYPE_MIDTERM,
                            'maximum_marks' => '100.00',
                            'pass_marks' => '40.00',
                            'created_by' => $admin->id,
                        ]);

                        app(AuditLogger::class)->record(
                            event: 'examination.created',
                            auditable: $examination,
                            properties: [
                                'changed_fields' => [
                                    'academic_term_id',
                                    'teaching_assignment_id',
                                    'exam_date',
                                    'start_time',
                                    'end_time',
                                    'created_by',
                                ],
                            ],
                            actor: $admin
                        );

                        return $examination;
                    }
                );

                coordinationSignal(
                    'exam-result',
                    'created:'.$examination->id
                );
            }
        } catch (ValidationException $exception) {
            $expectedField = $mode === 'term'
                ? 'start_date'
                : 'exam_date';

            if (! array_key_exists($expectedField, $exception->errors())) {
                throw $exception;
            }

            coordinationSignal("{$mode}-result", 'rejected');
        }

        echo "PASS: {$mode} worker completed.\n";
        exit(0);
    }

    $termResult = trim(file_get_contents(
        coordinationFile('term-result')
    ));

    $examResult = trim(file_get_contents(
        coordinationFile('exam-result')
    ));

    $term = AcademicTerm::findOrFail($fixture['term_id']);

    $exams = Examination::query()
        ->where('academic_term_id', $term->id)
        ->get();

    $adminId = $fixture['admin_id'];

    $termAudits = DB::table('audit_logs')
        ->where('event', 'academic_term.updated')
        ->where('user_id', $adminId)
        ->where('auditable_type', $term->getMorphClass())
        ->where('auditable_id', $term->id)
        ->count();

    $examAudits = DB::table('audit_logs')
        ->where('event', 'examination.created')
        ->where('user_id', $adminId)
        ->where('auditable_type', (new Examination)->getMorphClass())
        ->get();

    if ($termResult === 'updated' && $examResult === 'rejected') {
        if (
            $term->end_date->toDateString() !== '2044-01-31'
            || $exams->count() !== 0
            || $termAudits !== 1
            || $examAudits->count() !== 0
        ) {
            coordinationFail('Invalid term-first transaction outcome.');
        }

        echo "PASS: Term-first ordering preserved integrity.\n";
    } elseif (
        $termResult === 'rejected'
        && str_starts_with($examResult, 'created:')
    ) {
        $examId = (int) substr($examResult, strlen('created:'));

        if (
            $term->end_date->toDateString() !== '2044-04-30'
            || $exams->count() !== 1
            || (int) $exams->first()->id !== $examId
            || $exams->first()->exam_date->toDateString() !== '2044-02-10'
            || (int) $exams->first()->teaching_assignment_id
                !== (int) $fixture['assignment_id']
            || $termAudits !== 0
            || $examAudits->count() !== 1
            || (int) $examAudits->first()->auditable_id !== $examId
        ) {
            coordinationFail('Invalid examination-first transaction outcome.');
        }

        echo "PASS: Examination-first ordering preserved integrity.\n";
    } else {
        coordinationFail(
            "Unexpected outcomes: term={$termResult}, exam={$examResult}"
        );
    }

    echo "PASS: Related-record audit and rollback integrity verified.\n";
} catch (Throwable $exception) {
    coordinationFail(
        get_class($exception).': '.$exception->getMessage()
    );
}

<?php

declare(strict_types=1);

use App\Models\AcademicClass;
use App\Models\AcademicTerm;
use App\Models\AcademicYear;
use App\Models\Examination;
use App\Models\Subject;
use App\Models\Teacher;
use App\Models\TeachingAssignment;
use App\Models\User;
use App\Services\AuditLogger;
use App\Services\Examinations\ExaminationSchedulingService;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

require dirname(__DIR__, 3).'/vendor/autoload.php';

$app = require dirname(__DIR__, 3).'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

function failExamination(string $message): never
{
    fwrite(STDERR, "FAIL: {$message}\n");
    exit(1);
}

function examinationFile(string $name): string
{
    $directory = realpath(getenv('MYSQL_LOCK_TEST_DIR') ?: '');
    $runner = realpath(getenv('RUNNER_TEMP') ?: '');

    if (
        ! is_string($directory)
        || ! is_string($runner)
        || ! str_starts_with($directory, $runner.'/')
    ) {
        failExamination('Unsafe fixture directory.');
    }

    return $directory.'/'.$name;
}

function examinationSignal(
    string $name,
    string $value = 'ready'
): void {
    if (
        file_put_contents(examinationFile($name), $value)
        === false
    ) {
        failExamination("Cannot write checkpoint: {$name}");
    }
}

function awaitExaminationSignal(string $name): void
{
    $deadline = microtime(true) + 15;

    while (! is_file(examinationFile($name))) {
        if (microtime(true) >= $deadline) {
            failExamination("Timed out waiting for {$name}");
        }

        usleep(50_000);
    }
}

try {
    $mode = $argv[1] ?? '';
    $worker = $argv[2] ?? '';

    $scenario = getenv('MYSQL_EXAMINATION_SCENARIO') ?: 'create';

    if (! in_array($scenario, ['create', 'reschedule'], true)) {
        failExamination('Unsupported examination scenario.');
    }

    if (
        ! in_array($mode, ['seed', 'worker', 'verify'], true)
        || (
            $mode === 'worker'
            && ! in_array($worker, ['a', 'b'], true)
        )
    ) {
        failExamination('Invalid integration command.');
    }

    if (
        PHP_OS_FAMILY !== 'Linux'
        || getenv('CI') !== 'true'
        || getenv('RUN_MYSQL_SCHEDULING_INTEGRATION') !== '1'
        || config('app.env') !== 'testing'
        || config('database.default') !== 'mysql'
    ) {
        failExamination('Dedicated MySQL CI environment required.');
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
        failExamination('Unexpected database configuration.');
    }

    $identity = DB::selectOne(
        'SELECT DATABASE() AS database_name,
                CONNECTION_ID() AS connection_id'
    );

    if ($identity?->database_name !== 'scheduling_integration_ci') {
        failExamination('Unexpected connected database.');
    }

    if ($mode === 'seed') {
        $yearNumber = $scenario === 'reschedule' ? 2043 : 2042;

        $year = AcademicYear::factory()->create([
            'year' => $yearNumber,
            'name' => 'MySQL Examination Concurrency '.$yearNumber,
            'start_date' => "{$yearNumber}-01-01",
            'end_date' => "{$yearNumber}-12-31",
        ]);

        $term = AcademicTerm::factory()->create([
            'academic_year_id' => $year->id,
            'name' => 'Term 1',
            'term_number' => 1,
            'start_date' => "{$yearNumber}-01-01",
            'end_date' => "{$yearNumber}-04-30",
        ]);

        $class = AcademicClass::factory()->create([
            'academic_year' => $yearNumber,
            'status' => AcademicClass::STATUS_ACTIVE,
        ]);

        $subject = Subject::factory()->create([
            'status' => Subject::STATUS_ACTIVE,
        ]);

        $class->subjects()->attach($subject->id);

        $admin = User::factory()->create([
            'role' => User::ROLE_ADMIN,
            'is_active' => true,
        ]);

        $assignments = [];

        foreach (['a', 'b'] as $name) {
            $teacher = Teacher::factory()->create([
                'status' => Teacher::STATUS_ACTIVE,
            ]);

            $assignment = TeachingAssignment::factory()->create([
                'teacher_id' => $teacher->id,
                'academic_class_id' => $class->id,
                'subject_id' => $subject->id,
            ]);

            $assignments[$name] = $assignment->id;
        }

        $examinationIds = [];

        if ($scenario === 'reschedule') {
            foreach (['a', 'b'] as $name) {
                $examination = Examination::factory()->create([
                    'teaching_assignment_id' => $assignments[$name],
                    'academic_term_id' => $term->id,
                    'title' => "Rescheduling Fixture {$name}",
                    'exam_type' => Examination::TYPE_MIDTERM,
                    'exam_date' => "{$yearNumber}-02-10",
                    'start_time' => $name === 'a'
                        ? '08:00:00'
                        : '14:00:00',
                    'end_time' => $name === 'a'
                        ? '09:00:00'
                        : '15:00:00',
                    'maximum_marks' => '100.00',
                    'pass_marks' => '40.00',
                    'created_by' => $admin->id,
                ]);

                $examinationIds[$name] = $examination->id;
            }
        }

        examinationSignal(
            'examination-fixture.json',
            json_encode([
                'scenario' => $scenario,
                'year' => $yearNumber,
                'term_id' => $term->id,
                'class_id' => $class->id,
                'admin_id' => $admin->id,
                'assignments' => $assignments,
                'examinations' => $examinationIds,
            ], JSON_THROW_ON_ERROR)
        );

        echo "PASS: Synthetic examination fixture created.\n";
        exit(0);
    }

    $fixture = json_decode(
        file_get_contents(
            examinationFile('examination-fixture.json')
        ),
        true,
        512,
        JSON_THROW_ON_ERROR
    );

    if (($fixture['scenario'] ?? null) !== $scenario) {
        failExamination('Fixture does not match selected scenario.');
    }

    if ($mode === 'worker' && $scenario === 'reschedule') {
        $admin = User::query()->findOrFail($fixture['admin_id']);

        $examination = Examination::query()->findOrFail(
            $fixture['examinations'][$worker]
        );

        examinationSignal(
            "examination-{$worker}-connection",
            (string) $identity->connection_id
        );

        examinationSignal("examination-{$worker}-ready");

        awaitExaminationSignal('start-examination-workers');

        examinationSignal("examination-{$worker}-attempting");

        $attributes = [
            'academic_term_id' => $fixture['term_id'],
            'teaching_assignment_id' => $fixture['assignments'][$worker],
            'exam_date' => $fixture['year'].'-02-10',
            'start_time' => $worker === 'a' ? '10:00' : '11:00',
            'end_time' => $worker === 'a' ? '11:30' : '12:30',
        ];

        try {
            app(ExaminationSchedulingService::class)->run(
                function () use ($examination, $attributes): array {
                    $current = Examination::query()
                        ->whereKey($examination->id)
                        ->lockForUpdate()
                        ->firstOrFail();

                    return array_replace([
                        'academic_term_id' => $current->academic_term_id,
                        'teaching_assignment_id' => $current->teaching_assignment_id,
                        'exam_date' => $current->exam_date->toDateString(),
                        'start_time' => substr($current->start_time, 0, 5),
                        'end_time' => substr($current->end_time, 0, 5),
                    ], $attributes);
                },
                function () use (
                    $examination,
                    $attributes,
                    $admin
                ): void {
                    $current = Examination::query()
                        ->whereKey($examination->id)
                        ->lockForUpdate()
                        ->firstOrFail();

                    $current->fill([
                        'start_time' => $attributes['start_time'].':00',
                        'end_time' => $attributes['end_time'].':00',
                    ]);

                    $changedFields = array_keys($current->getDirty());

                    if (
                        ! in_array('start_time', $changedFields, true)
                        || ! in_array('end_time', $changedFields, true)
                    ) {
                        throw new LogicException(
                            'Expected both scheduling times to change.'
                        );
                    }

                    $current->save();

                    app(AuditLogger::class)->record(
                        event: 'examination.updated',
                        auditable: $current,
                        properties: [
                            'changed_fields' => $changedFields,
                        ],
                        actor: $admin
                    );
                },
                $examination
            );

            examinationSignal(
                "examination-{$worker}-result",
                'updated:'.$examination->id
            );
        } catch (ValidationException $exception) {
            if (! array_key_exists('start_time', $exception->errors())) {
                throw $exception;
            }

            examinationSignal(
                "examination-{$worker}-result",
                'conflict'
            );
        }

        echo "PASS: Rescheduling worker {$worker} finished.\n";

        exit(0);
    }

    if ($mode === 'worker') {
        $admin = User::query()
            ->findOrFail($fixture['admin_id']);

        examinationSignal(
            "examination-{$worker}-connection",
            (string) $identity->connection_id
        );

        examinationSignal("examination-{$worker}-ready");

        awaitExaminationSignal('start-examination-workers');

        examinationSignal("examination-{$worker}-attempting");

        $attributes = [
            'academic_term_id' => $fixture['term_id'],
            'teaching_assignment_id' => $fixture['assignments'][$worker],
            'exam_date' => '2042-02-10',
            'start_time' => $worker === 'a' ? '09:00' : '10:00',
            'end_time' => $worker === 'a' ? '11:00' : '12:00',
        ];

        try {
            $examination = app(
                ExaminationSchedulingService::class
            )->run(
                $attributes,
                function () use (
                    $attributes,
                    $worker,
                    $admin
                ): Examination {
                    $examination = Examination::query()->create([
                        ...$attributes,
                        'title' => "Concurrent Examination {$worker}",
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

            examinationSignal(
                "examination-{$worker}-result",
                'created:'.$examination->id
            );
        } catch (ValidationException $exception) {
            if (
                ! array_key_exists(
                    'start_time',
                    $exception->errors()
                )
            ) {
                throw $exception;
            }

            examinationSignal(
                "examination-{$worker}-result",
                'conflict'
            );
        }

        echo "PASS: Examination worker {$worker} finished.\n";
        exit(0);
    }

    if ($mode === 'verify' && $scenario === 'reschedule') {
        $results = [];

        foreach (['a', 'b'] as $name) {
            $results[$name] = trim(file_get_contents(
                examinationFile("examination-{$name}-result")
            ));
        }

        $successfulWorkers = [];

        foreach ($results as $name => $result) {
            if (str_starts_with($result, 'updated:')) {
                $successfulWorkers[] = $name;
            } elseif ($result !== 'conflict') {
                failExamination("Unexpected worker {$name} result.");
            }
        }

        if (
            count($successfulWorkers) !== 1
            || count(array_filter(
                $results,
                fn (string $result): bool => $result === 'conflict'
            )) !== 1
        ) {
            failExamination(
                'Expected one reschedule and one rejected conflict.'
            );
        }

        $winner = $successfulWorkers[0];

        $examinations = Examination::query()
            ->where('academic_term_id', $fixture['term_id'])
            ->get()
            ->keyBy('id');

        if ($examinations->count() !== 2) {
            failExamination('Expected exactly two original examinations.');
        }

        $expected = [
            'a' => [
                'original' => ['08:00', '09:00'],
                'updated' => ['10:00', '11:30'],
            ],
            'b' => [
                'original' => ['14:00', '15:00'],
                'updated' => ['11:00', '12:30'],
            ],
        ];

        foreach (['a', 'b'] as $name) {
            $id = (int) $fixture['examinations'][$name];
            $examination = $examinations->get($id);

            if ($examination === null) {
                failExamination("Original examination {$name} is missing.");
            }

            $actual = [
                substr($examination->start_time, 0, 5),
                substr($examination->end_time, 0, 5),
            ];

            $expectedTime = $name === $winner
                ? $expected[$name]['updated']
                : $expected[$name]['original'];

            if (
                $actual !== $expectedTime
                || $examination->exam_date->toDateString()
                    !== $fixture['year'].'-02-10'
                || (int) $examination->teaching_assignment_id
                    !== (int) $fixture['assignments'][$name]
            ) {
                failExamination(
                    "Examination {$name} has an unexpected final schedule."
                );
            }

            if (
                $name === $winner
                && $results[$name] !== 'updated:'.$id
            ) {
                failExamination('Winner result ID is incorrect.');
            }
        }

        $updateAudits = DB::table('audit_logs')
            ->where('event', 'examination.updated')
            ->where('auditable_type', (new Examination)->getMorphClass())
            ->where('user_id', $fixture['admin_id'])
            ->get();

        if (
            $updateAudits->count() !== 1
            || (int) $updateAudits->first()->auditable_id
                !== (int) $fixture['examinations'][$winner]
        ) {
            failExamination(
                'Expected one update audit for the winning examination.'
            );
        }

        $creationAudits = DB::table('audit_logs')
            ->where('event', 'examination.created')
            ->where('user_id', $fixture['admin_id'])
            ->count();

        if ($creationAudits !== 0) {
            failExamination('Unexpected examination creation audit.');
        }

        echo "PASS: Exactly one examination rescheduled.\n";
        echo "PASS: Rejected examination retained original schedule.\n";
        echo "PASS: Exactly one matching update audit committed.\n";

        exit(0);
    }

    $results = [
        trim(file_get_contents(
            examinationFile('examination-a-result')
        )),
        trim(file_get_contents(
            examinationFile('examination-b-result')
        )),
    ];

    $created = array_values(array_filter(
        $results,
        fn (string $result): bool => str_starts_with($result, 'created:')
    ));

    $conflicts = array_values(array_filter(
        $results,
        fn (string $result): bool => $result === 'conflict'
    ));

    if (count($created) !== 1 || count($conflicts) !== 1) {
        failExamination(
            'Expected exactly one creation and one conflict.'
        );
    }

    $assignmentA = TeachingAssignment::query()
        ->findOrFail($fixture['assignments']['a']);

    $assignmentB = TeachingAssignment::query()
        ->findOrFail($fixture['assignments']['b']);

    if (
        $assignmentA->academic_class_id
            !== $assignmentB->academic_class_id
        || $assignmentA->teacher_id === $assignmentB->teacher_id
        || (int) $assignmentA->academic_class_id
            !== (int) $fixture['class_id']
    ) {
        failExamination(
            'Expected one class with two different teachers.'
        );
    }

    $examinations = Examination::query()
        ->where('academic_term_id', $fixture['term_id'])
        ->get();

    if ($examinations->count() !== 1) {
        failExamination(
            'Expected exactly one committed examination.'
        );
    }

    $examination = $examinations->first();

    $createdId = (int) substr(
        $created[0],
        strlen('created:')
    );

    if (
        $examination->id !== $createdId
        || (int) $examination->created_by
            !== (int) $fixture['admin_id']
        || ! in_array(
            (int) $examination->teaching_assignment_id,
            array_map('intval', array_values(
                $fixture['assignments']
            )),
            true
        )
        || $examination->exam_date->toDateString()
            !== '2042-02-10'
    ) {
        failExamination(
            'Committed examination does not match worker result.'
        );
    }

    $auditCount = DB::table('audit_logs')
        ->where('event', 'examination.created')
        ->where(
            'auditable_type',
            (new Examination)->getMorphClass()
        )
        ->where('auditable_id', $createdId)
        ->where('user_id', $fixture['admin_id'])
        ->count();

    $allCreationAudits = DB::table('audit_logs')
        ->where('event', 'examination.created')
        ->where('user_id', $fixture['admin_id'])
        ->count();

    if ($auditCount !== 1 || $allCreationAudits !== 1) {
        failExamination(
            'Expected exactly one committed creation audit.'
        );
    }

    echo "PASS: One examination creation committed.\n";
    echo "PASS: Conflicting examination rejected.\n";
    echo "PASS: Audit integrity verified.\n";
} catch (Throwable $exception) {
    failExamination(
        get_class($exception).': '.$exception->getMessage()
    );
}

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
        $year = AcademicYear::factory()->create([
            'year' => 2042,
            'name' => 'MySQL Examination Concurrency 2042',
            'start_date' => '2042-01-01',
            'end_date' => '2042-12-31',
        ]);

        $term = AcademicTerm::factory()->create([
            'academic_year_id' => $year->id,
            'name' => 'Term 1',
            'term_number' => 1,
            'start_date' => '2042-01-01',
            'end_date' => '2042-04-30',
        ]);

        $class = AcademicClass::factory()->create([
            'academic_year' => 2042,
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

        examinationSignal(
            'examination-fixture.json',
            json_encode([
                'term_id' => $term->id,
                'class_id' => $class->id,
                'admin_id' => $admin->id,
                'assignments' => $assignments,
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

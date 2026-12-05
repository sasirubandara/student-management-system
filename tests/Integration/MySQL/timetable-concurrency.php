<?php

declare(strict_types=1);

use App\Models\AcademicClass;
use App\Models\AcademicTerm;
use App\Models\AcademicYear;
use App\Models\Subject;
use App\Models\Teacher;
use App\Models\TeachingAssignment;
use App\Models\TimetableEntry;
use App\Models\User;
use App\Services\Timetables\TimetableSchedulingService;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

require dirname(__DIR__, 3).'/vendor/autoload.php';

$app = require dirname(__DIR__, 3).'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

function failConcurrency(string $message): never
{
    fwrite(STDERR, "FAIL: {$message}\n");
    exit(1);
}

function concurrencyFile(string $name): string
{
    $directory = realpath(getenv('MYSQL_LOCK_TEST_DIR') ?: '');
    $runner = realpath(getenv('RUNNER_TEMP') ?: '');

    if (
        ! is_string($directory)
        || ! is_string($runner)
        || ! str_starts_with($directory, $runner.'/')
    ) {
        failConcurrency('Unsafe fixture directory.');
    }

    return $directory.'/'.$name;
}

function writeSignal(string $name, string $value = 'ready'): void
{
    if (file_put_contents(concurrencyFile($name), $value) === false) {
        failConcurrency("Cannot write {$name}.");
    }
}

function awaitSignal(string $name): void
{
    $deadline = microtime(true) + 15;

    while (! is_file(concurrencyFile($name))) {
        if (microtime(true) > $deadline) {
            failConcurrency("Timed out waiting for {$name}.");
        }

        usleep(50_000);
    }
}

try {
    $mode = $argv[1] ?? '';
    $worker = $argv[2] ?? '';

    $scenario = getenv('MYSQL_TIMETABLE_SCENARIO') ?: 'class';

    if (! in_array($scenario, ['class', 'teacher'], true)) {
        failConcurrency('Unsupported timetable concurrency scenario.');
    }

    if (
        ! in_array($mode, ['seed', 'worker', 'verify'], true)
        || ($mode === 'worker' && ! in_array($worker, ['a', 'b'], true))
    ) {
        failConcurrency('Invalid test command.');
    }

    if (
        PHP_OS_FAMILY !== 'Linux'
        || getenv('CI') !== 'true'
        || getenv('RUN_MYSQL_SCHEDULING_INTEGRATION') !== '1'
        || config('app.env') !== 'testing'
        || config('database.default') !== 'mysql'
    ) {
        failConcurrency('Dedicated MySQL CI environment required.');
    }

    $config = config('database.connections.mysql');

    if (
        ($config['host'] ?? null) !== '127.0.0.1'
        || (int) ($config['port'] ?? 0) !== 3306
        || ($config['database'] ?? null) !== 'scheduling_integration_ci'
        || ($config['username'] ?? null) !== 'scheduling_ci'
        || ! empty($config['url'])
        || ! empty($config['unix_socket'])
    ) {
        failConcurrency('Unexpected database configuration.');
    }

    $identity = DB::selectOne(
        'SELECT DATABASE() AS database_name,
                CONNECTION_ID() AS connection_id'
    );

    if ($identity?->database_name !== 'scheduling_integration_ci') {
        failConcurrency('Connected to an unexpected database.');
    }

    if ($mode === 'seed') {
        $yearNumber = $scenario === 'teacher' ? 2041 : 2040;

        $year = AcademicYear::factory()->create([
            'year' => $yearNumber,
            'name' => 'MySQL Concurrency '.$yearNumber,
            'start_date' => $yearNumber.'-01-01',
            'end_date' => $yearNumber.'-12-31',
        ]);

        $term = AcademicTerm::factory()->create([
            'academic_year_id' => $year->id,
            'name' => 'Term 1',
            'term_number' => 1,
            'start_date' => $yearNumber.'-01-01',
            'end_date' => $yearNumber.'-04-30',
        ]);

        $subject = Subject::factory()->create([
            'status' => Subject::STATUS_ACTIVE,
        ]);

        $admin = User::factory()->create([
            'role' => User::ROLE_ADMIN,
            'is_active' => true,
        ]);

        $sharedClass = null;
        $sharedTeacher = null;

        if ($scenario === 'class') {
            $sharedClass = AcademicClass::factory()->create([
                'academic_year' => $yearNumber,
                'status' => AcademicClass::STATUS_ACTIVE,
            ]);

            $sharedClass->subjects()->attach($subject->id);
        } else {
            $sharedTeacher = Teacher::factory()->create([
                'status' => Teacher::STATUS_ACTIVE,
            ]);
        }

        $assignments = [];

        foreach (['a', 'b'] as $name) {
            $class = $sharedClass;

            if ($class === null) {
                $class = AcademicClass::factory()->create([
                    'academic_year' => $yearNumber,
                    'status' => AcademicClass::STATUS_ACTIVE,
                ]);

                $class->subjects()->attach($subject->id);
            }

            $teacher = $sharedTeacher;

            if ($teacher === null) {
                $teacher = Teacher::factory()->create([
                    'status' => Teacher::STATUS_ACTIVE,
                ]);
            }

            $assignment = TeachingAssignment::factory()->create([
                'teacher_id' => $teacher->id,
                'academic_class_id' => $class->id,
                'subject_id' => $subject->id,
            ]);

            $assignments[$name] = $assignment->id;
        }

        $fixture = [
            'scenario' => $scenario,
            'term_id' => $term->id,
            'admin_id' => $admin->id,
            'assignments' => $assignments,
        ];

        writeSignal(
            'timetable-fixture.json',
            json_encode($fixture, JSON_THROW_ON_ERROR)
        );

        echo "PASS: Synthetic timetable fixture created.\n";

        exit(0);
    }

    $fixture = json_decode(
        file_get_contents(concurrencyFile('timetable-fixture.json')),
        true,
        512,
        JSON_THROW_ON_ERROR
    );

    if (($fixture['scenario'] ?? null) !== $scenario) {
        failConcurrency('Fixture does not match selected scenario.');
    }

    if ($mode === 'worker') {
        $admin = User::query()->findOrFail($fixture['admin_id']);

        writeSignal(
            "timetable-{$worker}-connection",
            (string) $identity->connection_id
        );

        writeSignal("timetable-{$worker}-ready");

        awaitSignal('start-timetable-workers');

        writeSignal("timetable-{$worker}-attempting");

        $attributes = [
            'academic_term_id' => $fixture['term_id'],
            'teaching_assignment_id' => $fixture['assignments'][$worker],
            'day_of_week' => 1,
            'start_time' => $worker === 'a' ? '08:00' : '08:15',
            'end_time' => $worker === 'a' ? '08:45' : '09:00',
        ];

        try {
            $entry = app(TimetableSchedulingService::class)
                ->create($attributes, $admin);

            writeSignal(
                "timetable-{$worker}-result",
                'created:'.$entry->id
            );

            echo "PASS: Worker {$worker} created a timetable entry.\n";
        } catch (ValidationException $exception) {
            if (! array_key_exists('start_time', $exception->errors())) {
                throw $exception;
            }

            writeSignal("timetable-{$worker}-result", 'conflict');

            echo "PASS: Worker {$worker} rejected conflicting timetable.\n";
        }

        exit(0);
    }

    $results = [
        trim(file_get_contents(concurrencyFile('timetable-a-result'))),
        trim(file_get_contents(concurrencyFile('timetable-b-result'))),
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
        failConcurrency('Expected exactly one creation and one conflict.');
    }

    $assignmentA = TeachingAssignment::query()
        ->findOrFail($fixture['assignments']['a']);

    $assignmentB = TeachingAssignment::query()
        ->findOrFail($fixture['assignments']['b']);

    if ($scenario === 'teacher') {
        if (
            $assignmentA->teacher_id !== $assignmentB->teacher_id
            || $assignmentA->academic_class_id
                === $assignmentB->academic_class_id
        ) {
            failConcurrency(
                'Teacher scenario must use one teacher and two classes.'
            );
        }
    } else {
        if (
            $assignmentA->academic_class_id
                !== $assignmentB->academic_class_id
            || $assignmentA->teacher_id === $assignmentB->teacher_id
        ) {
            failConcurrency(
                'Class scenario must use one class and two teachers.'
            );
        }
    }

    $entries = DB::table('timetable_entries')
        ->where('academic_term_id', $fixture['term_id'])
        ->get();

    if ($entries->count() !== 1) {
        failConcurrency('Expected exactly one committed timetable entry.');
    }

    $entry = $entries->first();

    if (
        (int) $entry->created_by !== (int) $fixture['admin_id']
        || ! in_array(
            (int) $entry->teaching_assignment_id,
            array_values($fixture['assignments']),
            true
        )
    ) {
        failConcurrency('Unexpected committed timetable entry.');
    }

    $createdId = (int) substr($created[0], strlen('created:'));

    if ((int) $entry->id !== $createdId) {
        failConcurrency('Worker result does not match committed entry.');
    }

    $auditCount = DB::table('audit_logs')
        ->where('event', 'timetable.entry.created')
        ->where('auditable_type', (new TimetableEntry)->getMorphClass())
        ->where('auditable_id', $createdId)
        ->where('user_id', $fixture['admin_id'])
        ->count();

    if ($auditCount !== 1) {
        failConcurrency('Expected exactly one matching audit event.');
    }

    $totalCreationAudits = DB::table('audit_logs')
        ->where('event', 'timetable.entry.created')
        ->where('user_id', $fixture['admin_id'])
        ->count();

    if ($totalCreationAudits !== 1) {
        failConcurrency('Unexpected additional timetable creation audits.');
    }

    echo "PASS: Exactly one conflicting timetable creation committed.\n";
    echo "PASS: Exactly one matching creation audit recorded.\n";
} catch (Throwable $exception) {
    failConcurrency(get_class($exception).': '.$exception->getMessage());
}

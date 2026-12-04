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
        'SELECT DATABASE() AS database_name'
    );

    if ($identity?->database_name !== 'scheduling_integration_ci') {
        failConcurrency('Connected to an unexpected database.');
    }

    if ($mode === 'seed') {
        $year = AcademicYear::factory()->create([
            'year' => 2040,
            'name' => 'MySQL Concurrency 2040',
            'start_date' => '2040-01-01',
            'end_date' => '2040-12-31',
        ]);

        $term = AcademicTerm::factory()->create([
            'academic_year_id' => $year->id,
            'name' => 'Term 1',
            'term_number' => 1,
            'start_date' => '2040-01-01',
            'end_date' => '2040-04-30',
        ]);

        $class = AcademicClass::factory()->create([
            'academic_year' => 2040,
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

        $fixture = [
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

    if ($mode === 'worker') {
        $admin = User::query()->findOrFail($fixture['admin_id']);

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
        ->count();

    if ($totalCreationAudits !== 1) {
        failConcurrency('Unexpected additional timetable creation audits.');
    }

    echo "PASS: Exactly one conflicting timetable creation committed.\n";
    echo "PASS: Exactly one matching creation audit recorded.\n";
} catch (Throwable $exception) {
    failConcurrency(get_class($exception).': '.$exception->getMessage());
}

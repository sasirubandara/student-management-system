<?php

use App\Models\User;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;

require __DIR__.'/guard.php';

if (PHP_SAPI !== 'cli') {
    exit(1);
}

$app = loadFixtureApplication();
$app->make(Kernel::class)->bootstrap();

$root = getenv('LOAD_FIXTURE_ROOT');
$size = getenv('LOAD_FIXTURE_SIZE');
$counts = match ($size) {
    'small' => [240, 12, 24, 8, 8, 2],
    'standard' => [1200, 24, 48, 12, 16, 3],
    'large' => [3600, 36, 72, 12, 24, 4],
    default => throw new RuntimeException('Invalid fixture size.'),
};

if (config('database.default') !== 'sqlite' || config('database.connections.sqlite.database') !== $root.'/fixture.sqlite'
    || config('database.connections.sqlite.url') || DB::select("SELECT name FROM sqlite_master WHERE type = 'table'") !== []) {
    throw new RuntimeException('Fixture database must be empty and isolated.');
}

if (Artisan::call('migrate', ['--force' => true, '--no-interaction' => true]) !== 0) {
    throw new RuntimeException('Fixture migration failed.');
}

DB::statement('PRAGMA journal_mode = WAL');

[$students, $classes, $teachers, $subjects, $sessions, $exams] = $counts;
$stamp = ['created_at' => now(), 'updated_at' => now()];
$insert = static function (string $table, array $rows): void {
    foreach (array_chunk($rows, 50) as $chunk) {
        DB::table($table)->insert($chunk);
    }
};

$password = bin2hex(random_bytes(32));
$user = User::create([
    'name' => 'Synthetic Load Administrator',
    'email' => 'load@example.test',
    'password' => $password,
    'role' => User::ROLE_ADMIN,
    'is_active' => true,
]);

DB::transaction(function () use ($students, $classes, $teachers, $subjects, $sessions, $exams, $stamp, $insert, $user): void {
    $insert('students', array_map(fn ($id) => $stamp + [
        'id' => $id, 'student_number' => 'LOAD-S'.$id, 'first_name' => 'Load', 'last_name' => 'Student '.$id,
        'enrollment_date' => '2026-01-01', 'status' => $id % 5 === 0 ? 'inactive' : 'active',
    ], range(1, $students)));
    $insert('teachers', array_map(fn ($id) => $stamp + [
        'id' => $id, 'teacher_number' => 'LOAD-T'.$id, 'first_name' => 'Load', 'last_name' => 'Teacher '.$id,
        'employment_date' => '2026-01-01', 'status' => 'active',
    ], range(1, $teachers)));
    $insert('academic_classes', array_map(fn ($id) => $stamp + [
        'id' => $id, 'name' => 'Load Class '.$id, 'code' => 'LOAD-C'.$id, 'grade_level' => 1 + $id % 12,
        'academic_year' => 2026, 'status' => 'active',
    ], range(1, $classes)));
    $insert('subjects', array_map(fn ($id) => $stamp + [
        'id' => $id, 'name' => 'Load Subject '.$id, 'code' => 'LOAD-U'.$id, 'status' => 'active',
    ], range(1, $subjects)));
    $insert('student_enrollments', array_map(fn ($id) => $stamp + [
        'id' => $id, 'student_id' => $id, 'academic_class_id' => 1 + ($id - 1) % $classes,
        'enrollment_date' => '2026-01-01', 'status' => $id % 5 === 0 ? 'withdrawn' : 'active',
    ], range(1, $students)));

    for ($class = 1; $class <= $classes; $class++) {
        $subject = 1 + ($class - 1) % $subjects;
        DB::table('academic_class_subject')->insert($stamp + ['academic_class_id' => $class, 'subject_id' => $subject]);
        DB::table('teaching_assignments')->insert($stamp + [
            'id' => $class, 'teacher_id' => $class, 'academic_class_id' => $class, 'subject_id' => $subject,
        ]);
        for ($day = 1; $day <= $sessions; $day++) {
            $session = DB::table('attendance_sessions')->insertGetId($stamp + [
                'teaching_assignment_id' => $class, 'attendance_date' => sprintf('2026-02-%02d', $day), 'created_by' => $user->id,
            ]);
            $rows = [];
            for ($id = $class; $id <= $students; $id += $classes) {
                $rows[] = $stamp + ['attendance_session_id' => $session, 'student_enrollment_id' => $id, 'status' => $id % 7 === 0 ? 'absent' : 'present'];
            }
            $insert('student_attendances', $rows);
        }
        for ($day = 1; $day <= $exams; $day++) {
            $exam = DB::table('examinations')->insertGetId($stamp + [
                'teaching_assignment_id' => $class, 'title' => 'Load Quiz '.$day, 'exam_type' => 'quiz',
                'exam_date' => sprintf('2026-03-%02d', $day), 'maximum_marks' => 100, 'pass_marks' => 50, 'created_by' => $user->id,
            ]);
            $rows = [];
            for ($id = $class; $id <= $students; $id += $classes) {
                $rows[] = $stamp + ['examination_id' => $exam, 'student_enrollment_id' => $id, 'marks_obtained' => 80, 'grade' => 'A'];
            }
            $insert('examination_results', $rows);
        }
    }
});

$tokens = [];
for ($i = 0; $i < 24; $i++) {
    $tokens[] = $user->createToken('synthetic-load', ['read'], now()->addHour())->plainTextToken;
}

umask(0077);
file_put_contents($root.'/credentials.json', json_encode([
    'tokens' => $tokens,
    'password' => $password,
    'dataset' => [
        'students' => $students, 'active_students' => $students - intdiv($students, 5), 'teachers' => $teachers,
        'classes' => $classes, 'subjects' => $subjects, 'attendance_sessions' => $classes * $sessions,
        'attendance_records' => $students * $sessions, 'examinations' => $classes * $exams, 'examination_results' => $students * $exams,
    ],
], JSON_THROW_ON_ERROR));

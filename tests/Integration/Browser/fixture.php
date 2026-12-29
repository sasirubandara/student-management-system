<?php

use App\Models\AcademicClass;
use App\Models\AttendanceSession;
use App\Models\ReportExportRequest;
use App\Models\Student;
use App\Models\StudentAttendance;
use App\Models\StudentEnrollment;
use App\Models\Subject;
use App\Models\Teacher;
use App\Models\TeachingAssignment;
use App\Models\User;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;

require __DIR__.'/guard.php';

if (PHP_SAPI !== 'cli') {
    exit(1);
}

$app = browserFixtureApplication();
$app->make(Kernel::class)->bootstrap();

$root = getenv('BROWSER_FIXTURE_ROOT');

if (config('database.default') !== 'sqlite'
    || config('database.connections.sqlite.database') !== $root.'/fixture.sqlite'
    || config('database.connections.sqlite.url')
    || config('queue.default') !== 'database'
    || config('filesystems.disks.local.root') !== $root.'/storage/app/private') {
    throw new RuntimeException('Browser fixture configuration is not isolated.');
}

if (($argv[1] ?? '') === 'worker') {
    if (Artisan::call('queue:work', [
        'connection' => 'database',
        '--queue' => 'report-exports',
        '--once' => true,
        '--tries' => 1,
        '--timeout' => 60,
        '--no-interaction' => true,
    ]) !== 0) {
        throw new RuntimeException('Browser fixture worker failed.');
    }

    exit(0);
}

if (($argv[1] ?? '') === 'verify') {
    require __DIR__.'/probe.php';
    echo json_encode(browserExportProbe(), JSON_THROW_ON_ERROR);

    exit(0);
}

if (($argv[1] ?? '') === 'expire') {
    if (ReportExportRequest::query()->where('status', ReportExportRequest::STATUS_COMPLETED)->update(['expires_at' => now()->subMinute()]) !== 1) {
        throw new RuntimeException('Expected one completed synthetic export.');
    }

    exit(0);
}

if (($argv[1] ?? '') !== 'seed' || DB::select("SELECT name FROM sqlite_master WHERE type = 'table'") !== []) {
    throw new RuntimeException('Browser fixture requires an empty database.');
}

if (Artisan::call('migrate', ['--force' => true, '--no-interaction' => true]) !== 0) {
    throw new RuntimeException('Browser fixture migration failed.');
}

DB::statement('PRAGMA journal_mode = WAL');

$password = getenv('BROWSER_FIXTURE_PASSWORD');
$admin = User::factory()->create([
    'name' => 'Synthetic Browser Administrator',
    'email' => 'browser-admin@example.test',
    'password' => $password,
    'role' => User::ROLE_ADMIN,
    'is_active' => true,
]);
User::factory()->create([
    'name' => 'Synthetic Browser Staff',
    'email' => 'browser-staff@example.test',
    'password' => $password,
    'role' => User::ROLE_STAFF,
    'is_active' => true,
]);

$student = Student::factory()->create([
    'student_number' => 'E2E-EXISTING',
    'first_name' => 'Synthetic',
    'last_name' => 'Existing',
    'email' => 'existing@example.test',
    'status' => Student::STATUS_ACTIVE,
]);
$teacher = Teacher::factory()->create(['status' => Teacher::STATUS_ACTIVE]);
$class = AcademicClass::factory()->create(['status' => AcademicClass::STATUS_ACTIVE]);
$subject = Subject::factory()->create(['status' => Subject::STATUS_ACTIVE]);
$class->subjects()->syncWithoutDetaching([$subject->id]);
$assignment = TeachingAssignment::create([
    'teacher_id' => $teacher->id,
    'academic_class_id' => $class->id,
    'subject_id' => $subject->id,
]);
$enrollment = StudentEnrollment::create([
    'student_id' => $student->id,
    'academic_class_id' => $class->id,
    'enrollment_date' => '2026-01-01',
    'status' => 'active',
]);
$session = AttendanceSession::create([
    'teaching_assignment_id' => $assignment->id,
    'attendance_date' => '2026-02-01',
    'created_by' => $admin->id,
]);
StudentAttendance::create([
    'attendance_session_id' => $session->id,
    'student_enrollment_id' => $enrollment->id,
    'status' => 'present',
]);

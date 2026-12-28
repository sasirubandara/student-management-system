<?php

use App\Models\AcademicClass;
use App\Models\ReportExportRequest;
use App\Models\Subject;
use App\Models\Teacher;
use App\Models\TeachingAssignment;
use App\Models\User;
use Illuminate\Contracts\Console\Kernel;

require __DIR__.'/../../vendor/autoload.php';

$app = require __DIR__.'/../../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

if (! app()->environment('testing') || config('database.default') !== 'sqlite') {
    throw new RuntimeException('Browser fixture requires isolated testing SQLite.');
}

$user = User::factory()->create([
    'email' => 'csp-browser@example.test',
    'password' => bcrypt('synthetic-browser-password'),
    'role' => User::ROLE_ADMIN,
    'is_active' => true,
]);

$teacher = Teacher::factory()->create(['status' => Teacher::STATUS_ACTIVE]);
$class = AcademicClass::factory()->create(['status' => AcademicClass::STATUS_ACTIVE]);
$subject = Subject::factory()->create(['status' => Subject::STATUS_ACTIVE]);
$class->subjects()->syncWithoutDetaching([$subject->id]);
TeachingAssignment::create([
    'teacher_id' => $teacher->id,
    'academic_class_id' => $class->id,
    'subject_id' => $subject->id,
]);

ReportExportRequest::create([
    'requested_by' => $user->id,
    'report_type' => ReportExportRequest::REPORT_ATTENDANCE,
    'format' => ReportExportRequest::FORMAT_PDF,
    'filters' => [],
    'status' => ReportExportRequest::STATUS_PENDING,
]);

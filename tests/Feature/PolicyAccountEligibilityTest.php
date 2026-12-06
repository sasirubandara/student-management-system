<?php

use App\Models\User;
use App\Policies\AcademicClassPolicy;
use App\Policies\AcademicTermPolicy;
use App\Policies\AcademicYearPolicy;
use App\Policies\ApplicationSettingPolicy;
use App\Policies\AttendanceSessionPolicy;
use App\Policies\AuditLogPolicy;
use App\Policies\ExaminationPolicy;
use App\Policies\ExaminationResultPolicy;
use App\Policies\StudentAttendancePolicy;
use App\Policies\StudentEnrollmentPolicy;
use App\Policies\StudentPolicy;
use App\Policies\StudentPromotionPolicy;
use App\Policies\SubjectPolicy;
use App\Policies\TeacherPolicy;
use App\Policies\TeachingAssignmentPolicy;
use App\Policies\TimetableEntryPolicy;
use App\Policies\UserPolicy;

dataset('application authorization policies', [
    'academic classes' => [AcademicClassPolicy::class, true],
    'academic terms' => [AcademicTermPolicy::class, true],
    'academic years' => [AcademicYearPolicy::class, true],
    'application settings' => [ApplicationSettingPolicy::class, false],
    'attendance sessions' => [AttendanceSessionPolicy::class, true],
    'audit logs' => [AuditLogPolicy::class, false],
    'examinations' => [ExaminationPolicy::class, true],
    'examination results' => [ExaminationResultPolicy::class, true],
    'student attendance' => [StudentAttendancePolicy::class, true],
    'student enrollments' => [StudentEnrollmentPolicy::class, true],
    'students' => [StudentPolicy::class, true],
    'student promotions' => [StudentPromotionPolicy::class, true],
    'subjects' => [SubjectPolicy::class, true],
    'teachers' => [TeacherPolicy::class, true],
    'teaching assignments' => [TeachingAssignmentPolicy::class, true],
    'timetable entries' => [TimetableEntryPolicy::class, true],
    'user management' => [UserPolicy::class, false],
]);

it('allows active administrators to view authorized resource listings', function (
    string $policyClass,
    bool $staffMayView
): void {
    $user = User::factory()->make([
        'role' => User::ROLE_ADMIN,
        'is_active' => true,
    ]);

    expect(app($policyClass)->viewAny($user))
        ->toBeTrue();
})->with('application authorization policies');

it('preserves active staff resource listing permissions', function (
    string $policyClass,
    bool $staffMayView
): void {
    $user = User::factory()->make([
        'role' => User::ROLE_STAFF,
        'is_active' => true,
    ]);

    expect(app($policyClass)->viewAny($user))
        ->toBe($staffMayView);
})->with('application authorization policies');

it('denies inactive administrators access to resource listings', function (
    string $policyClass,
    bool $staffMayView
): void {
    $user = User::factory()->make([
        'role' => User::ROLE_ADMIN,
        'is_active' => false,
    ]);

    expect(app($policyClass)->viewAny($user))
        ->toBeFalse();
})->with('application authorization policies');

it('denies inactive staff access to resource listings', function (
    string $policyClass,
    bool $staffMayView
): void {
    $user = User::factory()->make([
        'role' => User::ROLE_STAFF,
        'is_active' => false,
    ]);

    expect(app($policyClass)->viewAny($user))
        ->toBeFalse();
})->with('application authorization policies');

it('denies unsupported account roles access to resource listings', function (
    string $policyClass,
    bool $staffMayView
): void {
    $user = User::factory()->make([
        'role' => 'unsupported-role',
        'is_active' => true,
    ]);

    expect(app($policyClass)->viewAny($user))
        ->toBeFalse();
})->with('application authorization policies');

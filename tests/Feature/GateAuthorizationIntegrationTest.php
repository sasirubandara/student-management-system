<?php

use App\Models\AcademicClass;
use App\Models\AcademicTerm;
use App\Models\AcademicYear;
use App\Models\ApplicationSetting;
use App\Models\AttendanceSession;
use App\Models\AuditLog;
use App\Models\Examination;
use App\Models\ExaminationResult;
use App\Models\Student;
use App\Models\StudentAttendance;
use App\Models\StudentEnrollment;
use App\Models\StudentPromotion;
use App\Models\Subject;
use App\Models\Teacher;
use App\Models\TeachingAssignment;
use App\Models\TimetableEntry;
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
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\Gate;

dataset('application gate policy mappings', [
    'academic classes' => [
        AcademicClass::class, AcademicClassPolicy::class, true,
    ],
    'academic terms' => [
        AcademicTerm::class, AcademicTermPolicy::class, true,
    ],
    'academic years' => [
        AcademicYear::class, AcademicYearPolicy::class, true,
    ],
    'application settings' => [
        ApplicationSetting::class, ApplicationSettingPolicy::class, false,
    ],
    'attendance sessions' => [
        AttendanceSession::class, AttendanceSessionPolicy::class, true,
    ],
    'audit logs' => [
        AuditLog::class, AuditLogPolicy::class, false,
    ],
    'examinations' => [
        Examination::class, ExaminationPolicy::class, true,
    ],
    'examination results' => [
        ExaminationResult::class, ExaminationResultPolicy::class, true,
    ],
    'student attendance' => [
        StudentAttendance::class, StudentAttendancePolicy::class, true,
    ],
    'student enrollments' => [
        StudentEnrollment::class, StudentEnrollmentPolicy::class, true,
    ],
    'students' => [
        Student::class, StudentPolicy::class, true,
    ],
    'student promotions' => [
        StudentPromotion::class, StudentPromotionPolicy::class, true,
    ],
    'subjects' => [
        Subject::class, SubjectPolicy::class, true,
    ],
    'teachers' => [
        Teacher::class, TeacherPolicy::class, true,
    ],
    'teaching assignments' => [
        TeachingAssignment::class, TeachingAssignmentPolicy::class, true,
    ],
    'timetable entries' => [
        TimetableEntry::class, TimetableEntryPolicy::class, true,
    ],
    'user management' => [
        User::class, UserPolicy::class, false,
    ],
]);

it('resolves the expected authorization policy for each application model', function (
    string $modelClass,
    string $policyClass,
    bool $staffMayView
): void {
    expect(Gate::getPolicyFor($modelClass))
        ->toBeInstanceOf($policyClass);
})->with('application gate policy mappings');

it('authorizes active administrator listings through Laravel gates', function (
    string $modelClass,
    string $policyClass,
    bool $staffMayView
): void {
    $administrator = User::factory()->make([
        'role' => User::ROLE_ADMIN,
        'is_active' => true,
    ]);

    expect(Gate::forUser($administrator)->allows('viewAny', $modelClass))
        ->toBeTrue();
})->with('application gate policy mappings');

it('preserves staff listing permissions through Laravel gates', function (
    string $modelClass,
    string $policyClass,
    bool $staffMayView
): void {
    $staff = User::factory()->make([
        'role' => User::ROLE_STAFF,
        'is_active' => true,
    ]);

    expect(Gate::forUser($staff)->allows('viewAny', $modelClass))
        ->toBe($staffMayView);
})->with('application gate policy mappings');

it('denies inactive administrators through Laravel gates', function (
    string $modelClass,
    string $policyClass,
    bool $staffMayView
): void {
    $administrator = User::factory()->make([
        'role' => User::ROLE_ADMIN,
        'is_active' => false,
    ]);

    expect(Gate::forUser($administrator)->denies('viewAny', $modelClass))
        ->toBeTrue();
})->with('application gate policy mappings');

it('denies inactive staff through Laravel gates', function (
    string $modelClass,
    string $policyClass,
    bool $staffMayView
): void {
    $staff = User::factory()->make([
        'role' => User::ROLE_STAFF,
        'is_active' => false,
    ]);

    expect(Gate::forUser($staff)->denies('viewAny', $modelClass))
        ->toBeTrue();
})->with('application gate policy mappings');

it('denies unsupported account roles through Laravel gates', function (
    string $modelClass,
    string $policyClass,
    bool $staffMayView
): void {
    $user = User::factory()->make([
        'role' => 'unsupported-role',
        'is_active' => true,
    ]);

    expect(Gate::forUser($user)->denies('viewAny', $modelClass))
        ->toBeTrue();
})->with('application gate policy mappings');

it('denies unauthenticated users access to protected resource listings', function (
    string $modelClass,
    string $policyClass,
    bool $staffMayView
): void {
    $this->actingAsGuest();

    expect(Gate::denies('viewAny', $modelClass))
        ->toBeTrue();
})->with('application gate policy mappings');

it('resolves authorization policies for individual model instances', function (
    string $modelClass,
    string $policyClass,
    bool $staffMayView
): void {
    expect(Gate::getPolicyFor(new $modelClass))
        ->toBeInstanceOf($policyClass);
})->with('application gate policy mappings');

it('denies undefined authorization abilities for active administrators', function (): void {
    $administrator = User::factory()->make([
        'role' => User::ROLE_ADMIN,
        'is_active' => true,
    ]);

    expect(
        Gate::forUser($administrator)
            ->denies('undefined-application-ability', Student::class)
    )->toBeTrue();
});

it('does not grant administrators unsupported academic year deletion permissions', function (): void {
    $administrator = User::factory()->make([
        'role' => User::ROLE_ADMIN,
        'is_active' => true,
    ]);

    expect(
        Gate::forUser($administrator)
            ->denies('delete', new AcademicYear)
    )->toBeTrue();
});

it('does not grant administrators unsupported academic term deletion permissions', function (): void {
    $administrator = User::factory()->make([
        'role' => User::ROLE_ADMIN,
        'is_active' => true,
    ]);

    expect(
        Gate::forUser($administrator)
            ->denies('delete', new AcademicTerm)
    )->toBeTrue();
});

it('throws an authorization exception when a prohibited action is authorized', function (): void {
    $staff = User::factory()->make([
        'role' => User::ROLE_STAFF,
        'is_active' => true,
    ]);

    expect(
        fn () => Gate::forUser($staff)
            ->authorize('create', User::class)
    )->toThrow(AuthorizationException::class);
});

it('authorizes an individual resource using its resolved policy', function (): void {
    $staff = User::factory()->make([
        'role' => User::ROLE_STAFF,
        'is_active' => true,
    ]);

    expect(
        Gate::forUser($staff)->allows('view', new Student)
    )->toBeTrue();

    expect(
        Gate::forUser($staff)->denies('delete', new Student)
    )->toBeTrue();
});

it('uses the explicitly supplied actor rather than the authenticated administrator', function (): void {
    $administrator = User::factory()->create([
        'role' => User::ROLE_ADMIN,
        'is_active' => true,
    ]);

    $staff = User::factory()->make([
        'role' => User::ROLE_STAFF,
        'is_active' => true,
    ]);

    $this->actingAs($administrator);

    expect(Gate::allows('create', User::class))
        ->toBeTrue();

    expect(Gate::forUser($staff)->denies('create', User::class))
        ->toBeTrue();
});

it('applies policy eligibility through the user authorization helper', function (): void {
    $administrator = User::factory()->make([
        'role' => User::ROLE_ADMIN,
        'is_active' => true,
    ]);

    expect($administrator->can('create', User::class))
        ->toBeTrue();

    $administrator->is_active = false;

    expect($administrator->can('create', User::class))
        ->toBeFalse();
});

<?php

use App\Models\AcademicClass;
use App\Models\AcademicTerm;
use App\Models\AcademicYear;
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

dataset('application policy action matrix', [
    'academic class view' => [
        AcademicClassPolicy::class, 'view', AcademicClass::class, true, true,
    ],
    'academic class create' => [
        AcademicClassPolicy::class, 'create', null, true, false,
    ],
    'academic class update' => [
        AcademicClassPolicy::class, 'update', AcademicClass::class, true, false,
    ],
    'academic class delete' => [
        AcademicClassPolicy::class, 'delete', AcademicClass::class, true, false,
    ],

    'academic term view' => [
        AcademicTermPolicy::class, 'view', AcademicTerm::class, true, true,
    ],
    'academic term create' => [
        AcademicTermPolicy::class, 'create', null, true, false,
    ],
    'academic term update' => [
        AcademicTermPolicy::class, 'update', AcademicTerm::class, true, false,
    ],
    'academic term delete' => [
        AcademicTermPolicy::class, 'delete', AcademicTerm::class, false, false,
    ],

    'academic year view' => [
        AcademicYearPolicy::class, 'view', AcademicYear::class, true, true,
    ],
    'academic year create' => [
        AcademicYearPolicy::class, 'create', null, true, false,
    ],
    'academic year update' => [
        AcademicYearPolicy::class, 'update', AcademicYear::class, true, false,
    ],
    'academic year delete' => [
        AcademicYearPolicy::class, 'delete', AcademicYear::class, false, false,
    ],

    'application settings manage' => [
        ApplicationSettingPolicy::class, 'manage', null, true, false,
    ],

    'attendance session view' => [
        AttendanceSessionPolicy::class, 'view', AttendanceSession::class, true, true,
    ],
    'attendance session create' => [
        AttendanceSessionPolicy::class, 'create', null, true, true,
    ],
    'attendance session update' => [
        AttendanceSessionPolicy::class, 'update', AttendanceSession::class, true, true,
    ],
    'attendance session delete' => [
        AttendanceSessionPolicy::class, 'delete', AttendanceSession::class, true, false,
    ],

    'audit log view' => [
        AuditLogPolicy::class, 'view', AuditLog::class, true, false,
    ],

    'examination view' => [
        ExaminationPolicy::class, 'view', Examination::class, true, true,
    ],
    'examination create' => [
        ExaminationPolicy::class, 'create', null, true, true,
    ],
    'examination update' => [
        ExaminationPolicy::class, 'update', Examination::class, true, true,
    ],
    'examination delete' => [
        ExaminationPolicy::class, 'delete', Examination::class, true, false,
    ],

    'examination result view' => [
        ExaminationResultPolicy::class, 'view', ExaminationResult::class, true, true,
    ],
    'examination result create' => [
        ExaminationResultPolicy::class, 'create', null, true, true,
    ],
    'examination result update' => [
        ExaminationResultPolicy::class, 'update', ExaminationResult::class, true, true,
    ],
    'examination result delete' => [
        ExaminationResultPolicy::class, 'delete', ExaminationResult::class, true, false,
    ],

    'student attendance view' => [
        StudentAttendancePolicy::class, 'view', StudentAttendance::class, true, true,
    ],
    'student attendance create' => [
        StudentAttendancePolicy::class, 'create', null, true, true,
    ],
    'student attendance update' => [
        StudentAttendancePolicy::class, 'update', StudentAttendance::class, true, true,
    ],
    'student attendance delete' => [
        StudentAttendancePolicy::class, 'delete', StudentAttendance::class, true, false,
    ],

    'student enrollment view' => [
        StudentEnrollmentPolicy::class, 'view', StudentEnrollment::class, true, true,
    ],
    'student enrollment create' => [
        StudentEnrollmentPolicy::class, 'create', null, true, false,
    ],
    'student enrollment update' => [
        StudentEnrollmentPolicy::class, 'update', StudentEnrollment::class, true, false,
    ],

    'student view' => [
        StudentPolicy::class, 'view', Student::class, true, true,
    ],
    'student create' => [
        StudentPolicy::class, 'create', null, true, true,
    ],
    'student update' => [
        StudentPolicy::class, 'update', Student::class, true, true,
    ],
    'student delete' => [
        StudentPolicy::class, 'delete', Student::class, true, false,
    ],
    'student restore' => [
        StudentPolicy::class, 'restore', Student::class, true, false,
    ],
    'student view archived' => [
        StudentPolicy::class, 'viewArchived', null, true, false,
    ],

    'student promotion view' => [
        StudentPromotionPolicy::class, 'view', StudentPromotion::class, true, true,
    ],
    'student promotion create' => [
        StudentPromotionPolicy::class, 'create', null, true, false,
    ],

    'subject view' => [
        SubjectPolicy::class, 'view', Subject::class, true, true,
    ],
    'subject create' => [
        SubjectPolicy::class, 'create', null, true, false,
    ],
    'subject update' => [
        SubjectPolicy::class, 'update', Subject::class, true, false,
    ],
    'subject delete' => [
        SubjectPolicy::class, 'delete', Subject::class, true, false,
    ],

    'teacher view' => [
        TeacherPolicy::class, 'view', Teacher::class, true, true,
    ],
    'teacher create' => [
        TeacherPolicy::class, 'create', null, true, false,
    ],
    'teacher update' => [
        TeacherPolicy::class, 'update', Teacher::class, true, false,
    ],
    'teacher delete' => [
        TeacherPolicy::class, 'delete', Teacher::class, true, false,
    ],
    'teacher restore' => [
        TeacherPolicy::class, 'restore', Teacher::class, true, false,
    ],
    'teacher view archived' => [
        TeacherPolicy::class, 'viewArchived', null, true, false,
    ],

    'teaching assignment view' => [
        TeachingAssignmentPolicy::class, 'view', TeachingAssignment::class, true, true,
    ],
    'teaching assignment create' => [
        TeachingAssignmentPolicy::class, 'create', null, true, false,
    ],
    'teaching assignment update' => [
        TeachingAssignmentPolicy::class, 'update', TeachingAssignment::class, true, false,
    ],
    'teaching assignment delete' => [
        TeachingAssignmentPolicy::class, 'delete', TeachingAssignment::class, true, false,
    ],

    'timetable entry view' => [
        TimetableEntryPolicy::class, 'view', TimetableEntry::class, true, true,
    ],
    'timetable entry create' => [
        TimetableEntryPolicy::class, 'create', null, true, false,
    ],
    'timetable entry update' => [
        TimetableEntryPolicy::class, 'update', TimetableEntry::class, true, false,
    ],
    'timetable entry delete' => [
        TimetableEntryPolicy::class, 'delete', TimetableEntry::class, true, false,
    ],

    'user create' => [
        UserPolicy::class, 'create', null, true, false,
    ],
    'user update role' => [
        UserPolicy::class, 'updateRole', User::class, true, false,
    ],
    'user update status' => [
        UserPolicy::class, 'updateStatus', User::class, true, false,
    ],
]);

dataset('policy account scenarios', [
    'active administrator' => [User::ROLE_ADMIN, true],
    'active staff' => [User::ROLE_STAFF, true],
    'inactive administrator' => [User::ROLE_ADMIN, false],
    'inactive staff' => [User::ROLE_STAFF, false],
    'unsupported active role' => ['unsupported-role', true],
    'unsupported inactive role' => ['unsupported-role', false],
]);

it('enforces the expected authorization decision for each policy action', function (
    string $policyClass,
    string $ability,
    ?string $resourceClass,
    bool $administratorAllowed,
    bool $staffAllowed,
    string $role,
    bool $active
): void {
    $actor = User::factory()->make([
        'role' => $role,
        'is_active' => $active,
    ]);

    $policy = app($policyClass);

    $arguments = [$actor];

    if ($resourceClass !== null) {
        $arguments[] = new $resourceClass;
    }

    $expected = $active && match ($role) {
        User::ROLE_ADMIN => $administratorAllowed,
        User::ROLE_STAFF => $staffAllowed,
        default => false,
    };

    expect($policy->{$ability}(...$arguments))
        ->toBe($expected);
})->with('application policy action matrix')
    ->with('policy account scenarios');

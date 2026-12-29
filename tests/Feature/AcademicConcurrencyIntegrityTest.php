<?php

use App\Models\AcademicClass;
use App\Models\Student;
use App\Models\StudentEnrollment;
use App\Services\StudentEnrollments\ActiveEnrollmentGuard;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

it('rechecks student and class uniqueness independently of enrollment status', function (string $status): void {
    $existing = StudentEnrollment::factory()->create(['status' => $status]);
    $guard = app(ActiveEnrollmentGuard::class);

    expect(fn () => DB::transaction(function () use ($existing, $guard): void {
        Student::query()->whereKey($existing->student_id)->lockForUpdate()->firstOrFail();
        $guard->assertClassAvailable($existing->student_id, $existing->academic_class_id);
    }))->toThrow(ValidationException::class);

    expect(StudentEnrollment::findOrFail($existing->id)->status)->toBe($status);
    $this->assertDatabaseCount('student_enrollments', 1);
})->with([
    StudentEnrollment::STATUS_ACTIVE,
    StudentEnrollment::STATUS_COMPLETED,
    StudentEnrollment::STATUS_WITHDRAWN,
]);

it('allows a different student or class when the student class pair is available', function (): void {
    $existing = StudentEnrollment::factory()->create();
    $otherStudent = Student::factory()->create();
    $otherClass = AcademicClass::factory()->create();
    $guard = app(ActiveEnrollmentGuard::class);

    DB::transaction(function () use ($existing, $otherStudent, $otherClass, $guard): void {
        Student::query()->whereKey($existing->student_id)->lockForUpdate()->firstOrFail();
        $guard->assertClassAvailable($existing->student_id, $otherClass->id);

        Student::query()->whereKey($otherStudent->id)->lockForUpdate()->firstOrFail();
        $guard->assertClassAvailable($otherStudent->id, $existing->academic_class_id);
    });

    $this->assertDatabaseCount('student_enrollments', 1);
});

it('allows an existing active enrollment to retain its status but rejects a second active enrollment', function (): void {
    $existing = StudentEnrollment::factory()->create();
    $guard = app(ActiveEnrollmentGuard::class);

    DB::transaction(function () use ($existing, $guard): void {
        Student::query()->whereKey($existing->student_id)->lockForUpdate()->firstOrFail();
        $guard->assertCanActivate($existing->student_id, $existing->id);

        expect(fn () => $guard->assertCanActivate($existing->student_id))
            ->toThrow(ValidationException::class);
    });

    $this->assertDatabaseCount('student_enrollments', 1);
});

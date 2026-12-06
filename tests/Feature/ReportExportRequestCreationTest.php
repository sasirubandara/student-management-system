<?php

use App\Models\ReportExportRequest;
use App\Models\Student;
use App\Models\User;
use App\Services\Reports\ReportExportRequestCreator;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Validation\ValidationException;

function createSecureReportRequest(User $user, array $input): ReportExportRequest
{
    return app(ReportExportRequestCreator::class)
        ->create($user, $input);
}

it('allows staff to create a valid attendance export request', function (): void {
    $staff = User::factory()->create([
        'role' => User::ROLE_STAFF,
        'is_active' => true,
    ]);

    $export = createSecureReportRequest($staff, [
        'report_type' => 'attendance',
        'format' => 'pdf',
        'filters' => [
            'start_date' => '2026-01-01',
            'end_date' => '2026-12-31',
        ],
        'requested_by' => 999,
        'status' => 'completed',
        'storage_path' => 'unsafe/example.pdf',
    ]);

    expect($export->requested_by)->toBe($staff->id)
        ->and($export->status)->toBe('pending')
        ->and($export->storage_path)->toBeNull()
        ->and($export->filters)->toBe([
            'start_date' => '2026-01-01',
            'end_date' => '2026-12-31',
        ]);
});

it('allows staff to request an active student report', function (): void {
    $staff = User::factory()->create([
        'role' => User::ROLE_STAFF,
        'is_active' => true,
    ]);

    $student = Student::factory()->create();

    $export = createSecureReportRequest($staff, [
        'report_type' => 'student',
        'format' => 'xlsx',
        'student_id' => $student->id,
    ]);

    expect($export->filters)->toBe([
        'student_id' => $student->id,
    ]);
});

it('allows administrators to request archived student reports', function (): void {
    $admin = User::factory()->create([
        'role' => User::ROLE_ADMIN,
        'is_active' => true,
    ]);

    $student = Student::factory()->create();
    $student->delete();

    $export = createSecureReportRequest($admin, [
        'report_type' => 'student',
        'format' => 'pdf',
        'student_id' => $student->id,
    ]);

    expect($export->status)->toBe('pending')
        ->and($export->filters['student_id'])->toBe($student->id);
});

it('denies staff access to archived student reports', function (): void {
    $staff = User::factory()->create([
        'role' => User::ROLE_STAFF,
        'is_active' => true,
    ]);

    $student = Student::factory()->create();
    $student->delete();

    $this->expectException(AuthorizationException::class);

    createSecureReportRequest($staff, [
        'report_type' => 'student',
        'format' => 'pdf',
        'student_id' => $student->id,
    ]);
});

it('denies export requests from inactive users', function (): void {
    $staff = User::factory()->create([
        'role' => User::ROLE_STAFF,
        'is_active' => false,
    ]);

    $this->expectException(AuthorizationException::class);

    createSecureReportRequest($staff, [
        'report_type' => 'attendance',
        'format' => 'pdf',
    ]);
});

it('rejects unsupported export formats', function (): void {
    $staff = User::factory()->create([
        'role' => User::ROLE_STAFF,
        'is_active' => true,
    ]);

    $this->expectException(ValidationException::class);

    createSecureReportRequest($staff, [
        'report_type' => 'attendance',
        'format' => 'html',
    ]);
});

it('rejects unsupported report types', function (): void {
    $staff = User::factory()->create([
        'role' => User::ROLE_STAFF,
        'is_active' => true,
    ]);

    $this->expectException(ValidationException::class);

    createSecureReportRequest($staff, [
        'report_type' => 'users',
        'format' => 'pdf',
    ]);
});

it('rejects unexpected report filter keys', function (): void {
    $staff = User::factory()->create([
        'role' => User::ROLE_STAFF,
        'is_active' => true,
    ]);

    $this->expectException(ValidationException::class);

    createSecureReportRequest($staff, [
        'report_type' => 'attendance',
        'format' => 'pdf',
        'filters' => [
            'storage_path' => '../../private/example.pdf',
        ],
    ]);
});

it('rejects an invalid report date range', function (): void {
    $staff = User::factory()->create([
        'role' => User::ROLE_STAFF,
        'is_active' => true,
    ]);

    $this->expectException(ValidationException::class);

    createSecureReportRequest($staff, [
        'report_type' => 'examination',
        'format' => 'xlsx',
        'filters' => [
            'start_date' => '2026-12-31',
            'end_date' => '2026-01-01',
        ],
    ]);
});

it('denies unsupported account roles from requesting academic report exports', function (
    string $reportType
): void {
    $user = User::factory()->create([
        'role' => 'unsupported-role',
        'is_active' => true,
    ]);

    $input = [
        'report_type' => $reportType,
        'format' => ReportExportRequest::FORMAT_PDF,
    ];

    if ($reportType === ReportExportRequest::REPORT_STUDENT) {
        $student = Student::factory()->create();

        $input['student_id'] = $student->id;
    }

    expect(fn () => createSecureReportRequest(
        $user,
        $input
    ))->toThrow(AuthorizationException::class);

    $this->assertDatabaseCount(
        'report_export_requests',
        0
    );
})->with([
    'student report' => [
        ReportExportRequest::REPORT_STUDENT,
    ],
    'attendance report' => [
        ReportExportRequest::REPORT_ATTENDANCE,
    ],
    'examination report' => [
        ReportExportRequest::REPORT_EXAMINATION,
    ],
]);

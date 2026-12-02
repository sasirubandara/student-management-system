<?php

use App\Jobs\GenerateReportExport;
use App\Models\ReportExportRequest;
use App\Models\Student;
use App\Models\User;
use Illuminate\Support\Facades\Queue;

beforeEach(function (): void {
    Queue::fake();
});

it('allows active staff to create an attendance export request', function (): void {
    $staff = User::factory()->create([
        'role' => User::ROLE_STAFF,
        'is_active' => true,
    ]);

    $response = $this->actingAs($staff)->postJson(
        route('reports.exports.store'),
        [
            'report_type' => 'attendance',
            'format' => 'pdf',
            'filters' => [
                'start_date' => '2026-01-01',
                'end_date' => '2026-12-31',
            ],
        ]
    );

    $response->assertCreated()
        ->assertJsonPath('data.report_type', 'attendance')
        ->assertJsonPath('data.format', 'pdf')
        ->assertJsonPath('data.status', 'pending')
        ->assertJsonStructure([
            'message',
            'data' => [
                'uuid',
                'report_type',
                'format',
                'status',
                'created_at',
            ],
        ]);

    $this->assertDatabaseHas('report_export_requests', [
        'uuid' => $response->json('data.uuid'),
        'requested_by' => $staff->id,
        'status' => ReportExportRequest::STATUS_PENDING,
    ]);

    $export = ReportExportRequest::where(
        'uuid',
        $response->json('data.uuid')
    )->firstOrFail();

    Queue::assertPushed(
        GenerateReportExport::class,
        function (GenerateReportExport $job) use ($export): bool {
            return $job->exportRequestId === $export->id
                && $job->queue === 'report-exports';
        }
    );

    Queue::assertPushed(GenerateReportExport::class, 1);

    $this->assertDatabaseHas('audit_logs', [
        'event' => 'reports.export.requested',
        'user_id' => $staff->id,
        'auditable_id' => $export->id,
    ]);
});

it('requires authentication to request an export', function (): void {
    $this->actingAsGuest();

    $this->postJson(route('reports.exports.store'), [
        'report_type' => 'attendance',
        'format' => 'pdf',
    ])->assertUnauthorized();

    $this->assertDatabaseCount('report_export_requests', 0);

    Queue::assertNothingPushed();
});

it('logs out inactive users and prevents export requests', function (): void {
    $user = User::factory()->create([
        'role' => User::ROLE_STAFF,
        'is_active' => false,
    ]);

    $response = $this->actingAs($user)->postJson(
        route('reports.exports.store'),
        [
            'report_type' => 'attendance',
            'format' => 'pdf',
        ]
    );

    $response->assertRedirect(route('login'))
        ->assertSessionHas(
            'status',
            'Your account is inactive. Please contact an administrator.'
        );

    $this->assertGuest();

    $this->assertDatabaseCount('report_export_requests', 0);

    Queue::assertNothingPushed();
});

it('allows an administrator to request an archived student report', function (): void {
    $admin = User::factory()->create([
        'role' => User::ROLE_ADMIN,
        'is_active' => true,
    ]);

    $student = Student::factory()->create();
    $student->delete();

    $response = $this->actingAs($admin)->postJson(
        route('reports.exports.store'),
        [
            'report_type' => 'student',
            'format' => 'xlsx',
            'student_id' => $student->id,
        ]
    );

    $response->assertCreated();

    $export = ReportExportRequest::where(
        'uuid',
        $response->json('data.uuid')
    )->firstOrFail();

    expect($export->filters['student_id'])->toBe($student->id);
});

it('prevents staff from requesting an archived student report', function (): void {
    $staff = User::factory()->create([
        'role' => User::ROLE_STAFF,
        'is_active' => true,
    ]);

    $student = Student::factory()->create();
    $student->delete();

    $this->actingAs($staff)->postJson(
        route('reports.exports.store'),
        [
            'report_type' => 'student',
            'format' => 'pdf',
            'student_id' => $student->id,
        ]
    )->assertForbidden();

    $this->assertDatabaseCount('report_export_requests', 0);

    Queue::assertNothingPushed();
});

it('rejects invalid report types and formats', function (): void {
    $staff = User::factory()->create([
        'role' => User::ROLE_STAFF,
        'is_active' => true,
    ]);

    $this->actingAs($staff)->postJson(
        route('reports.exports.store'),
        [
            'report_type' => 'unknown',
            'format' => 'html',
        ]
    )->assertUnprocessable()
        ->assertJsonValidationErrors([
            'report_type',
            'format',
        ]);

    $this->assertDatabaseCount('report_export_requests', 0);

    Queue::assertNothingPushed();
});

it('does not accept client-controlled storage metadata', function (): void {
    $staff = User::factory()->create([
        'role' => User::ROLE_STAFF,
        'is_active' => true,
    ]);

    $response = $this->actingAs($staff)->postJson(
        route('reports.exports.store'),
        [
            'report_type' => 'examination',
            'format' => 'pdf',
            'requested_by' => 999,
            'status' => 'completed',
            'storage_disk' => 'public',
            'storage_path' => 'unsafe.pdf',
        ]
    );

    $response->assertCreated();

    $export = ReportExportRequest::where(
        'uuid',
        $response->json('data.uuid')
    )->firstOrFail();

    expect($export->requested_by)->toBe($staff->id)
        ->and($export->status)->toBe(
            ReportExportRequest::STATUS_PENDING
        )
        ->and($export->storage_disk)->toBeNull()
        ->and($export->storage_path)->toBeNull();
});

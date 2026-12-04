<?php

use App\Models\ReportExportRequest;
use App\Models\User;
use Illuminate\Support\Facades\Queue;

it('redirects a successful browser export request to the export center', function (): void {
    Queue::fake();

    $staff = User::factory()->create([
        'role' => User::ROLE_STAFF,
        'is_active' => true,
    ]);

    $response = $this->actingAs($staff)->post(
        route('reports.exports.store'),
        [
            'report_type' => 'attendance',
            'format' => 'pdf',
            'filters' => [],
        ]
    );

    $response
        ->assertRedirect(route('reports.exports.index'))
        ->assertSessionHas('success');

    $this->assertDatabaseHas('report_export_requests', [
        'requested_by' => $staff->id,
        'report_type' => ReportExportRequest::REPORT_ATTENDANCE,
        'format' => ReportExportRequest::FORMAT_PDF,
        'status' => ReportExportRequest::STATUS_PENDING,
    ]);
});

it('preserves the existing JSON export request response', function (): void {
    Queue::fake();

    $staff = User::factory()->create([
        'role' => User::ROLE_STAFF,
        'is_active' => true,
    ]);

    $this->actingAs($staff)
        ->postJson(route('reports.exports.store'), [
            'report_type' => 'examination',
            'format' => 'xlsx',
            'filters' => [],
        ])
        ->assertCreated()
        ->assertJsonPath(
            'data.report_type',
            ReportExportRequest::REPORT_EXAMINATION
        )
        ->assertJsonPath(
            'data.format',
            ReportExportRequest::FORMAT_XLSX
        )
        ->assertJsonPath(
            'data.status',
            ReportExportRequest::STATUS_PENDING
        );
});

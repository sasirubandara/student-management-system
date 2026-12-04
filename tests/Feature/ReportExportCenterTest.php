<?php

use App\Models\ReportExportRequest;
use App\Models\Student;
use App\Models\User;

it('requires authentication to view the export center', function (): void {
    $this->actingAsGuest();

    $this->get(route('reports.exports.index'))
        ->assertRedirect(route('login'));
});

it('allows an active staff user to view an empty export center', function () {
    $user = User::factory()->create([
        'role' => User::ROLE_STAFF,
        'is_active' => true,
    ]);

    $this->actingAs($user)
        ->get(route('reports.exports.index'))
        ->assertOk()
        ->assertSee('Academic Report Export Center')
        ->assertSee('No export requests to display')
        ->assertSee('Browse Academic Reports');
});

it('shows only the current users export requests', function () {
    $owner = User::factory()->create([
        'role' => User::ROLE_STAFF,
        'is_active' => true,
    ]);

    $otherUser = User::factory()->create([
        'role' => User::ROLE_STAFF,
        'is_active' => true,
    ]);

    $ownExport = ReportExportRequest::create([
        'requested_by' => $owner->id,
        'report_type' => ReportExportRequest::REPORT_ATTENDANCE,
        'format' => ReportExportRequest::FORMAT_PDF,
        'filters' => [],
        'status' => ReportExportRequest::STATUS_PENDING,
    ]);

    $otherExport = ReportExportRequest::create([
        'requested_by' => $otherUser->id,
        'report_type' => ReportExportRequest::REPORT_EXAMINATION,
        'format' => ReportExportRequest::FORMAT_XLSX,
        'filters' => [],
        'status' => ReportExportRequest::STATUS_PENDING,
    ]);

    $response = $this->actingAs($owner)
        ->get(route('reports.exports.index'));

    $response->assertOk();

    // Inspect rendered export records directly rather
    // than relying on incidental page text.
    $response->assertViewHas('exports', function ($exports) use (
        $ownExport,
        $otherExport
    ) {
        $ids = $exports->pluck('id');

        return $ids->contains($ownExport->id)
            && ! $ids->contains($otherExport->id);
    });
});

it('hides archived student exports from staff users', function (): void {
    $staff = User::factory()->create([
        'role' => User::ROLE_STAFF,
        'is_active' => true,
    ]);

    $student = Student::factory()->create();

    $export = ReportExportRequest::create([
        'requested_by' => $staff->id,
        'report_type' => ReportExportRequest::REPORT_STUDENT,
        'format' => ReportExportRequest::FORMAT_PDF,
        'filters' => [
            'student_id' => $student->id,
        ],
        'status' => ReportExportRequest::STATUS_PENDING,
    ]);

    // Permission changes after the export request exists.
    $student->delete();

    $response = $this->actingAs($staff)
        ->get(route('reports.exports.index'));

    $response->assertOk();

    $response->assertViewHas('exports', function ($exports) use ($export) {
        return ! $exports->pluck('id')->contains($export->id);
    });
});

it('allows administrators to view their archived student exports', function (): void {
    $admin = User::factory()->create([
        'role' => User::ROLE_ADMIN,
        'is_active' => true,
    ]);

    $student = Student::factory()->create();
    $student->delete();

    $export = ReportExportRequest::create([
        'requested_by' => $admin->id,
        'report_type' => ReportExportRequest::REPORT_STUDENT,
        'format' => ReportExportRequest::FORMAT_PDF,
        'filters' => [
            'student_id' => $student->id,
        ],
        'status' => ReportExportRequest::STATUS_PENDING,
    ]);

    $response = $this->actingAs($admin)
        ->get(route('reports.exports.index'));

    $response->assertOk();

    $response->assertViewHas('exports', function ($exports) use ($export) {
        return $exports->pluck('id')->contains($export->id);
    });
});

it('denies inactive users access to the export center', function (): void {
    $staff = User::factory()->create([
        'role' => User::ROLE_STAFF,
        'is_active' => false,
    ]);

    $response = $this->actingAs($staff)
        ->get(route('reports.exports.index'));

    // The existing active-account middleware ends the session
    // and redirects the browser to login.
    $response->assertRedirect(route('login'));

    $this->assertGuest();
});

it('does not leave the first page empty when accessible exports exist later', function (): void {
    $staff = User::factory()->create([
        'role' => User::ROLE_STAFF,
        'is_active' => true,
    ]);

    // Create an accessible older export.
    $accessible = ReportExportRequest::create([
        'requested_by' => $staff->id,
        'report_type' => ReportExportRequest::REPORT_ATTENDANCE,
        'format' => ReportExportRequest::FORMAT_PDF,
        'filters' => [],
        'status' => ReportExportRequest::STATUS_PENDING,
    ]);

    // Create newer exports that staff can no longer view.
    for ($i = 0; $i < 15; $i++) {
        $student = Student::factory()->create();
        $student->delete();

        ReportExportRequest::create([
            'requested_by' => $staff->id,
            'report_type' => ReportExportRequest::REPORT_STUDENT,
            'format' => ReportExportRequest::FORMAT_PDF,
            'filters' => [
                'student_id' => $student->id,
            ],
            'status' => ReportExportRequest::STATUS_PENDING,
        ]);
    }

    $response = $this->actingAs($staff)
        ->get(route('reports.exports.index'));

    $response->assertOk();

    $response->assertViewHas(
        'exports',
        function ($exports) use ($accessible): bool {
            return $exports->contains('id', $accessible->id);
        }
    );
});

it('navigates between older and newer export requests', function (): void {
    $staff = User::factory()->create([
        'role' => User::ROLE_STAFF,
        'is_active' => true,
    ]);

    for ($i = 0; $i < 20; $i++) {
        ReportExportRequest::create([
            'requested_by' => $staff->id,
            'report_type' => ReportExportRequest::REPORT_ATTENDANCE,
            'format' => ReportExportRequest::FORMAT_PDF,
            'filters' => [],
            'status' => ReportExportRequest::STATUS_PENDING,
        ]);
    }

    $first = $this->actingAs($staff)
        ->get(route('reports.exports.index'));

    $first->assertOk();

    $first->assertViewHas('exports', function ($exports) {
        return $exports->count() === 15;
    });

    $olderCursor = $first->viewData('olderCursor');

    expect($olderCursor)->not->toBeNull();

    $second = $this->get(route(
        'reports.exports.index',
        ['before' => $olderCursor]
    ));

    $second->assertOk();

    $second->assertViewHas('exports', function ($exports) {
        return $exports->count() === 5;
    });

    $newerCursor = $second->viewData('newerCursor');

    expect($newerCursor)->not->toBeNull();

    $return = $this->get(route(
        'reports.exports.index',
        ['after' => $newerCursor]
    ));

    $return->assertOk();

    $return->assertViewHas('exports', function ($exports) {
        return $exports->count() === 15;
    });
});

it('shows safe status information without leaking failure details', function (): void {
    $staff = User::factory()->create([
        'role' => User::ROLE_STAFF,
        'is_active' => true,
    ]);

    ReportExportRequest::create([
        'requested_by' => $staff->id,
        'report_type' => ReportExportRequest::REPORT_ATTENDANCE,
        'format' => ReportExportRequest::FORMAT_PDF,
        'filters' => [],
        'status' => ReportExportRequest::STATUS_FAILED,
        'failure_message' => 'Internal exception with private file path',
    ]);

    $response = $this->actingAs($staff)
        ->get(route('reports.exports.index'));

    $response->assertOk()
        ->assertSee('Generation failed')
        ->assertSee('Please try a new request.')
        ->assertDontSee('Internal exception')
        ->assertDontSee('private file path');
});

it('does not display download links for expired reports', function (): void {
    $staff = User::factory()->create([
        'role' => User::ROLE_STAFF,
        'is_active' => true,
    ]);

    $export = ReportExportRequest::create([
        'requested_by' => $staff->id,
        'report_type' => ReportExportRequest::REPORT_ATTENDANCE,
        'format' => ReportExportRequest::FORMAT_PDF,
        'filters' => [],
        'status' => ReportExportRequest::STATUS_COMPLETED,
        'expires_at' => now()->subMinute(),
    ]);

    $response = $this->actingAs($staff)
        ->get(route('reports.exports.index'));

    $response->assertOk()
        ->assertSee('Expired')
        ->assertDontSee(
            route('reports.exports.download', $export->uuid),
            false
        );
});

it('provides authorized status URLs for active exports', function (): void {
    $staff = User::factory()->create([
        'role' => User::ROLE_STAFF,
        'is_active' => true,
    ]);

    $export = ReportExportRequest::create([
        'requested_by' => $staff->id,
        'report_type' => ReportExportRequest::REPORT_ATTENDANCE,
        'format' => ReportExportRequest::FORMAT_PDF,
        'filters' => [],
        'status' => ReportExportRequest::STATUS_PENDING,
    ]);

    $response = $this->actingAs($staff)
        ->get(route('reports.exports.index'));

    $response->assertOk()
        ->assertSee(
            route('reports.exports.show', $export->uuid),
            false
        )
        ->assertSee('data-export-status="pending"', false)
        ->assertSee('data-export-status-label', false)
        ->assertSee('Refresh now');
});

it('does not expose download URLs for pending exports', function (): void {
    $staff = User::factory()->create([
        'role' => User::ROLE_STAFF,
        'is_active' => true,
    ]);

    $export = ReportExportRequest::create([
        'requested_by' => $staff->id,
        'report_type' => ReportExportRequest::REPORT_ATTENDANCE,
        'format' => ReportExportRequest::FORMAT_PDF,
        'filters' => [],
        'status' => ReportExportRequest::STATUS_PENDING,
    ]);

    $this->actingAs($staff)
        ->get(route('reports.exports.index'))
        ->assertOk()
        ->assertSee(
            route('reports.exports.show', $export->uuid),
            false
        )
        ->assertDontSee(
            route('reports.exports.download', $export->uuid),
            false
        );
});

it('rejects invalid export center pagination cursors', function (): void {
    $staff = User::factory()->create([
        'role' => User::ROLE_STAFF,
        'is_active' => true,
    ]);

    $this->actingAs($staff);

    $invalidQueries = [
        ['before' => 'invalid'],
        ['after' => 'invalid'],
        ['before' => '-1'],
        ['after' => '0'],
        ['before' => '1', 'after' => '2'],
    ];

    foreach ($invalidQueries as $query) {
        $this->get(route('reports.exports.index', $query))
            ->assertSessionHasErrors();
    }
});

it('accepts a valid pagination cursor with no matching records', function (): void {
    $staff = User::factory()->create([
        'role' => User::ROLE_STAFF,
        'is_active' => true,
    ]);

    $this->actingAs($staff)
        ->get(route('reports.exports.index', [
            'before' => 999999,
        ]))
        ->assertOk()
        ->assertSee('No export requests to display');
});

it('advances past a bounded page of inaccessible exports', function (): void {
    $staff = User::factory()->create([
        'role' => User::ROLE_STAFF,
        'is_active' => true,
    ]);

    $accessible = ReportExportRequest::create([
        'requested_by' => $staff->id,
        'report_type' => ReportExportRequest::REPORT_ATTENDANCE,
        'format' => ReportExportRequest::FORMAT_PDF,
        'filters' => [],
        'status' => ReportExportRequest::STATUS_PENDING,
    ]);

    // Create 301 newer requests that this staff user
    // is no longer authorized to view.
    for ($i = 0; $i < 301; $i++) {
        $student = Student::factory()->create();

        $student->delete();

        ReportExportRequest::create([
            'requested_by' => $staff->id,
            'report_type' => ReportExportRequest::REPORT_STUDENT,
            'format' => ReportExportRequest::FORMAT_PDF,
            'filters' => [
                'student_id' => $student->id,
            ],
            'status' => ReportExportRequest::STATUS_PENDING,
        ]);
    }

    $first = $this->actingAs($staff)
        ->get(route('reports.exports.index'));

    $first->assertOk();

    $cursor = $first->viewData('olderCursor');

    expect($cursor)->not->toBeNull();

    $second = $this->get(route(
        'reports.exports.index',
        ['before' => $cursor]
    ));

    $second->assertOk();

    $second->assertViewHas(
        'exports',
        fn ($exports): bool => $exports
            ->contains('id', $accessible->id)
    );
});

it('does not reveal another users export status', function (): void {
    $owner = User::factory()->create([
        'role' => User::ROLE_STAFF,
        'is_active' => true,
    ]);

    $otherUser = User::factory()->create([
        'role' => User::ROLE_STAFF,
        'is_active' => true,
    ]);

    $export = ReportExportRequest::create([
        'requested_by' => $owner->id,
        'report_type' => ReportExportRequest::REPORT_ATTENDANCE,
        'format' => ReportExportRequest::FORMAT_PDF,
        'filters' => [],
        'status' => ReportExportRequest::STATUS_PROCESSING,
    ]);

    $this->actingAs($otherUser)
        ->getJson(route('reports.exports.show', $export->uuid))
        ->assertNotFound();
});

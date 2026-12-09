<?php

use App\Models\ReportExportRequest;
use App\Models\Student;
use App\Models\User;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

function makeDownloadTestExport(
    User $user,
    array $attributes = []
): ReportExportRequest {
    return ReportExportRequest::create(array_merge([
        'requested_by' => $user->id,
        'report_type' => ReportExportRequest::REPORT_ATTENDANCE,
        'format' => ReportExportRequest::FORMAT_PDF,
        'filters' => [],
        'status' => ReportExportRequest::STATUS_PENDING,
    ], $attributes));
}

function completeDownloadTestExport(
    ReportExportRequest $export
): ReportExportRequest {
    $token = (string) Str::uuid();

    $path = 'report-exports/'
        .$export->uuid
        .'/'
        .$token
        .'/report.'
        .$export->format;

    Storage::disk('local')->put(
        $path,
        '%PDF-1.4 test report'
    );

    $export->update([
        'status' => ReportExportRequest::STATUS_COMPLETED,
        'processing_token' => $token,
        'storage_disk' => 'local',
        'storage_path' => $path,
        'completed_at' => now(),
        'expires_at' => now()->addDay(),
    ]);

    return $export->fresh();
}

it('allows the owner to check an export request status', function (): void {
    $staff = User::factory()->create([
        'role' => User::ROLE_STAFF,
        'is_active' => true,
    ]);

    $export = makeDownloadTestExport($staff);

    $this->actingAs($staff)
        ->getJson(route('reports.exports.show', $export->uuid))
        ->assertOk()
        ->assertJsonPath('data.uuid', $export->uuid)
        ->assertJsonPath('data.status', 'pending')
        ->assertJsonMissingPath('data.storage_path')
        ->assertJsonMissingPath('data.storage_disk');
});

it('does not reveal exports belonging to another user', function (): void {
    $owner = User::factory()->create([
        'role' => User::ROLE_STAFF,
    ]);

    $other = User::factory()->create([
        'role' => User::ROLE_STAFF,
    ]);

    $export = makeDownloadTestExport($owner);

    $this->actingAs($other)
        ->getJson(route('reports.exports.show', $export->uuid))
        ->assertNotFound();

    $this->actingAs($other)
        ->get(route('reports.exports.download', $export->uuid))
        ->assertNotFound();
});

it('requires authentication for status and download requests', function (): void {
    $staff = User::factory()->create([
        'role' => User::ROLE_STAFF,
    ]);

    $export = makeDownloadTestExport($staff);

    $this->actingAsGuest()
        ->getJson(route('reports.exports.show', $export->uuid))
        ->assertUnauthorized();

    $this->actingAsGuest()
        ->getJson(route('reports.exports.download', $export->uuid))
        ->assertUnauthorized();
});

it('downloads completed files using private storage', function (): void {
    Storage::fake('local');

    $staff = User::factory()->create([
        'role' => User::ROLE_STAFF,
        'is_active' => true,
    ]);

    $export = completeDownloadTestExport(
        makeDownloadTestExport($staff)
    );

    $response = $this->actingAs($staff)
        ->get(route('reports.exports.download', $export->uuid));

    $response
        ->assertOk()
        ->assertHeader('Content-Type', 'application/pdf')
        ->assertHeader('X-Content-Type-Options', 'nosniff');

    $cacheControl = strtolower(
        $response->headers->get('Cache-Control', '')
    );

    $directives = array_map(
        'trim',
        explode(',', $cacheControl)
    );

    expect($directives)
        ->toContain('private', 'no-store');

    Storage::disk('local')->assertExists($export->storage_path);

    $this->assertDatabaseHas('audit_logs', [
        'event' => 'reports.export.downloaded',
        'user_id' => $staff->id,
        'auditable_id' => $export->id,
    ]);
});

it('prevents downloading unfinished exports', function (): void {
    Storage::fake('local');

    $staff = User::factory()->create([
        'role' => User::ROLE_STAFF,
    ]);

    $export = makeDownloadTestExport($staff);

    $this->actingAs($staff)
        ->get(route('reports.exports.download', $export->uuid))
        ->assertStatus(409);

    $this->assertDatabaseMissing('audit_logs', [
        'event' => 'reports.export.downloaded',
        'auditable_id' => $export->id,
    ]);
});

it('refuses expired report downloads', function (): void {
    Storage::fake('local');

    $staff = User::factory()->create([
        'role' => User::ROLE_STAFF,
    ]);

    $export = completeDownloadTestExport(
        makeDownloadTestExport($staff)
    );

    $export->update([
        'expires_at' => now()->subMinute(),
    ]);

    $this->actingAs($staff)
        ->get(route('reports.exports.download', $export->uuid))
        ->assertStatus(410);
});

it('rejects unexpected storage paths', function (): void {
    Storage::fake('local');

    $staff = User::factory()->create([
        'role' => User::ROLE_STAFF,
    ]);

    $export = completeDownloadTestExport(
        makeDownloadTestExport($staff)
    );

    $export->update([
        'storage_path' => 'other-directory/report.pdf',
    ]);

    $this->actingAs($staff)
        ->get(route('reports.exports.download', $export->uuid))
        ->assertNotFound();
});

it('rejects downloads when the private file is missing', function (): void {
    Storage::fake('local');

    $staff = User::factory()->create([
        'role' => User::ROLE_STAFF,
    ]);

    $export = completeDownloadTestExport(
        makeDownloadTestExport($staff)
    );

    Storage::disk('local')->delete($export->storage_path);

    $this->actingAs($staff)
        ->get(route('reports.exports.download', $export->uuid))
        ->assertNotFound();
});

it('rechecks archived student permissions at download time', function (): void {
    Storage::fake('local');

    $staff = User::factory()->create([
        'role' => User::ROLE_STAFF,
        'is_active' => true,
    ]);

    $student = Student::factory()->create();

    $export = completeDownloadTestExport(
        makeDownloadTestExport($staff, [
            'report_type' => ReportExportRequest::REPORT_STUDENT,
            'filters' => ['student_id' => $student->id],
        ])
    );

    // Permissions change after the report has been generated.
    $student->delete();

    $this->actingAs($staff)
        ->get(route('reports.exports.download', $export->uuid))
        ->assertForbidden();

    $this->actingAs($staff)
        ->getJson(route('reports.exports.show', $export->uuid))
        ->assertForbidden();
});

it('does not reveal another users completed export to an administrator', function (): void {
    Storage::fake('local');

    $owner = User::factory()->create([
        'role' => User::ROLE_STAFF,
        'is_active' => true,
    ]);

    $administrator = User::factory()->create([
        'role' => User::ROLE_ADMIN,
        'is_active' => true,
    ]);

    $export = completeDownloadTestExport(
        makeDownloadTestExport($owner)
    );

    $originalAttributes = $export->getRawOriginal();

    $this->actingAs($administrator)
        ->getJson(route('reports.exports.show', $export->uuid))
        ->assertNotFound();

    $this->get(route('reports.exports.download', $export->uuid))
        ->assertNotFound();

    expect($export->fresh()->getRawOriginal())
        ->toBe($originalAttributes);

    Storage::disk('local')
        ->assertExists($export->storage_path);

    $this->assertDatabaseMissing('audit_logs', [
        'event' => 'reports.export.downloaded',
        'user_id' => $administrator->id,
        'auditable_id' => $export->id,
    ]);
});

it('allows an administrator to download their own completed export', function (): void {
    Storage::fake('local');

    $administrator = User::factory()->create([
        'role' => User::ROLE_ADMIN,
        'is_active' => true,
    ]);

    $export = completeDownloadTestExport(
        makeDownloadTestExport($administrator)
    );

    $this->actingAs($administrator)
        ->getJson(route('reports.exports.show', $export->uuid))
        ->assertOk()
        ->assertJsonPath('data.uuid', $export->uuid);

    $this->get(route('reports.exports.download', $export->uuid))
        ->assertOk()
        ->assertHeader('Content-Type', 'application/pdf');

    $this->assertDatabaseHas('audit_logs', [
        'event' => 'reports.export.downloaded',
        'user_id' => $administrator->id,
        'auditable_id' => $export->id,
    ]);
});

it('rejects invalid report file metadata without altering existing private files', function (
    array $attributes
): void {
    Storage::fake('local');

    $staff = User::factory()->create([
        'role' => User::ROLE_STAFF,
        'is_active' => true,
    ]);

    $export = completeDownloadTestExport(
        makeDownloadTestExport($staff)
    );

    $originalPath = $export->storage_path;

    $export->update($attributes);

    $this->actingAs($staff)
        ->get(route(
            'reports.exports.download',
            $export->uuid
        ))
        ->assertNotFound();

    Storage::disk('local')
        ->assertExists($originalPath);

    expect(Storage::disk('local')->get($originalPath))
        ->toBe('%PDF-1.4 test report');

    $this->assertDatabaseMissing('audit_logs', [
        'event' => 'reports.export.downloaded',
        'auditable_id' => $export->id,
    ]);
})->with([
    'missing processing token' => [
        ['processing_token' => null],
    ],
    'invalid processing token' => [
        ['processing_token' => 'invalid-token'],
    ],
    'unexpected storage disk' => [
        ['storage_disk' => 'public'],
    ],
    'missing storage path' => [
        ['storage_path' => null],
    ],
    'missing storage disk' => [
        ['storage_disk' => null],
    ],
]);

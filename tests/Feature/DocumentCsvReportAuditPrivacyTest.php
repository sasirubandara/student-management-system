<?php

use App\Models\AuditLog;
use App\Models\ReportExportRequest;
use App\Models\Student;
use App\Models\User;
use App\Services\AuditLogger;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;

beforeEach(function (): void {
    $this->exportActor = User::factory()->create(['role' => User::ROLE_ADMIN, 'is_active' => true]);
    $this->actingAs($this->exportActor);
});

it('keeps only the operational summary for each document, CSV and report event', function (
    string $event,
    array $expected
): void {
    $this->actingAs(User::factory()->create(['role' => User::ROLE_STAFF]));
    $properties = [
        ...$expected,
        'original_name' => 'private-student.pdf',
        'title' => 'Personal record',
        'description' => 'Private document description',
        'file_path' => 'students/17/private.pdf',
        'filename' => 'private-export.xlsx',
        'rows' => [['email' => 'private@example.org']],
        'errors' => ['Invalid private@example.org'],
        'search' => 'Private Student',
        'filters' => ['student_id' => 17, 'start_date' => '2025-02-01'],
        'download_url' => 'https://example.org/private',
        'details' => ['notes' => 'Confidential'],
    ];

    if ($event === 'student.document_deleted') {
        $properties['changed_fields'] = ['deleted', 'private.pdf', 'deleted'];
    }

    $entry = app(AuditLogger::class)->record($event, properties: $properties, actor: $this->exportActor);

    expect($entry->refresh()->user_id)->toBe($this->exportActor->id)
        ->and($entry->event)->toBe($event)
        ->and($entry->properties)->toEqual($expected);
})->with([
    'document upload' => ['student.document_uploaded', [
        'student_id' => 17, 'category' => 'academic', 'mime_type' => 'application/pdf', 'file_size' => 2048,
    ]],
    'document deletion' => ['student.document_deleted', [
        'student_id' => 17, 'category' => 'identification', 'mime_type' => 'image/jpeg',
        'file_size' => 1024, 'changed_fields' => ['deleted'],
    ]],
    'CSV import' => ['student.csv_import_processed', [
        'imported_rows' => 3, 'failed_rows' => 0, 'has_errors' => false,
    ]],
    'CSV export' => ['student.csv_export_requested', ['records_count' => 0, 'search_filter_applied' => false]],
    'CSV template' => ['student.csv_template_download_requested', []],
    'student report' => ['reports.student.exported', ['format' => 'pdf', 'report_type' => 'student_academic']],
    'attendance report' => ['reports.attendance.exported', [
        'format' => 'xlsx', 'report_type' => 'attendance', 'filters_applied' => false,
    ]],
    'examination report' => ['reports.examinations.exported', [
        'format' => 'pdf', 'report_type' => 'examinations', 'filters_applied' => true,
    ]],
    'queue request' => ['reports.export.requested', ['report_type' => 'student', 'format' => 'xlsx']],
    'worker completion' => ['reports.export.generated', ['report_type' => 'examination', 'format' => 'pdf']],
    'file download' => ['reports.export.downloaded', ['report_type' => 'attendance', 'format' => 'xlsx']],
]);

it('rejects private or malformed values inside permitted operational fields', function (
    string $event,
    array $invalid,
    array $valid
): void {
    $entry = app(AuditLogger::class)->record($event, properties: [...$valid, ...$invalid]);

    expect($entry->refresh()->properties)->toBe($valid);
})->with([
    'document metadata' => ['student.document_uploaded', [
        'student_id' => 'private@example.org', 'category' => 'Private notes',
        'mime_type' => 'application/pdf; name=private.pdf', 'file_size' => -1,
    ], []],
    'CSV counts and flag' => ['student.csv_import_processed', [
        'imported_rows' => -1, 'failed_rows' => ['private row'], 'has_errors' => 'private details',
    ], []],
    'CSV search' => ['student.csv_export_requested', [
        'search_filter_applied' => 'private@example.org',
    ], ['records_count' => 0]],
    'direct report type mismatch' => ['reports.attendance.exported', [
        'report_type' => 'examinations', 'filters_applied' => ['student_id' => 17],
    ], ['format' => 'xlsx']],
    'student report filter flag' => ['reports.student.exported', [
        'filters_applied' => true, 'format' => 'private.pdf',
    ], ['report_type' => 'student_academic']],
    'queue metadata' => ['reports.export.generated', [
        'report_type' => 'private@example.org', 'format' => ['file_path' => 'private.xlsx'],
    ], []],
]);

it('keeps private document names and paths out of persisted lifecycle events', function (string $action): void {
    Storage::fake('student_documents');
    $student = Student::factory()->create();

    $this->post(route('students.documents.store', $student), [
        'title' => 'Confidential record',
        'description' => 'Private description',
        'category' => 'consent',
        'file' => UploadedFile::fake()->create('private-student.pdf', 100, 'application/pdf'),
    ])->assertSessionHasNoErrors()->assertRedirect();

    $document = $student->documents()->sole();
    Storage::disk('student_documents')->assertExists($document->file_path);
    $expected = [
        'student_id' => $student->id,
        'category' => 'consent',
        'mime_type' => 'application/pdf',
        'file_size' => $document->file_size,
    ];

    if ($action === 'deleted') {
        $this->delete(route('students.documents.destroy', [$student, $document]))
            ->assertSessionHasNoErrors()
            ->assertRedirect();
        $this->assertModelMissing($document);
        $expected['changed_fields'] = ['deleted'];
    }

    $entry = AuditLog::query()->where('event', 'student.document_'.$action)->sole();
    expect($entry->user_id)->toBe($this->exportActor->id)
        ->and($entry->auditable_type)->toBe($document->getMorphClass())
        ->and($entry->auditable_id)->toBe($document->id)
        ->and($entry->properties)->toEqual($expected);
})->with(['uploaded', 'deleted']);

it('audits a partial CSV import without copying row contents or validation messages', function (): void {
    $csv = "student_number,first_name,last_name,enrollment_date,email\n"
        ."STU-600001,Avery,Example,2025-01-02,private@example.org\n"
        ."STU-600002,Robin,Example,2025-01-02,invalid-email\n";

    $this->post(route('students.import.store'), [
        'file' => UploadedFile::fake()->createWithContent('private-roster.csv', $csv),
    ])->assertSessionHasNoErrors()->assertRedirect(route('students.import.create'));

    $this->assertDatabaseHas('students', ['email' => 'private@example.org']);
    $this->assertDatabaseMissing('students', ['student_number' => 'STU-600002']);
    $entry = AuditLog::query()->where('event', 'student.csv_import_processed')->sole();
    expect($entry->properties)->toBe(['imported_rows' => 1, 'failed_rows' => 1, 'has_errors' => true]);
});

it('records the CSV search flag and count without the search term', function (): void {
    Student::factory()->create(['email' => 'private@example.org']);

    $this->get(route('students.export', ['search' => 'private@example.org']))->assertOk();

    $entry = AuditLog::query()->where('event', 'student.csv_export_requested')->sole();
    expect($entry->properties)->toBe(['records_count' => 1, 'search_filter_applied' => true]);
});

it('records a CSV template download without additional properties', function (): void {
    $this->get(route('students.import.template'))->assertOk();

    $entry = AuditLog::query()->where('event', 'student.csv_template_download_requested')->sole();
    expect($entry->properties)->toBe([]);
});

it('keeps student selection in the export request and out of its audit properties', function (): void {
    Queue::fake();
    $student = Student::factory()->create();

    $this->post(route('reports.exports.store'), [
        'report_type' => 'student',
        'format' => 'pdf',
        'student_id' => $student->id,
    ])->assertSessionHasNoErrors()->assertRedirect(route('reports.exports.index'));

    $export = ReportExportRequest::query()->sole();
    $entry = AuditLog::query()->where('event', 'reports.export.requested')->sole();

    expect($export->filters['student_id'])->toBe($student->id)
        ->and($entry->user_id)->toBe($this->exportActor->id)
        ->and($entry->auditable_type)->toBe($export->getMorphClass())
        ->and($entry->auditable_id)->toBe($export->id)
        ->and($entry->properties)->toEqual(['report_type' => 'student', 'format' => 'pdf']);
});

<?php

use App\Models\AuditLog;
use App\Models\Student;
use App\Models\User;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Maatwebsite\Excel\Facades\Excel;
use Tests\Support\AcademicAuditActorProbe;

beforeEach(function (): void {
    config(['app.debug' => false]);
    $this->actor = User::factory()->create(['role' => User::ROLE_STAFF, 'is_active' => true]);
    $this->actingAs($this->actor);
    $this->student = Student::factory()->create(['student_number' => 'PRIVATE-EXPORT-79']);
    AuditLog::create([
        'user_id' => $this->actor->id,
        'event' => 'reports.student.exported',
        'auditable_type' => $this->student->getMorphClass(),
        'auditable_id' => $this->student->id,
        'properties' => ['format' => 'pdf', 'report_type' => 'student_academic'],
        'created_at' => now()->subDay(),
    ]);
});

dataset('direct academic export routes', [
    'student PDF' => ['student', 'pdf'],
    'student XLSX' => ['student', 'xlsx'],
    'attendance PDF' => ['attendance', 'pdf'],
    'attendance XLSX' => ['attendance', 'xlsx'],
    'examinations PDF' => ['examinations', 'pdf'],
    'examinations XLSX' => ['examinations', 'xlsx'],
]);

function directAcademicExportUrl(string $report, string $format, Student $student, bool $invalid = false): string
{
    $resource = $report === 'student' ? 'students' : $report;
    $extension = $format === 'xlsx' ? 'excel' : 'pdf';
    $parameters = $report === 'student' ? ['student' => $student->id] : [
        'start_date' => '2026-01-01',
        'end_date' => $invalid ? '2025-12-31' : '2026-12-31',
    ];

    return route("reports.{$resource}.export.{$extension}", $parameters);
}

function directExportAuditHistory(): array
{
    return DB::table('audit_logs')->orderBy('id')->get()
        ->map(fn (object $row): array => (array) $row)->all();
}

function assertPrivateDirectExportResponse(TestResponse $response): void
{
    $headers = $response->baseResponse->headers;
    expect($headers->hasCacheControlDirective('private'))->toBeTrue()
        ->and($headers->hasCacheControlDirective('no-store'))->toBeTrue()
        ->and($headers->hasCacheControlDirective('public'))->toBeFalse()
        ->and($headers->hasCacheControlDirective('s-maxage'))->toBeFalse();
    $response->assertHeader('X-Content-Type-Options', 'nosniff');
}

function assertDirectExportWithheld(TestResponse $response): void
{
    $response->assertStatus(500)->assertHeaderMissing('Content-Disposition');
    assertPrivateDirectExportResponse($response);
    expect($response->headers->get('Content-Type', ''))->not->toContain('application/pdf')
        ->not->toContain('spreadsheetml.sheet')
        ->and($response->getContent())->not->toContain('PRIVATE-EXPORT-79')
        ->not->toContain('PRIVATE-RENDERER-DETAIL')
        ->not->toContain('PRIVATE-AUDIT-DETAIL')
        ->not->toStartWith('%PDF-')
        ->not->toStartWith("PK\x03\x04");
}

it('withholds failed or invalid direct report output before attempting a success audit', function (
    string $report,
    string $format,
    string $failure
): void {
    $before = directExportAuditHistory();
    $level = DB::transactionLevel();
    $attempted = false;
    $rendered = false;
    AuditLog::creating(function () use (&$attempted): void {
        $attempted = true;
    });

    $render = function () use ($failure, &$rendered): string {
        $rendered = true;

        return match ($failure) {
            'exception' => throw new RuntimeException('PRIVATE-RENDERER-DETAIL'),
            'empty' => '',
            'wrong format' => '<html>PRIVATE-RENDERER-DETAIL</html>',
        };
    };

    if ($format === 'pdf') {
        $pdf = Mockery::mock(Barryvdh\DomPDF\PDF::class);
        $pdf->shouldReceive('setPaper')->once()->andReturnSelf();
        $pdf->shouldReceive('output')->once()->andReturnUsing($render);
        Pdf::shouldReceive('loadView')->once()->andReturn($pdf);
    } else {
        Excel::shouldReceive('raw')->once()->andReturnUsing($render);
    }

    $response = $this->get(directAcademicExportUrl($report, $format, $this->student));

    expect($rendered)->toBeTrue()
        ->and($attempted)->toBeFalse()
        ->and(DB::transactionLevel())->toBe($level)
        ->and(directExportAuditHistory())->toBe($before);
    assertDirectExportWithheld($response);
})->with('direct academic export routes')
    ->with(['exception', 'empty', 'wrong format']);

it('withholds a generated direct report and restores audit history when logging fails', function (
    string $report,
    string $format,
    string $failure
): void {
    $before = directExportAuditHistory();
    $level = DB::transactionLevel();
    $attempted = false;
    $inserted = false;

    AuditLog::creating(function (AuditLog $entry) use ($report, $format, $failure, &$attempted): bool {
        $attempted = $entry->event === "reports.{$report}.exported"
            && $entry->user_id === $this->actor->id
            && ($entry->properties['format'] ?? null) === $format;

        return $failure !== 'cancel';
    });
    AuditLog::created(function (AuditLog $entry) use (&$inserted): void {
        $inserted = AuditLog::query()->whereKey($entry->id)->exists();

        throw new RuntimeException('PRIVATE-AUDIT-DETAIL');
    });

    $response = $this->get(directAcademicExportUrl($report, $format, $this->student));

    expect($attempted)->toBeTrue()
        ->and($inserted)->toBe($failure === 'after insert')
        ->and(DB::transactionLevel())->toBe($level)
        ->and(directExportAuditHistory())->toBe($before);
    assertDirectExportWithheld($response);
})->with('direct academic export routes')
    ->with(['cancel', 'after insert']);

it('returns a private direct attachment and exactly one attributable minimal export audit', function (
    string $report,
    string $format
): void {
    $lastId = AuditLog::query()->max('id');
    $studentReport = $report === 'student';
    $name = match ($report) {
        'student' => 'student-academic-report-'.$this->student->id,
        'attendance' => 'attendance-report',
        'examinations' => 'examination-report',
    };
    $mime = $format === 'pdf'
        ? 'application/pdf'
        : 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet';

    $response = $this->get(directAcademicExportUrl($report, $format, $this->student));
    $response->assertOk()->assertDownload($name.'.'.$format)->assertHeader('Content-Type', $mime);
    assertPrivateDirectExportResponse($response);

    $entry = AuditLog::query()->where('id', '>', $lastId)->sole();
    expect($response->getContent())->toStartWith($format === 'pdf' ? '%PDF-' : "PK\x03\x04")
        ->and($entry->event)->toBe("reports.{$report}.exported")
        ->and($entry->user_id)->toBe($this->actor->id)
        ->and($entry->auditable_type)->toBe($studentReport ? $this->student->getMorphClass() : null)
        ->and($entry->auditable_id)->toBe($studentReport ? $this->student->id : null)
        ->and($entry->properties)->toEqual([
            'format' => $format,
            'report_type' => $studentReport ? 'student_academic' : $report,
            ...($studentReport ? [] : ['filters_applied' => true]),
        ]);
})->with('direct academic export routes');

it('rejects unauthorized archived reports and invalid filters before rendering or auditing', function (
    string $report,
    string $format
): void {
    if ($report === 'student') {
        $this->student->delete();
    }

    $before = directExportAuditHistory();
    $attempted = false;
    AuditLog::creating(function () use (&$attempted): void {
        $attempted = true;
    });

    if ($format === 'pdf') {
        Pdf::shouldReceive('loadView')->never();
    } else {
        Excel::shouldReceive('raw')->never();
    }

    $response = $this->get(directAcademicExportUrl($report, $format, $this->student, true));

    if ($report === 'student') {
        $response->assertForbidden();
    } else {
        $response->assertRedirect()->assertSessionHasErrors('end_date');
    }

    $response->assertHeaderMissing('Content-Disposition');
    assertPrivateDirectExportResponse($response);
    expect($attempted)->toBeFalse()
        ->and(directExportAuditHistory())->toBe($before);
})->with('direct academic export routes');

it('keeps direct report audit attribution bound to the authorized actor during rendering', function (
    string $report,
    string $format,
    string $state
): void {
    $probe = new AcademicAuditActorProbe($this->actor, $state);
    $render = function () use ($probe, $format): string {
        $probe->changeGuard();

        return $format === 'pdf' ? '%PDF-1.4 audit fixture' : "PK\x03\x04 audit fixture";
    };

    if ($format === 'pdf') {
        $pdf = Mockery::mock(Barryvdh\DomPDF\PDF::class);
        $pdf->shouldReceive('setPaper')->once()->andReturnSelf();
        $pdf->shouldReceive('output')->once()->andReturnUsing($render);
        Pdf::shouldReceive('loadView')->once()->andReturn($pdf);
    } else {
        Excel::shouldReceive('raw')->once()->andReturnUsing($render);
    }

    $this->get(directAcademicExportUrl($report, $format, $this->student))->assertOk();

    $probe->assertEntries([
        ["reports.{$report}.exported", $report === 'student' ? $this->student : null],
    ]);
})->with('direct academic export routes')->with(['replaced', 'cleared']);

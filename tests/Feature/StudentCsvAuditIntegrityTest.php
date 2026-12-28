<?php

use App\Models\AuditLog;
use App\Models\Student;
use App\Models\User;
use Illuminate\Database\Events\TransactionBeginning;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Tests\Support\AcademicAuditActorProbe;

beforeEach(function (): void {
    $this->actor = User::factory()->create(['role' => User::ROLE_STAFF, 'is_active' => true]);
    $this->actingAs($this->actor);
    Student::factory()->create(['student_number' => 'CSV-EXISTING']);
    Student::factory()->create(['student_number' => 'CSV-ARCHIVED'])->delete();
    AuditLog::create([
        'user_id' => $this->actor->id,
        'event' => 'student.csv_import_processed',
        'properties' => ['imported_rows' => 1, 'failed_rows' => 0, 'has_errors' => false],
        'created_at' => now()->subDay(),
    ]);
});

function csvIntegrityUpload(?array $rows = null): UploadedFile
{
    $rows ??= [
        'BATCH-01,Alex,Test,2026-01-01',
        'BATCH-02,Sam,Test,2026-01-02',
        'BATCH-03,Lee,Test,2026-01-03',
    ];

    return UploadedFile::fake()->createWithContent('private-batch.csv', implode("\n", [
        'student_number,first_name,last_name,enrollment_date',
        ...$rows,
    ]));
}

function csvIntegritySnapshot(): array
{
    $state = [];

    foreach (['students', 'audit_logs'] as $table) {
        $state[$table] = DB::table($table)->orderBy('id')->get()
            ->map(fn (object $row): array => (array) $row)->all();
    }

    return $state;
}

it('stops a CSV import at a cancelled student insert and restores earlier rows', function (int $position): void {
    $before = csvIntegritySnapshot();
    $level = DB::transactionLevel();
    $attempts = 0;
    $persisted = [];
    $audited = false;

    Student::creating(function () use ($position, &$attempts): bool {
        return ++$attempts !== $position;
    });
    Student::created(function (Student $student) use (&$persisted): void {
        if (Student::query()->whereKey($student->id)->exists()) {
            $persisted[] = $student->student_number;
        }
    });
    AuditLog::creating(function () use (&$audited): void {
        $audited = true;
    });

    $response = $this->post(route('students.import.store'), ['file' => csvIntegrityUpload()]);

    expect($attempts)->toBe($position)
        ->and($persisted)->toBe(array_slice(['BATCH-01', 'BATCH-02'], 0, $position - 1))
        ->and($audited)->toBeFalse()
        ->and(DB::transactionLevel())->toBe($level)
        ->and(csvIntegritySnapshot())->toBe($before);
    $response->assertStatus(500)->assertSessionMissing('success')->assertSessionMissing('import_result');
})->with([1, 2, 3]);

it('rolls back the entire CSV batch when a student observer fails after insertion', function (): void {
    $before = csvIntegritySnapshot();
    $level = DB::transactionLevel();
    $observed = false;

    Student::created(function (Student $student) use (&$observed): void {
        if ($student->student_number === 'BATCH-02') {
            $observed = Student::query()->whereIn('student_number', ['BATCH-01', 'BATCH-02'])->count() === 2;

            throw new RuntimeException('Simulated student insertion failure.');
        }
    });

    $response = $this->post(route('students.import.store'), ['file' => csvIntegrityUpload()]);

    expect($observed)->toBeTrue()
        ->and(DB::transactionLevel())->toBe($level)
        ->and(csvIntegritySnapshot())->toBe($before);
    $response->assertStatus(500)->assertSessionMissing('success')->assertSessionMissing('import_result');
});

it('commits accepted CSV rows and their summary audit as one operation', function (string $failure): void {
    $before = csvIntegritySnapshot();
    $level = DB::transactionLevel();
    $observed = false;
    $inserted = false;

    AuditLog::creating(function (AuditLog $audit) use ($failure, $level, &$observed): bool {
        $observed = DB::transactionLevel() > $level
            && $audit->event === 'student.csv_import_processed'
            && $audit->user_id === $this->actor->id
            && $audit->properties === ['imported_rows' => 2, 'failed_rows' => 1, 'has_errors' => true]
            && Student::query()->whereIn('student_number', ['BATCH-01', 'BATCH-03'])->count() === 2;

        return $failure !== 'cancel';
    });
    AuditLog::created(function (AuditLog $audit) use (&$inserted): void {
        $inserted = AuditLog::query()->whereKey($audit->id)->exists();

        throw new RuntimeException('Simulated CSV summary failure.');
    });

    $response = $this->post(route('students.import.store'), ['file' => csvIntegrityUpload([
        'BATCH-01,Alex,Test,2026-01-01',
        'CSV-ARCHIVED,Sam,Test,2026-01-02',
        'BATCH-03,Lee,Test,2026-01-03',
    ])]);

    expect($observed)->toBeTrue()
        ->and($inserted)->toBe($failure === 'after insert')
        ->and(DB::transactionLevel())->toBe($level)
        ->and(csvIntegritySnapshot())->toBe($before);
    $response->assertStatus(500)->assertSessionMissing('success')->assertSessionMissing('import_result');
})->with(['cancel', 'after insert']);

it('preserves valid CSV rows and counts rejected rows without exposing row data', function (string $role): void {
    $actor = User::factory()->create(['role' => $role, 'is_active' => true]);
    $lastId = AuditLog::query()->max('id');
    $this->actingAs($actor)->post(route('students.import.store'), ['file' => csvIntegrityUpload([
        'BATCH-01,Alex,Test,2026-01-01',
        'BATCH-01,Duplicate,Test,2026-01-02',
        'CSV-ARCHIVED,Archived,Test,2026-01-03',
        'BATCH-02,,Test,2026-01-04',
        'BATCH-03,Lee,Test,2026-01-05',
    ])])->assertRedirect(route('students.import.create'))
        ->assertSessionHas('success')
        ->assertSessionHas('import_result', fn (array $result): bool => $result['imported'] === 2 && $result['failed'] === 3);

    $audit = AuditLog::query()->where('id', '>', $lastId)->sole();
    expect(Student::query()->where('student_number', 'like', 'BATCH-%')->orderBy('id')->pluck('student_number')->all())
        ->toBe(['BATCH-01', 'BATCH-03'])
        ->and(Student::onlyTrashed()->where('student_number', 'CSV-ARCHIVED')->count())->toBe(1)
        ->and($audit->event)->toBe('student.csv_import_processed')
        ->and($audit->user_id)->toBe($actor->id)
        ->and($audit->properties)->toBe(['imported_rows' => 2, 'failed_rows' => 3, 'has_errors' => true]);
})->with([User::ROLE_ADMIN, User::ROLE_STAFF]);

it('audits a processed CSV with no accepted rows without reporting success', function (): void {
    $before = csvIntegritySnapshot();
    $lastId = AuditLog::query()->max('id');
    $this->post(route('students.import.store'), ['file' => csvIntegrityUpload([
        'CSV-EXISTING,Duplicate,Test,2026-01-01',
        'BATCH-01,,Test,2026-01-02',
    ])])->assertRedirect(route('students.import.create'))->assertSessionMissing('success');

    $audit = AuditLog::query()->where('id', '>', $lastId)->sole();
    expect(csvIntegritySnapshot()['students'])->toBe($before['students'])
        ->and($audit->event)->toBe('student.csv_import_processed')
        ->and($audit->properties)->toBe(['imported_rows' => 0, 'failed_rows' => 2, 'has_errors' => true]);
});

it('rejects invalid CSV requests before changing student or audit history', function (string $operation): void {
    $before = csvIntegritySnapshot();

    if ($operation === 'import') {
        $file = UploadedFile::fake()->createWithContent('invalid.csv', "student_number,first_name\nBATCH-01,Alex");
        $this->post(route('students.import.store'), ['file' => $file])->assertSessionHasErrors('file');
    } else {
        $this->get(route('students.export', ['search' => ['invalid']]))->assertSessionHasErrors('search');
    }

    expect(csvIntegritySnapshot())->toBe($before);
})->with(['import', 'export']);

it('withholds CSV streams and restores audit history when request logging fails', function (
    string $operation,
    string $failure
): void {
    $template = $operation === 'template';
    $event = $template ? 'student.csv_template_download_requested' : 'student.csv_export_requested';
    $before = csvIntegritySnapshot();
    $level = DB::transactionLevel();
    $attempted = false;
    $inserted = false;

    AuditLog::creating(function (AuditLog $audit) use ($event, $failure, &$attempted): bool {
        $attempted = $audit->event === $event && $audit->user_id === $this->actor->id;

        return $failure !== 'cancel';
    });
    AuditLog::created(function (AuditLog $audit) use (&$inserted): void {
        $inserted = AuditLog::query()->whereKey($audit->id)->exists();

        throw new RuntimeException('Simulated CSV request audit failure.');
    });

    $response = $this->get(route($template ? 'students.import.template' : 'students.export'));

    expect($attempted)->toBeTrue()
        ->and($inserted)->toBe($failure === 'after insert')
        ->and($response->baseResponse)->not->toBeInstanceOf(StreamedResponse::class)
        ->and(DB::transactionLevel())->toBe($level)
        ->and(csvIntegritySnapshot())->toBe($before);
    $response->assertStatus(500)->assertHeaderMissing('Content-Disposition');
})->with(['export', 'template'])
    ->with(['cancel', 'after insert']);

it('records a single minimal CSV request before streaming and never changes student history', function (
    string $operation,
    string $role
): void {
    $actor = User::factory()->create(['role' => $role, 'is_active' => true]);
    $template = $operation === 'template';
    $before = csvIntegritySnapshot();
    $lastId = AuditLog::query()->max('id');
    $url = $template ? route('students.import.template') : route('students.export', ['search' => 'CSV-EXISTING']);

    $response = $this->actingAs($actor)->get($url)->assertOk()->assertDownload();
    $audit = AuditLog::query()->where('id', '>', $lastId)->sole();
    $body = $response->streamedContent();

    expect($audit->event)->toBe($template ? 'student.csv_template_download_requested' : 'student.csv_export_requested')
        ->and($audit->user_id)->toBe($actor->id)
        ->and($audit->auditable_id)->toBeNull()
        ->and($audit->auditable_type)->toBeNull()
        ->and($audit->properties)->toBe($template ? [] : ['records_count' => 1, 'search_filter_applied' => true])
        ->and($body)->toContain('student_number,first_name,last_name')
        ->and($body)->not->toContain('CSV-ARCHIVED')
        ->and(str_contains($body, 'CSV-EXISTING'))->toBe(! $template)
        ->and(AuditLog::query()->where('id', '>', $lastId)->count())->toBe(1)
        ->and(csvIntegritySnapshot()['students'])->toBe($before['students']);
})->with(['export', 'template'])
    ->with([User::ROLE_ADMIN, User::ROLE_STAFF]);

it('keeps CSV audit attribution bound to the authorized actor when the guard changes inside the transaction', function (string $operation, string $state): void {
    $probe = new AcademicAuditActorProbe($this->actor, $state);
    Event::listen(TransactionBeginning::class, static function () use ($probe): void {
        $probe->changeGuard();
    });

    if ($operation === 'import') {
        $this->post(route('students.import.store'), ['file' => csvIntegrityUpload()])
            ->assertRedirect(route('students.import.create'));
    } else {
        $this->get(route($operation === 'template' ? 'students.import.template' : 'students.export'))->assertOk();
    }

    $event = match ($operation) {
        'import' => 'student.csv_import_processed',
        'export' => 'student.csv_export_requested',
        'template' => 'student.csv_template_download_requested',
    };

    $probe->assertEntries([[$event, null]]);
})->with(['import', 'export', 'template'])->with(['replaced', 'cleared']);

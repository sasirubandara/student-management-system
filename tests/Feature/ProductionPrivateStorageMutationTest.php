<?php

use App\Http\Controllers\StudentDocumentController;
use App\Jobs\GenerateReportExport;
use App\Models\AuditLog;
use App\Models\ReportExportRequest;
use App\Models\Student;
use App\Models\StudentDocument;
use App\Models\User;
use App\Services\AuditLogger;
use App\Services\NotificationService;
use App\Services\PrivateStorageMutation;
use App\Services\PrivateStorageMutationException;
use App\Services\ProductionCacheConfiguration;
use App\Services\ProductionDatabaseConfiguration;
use App\Services\Reports\ReportExportFileGenerator;
use App\Services\Reports\ReportExportPath;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

function productionWriteProfile(): array
{
    $private = [
        'driver' => 'local',
        'visibility' => 'private',
        'directory_visibility' => 'private',
        'serve' => false,
        'throw' => true,
        'report' => false,
    ];

    return [
        'app.env' => 'production',
        'app.debug' => false,
        'filesystems.default' => 'local',
        'filesystems.disks.local' => [...$private, 'root' => storage_path('app/private')],
        'filesystems.disks.student_documents' => [...$private, 'root' => storage_path('app/private/student-documents')],
        'filesystems.disks.public' => [
            'driver' => 'local',
            'root' => storage_path('app/public'),
            'visibility' => 'public',
            'serve' => false,
            'throw' => false,
            'report' => false,
        ],
        'filesystems.links' => [public_path('storage') => storage_path('app/public')],
        'cache.default' => 'array',
    ];
}

beforeEach(function (): void {
    expect(config('database.default'))->toBe('sqlite')
        ->and(config('database.connections.sqlite.database'))->toBe(':memory:');

    $this->originalStorage = storage_path();
    $this->originalPublic = public_path();
    $this->writeSandbox = sys_get_temp_dir().'/sms-storage-write-'.Str::uuid();

    app()->useStoragePath($this->writeSandbox.'/storage');
    app()->usePublicPath($this->writeSandbox.'/public');

    foreach ([storage_path('app/private/student-documents'), storage_path('app/public'), public_path(), $this->writeSandbox.'/outside'] as $directory) {
        File::ensureDirectoryExists($directory);
    }

    config(productionWriteProfile());
    Storage::forgetDisk(['local', 'student_documents', 'public']);

    $this->writeActor = User::factory()->create(['role' => User::ROLE_ADMIN, 'is_active' => true]);
    $this->actingAs($this->writeActor);

    // Exercise production storage rules against the real application and
    // SQLite/array cache; isolate only the unrelated infrastructure checks.
    $this->mock(ProductionDatabaseConfiguration::class, function ($mock): void {
        $mock->shouldReceive('violations')->andReturn([]);
    });
    $this->mock(ProductionCacheConfiguration::class, function ($mock): void {
        $mock->shouldReceive('violations')->andReturn([]);
    });
});

afterEach(function (): void {
    app()->useStoragePath($this->originalStorage);
    app()->usePublicPath($this->originalPublic);
    File::deleteDirectory($this->writeSandbox);
});

function productionWriteLink(string $target, string $link): void
{
    File::ensureDirectoryExists(dirname($link));

    if (! function_exists('symlink') || ! @symlink($target, $link)) {
        test()->markTestSkipped('Symbolic link creation is not supported by this runtime.');
    }
}

function productionWriteFile(string $path, string $bytes): void
{
    File::ensureDirectoryExists(dirname($path));
    File::put($path, $bytes);
}

function productionDocumentRequest(User $actor, bool $upload): Request
{
    $request = Request::create('https://student-management.example.test', $upload ? 'POST' : 'DELETE', $upload ? [
        'title' => 'Synthetic document',
        'category' => 'academic',
        'description' => 'Synthetic private notes',
    ] : [], [], $upload ? [
        'file' => UploadedFile::fake()->createWithContent('synthetic.pdf', '%PDF-1.4 synthetic upload'),
    ] : []);
    $request->setUserResolver(fn (): User => $actor);

    return $request;
}

function productionStudentUpload(Student $student, User $actor): array
{
    try {
        $response = app(StudentDocumentController::class)->store(
            productionDocumentRequest($actor, true),
            $student,
            app(AuditLogger::class),
            app(NotificationService::class),
        );

        return [$response->getStatusCode(), '', $response];
    } catch (HttpExceptionInterface $exception) {
        return [$exception->getStatusCode(), $exception->getMessage(), null];
    } catch (Throwable $exception) {
        return [null, $exception->getMessage(), null];
    }
}

function productionStudentDelete(Student $student, StudentDocument $document, User $actor): array
{
    try {
        $response = app(StudentDocumentController::class)->destroy(
            productionDocumentRequest($actor, false),
            $student,
            $document,
            app(AuditLogger::class),
        );

        return [$response->getStatusCode(), '', $response];
    } catch (HttpExceptionInterface $exception) {
        return [$exception->getStatusCode(), $exception->getMessage(), null];
    } catch (Throwable $exception) {
        return [null, $exception->getMessage(), null];
    }
}

function productionDocumentRecord(Student $student, User $actor): StudentDocument
{
    return $student->documents()->create([
        'uploaded_by' => $actor->id,
        'title' => 'Synthetic document',
        'category' => 'academic',
        'original_name' => 'synthetic.pdf',
        'file_path' => 'students/'.$student->id.'/'.Str::uuid().'.pdf',
        'mime_type' => 'application/pdf',
        'file_size' => 25,
    ]);
}

function productionExportRecord(User $actor, array $attributes = []): ReportExportRequest
{
    return ReportExportRequest::create([
        'requested_by' => $actor->id,
        'report_type' => ReportExportRequest::REPORT_ATTENDANCE,
        'format' => ReportExportRequest::FORMAT_PDF,
        'filters' => [],
        ...$attributes,
    ]);
}

function productionExportGenerator(?int &$calls = null): ReportExportFileGenerator
{
    $generator = Mockery::mock(ReportExportFileGenerator::class);
    $generator->shouldReceive('generate')->andReturnUsing(function () use (&$calls): string {
        $calls++;

        return '%PDF-1.4 synthetic report';
    });

    return $generator;
}

function productionGenerateReport(GenerateReportExport $job, ReportExportFileGenerator $generator): array
{
    try {
        $job->handle($generator);

        return [true, ''];
    } catch (Throwable $exception) {
        return [false, $exception->getMessage()];
    }
}

function productionCleanupReport(bool $execute = true): array
{
    try {
        $status = Artisan::call('reports:cleanup-exports', $execute ? ['--execute' => true] : []);

        return [$status, Artisan::output()];
    } catch (Throwable $exception) {
        return [null, $exception->getMessage()];
    }
}

function productionReportPath(ReportExportRequest $export, string $token): string
{
    return ReportExportPath::file($export->uuid, $token, $export->format);
}

function productionMarkReport(ReportExportRequest $export, string $status, string $token): string
{
    $path = productionReportPath($export, $token);
    $export->update([
        'status' => $status,
        'processing_token' => $token,
        'started_at' => now()->subHour(),
        'storage_disk' => 'local',
        'storage_path' => $path,
        'completed_at' => now()->subHour(),
        'expires_at' => now()->subMinute(),
    ]);

    return $path;
}

function expectNoProductionUpload(Student $student): void
{
    expect($student->documents()->count())->toBe(0)
        ->and(AuditLog::query()->where('event', 'student.document_uploaded')->exists())->toBeFalse()
        ->and(DB::table('notifications')->where('type', 'student.document_uploaded')->exists())->toBeFalse();
}

function expectNoProductionReportCompletion(ReportExportRequest $export): void
{
    $current = $export->fresh();

    expect($current->status)->not->toBe(ReportExportRequest::STATUS_COMPLETED)
        ->and($current->storage_disk)->toBeNull()
        ->and($current->storage_path)->toBeNull()
        ->and($current->completed_at)->toBeNull()
        ->and(AuditLog::query()->where('event', 'reports.export.generated')->where('auditable_id', $export->id)->exists())->toBeFalse();
}

it('preserves successful verified production student uploads and authorized deletion', function (): void {
    $student = Student::factory()->create();
    [$status, , $response] = productionStudentUpload($student, $this->writeActor);

    expect($status)->toBe(302)
        ->and($response)->toBeInstanceOf(Response::class);

    $document = $student->documents()->sole();
    $absolute = storage_path('app/private/student-documents/'.$document->file_path);
    expect(File::get($absolute))->toBe('%PDF-1.4 synthetic upload')
        ->and(AuditLog::query()->where('event', 'student.document_uploaded')->where('auditable_id', $document->id)->exists())->toBeTrue();

    [$status] = productionStudentDelete($student, $document, $this->writeActor);

    expect($status)->toBe(302)
        ->and($student->documents()->count())->toBe(0)
        ->and(is_file($absolute))->toBeFalse()
        ->and(AuditLog::query()->where('event', 'student.document_deleted')->where('auditable_id', $document->id)->exists())->toBeTrue();
});

it('preserves verified production report generation dry runs and expired file cleanup', function (): void {
    $export = productionExportRecord($this->writeActor);
    $job = new GenerateReportExport($export->id);
    $path = productionReportPath($export, $job->processingToken);
    [$success] = productionGenerateReport($job, productionExportGenerator());

    expect($success)->toBeTrue()
        ->and($export->fresh()->status)->toBe(ReportExportRequest::STATUS_COMPLETED)
        ->and(File::get(storage_path('app/private/'.$path)))->toBe('%PDF-1.4 synthetic report')
        ->and(AuditLog::query()->where('event', 'reports.export.generated')->where('auditable_id', $export->id)->exists())->toBeTrue();

    $export->update(['expires_at' => now()->subMinute()]);
    [$status] = productionCleanupReport(false);
    expect($status)->toBe(0)
        ->and($export->fresh()->status)->toBe(ReportExportRequest::STATUS_COMPLETED)
        ->and(is_file(storage_path('app/private/'.$path)))->toBeTrue();

    [$status] = productionCleanupReport();

    expect($status)->toBe(0)
        ->and($export->fresh()->status)->toBe(ReportExportRequest::STATUS_EXPIRED)
        ->and($export->fresh()->storage_path)->toBeNull()
        ->and(is_file(storage_path('app/private/'.$path)))->toBeFalse();
});

it('rejects unsafe production upload disk configuration before resolving storage or writing metadata', function (string $variant): void {
    $student = Student::factory()->create();
    $overrides = match ($variant) {
        'public root' => ['filesystems.disks.student_documents.root' => public_path('private-write-marker')],
        'public visibility' => ['filesystems.disks.student_documents.visibility' => 'public'],
        'generic serving' => ['filesystems.disks.student_documents.serve' => true],
        'default disk' => ['filesystems.default' => 'public'],
        'unverified driver' => ['filesystems.disks.student_documents.driver' => 'private-write-marker'],
    };
    config($overrides);

    $calls = 0;
    Storage::shouldReceive('disk')->andReturnUsing(function () use (&$calls): never {
        $calls++;

        throw new RuntimeException('private-write-marker');
    });

    [$status, $message] = productionStudentUpload($student, $this->writeActor);

    expect($status)->toBe(503)
        ->and($message)->not->toContain('private-write-marker')
        ->and($message)->not->toContain($this->writeSandbox)
        ->and($calls)->toBe(0);

    expectNoProductionUpload($student);
})->with(['public root', 'public visibility', 'generic serving', 'default disk', 'unverified driver']);

it('rejects unsafe report storage configuration before claiming or generating a report', function (string $variant): void {
    $export = productionExportRecord($this->writeActor);
    $job = new GenerateReportExport($export->id);
    $overrides = match ($variant) {
        'public root' => ['filesystems.disks.local.root' => public_path('private-write-marker')],
        'generic serving' => ['filesystems.disks.local.serve' => true],
        'unverified driver' => ['filesystems.disks.local.driver' => 'private-write-marker'],
        'default disk' => ['filesystems.default' => 'public'],
    };
    config($overrides);

    $storageCalls = 0;
    $generatorCalls = 0;
    Storage::shouldReceive('disk')->andReturnUsing(function () use (&$storageCalls): never {
        $storageCalls++;

        throw new RuntimeException('private-write-marker');
    });

    [$success, $message] = productionGenerateReport($job, productionExportGenerator($generatorCalls));

    expect($success)->toBeFalse()
        ->and($message)->not->toContain('private-write-marker')
        ->and($message)->not->toContain($this->writeSandbox)
        ->and($storageCalls)->toBe(0)
        ->and($generatorCalls)->toBe(0)
        ->and($export->fresh()->status)->toBe(ReportExportRequest::STATUS_PENDING);

    expectNoProductionReportCompletion($export);
})->with(['public root', 'generic serving', 'unverified driver', 'default disk']);

it('refuses student uploads through linked directory components without writing external bytes', function (string $component): void {
    $student = Student::factory()->create();
    $root = storage_path('app/private/student-documents');
    $outside = $this->writeSandbox.'/outside';
    $link = $component === 'students' ? $root.'/students' : $root.'/students/'.$student->id;
    productionWriteFile($outside.'/sentinel.txt', 'unrelated private bytes');
    productionWriteLink($outside, $link);

    [$status, $message] = productionStudentUpload($student, $this->writeActor);

    expect($status)->toBe(503)
        ->and($message)->not->toContain($this->writeSandbox)
        ->and(count(File::allFiles($outside)))->toBe(1)
        ->and(File::get($outside.'/sentinel.txt'))->toBe('unrelated private bytes')
        ->and(is_link($link))->toBeTrue();

    expectNoProductionUpload($student);
})->with(['students', 'student']);

it('refuses deleting a student document through a linked directory before changing metadata or audit history', function (): void {
    $student = Student::factory()->create();
    $document = productionDocumentRecord($student, $this->writeActor);
    $absolute = storage_path('app/private/student-documents/'.$document->file_path);
    $outside = $this->writeSandbox.'/outside/'.basename($absolute);
    File::put($outside, 'unrelated private bytes');
    productionWriteLink(dirname($outside), dirname($absolute));

    [$status, $message] = productionStudentDelete($student, $document, $this->writeActor);

    expect($status)->toBe(503)
        ->and($message)->not->toContain($this->writeSandbox)
        ->and(is_file($outside))->toBeTrue()
        ->and(File::get($outside))->toBe('unrelated private bytes')
        ->and($student->documents()->whereKey($document->id)->exists())->toBeTrue()
        ->and(AuditLog::query()->where('event', 'student.document_deleted')->exists())->toBeFalse();
});

it('refuses student writes using a previously resolved disk with an unapproved physical root', function (): void {
    $student = Student::factory()->create();
    $safeRoot = config('filesystems.disks.student_documents.root');
    config(['filesystems.disks.student_documents.root' => $this->writeSandbox.'/outside']);
    Storage::disk('student_documents');
    config(['filesystems.disks.student_documents.root' => $safeRoot]);

    [$status, $message] = productionStudentUpload($student, $this->writeActor);

    expect($status)->toBe(503)
        ->and($message)->not->toContain($this->writeSandbox)
        ->and(File::allFiles($this->writeSandbox.'/outside'))->toBe([]);

    expectNoProductionUpload($student);
});

it('rejects a report destination collision or a linked file or ancestor without overwriting existing bytes', function (string $variant): void {
    $export = productionExportRecord($this->writeActor);
    $job = new GenerateReportExport($export->id);
    $path = productionReportPath($export, $job->processingToken);
    $absolute = storage_path('app/private/'.$path);
    $outside = $this->writeSandbox.'/outside/report.pdf';
    File::put($outside, 'existing external bytes');

    if ($variant === 'existing file') {
        productionWriteFile($absolute, 'existing private bytes');
    } elseif ($variant === 'file symlink') {
        productionWriteLink($outside, $absolute);
    } elseif ($variant === 'attempt symlink') {
        productionWriteLink(dirname($outside), dirname($absolute));
    } else {
        File::ensureDirectoryExists(dirname($absolute));

        if (! function_exists('link') || ! @link($outside, $absolute)) {
            $this->markTestSkipped('Hardlink creation is not supported by this runtime.');
        }
    }

    [$success, $message] = productionGenerateReport($job, productionExportGenerator());

    expect($success)->toBeFalse()
        ->and($message)->not->toContain($this->writeSandbox)
        ->and(File::get($outside))->toBe('existing external bytes')
        ->and(File::get($absolute))->toBe($variant === 'existing file' ? 'existing private bytes' : 'existing external bytes');

    expectNoProductionReportCompletion($export);
})->with(['existing file', 'file symlink', 'attempt symlink', 'hardlink']);

it('rejects report generation using a previously resolved local disk with an unapproved root', function (): void {
    $export = productionExportRecord($this->writeActor);
    $job = new GenerateReportExport($export->id);
    $safeRoot = config('filesystems.disks.local.root');
    config(['filesystems.disks.local.root' => $this->writeSandbox.'/outside']);
    Storage::disk('local');
    config(['filesystems.disks.local.root' => $safeRoot]);

    [$success, $message] = productionGenerateReport($job, productionExportGenerator());

    expect($success)->toBeFalse()
        ->and($message)->not->toContain($this->writeSandbox)
        ->and(File::allFiles($this->writeSandbox.'/outside'))->toBe([]);

    expectNoProductionReportCompletion($export);
});

it('does not persist a document when the filesystem reports success without storing the exact upload bytes', function (string $variant): void {
    $student = Student::factory()->create();
    $disk = Storage::disk('student_documents');
    $proxy = Mockery::mock($disk)->makePartial();
    $written = null;
    $proxy->shouldReceive('putFileAs')->once()->andReturnUsing(function ($directory, $file, $filename) use ($disk, $variant, &$written): string {
        $written = $directory.'/'.$filename;

        if ($variant === 'truncated') {
            $disk->put($written, 'partial');
        } elseif ($variant === 'same length') {
            $disk->put($written, str_repeat('x', strlen('%PDF-1.4 synthetic upload')));
        }

        return $written;
    });
    Storage::set('student_documents', $proxy);

    [$status, $message] = productionStudentUpload($student, $this->writeActor);

    expect($status)->toBe(503)
        ->and($message)->not->toContain($this->writeSandbox)
        ->and($written)->toBeString()
        ->and($disk->exists($written))->toBeFalse();

    expectNoProductionUpload($student);
})->with(['missing', 'truncated', 'same length']);

it('does not commit report metadata or generation audit when stored bytes differ from the generated output', function (string $variant): void {
    $export = productionExportRecord($this->writeActor);
    $job = new GenerateReportExport($export->id);
    $path = productionReportPath($export, $job->processingToken);
    $disk = Storage::disk('local');
    $proxy = Mockery::mock($disk)->makePartial();
    $proxy->shouldReceive('put')->once()->with($path, '%PDF-1.4 synthetic report')->andReturnUsing(function () use ($disk, $path, $variant): bool {
        if ($variant === 'truncated') {
            $disk->put($path, '%PDF-1.4');
        } elseif ($variant === 'same length') {
            $disk->put($path, '%PDF-1.4'.str_repeat('x', strlen(' synthetic report')));
        }

        return true;
    });
    Storage::set('local', $proxy);

    [$success, $message] = productionGenerateReport($job, productionExportGenerator());

    expect($success)->toBeFalse()
        ->and($message)->not->toContain($this->writeSandbox)
        ->and($disk->exists($path))->toBeFalse();

    expectNoProductionReportCompletion($export);
})->with(['missing', 'truncated', 'same length']);

it('returns a confidential availability failure and removes partial student uploads after storage exceptions', function (): void {
    $student = Student::factory()->create();
    $disk = Storage::disk('student_documents');
    $proxy = Mockery::mock($disk)->makePartial();
    $written = null;
    $proxy->shouldReceive('putFileAs')->once()->andReturnUsing(function ($directory, $file, $filename) use ($disk, &$written): never {
        $written = $directory.'/'.$filename;
        $disk->put($written, 'partial');

        throw new RuntimeException('private-write-marker');
    });
    Storage::set('student_documents', $proxy);

    [$status, $message] = productionStudentUpload($student, $this->writeActor);

    expect($status)->toBe(503)
        ->and($message)->not->toContain('private-write-marker')
        ->and($written)->toBeString()
        ->and($disk->exists($written))->toBeFalse();

    expectNoProductionUpload($student);
});

it('keeps report storage exceptions confidential and removes only partial bytes from its own attempt', function (bool $loggerFails): void {
    $export = productionExportRecord($this->writeActor);
    $job = new GenerateReportExport($export->id);
    $path = productionReportPath($export, $job->processingToken);
    $disk = Storage::disk('local');
    $other = 'report-exports/'.Str::uuid().'/'.Str::uuid().'/report.pdf';
    $disk->put($other, 'unrelated private bytes');
    $proxy = Mockery::mock($disk)->makePartial();
    $proxy->shouldReceive('put')->once()->with($path, '%PDF-1.4 synthetic report')->andReturnUsing(function () use ($disk, $path): never {
        $disk->put($path, 'partial');

        throw new RuntimeException('private-write-marker');
    });

    if ($loggerFails) {
        $proxy->shouldReceive('delete')->once()->with($path)->andThrow(new RuntimeException('private-cleanup-marker'));
        Log::shouldReceive('warning')->andThrow(new RuntimeException('private-logging-marker'));
    }

    Storage::set('local', $proxy);

    [$success, $message] = productionGenerateReport($job, productionExportGenerator());

    expect($success)->toBeFalse()
        ->and($message)->not->toContain('private-write-marker')
        ->not->toContain('private-cleanup-marker')
        ->not->toContain('private-logging-marker')
        ->and($disk->get($other))->toBe('unrelated private bytes')
        ->and($disk->exists($path))->toBe($loggerFails);

    expectNoProductionReportCompletion($export);
})->with(['normal cleanup' => [false], 'failed cleanup and logging' => [true]]);

it('does not report successful student file cleanup when the adapter leaves the file in place', function (): void {
    $student = Student::factory()->create();
    $document = productionDocumentRecord($student, $this->writeActor);
    $disk = Storage::disk('student_documents');
    $disk->put($document->file_path, 'existing private bytes');
    $proxy = Mockery::mock($disk)->makePartial();
    $proxy->shouldReceive('delete')->once()->with($document->file_path)->andReturnTrue();
    Storage::set('student_documents', $proxy);

    [$status] = productionStudentDelete($student, $document, $this->writeActor);

    expect($status)->toBe(302)
        ->and($student->documents()->whereKey($document->id)->exists())->toBeFalse()
        ->and(AuditLog::query()->where('event', 'student.document_deleted')->where('auditable_id', $document->id)->exists())->toBeTrue()
        ->and($disk->get($document->file_path))->toBe('existing private bytes')
        ->and(session()->has('warning'))->toBeTrue()
        ->and(session()->has('success'))->toBeFalse();
});

it('rechecks student cleanup boundaries after an outer transaction commits', function (): void {
    $student = Student::factory()->create();
    $document = productionDocumentRecord($student, $this->writeActor);
    $absolute = storage_path('app/private/student-documents/'.$document->file_path);
    productionWriteFile($absolute, 'original private bytes');
    $outside = $this->writeSandbox.'/outside/'.basename($absolute);
    File::put($outside, 'unrelated private bytes');
    $probe = $this->writeSandbox.'/probe';
    productionWriteLink(dirname($outside), $probe);
    unlink($probe);

    $level = DB::transactionLevel();
    DB::beginTransaction();

    try {
        [$status] = productionStudentDelete($student, $document, $this->writeActor);
        expect($status)->toBe(302)
            ->and(is_file($absolute))->toBeTrue();

        rename(dirname($absolute), dirname($absolute).'-original');
        productionWriteLink(dirname($outside), dirname($absolute));

        DB::commit();
    } finally {
        if (DB::transactionLevel() > $level) {
            DB::rollBack($level);
        }
    }

    expect(DB::transactionLevel())->toBe($level)
        ->and(is_file($outside))->toBeTrue()
        ->and(File::get($outside))->toBe('unrelated private bytes')
        ->and(File::get(dirname($absolute).'-original/'.basename($absolute)))->toBe('original private bytes')
        ->and($student->documents()->whereKey($document->id)->exists())->toBeFalse()
        ->and(AuditLog::query()->where('event', 'student.document_deleted')->where('auditable_id', $document->id)->exists())->toBeTrue();
});

it('keeps terminal report failure cleanup within the owned safe attempt when its directory is linked', function (): void {
    $export = productionExportRecord($this->writeActor, ['status' => ReportExportRequest::STATUS_PROCESSING]);
    $job = new GenerateReportExport($export->id);
    $export->update(['processing_token' => $job->processingToken, 'started_at' => now()->subHour()]);
    $path = productionReportPath($export, $job->processingToken);
    $absolute = storage_path('app/private/'.$path);
    $outside = $this->writeSandbox.'/outside/report.pdf';
    File::put($outside, 'unrelated private bytes');
    productionWriteLink(dirname($outside), dirname($absolute));

    $job->failed(new RuntimeException('private-write-marker'));

    expect($export->fresh()->status)->toBe(ReportExportRequest::STATUS_FAILED)
        ->and($export->fresh()->failure_message)->toBe('Report generation failed.')
        ->and(is_file($outside))->toBeTrue()
        ->and(File::get($outside))->toBe('unrelated private bytes')
        ->and(is_link(dirname($absolute)))->toBeTrue();
});

it('does not allow a logging outage to interrupt terminal report failure recovery', function (): void {
    $export = productionExportRecord($this->writeActor, ['status' => ReportExportRequest::STATUS_PROCESSING]);
    $job = new GenerateReportExport($export->id);
    $export->update(['processing_token' => $job->processingToken, 'started_at' => now()->subHour()]);
    $path = productionReportPath($export, $job->processingToken);
    $disk = Storage::disk('local');
    $disk->put($path, 'partial private bytes');
    $proxy = Mockery::mock($disk)->makePartial();
    $proxy->shouldReceive('delete')->once()->with($path)->andThrow(new RuntimeException('private-cleanup-marker'));
    Storage::set('local', $proxy);
    Log::shouldReceive('warning')->andThrow(new RuntimeException('private-logging-marker'));

    $completed = true;
    $message = '';

    try {
        $job->failed(new RuntimeException('private-write-marker'));
    } catch (Throwable $exception) {
        $completed = false;
        $message = $exception->getMessage();
    }

    expect($completed)->toBeTrue()
        ->and($message)->toBe('')
        ->and($export->fresh()->status)->toBe(ReportExportRequest::STATUS_FAILED)
        ->and($export->fresh()->failure_message)->toBe('Report generation failed.')
        ->and($disk->exists($path))->toBeTrue();
});

it('defers terminal report failure file deletion until the surrounding transaction commits', function (string $outcome): void {
    $export = productionExportRecord($this->writeActor, ['status' => ReportExportRequest::STATUS_PROCESSING]);
    $job = new GenerateReportExport($export->id);
    $export->update(['processing_token' => $job->processingToken, 'started_at' => now()->subMinute()]);
    $path = productionReportPath($export, $job->processingToken);
    $absolute = storage_path('app/private/'.$path);
    productionWriteFile($absolute, 'partial private bytes');

    $level = DB::transactionLevel();
    DB::beginTransaction();

    try {
        $job->failed(new RuntimeException('private-write-marker'));
        $presentBeforeOutcome = is_file($absolute);

        expect($export->fresh()->status)->toBe(ReportExportRequest::STATUS_FAILED);

        if ($outcome === 'commit') {
            DB::commit();
        }
    } finally {
        if (DB::transactionLevel() > $level) {
            DB::rollBack($level);
        }
    }

    expect(DB::transactionLevel())->toBe($level)
        ->and($presentBeforeOutcome)->toBeTrue()
        ->and(is_file($absolute))->toBe($outcome === 'rollback')
        ->and($export->fresh()->status)->toBe($outcome === 'rollback' ? ReportExportRequest::STATUS_PROCESSING : ReportExportRequest::STATUS_FAILED);
})->with(['commit', 'rollback']);

it('rejects production cleanup with an unsafe storage profile before changing report state or resolving a disk', function (string $variant): void {
    $export = productionExportRecord($this->writeActor);
    $path = productionMarkReport($export, ReportExportRequest::STATUS_COMPLETED, (string) Str::uuid());
    $absolute = storage_path('app/private/'.$path);
    productionWriteFile($absolute, 'existing private bytes');
    config(match ($variant) {
        'root' => ['filesystems.disks.local.root' => public_path('private-cleanup-marker')],
        'serving' => ['filesystems.disks.local.serve' => true],
        'default disk' => ['filesystems.default' => 'public'],
    });

    $calls = 0;
    Storage::shouldReceive('disk')->andReturnUsing(function () use (&$calls): never {
        $calls++;

        throw new RuntimeException('private-cleanup-marker');
    });

    [$status, $output] = productionCleanupReport();

    expect($status)->toBe(1)
        ->and($output)->toContain('FILESYSTEM_')
        ->not->toContain('private-cleanup-marker')
        ->not->toContain($this->writeSandbox)
        ->and($calls)->toBe(0)
        ->and($export->fresh()->status)->toBe(ReportExportRequest::STATUS_COMPLETED)
        ->and($export->fresh()->storage_path)->toBe($path)
        ->and(File::get($absolute))->toBe('existing private bytes');
})->with(['root', 'serving', 'default disk']);

it('rejects a linked expired export directory without deleting external files or clearing retry metadata', function (string $component): void {
    $export = productionExportRecord($this->writeActor);
    $token = (string) Str::uuid();
    $path = productionMarkReport($export, ReportExportRequest::STATUS_EXPIRED, $token);
    $root = storage_path('app/private');
    $outside = $this->writeSandbox.'/outside';

    if ($component === 'export') {
        productionWriteFile($outside.'/'.$token.'/report.pdf', 'unrelated private bytes');
        productionWriteLink($outside, $root.'/'.ReportExportPath::directory($export->uuid));
    } else {
        productionWriteFile($outside.'/report.pdf', 'unrelated private bytes');
        productionWriteLink($outside, dirname($root.'/'.$path));
    }

    [$status, $output] = productionCleanupReport();

    expect($status)->toBe(1)
        ->and($output)->not->toContain($this->writeSandbox)
        ->and($export->fresh()->storage_path)->toBe($path)
        ->and($export->fresh()->storage_disk)->toBe('local')
        ->and(is_file($component === 'export' ? $outside.'/'.$token.'/report.pdf' : $outside.'/report.pdf'))->toBeTrue();
})->with(['export', 'attempt']);

it('does not trust an adapter listing that includes another export or an invalid relative path', function (string $variant): void {
    $expired = productionExportRecord($this->writeActor);
    $active = productionExportRecord($this->writeActor);
    $path = productionMarkReport($expired, ReportExportRequest::STATUS_EXPIRED, (string) Str::uuid());
    $activePath = productionMarkReport($active, ReportExportRequest::STATUS_COMPLETED, (string) Str::uuid());
    $active->update(['expires_at' => now()->addDay()]);
    $disk = Storage::disk('local');
    $disk->put($path, 'expired private bytes');
    $disk->put($activePath, 'active private bytes');
    $directory = ReportExportPath::directory($expired->uuid);
    $proxy = Mockery::mock($disk)->makePartial();
    $invalid = $variant === 'unrelated export' ? $activePath : $directory.'/../'.$active->uuid.'/'.$active->processing_token.'/report.pdf';
    $proxy->shouldReceive('allFiles')->with($directory)->andReturn([$path, $invalid], []);
    Storage::set('local', $proxy);

    [$status, $output] = productionCleanupReport();

    expect($status)->toBe(1)
        ->and($output)->not->toContain($activePath)
        ->and($disk->exists($path))->toBeTrue()
        ->and($disk->get($activePath))->toBe('active private bytes')
        ->and($expired->fresh()->storage_path)->toBe($path)
        ->and($active->fresh()->status)->toBe(ReportExportRequest::STATUS_COMPLETED);
})->with(['unrelated export', 'invalid traversal']);

it('preserves cleanup retry metadata when an adapter falsely reports that an expired file was removed', function (): void {
    $export = productionExportRecord($this->writeActor);
    $path = productionMarkReport($export, ReportExportRequest::STATUS_EXPIRED, (string) Str::uuid());
    $disk = Storage::disk('local');
    $disk->put($path, 'expired private bytes');
    $directory = ReportExportPath::directory($export->uuid);
    $proxy = Mockery::mock($disk)->makePartial();
    $proxy->shouldReceive('allFiles')->with($directory)->andReturn([$path], []);
    $proxy->shouldReceive('delete')->andReturnTrue();
    Storage::set('local', $proxy);

    [$status] = productionCleanupReport();

    expect($status)->toBe(1)
        ->and($export->fresh()->storage_disk)->toBe('local')
        ->and($export->fresh()->storage_path)->toBe($path)
        ->and($disk->get($path))->toBe('expired private bytes');
});

it('reports unsuccessful cleanup metadata persistence and allows the next invocation to retry', function (): void {
    $export = productionExportRecord($this->writeActor);
    $path = productionMarkReport($export, ReportExportRequest::STATUS_EXPIRED, (string) Str::uuid());
    $absolute = storage_path('app/private/'.$path);
    productionWriteFile($absolute, 'expired private bytes');
    $cancel = true;

    ReportExportRequest::updating(function (ReportExportRequest $current) use ($export, &$cancel): bool {
        return ! ($cancel && $current->id === $export->id && $current->isDirty('storage_path') && $current->storage_path === null);
    });

    [$status] = productionCleanupReport();

    expect($status)->toBe(1)
        ->and($export->fresh()->storage_path)->toBe($path);

    $cancel = false;
    [$status] = productionCleanupReport();

    expect($status)->toBe(0)
        ->and($export->fresh()->storage_path)->toBeNull()
        ->and(is_file($absolute))->toBeFalse();
});

it('continues independent expired report cleanup when storage and diagnostic logging fail for one request', function (): void {
    $first = productionExportRecord($this->writeActor);
    $second = productionExportRecord($this->writeActor);
    $firstPath = productionMarkReport($first, ReportExportRequest::STATUS_EXPIRED, (string) Str::uuid());
    $secondPath = productionMarkReport($second, ReportExportRequest::STATUS_EXPIRED, (string) Str::uuid());
    $disk = Storage::disk('local');
    $disk->put($firstPath, 'first private bytes');
    $disk->put($secondPath, 'second private bytes');
    $proxy = Mockery::mock($disk)->makePartial();
    $proxy->shouldReceive('allFiles')->with(ReportExportPath::directory($first->uuid))->once()->andThrow(new RuntimeException('private-cleanup-marker'));
    Storage::set('local', $proxy);
    Log::shouldReceive('warning')->andThrow(new RuntimeException('private-logging-marker'));

    [$status, $output] = productionCleanupReport();

    expect($status)->toBe(1)
        ->and($output)->not->toContain('private-cleanup-marker', 'private-logging-marker')
        ->and($first->fresh()->storage_path)->toBe($firstPath)
        ->and($disk->exists($firstPath))->toBeTrue()
        ->and($second->fresh()->storage_path)->toBeNull()
        ->and($disk->exists($secondPath))->toBeFalse();
});

it('does not remove report files when a surrounding cleanup transaction rolls back', function (): void {
    $export = productionExportRecord($this->writeActor);
    $path = productionMarkReport($export, ReportExportRequest::STATUS_COMPLETED, (string) Str::uuid());
    $absolute = storage_path('app/private/'.$path);
    productionWriteFile($absolute, 'existing private bytes');

    $level = DB::transactionLevel();
    DB::beginTransaction();

    try {
        [$status] = productionCleanupReport();
        $presentBeforeRollback = is_file($absolute);
        expect($status)->toBe(0);
    } finally {
        if (DB::transactionLevel() > $level) {
            DB::rollBack($level);
        }
    }

    expect(DB::transactionLevel())->toBe($level)
        ->and($presentBeforeRollback)->toBeTrue()
        ->and(is_file($absolute))->toBeTrue()
        ->and($export->fresh()->status)->toBe(ReportExportRequest::STATUS_COMPLETED)
        ->and($export->fresh()->storage_path)->toBe($path);
});

it('rejects a production student deletion with unsafe storage settings before removing metadata', function (string $variant): void {
    $student = Student::factory()->create();
    $document = productionDocumentRecord($student, $this->writeActor);
    $absolute = storage_path('app/private/student-documents/'.$document->file_path);
    productionWriteFile($absolute, 'existing private bytes');
    config(match ($variant) {
        'root' => ['filesystems.disks.student_documents.root' => public_path('private-cleanup-marker')],
        'serving' => ['filesystems.disks.student_documents.serve' => true],
        'default disk' => ['filesystems.default' => 'public'],
    });

    $calls = 0;
    Storage::shouldReceive('disk')->andReturnUsing(function () use (&$calls): never {
        $calls++;

        throw new RuntimeException('private-cleanup-marker');
    });

    [$status, $message] = productionStudentDelete($student, $document, $this->writeActor);

    expect($status)->toBe(503)
        ->and($message)->not->toContain('private-cleanup-marker')
        ->and($calls)->toBe(0)
        ->and($student->documents()->whereKey($document->id)->exists())->toBeTrue()
        ->and(AuditLog::query()->where('event', 'student.document_deleted')->exists())->toBeFalse()
        ->and(File::get($absolute))->toBe('existing private bytes');
})->with(['root', 'serving', 'default disk']);

it('does not delete another file substituted for a newly written document or report before rollback', function (string $type): void {
    $student = Student::factory()->create();
    $export = productionExportRecord($this->writeActor);
    $job = new GenerateReportExport($export->id);
    $level = DB::transactionLevel();
    DB::beginTransaction();

    try {
        if ($type === 'document') {
            [$status] = productionStudentUpload($student, $this->writeActor);
            expect($status)->toBe(302);
            $document = $student->documents()->sole();
            $absolute = storage_path('app/private/student-documents/'.$document->file_path);
        } else {
            [$success] = productionGenerateReport($job, productionExportGenerator());
            expect($success)->toBeTrue();
            $absolute = storage_path('app/private/'.productionReportPath($export, $job->processingToken));
        }

        expect(is_file($absolute))->toBeTrue();
        rename($absolute, $absolute.'.original');
        productionWriteFile($absolute, 'unrelated replacement bytes');
    } finally {
        if (DB::transactionLevel() > $level) {
            DB::rollBack($level);
        }
    }

    expect(DB::transactionLevel())->toBe($level)
        ->and(is_file($absolute))->toBeTrue()
        ->and(File::get($absolute))->toBe('unrelated replacement bytes')
        ->and($student->documents()->count())->toBe(0)
        ->and($export->fresh()->status)->toBe(ReportExportRequest::STATUS_PENDING)
        ->and(AuditLog::query()->whereIn('event', ['student.document_uploaded', 'reports.export.generated'])->exists())->toBeFalse();
})->with(['document', 'report']);

it('rejects a physically public file even when the adapter writes the exact requested bytes', function (): void {
    if (DIRECTORY_SEPARATOR !== '/') {
        test()->markTestSkipped('POSIX filesystem permissions are required.');
    }

    $path = 'report-exports/'.Str::uuid().'/'.Str::uuid().'/report.pdf';
    $disk = Storage::disk('local');
    $proxy = Mockery::mock($disk)->makePartial();
    $proxy->shouldReceive('put')->once()->andReturnUsing(function () use ($disk, $path): bool {
        $disk->put($path, 'private content');
        chmod($disk->path($path), 0644);

        return true;
    });
    Storage::set('local', $proxy);

    expect(fn () => app(PrivateStorageMutation::class)->put('local', $path, 'private content', static fn () => null))
        ->toThrow(PrivateStorageMutationException::class)
        ->and($disk->exists($path))->toBeFalse();
});

it('rejects ambiguous mutation paths without altering an unrelated private file', function (string $path): void {
    $disk = Storage::disk('local');
    $disk->put('protected.pdf', 'protected bytes');
    $mutation = app(PrivateStorageMutation::class);

    expect(fn () => $mutation->put('local', $path, 'replacement', static fn () => null))
        ->toThrow(PrivateStorageMutationException::class)
        ->and($disk->get('protected.pdf'))->toBe('protected bytes');
})->with(['../protected.pdf', '/protected.pdf', 'folder//protected.pdf', 'folder/./protected.pdf', 'folder\\protected.pdf', 'protected.pdf/']);

it('rejects hardlinked private files without changing either physical name', function (): void {
    $disk = Storage::disk('local');
    $path = 'protected.pdf';
    $disk->put($path, 'protected bytes');
    $outside = $this->writeSandbox.'/outside/linked.pdf';

    if (! function_exists('link') || ! @link($disk->path($path), $outside)) {
        test()->markTestSkipped('Hard links are not supported by this runtime.');
    }

    $mutation = app(PrivateStorageMutation::class);

    expect(fn () => $mutation->capture('local', $path))->toThrow(PrivateStorageMutationException::class)
        ->and(fn () => $mutation->put('local', $path, 'replacement', static fn () => null))->toThrow(PrivateStorageMutationException::class)
        ->and(File::get($outside))->toBe('protected bytes')
        ->and($disk->get($path))->toBe('protected bytes');
});

it('detects a replaced parent directory even when deletion appears to succeed', function (): void {
    $disk = Storage::disk('local');
    $path = 'report-exports/'.Str::uuid().'/'.Str::uuid().'/report.pdf';
    $disk->put($path, 'protected bytes');
    $mutation = app(PrivateStorageMutation::class);
    $snapshot = $mutation->capture('local', $path);
    $directory = dirname($disk->path($path));
    $proxy = Mockery::mock($disk)->makePartial();
    $proxy->shouldReceive('delete')->once()->with($path)->andReturnUsing(function () use ($directory): bool {
        rename($directory, $directory.'-original');
        mkdir($directory, 0700);

        return true;
    });
    Storage::set('local', $proxy);

    expect(fn () => $mutation->remove('local', $path, $snapshot))->toThrow(PrivateStorageMutationException::class)
        ->and(File::get($directory.'-original/report.pdf'))->toBe('protected bytes');
});

it('leaves a changed terminal report attempt for the next maintenance scan after commit', function (): void {
    $export = productionExportRecord($this->writeActor);
    $oldPath = productionMarkReport($export, ReportExportRequest::STATUS_EXPIRED, (string) Str::uuid());
    $disk = Storage::disk('local');
    $disk->put($oldPath, 'previous attempt');
    $level = DB::transactionLevel();
    DB::beginTransaction();

    try {
        [$status] = productionCleanupReport();
        expect($status)->toBe(0);

        $newPath = productionMarkReport($export, ReportExportRequest::STATUS_EXPIRED, (string) Str::uuid());
        $disk->put($newPath, 'new attempt');
        DB::commit();
    } finally {
        if (DB::transactionLevel() > $level) {
            DB::rollBack($level);
        }
    }

    expect(DB::transactionLevel())->toBe($level)
        ->and($disk->get($oldPath))->toBe('previous attempt')
        ->and($disk->get($newPath))->toBe('new attempt')
        ->and($export->fresh()->storage_path)->toBe($newPath);

    [$status] = productionCleanupReport();

    expect($status)->toBe(0)
        ->and($disk->exists($oldPath))->toBeFalse()
        ->and($disk->exists($newPath))->toBeFalse()
        ->and($export->fresh()->storage_path)->toBeNull();
});

it('never deletes a file created after an absent destination was captured', function (): void {
    $disk = Storage::disk('local');
    $path = 'report-exports/'.Str::uuid().'/'.Str::uuid().'/report.pdf';
    $mutation = app(PrivateStorageMutation::class);
    $snapshot = $mutation->capture('local', $path);
    $disk->put($path, 'new private bytes');

    expect(fn () => $mutation->remove('local', $path, $snapshot))->toThrow(PrivateStorageMutationException::class)
        ->and($disk->get($path))->toBe('new private bytes');
});

it('allows repeated cleanup of a verified absent file without attempting another deletion', function (): void {
    $disk = Storage::disk('local');
    $path = 'report-exports/'.Str::uuid().'/'.Str::uuid().'/report.pdf';
    $mutation = app(PrivateStorageMutation::class);
    $snapshot = $mutation->put('local', $path, 'private bytes', static fn () => null);
    $mutation->remove('local', $path, $snapshot);
    $proxy = Mockery::mock($disk)->makePartial();
    $proxy->shouldReceive('delete')->never();
    Storage::set('local', $proxy);

    $mutation->remove('local', $path, $snapshot);

    expect($disk->exists($path))->toBeFalse();
});

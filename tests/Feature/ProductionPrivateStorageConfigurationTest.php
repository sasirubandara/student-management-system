<?php

use App\Http\Controllers\ReportExportRequestController;
use App\Http\Controllers\StudentDocumentController;
use App\Models\AuditLog;
use App\Models\ReportExportRequest;
use App\Models\Student;
use App\Models\User;
use App\Services\AuditLogger;
use App\Services\PrivateFileAccess;
use App\Services\ProductionConfigurationValidator;
use App\Services\Reports\ReportExportAccess;
use App\Services\Reports\ReportExportPath;
use Illuminate\Filesystem\FilesystemAdapter;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Symfony\Component\Process\Process;
use Tests\Support\ProductionCacheFixture;
use Tests\Support\ProductionDatabaseFixture;
use Tests\Support\ProductionQueueFixture;
use Tests\Support\ProductionSessionFixture;

function privateStorageProfile(): array
{
    return [
        'filesystems.default' => 'local',
        'filesystems.disks.local' => [
            'driver' => 'local',
            'root' => storage_path('app/private'),
            'visibility' => 'private',
            'directory_visibility' => 'private',
            'serve' => false,
            'throw' => true,
            'report' => false,
        ],
        'filesystems.disks.student_documents' => [
            'driver' => 'local',
            'root' => storage_path('app/private/student-documents'),
            'visibility' => 'private',
            'directory_visibility' => 'private',
            'serve' => false,
            'throw' => true,
            'report' => false,
        ],
        'filesystems.disks.public' => [
            'driver' => 'local',
            'root' => storage_path('app/public'),
            'visibility' => 'public',
            'serve' => false,
            'throw' => false,
            'report' => false,
        ],
        'filesystems.links' => [
            public_path('storage') => storage_path('app/public'),
        ],
    ];
}

function withPrivateStoragePreflight(): void
{
    config([
        'app.env' => 'production',
        'app.debug' => false,
        'app.key' => 'base64:'.base64_encode(str_repeat('k', 32)),
        'app.cipher' => 'AES-256-CBC',
        'app.previous_keys' => [],
        'app.url' => 'https://student-management.example.test',
        'security.transport.trusted_proxies' => [],
        'security.transport.trusted_hosts' => [],
        'security.headers.hsts.enabled' => false,
        'security.headers.hsts.max_age' => 31536000,
        'security.headers.hsts.include_subdomains' => false,
        ...ProductionSessionFixture::configuration(),
        ...ProductionDatabaseFixture::configuration(),
        ...ProductionCacheFixture::configuration(),
        ...ProductionQueueFixture::configuration(),
    ]);
}

function runPrivateStoragePreflight(): array
{
    $configuration = config('filesystems');
    $connections = DB::getConnections();
    $bindings = ['filesystem', 'filesystem.disk', 'filesystem.cloud'];
    $resolved = array_map(fn (string $binding): bool => app()->resolved($binding), $bindings);

    $status = Artisan::call('security:check-production', ['--require-production' => true]);
    $output = Artisan::output();

    expect(config('filesystems'))->toBe($configuration)
        ->and(DB::getConnections())->toBe($connections)
        ->and(array_map(fn (string $binding): bool => app()->resolved($binding), $bindings))->toBe($resolved);

    return [$status, $output];
}

function privateStorageLink(string $target, string $link): void
{
    File::ensureDirectoryExists(dirname($link));

    if (! function_exists('symlink') || ! @symlink($target, $link)) {
        test()->markTestSkipped('Symbolic link creation is not available in this test runtime.');
    }
}

beforeEach(function (): void {
    expect(config('database.default'))->toBe('sqlite')
        ->and(config('database.connections.sqlite.database'))->toBe(':memory:');

    $this->originalStoragePath = storage_path();
    $this->originalPublicPath = public_path();
    $this->privateStorageSandbox = sys_get_temp_dir().'/sms-storage-'.Str::uuid();

    File::ensureDirectoryExists($this->privateStorageSandbox);
    app()->useStoragePath($this->privateStorageSandbox.'/storage');
    app()->usePublicPath($this->privateStorageSandbox.'/public');

    foreach ([storage_path('app/private/student-documents'), storage_path('app/public'), public_path(), $this->privateStorageSandbox.'/outside'] as $directory) {
        File::ensureDirectoryExists($directory);
    }

    config(privateStorageProfile());
});

afterEach(function (): void {
    config(['database.default' => 'sqlite']);
    app()->useStoragePath($this->originalStoragePath);
    app()->usePublicPath($this->originalPublicPath);
    File::deleteDirectory($this->privateStorageSandbox);
});

it('accepts the verified private filesystem configuration without resolving a disk or contacting MySQL', function (): void {
    withPrivateStoragePreflight();

    [$status, $output] = runPrivateStoragePreflight();

    expect($status)->toBe(0)
        ->and($output)->toContain('passed')
        ->not->toContain($this->privateStorageSandbox)
        ->not->toContain('synthetic-db-password-only!');
});

it('rejects unsafe production default filesystem selections without exposing the configured value', function (mixed $disk): void {
    withPrivateStoragePreflight();
    config(['filesystems.default' => $disk]);

    [$status, $output] = runPrivateStoragePreflight();

    expect($status)->toBe(1)
        ->and($output)->toContain('FILESYSTEM_DISK')
        ->not->toContain('private-storage-config-marker')
        ->and(config('filesystems.default'))->toBe($disk);
})->with([
    'public disk' => ['public'],
    'unverified cloud disk' => ['s3'],
    'document-specific default' => ['student_documents'],
    'unknown disk' => ['private-storage-config-marker'],
    'empty disk' => [''],
    'absent disk' => [null],
    'array disk' => [['local']],
    'boolean disk' => [false],
    'case-variant disk' => ['LOCAL'],
]);

it('rejects malformed definitions and nonlocal drivers for the two private disks', function (string $disk, mixed $definition): void {
    withPrivateStoragePreflight();
    config(['filesystems.disks.'.$disk => $definition]);

    [$status, $output] = runPrivateStoragePreflight();

    $label = $disk === 'local' ? 'FILESYSTEM_LOCAL_DRIVER' : 'FILESYSTEM_STUDENT_DOCUMENTS_DRIVER';

    expect($status)->toBe(1)
        ->and($output)->toContain($label)
        ->not->toContain('private-storage-config-marker');
})->with([
    'report disk missing' => ['local', null],
    'report disk scalar' => ['local', 'private-storage-config-marker'],
    'report disk array driver' => ['local', ['driver' => ['local']]],
    'report disk remote driver' => ['local', ['driver' => 's3']],
    'document disk missing' => ['student_documents', null],
    'document disk scalar' => ['student_documents', true],
    'document disk scoped alias' => ['student_documents', ['driver' => 'scoped', 'disk' => 'public']],
    'document disk remote driver' => ['student_documents', ['driver' => 'sftp']],
]);

it('rejects unverified private filesystem roots without returning their paths', function (string $disk, string $variant): void {
    withPrivateStoragePreflight();

    $value = match ($variant) {
        'public' => public_path('private-storage-config-marker'),
        'public storage' => storage_path('app/public'),
        'parent' => storage_path('app'),
        'other private disk' => $disk === 'local' ? storage_path('app/private/student-documents') : storage_path('app/private'),
        'traversal' => storage_path('app/private/../private-storage-config-marker'),
        'relative' => 'private-storage-config-marker',
        'external' => $this->privateStorageSandbox.'/outside/private-storage-config-marker',
        'array' => [storage_path('app/private')],
        'missing' => null,
        'empty' => '',
    };

    config(['filesystems.disks.'.$disk.'.root' => $value]);
    [$status, $output] = runPrivateStoragePreflight();

    $label = $disk === 'local' ? 'FILESYSTEM_LOCAL_ROOT' : 'FILESYSTEM_STUDENT_DOCUMENTS_ROOT';

    expect($status)->toBe(1)
        ->and($output)->toContain($label)
        ->not->toContain($this->privateStorageSandbox)
        ->not->toContain('private-storage-config-marker');
})->with(['local', 'student_documents'])->with([
    'public', 'public storage', 'parent', 'other private disk', 'traversal', 'relative', 'external', 'array', 'missing', 'empty',
]);

it('rejects private disk visibility, serving and diagnostic policy overrides', function (string $disk, string $setting, string $suffix, mixed $value): void {
    withPrivateStoragePreflight();
    config(['filesystems.disks.'.$disk.'.'.$setting => $value]);

    [$status, $output] = runPrivateStoragePreflight();

    $label = ($disk === 'local' ? 'FILESYSTEM_LOCAL_' : 'FILESYSTEM_STUDENT_DOCUMENTS_').$suffix;

    expect($status)->toBe(1)
        ->and($output)->toContain($label)
        ->not->toContain('private-storage-config-marker');
})->with(['local', 'student_documents'])->with([
    'public file visibility' => ['visibility', 'VISIBILITY', 'public'],
    'ambiguous visibility' => ['visibility', 'VISIBILITY', 'private-storage-config-marker'],
    'missing visibility' => ['visibility', 'VISIBILITY', null],
    'public directory visibility' => ['directory_visibility', 'VISIBILITY', 'public'],
    'malformed directory visibility' => ['directory_visibility', 'VISIBILITY', ['private']],
    'signed file serving' => ['serve', 'SERVE', true],
    'ambiguous serving switch' => ['serve', 'SERVE', 'false'],
    'missing serving switch' => ['serve', 'SERVE', null],
    'private URL override' => ['url', 'URL', 'https://private-storage-config-marker.example.test'],
    'silent filesystem failures' => ['throw', 'THROW', false],
    'ambiguous throwing switch' => ['throw', 'THROW', 'true'],
    'raw framework error reporting' => ['report', 'REPORT', true],
    'ambiguous reporting switch' => ['report', 'REPORT', 'false'],
    'world-readable permissions' => ['permissions', 'OPTIONS', ['file' => ['private' => 0644]]],
    'unverified links policy' => ['links', 'OPTIONS', 'skip'],
]);

it('rejects a public disk redirected to confidential storage', function (string $setting, mixed $value, string $label): void {
    withPrivateStoragePreflight();

    if ($setting === 'root') {
        $value = storage_path($value);
    }

    config(['filesystems.disks.public.'.$setting => $value]);
    [$status, $output] = runPrivateStoragePreflight();

    expect($status)->toBe(1)
        ->and($output)->toContain($label)
        ->not->toContain($this->privateStorageSandbox)
        ->not->toContain('private-storage-config-marker');
})->with([
    'private root as public' => ['root', 'app/private', 'FILESYSTEM_PUBLIC_ROOT'],
    'documents as public' => ['root', 'app/private/student-documents', 'FILESYSTEM_PUBLIC_ROOT'],
    'ancestor of private root' => ['root', 'app', 'FILESYSTEM_PUBLIC_ROOT'],
    'unverified public driver' => ['driver', 'private-storage-config-marker', 'FILESYSTEM_PUBLIC_DRIVER'],
]);

it('rejects unsafe public storage link configuration', function (string $variant): void {
    withPrivateStoragePreflight();
    $links = match ($variant) {
        'private' => [public_path('storage') => storage_path('app/private')],
        'documents' => [public_path('storage') => storage_path('app/private/student-documents')],
        'ancestor' => [public_path('storage') => storage_path('app')],
        'extra' => [public_path('storage') => storage_path('app/public'), public_path('private-storage-config-marker') => storage_path('app/private')],
        'nested' => [public_path('storage/private-storage-config-marker') => storage_path('app/public')],
        'scalar' => 'private-storage-config-marker',
        'missing' => null,
    };

    config(['filesystems.links' => $links]);

    [$status, $output] = runPrivateStoragePreflight();

    expect($status)->toBe(1)
        ->and($output)->toContain('FILESYSTEM_LINKS')
        ->not->toContain($this->privateStorageSandbox)
        ->not->toContain('private-storage-config-marker');
})->with(['private', 'documents', 'ancestor', 'extra', 'nested', 'scalar', 'missing']);

it('rejects additional exposed local aliases overlapping a private storage root', function (string $root): void {
    withPrivateStoragePreflight();
    config(['filesystems.disks.private-storage-config-marker' => [
        'driver' => 'local',
        'root' => storage_path($root),
        'visibility' => 'public',
        'serve' => true,
        'url' => 'https://private-storage-config-marker.example.test',
    ]]);

    [$status, $output] = runPrivateStoragePreflight();

    expect($status)->toBe(1)
        ->and($output)->toContain('FILESYSTEM_PRIVATE_ALIASES')
        ->not->toContain($this->privateStorageSandbox)
        ->not->toContain('private-storage-config-marker');
})->with(['app/private', 'app/private/student-documents', 'app', 'app/private/report-exports']);

it('reports independent filesystem violations using only fixed setting labels and messages', function (): void {
    withPrivateStoragePreflight();
    config([
        'filesystems.default' => 'private-storage-config-marker',
        'filesystems.disks.local.visibility' => 'public',
        'filesystems.disks.student_documents.serve' => true,
        'filesystems.links' => [public_path('storage') => storage_path('app/private')],
    ]);

    [$status, $output] = runPrivateStoragePreflight();

    expect($status)->toBe(1)
        ->and($output)->toContain('FILESYSTEM_DISK', 'FILESYSTEM_LOCAL_VISIBILITY', 'FILESYSTEM_STUDENT_DOCUMENTS_SERVE', 'FILESYSTEM_LINKS')
        ->not->toContain('private-storage-config-marker')
        ->not->toContain($this->privateStorageSandbox);

    $violations = app(ProductionConfigurationValidator::class)->violations();
    expect(array_keys($violations))->toContain('FILESYSTEM_DISK', 'FILESYSTEM_LOCAL_VISIBILITY', 'FILESYSTEM_STUDENT_DOCUMENTS_SERVE', 'FILESYSTEM_LINKS');
});

it('rejects actual private or public roots that are symbolic links to other directories', function (string $disk, string $label): void {
    $root = config('filesystems.disks.'.$disk.'.root');
    File::deleteDirectory($root);
    privateStorageLink($this->privateStorageSandbox.'/outside', $root);
    withPrivateStoragePreflight();

    [$status, $output] = runPrivateStoragePreflight();

    expect($status)->toBe(1)
        ->and($output)->toContain($label)
        ->not->toContain($this->privateStorageSandbox)
        ->and(is_link($root))->toBeTrue();
})->with([
    'report root' => ['local', 'FILESYSTEM_LOCAL_ROOT'],
    'student document root' => ['student_documents', 'FILESYSTEM_STUDENT_DOCUMENTS_ROOT'],
    'public disk root' => ['public', 'FILESYSTEM_PUBLIC_ROOT'],
]);

it('rejects a physical public storage symlink into private storage and never modifies it', function (): void {
    $link = public_path('storage');
    privateStorageLink(storage_path('app/private'), $link);
    withPrivateStoragePreflight();

    [$status, $output] = runPrivateStoragePreflight();

    expect($status)->toBe(1)
        ->and($output)->toContain('FILESYSTEM_LINKS')
        ->not->toContain($this->privateStorageSandbox)
        ->and(is_link($link))->toBeTrue()
        ->and(realpath($link))->toBe(realpath(storage_path('app/private')));
});

it('accepts an existing public storage symlink only to the approved public directory', function (): void {
    privateStorageLink(storage_path('app/public'), public_path('storage'));
    withPrivateStoragePreflight();

    [$status] = runPrivateStoragePreflight();

    expect($status)->toBe(0);
});

it('does not create missing private directories during configuration-only verification', function (): void {
    File::deleteDirectory(storage_path('app/private'));
    withPrivateStoragePreflight();

    [$status] = runPrivateStoragePreflight();

    expect($status)->toBe(0)
        ->and(is_dir(storage_path('app/private')))->toBeFalse();
});

it('preserves non-production configuration checks when an alternative filesystem is selected', function (string $environment): void {
    config(['app.env' => $environment, 'filesystems.default' => 's3']);

    expect(Artisan::call('security:check-production'))->toBe(0)
        ->and(Artisan::output())->toContain('skipped')
        ->and(config('filesystems.default'))->toBe('s3');
})->with(['local', 'testing']);

it('disables generic private file serving and configures explicit private permissions in production while preserving local serving', function (string $environment, bool $serve): void {
    $process = new Process(
        [PHP_BINARY, '-r', 'require "vendor/autoload.php"; require "bootstrap/app.php"; echo json_encode(require "config/filesystems.php", JSON_THROW_ON_ERROR);'],
        base_path(),
        ['APP_ENV' => $environment, 'FILESYSTEM_DISK' => 'local'],
    );
    $process->mustRun();
    $configuration = json_decode($process->getOutput(), true, 512, JSON_THROW_ON_ERROR);

    expect($configuration['disks']['local']['serve'])->toBe($serve)
        ->and($configuration['disks']['student_documents']['visibility'])->toBe('private');

    if ($environment === 'production') {
        foreach (['local', 'student_documents'] as $disk) {
            expect($configuration['disks'][$disk])->toMatchArray([
                'serve' => false,
                'visibility' => 'private',
                'directory_visibility' => 'private',
                'throw' => true,
                'report' => false,
            ]);
        }
    }
})->with(['production' => ['production', false], 'local' => ['local', true], 'testing' => ['testing', true]]);

it('does not register generic signed private download or upload routes in a fresh production application', function (): void {
    $script = <<<'PHP'
require "vendor/autoload.php";
$app = require "bootstrap/app.php";
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
$routes = $app["router"]->getRoutes();
echo json_encode([
    "local" => $routes->getByName("storage.local") !== null,
    "local_upload" => $routes->getByName("storage.local.upload") !== null,
    "documents" => $routes->getByName("storage.student_documents") !== null,
    "documents_upload" => $routes->getByName("storage.student_documents.upload") !== null,
    "authorized_document" => $routes->getByName("students.documents.download") !== null,
    "authorized_report" => $routes->getByName("reports.exports.download") !== null,
], JSON_THROW_ON_ERROR);
PHP;

    $process = new Process([PHP_BINARY, '-r', $script], base_path(), [
        'APP_ENV' => 'production',
        'APP_DEBUG' => 'false',
        'APP_URL' => 'https://student-management.example.test',
        'APP_CONFIG_CACHE' => $this->privateStorageSandbox.'/config.php',
        'APP_ROUTES_CACHE' => $this->privateStorageSandbox.'/routes.php',
    ]);
    $process->mustRun();

    expect(json_decode($process->getOutput(), true, 512, JSON_THROW_ON_ERROR))->toBe([
        'local' => false,
        'local_upload' => false,
        'documents' => false,
        'documents_upload' => false,
        'authorized_document' => true,
        'authorized_report' => true,
    ]);
});

function privateStorageAccessRecord(string $type, User $actor): array
{
    if ($type === 'document') {
        $student = Student::factory()->create();
        $path = 'students/'.$student->getKey().'/'.Str::uuid().'.pdf';
        $document = $student->documents()->create([
            'uploaded_by' => $actor->getKey(),
            'title' => 'Synthetic document',
            'category' => 'academic',
            'original_name' => 'synthetic.pdf',
            'file_path' => $path,
            'mime_type' => 'application/pdf',
            'file_size' => 24,
        ]);

        return ['student_documents', $path, $student, $document];
    }

    $export = ReportExportRequest::create([
        'requested_by' => $actor->id,
        'report_type' => ReportExportRequest::REPORT_ATTENDANCE,
        'format' => ReportExportRequest::FORMAT_PDF,
        'filters' => [],
        'status' => ReportExportRequest::STATUS_COMPLETED,
        'processing_token' => (string) Str::uuid(),
        'storage_disk' => 'local',
        'completed_at' => now(),
        'expires_at' => now()->addDay(),
    ]);
    $path = ReportExportPath::file($export->uuid, $export->processing_token, $export->format);
    $export->update(['storage_path' => $path]);

    return ['local', $path, $export, null];
}

/**
 * Exercise the actual authorized controllers without replacing their
 * authorization or audit services, or booting a production web session.
 */
function privateStorageDownload(array $record, User $actor): array
{
    try {
        if ($record[2] instanceof Student) {
            $response = app(StudentDocumentController::class)->download($record[2], $record[3]);
        } else {
            $request = Request::create('https://student-management.example.test');
            $request->setUserResolver(fn (): User => $actor);
            $response = app(ReportExportRequestController::class)->download(
                $request, $record[2]->uuid, app(ReportExportAccess::class), app(AuditLogger::class),
            );
        }

        return [$response->getStatusCode(), '', $response];
    } catch (HttpExceptionInterface $exception) {
        return [$exception->getStatusCode(), $exception->getMessage(), null];
    } catch (Throwable $exception) {
        return [null, $exception->getMessage(), null];
    }
}

it('preserves authorized downloads from normal isolated private files', function (string $type, string $environment): void {
    config(['app.env' => $environment]);

    $actor = User::factory()->create(['role' => User::ROLE_STAFF, 'is_active' => true]);
    $this->actingAs($actor);
    $record = privateStorageAccessRecord($type, $actor);
    $absolute = config('filesystems.disks.'.$record[0].'.root').'/'.$record[1];
    File::ensureDirectoryExists(dirname($absolute));
    File::put($absolute, '%PDF-1.4 synthetic private content');

    [$status, , $response] = privateStorageDownload($record, $actor);

    expect($status)->toBe(200)
        ->and($response)->toBeInstanceOf(Response::class)
        ->and($response->headers->get('Content-Disposition'))->toContain('attachment')
        ->and($response->headers->get('X-Content-Type-Options'))->toBe('nosniff');

    ob_start();
    try {
        $response->sendContent();
    } finally {
        $contents = ob_get_clean();
    }

    expect($contents)->toBe('%PDF-1.4 synthetic private content');
})->with(['document', 'report'])->with(['testing', 'production']);

it('requires explicit private no-store caching on authorized student document downloads', function (): void {
    $actor = User::factory()->create(['role' => User::ROLE_STAFF, 'is_active' => true]);
    $this->actingAs($actor);
    $record = privateStorageAccessRecord('document', $actor);
    $absolute = config('filesystems.disks.student_documents.root').'/'.$record[1];
    File::ensureDirectoryExists(dirname($absolute));
    File::put($absolute, '%PDF-1.4 synthetic private content');

    [$status, , $response] = privateStorageDownload($record, $actor);

    expect($status)->toBe(200)
        ->and($response->headers->hasCacheControlDirective('private'))->toBeTrue()
        ->and($response->headers->hasCacheControlDirective('no-store'))->toBeTrue();
});

it('fails closed before resolving a misconfigured production private disk during authorized downloads', function (string $type): void {
    $actor = User::factory()->create(['role' => User::ROLE_STAFF, 'is_active' => true]);
    $this->actingAs($actor);
    $record = privateStorageAccessRecord($type, $actor);
    config(['app.env' => 'production', 'filesystems.disks.'.$record[0].'.root' => public_path('private-storage-config-marker')]);

    $calls = 0;
    Storage::shouldReceive('disk')->andReturnUsing(function () use (&$calls): never {
        $calls++;

        throw new RuntimeException('private-storage-access-marker');
    });

    [$status, $message] = privateStorageDownload($record, $actor);

    expect($status)->toBe(503)
        ->and($message)->not->toContain('private-storage-access-marker')
        ->not->toContain('private-storage-config-marker')
        ->and($calls)->toBe(0);

    expect(AuditLog::query()->where('event', 'reports.export.downloaded')->exists())->toBeFalse();
})->with(['document', 'report']);

it('rejects symlinked private files and directory components without exposing external content', function (string $type, bool $directoryLink): void {
    $actor = User::factory()->create(['role' => User::ROLE_STAFF, 'is_active' => true]);
    $this->actingAs($actor);
    $record = privateStorageAccessRecord($type, $actor);
    $absolute = config('filesystems.disks.'.$record[0].'.root').'/'.$record[1];
    $outside = $this->privateStorageSandbox.'/outside/'.basename($absolute);
    File::put($outside, '%PDF-1.4 private-storage-external-marker');

    if ($directoryLink) {
        privateStorageLink(dirname($outside), dirname($absolute));
    } else {
        privateStorageLink($outside, $absolute);
    }

    config(['app.env' => 'production']);

    [$status, $message] = privateStorageDownload($record, $actor);

    expect($status)->toBe(404)
        ->and($message)->not->toContain('private-storage-external-marker')
        ->not->toContain($this->privateStorageSandbox)
        ->and(File::get($outside))->toBe('%PDF-1.4 private-storage-external-marker');

    expect(AuditLog::query()->where('event', 'reports.export.downloaded')->exists())->toBeFalse();
})->with(['document', 'report'])->with(['file symlink' => [false], 'directory symlink' => [true]]);

it('returns confidential HTTP failures for storage resolution and read errors without a download audit', function (string $type, string $operation): void {
    $actor = User::factory()->create(['role' => User::ROLE_STAFF, 'is_active' => true]);
    $this->actingAs($actor);
    $record = privateStorageAccessRecord($type, $actor);
    $absolute = config('filesystems.disks.'.$record[0].'.root').'/'.$record[1];
    File::ensureDirectoryExists(dirname($absolute));
    File::put($absolute, '%PDF-1.4 synthetic private content');
    config(['app.env' => 'production']);

    if ($operation === 'resolve') {
        Storage::shouldReceive('disk')->andThrow(new RuntimeException('private-storage-read-marker'));
    } else {
        $disk = Mockery::mock(FilesystemAdapter::class);
        Storage::shouldReceive('disk')->once()->andReturn($disk);
        $disk->shouldReceive('path')->with('')->once()->andReturn(config('filesystems.disks.'.$record[0].'.root'));

        if ($operation === 'exists') {
            $disk->shouldReceive('exists')->once()->andThrow(new RuntimeException('private-storage-read-marker'));
        } else {
            $disk->shouldReceive('exists')->once()->andReturnTrue();
            $disk->shouldReceive('readStream')->once()->andThrow(new RuntimeException('private-storage-read-marker'));
        }
    }

    [$status, $message] = privateStorageDownload($record, $actor);

    expect($status)->toBe(503)
        ->and($message)->not->toContain('private-storage-read-marker')
        ->not->toContain($this->privateStorageSandbox);

    expect(AuditLog::query()->where('event', 'reports.export.downloaded')->exists())->toBeFalse();
})->with(['document', 'report'])->with(['resolve', 'exists', 'read']);

it('rejects a resolved production disk whose root no longer matches the approved configuration', function (string $type): void {
    $actor = User::factory()->create(['role' => User::ROLE_STAFF, 'is_active' => true]);
    $this->actingAs($actor);
    $record = privateStorageAccessRecord($type, $actor);
    config(['app.env' => 'production']);

    $disk = Mockery::mock(FilesystemAdapter::class);
    Storage::shouldReceive('disk')->with($record[0])->once()->andReturn($disk);
    $disk->shouldReceive('path')->with('')->once()->andReturn($this->privateStorageSandbox.'/outside');
    $disk->shouldNotReceive('exists');
    $disk->shouldNotReceive('readStream');
    $disk->shouldNotReceive('download');

    [$status, $message] = privateStorageDownload($record, $actor);

    expect($status)->toBe(503)
        ->and($message)->not->toContain($this->privateStorageSandbox);

    expect(AuditLog::query()->where('event', 'reports.export.downloaded')->exists())->toBeFalse();
})->with(['document', 'report']);

it('rejects nested public links without traversing or changing their targets', function (string $location, string $target): void {
    $directory = $location === 'web root' ? public_path('assets') : storage_path('app/public/assets');
    $link = $directory.'/private-storage-edge-marker';
    $destination = match ($target) {
        'private directory' => storage_path('app/private'),
        'dangling private directory' => storage_path('app/private/not-created'),
        'external directory' => $this->privateStorageSandbox.'/outside',
    };
    privateStorageLink($destination, $link);
    withPrivateStoragePreflight();

    [$status, $output] = runPrivateStoragePreflight();

    expect($status)->toBe(1)
        ->and($output)->toContain('FILESYSTEM_PUBLIC_TREE')
        ->not->toContain('private-storage-edge-marker')
        ->not->toContain($this->privateStorageSandbox)
        ->and(is_link($link))->toBeTrue();
})->with(['web root', 'public disk'])->with(['private directory', 'dangling private directory', 'external directory']);

it('rechecks physical public storage links after removal or retargeting', function (): void {
    $link = public_path('storage');
    privateStorageLink(storage_path('app/public'), $link);
    withPrivateStoragePreflight();

    [$status] = runPrivateStoragePreflight();
    expect($status)->toBe(0);

    unlink($link);
    privateStorageLink(storage_path('app/private'), $link);
    [$status, $output] = runPrivateStoragePreflight();

    expect($status)->toBe(1)
        ->and($output)->toContain('FILESYSTEM_LINKS')
        ->not->toContain($this->privateStorageSandbox)
        ->and(is_link($link))->toBeTrue();

    unlink($link);
    [$status] = runPrivateStoragePreflight();
    expect($status)->toBe(0);
});

it('accepts regular public asset trees and the approved link without creating private storage', function (): void {
    File::ensureDirectoryExists(public_path('assets/css'));
    File::ensureDirectoryExists(storage_path('app/public/images'));
    File::put(public_path('assets/css/app.css'), 'body{}');
    File::put(storage_path('app/public/images/synthetic.txt'), 'public asset');
    privateStorageLink(storage_path('app/public'), public_path('storage'));
    File::deleteDirectory(storage_path('app/private'));
    withPrivateStoragePreflight();

    [$status] = runPrivateStoragePreflight();

    expect($status)->toBe(0)
        ->and(is_dir(storage_path('app/private')))->toBeFalse();
});

it('rejects ambiguous additional filesystem aliases without disclosing their definitions', function (string $variant): void {
    withPrivateStoragePreflight();

    $alias = match ($variant) {
        'scoped private' => ['driver' => 'scoped', 'disk' => 'local'],
        'custom driver' => ['driver' => 'private-storage-edge-marker'],
        'local prefix' => ['driver' => 'local', 'root' => $this->privateStorageSandbox.'/outside', 'prefix' => '../private-storage-edge-marker'],
        'relative root' => ['driver' => 'local', 'root' => 'private-storage-edge-marker'],
        'control character' => ['driver' => 'local', 'root' => $this->privateStorageSandbox."/outside/private-storage-edge-marker\n"],
        'ambiguous traversal' => ['driver' => 'local', 'root' => $this->privateStorageSandbox.'/outside/../private-storage-edge-marker'],
        'malformed root' => ['driver' => 'local', 'root' => ['private-storage-edge-marker']],
    };

    config(['filesystems.disks.private-storage-edge-marker' => $alias]);
    [$status, $output] = runPrivateStoragePreflight();

    expect($status)->toBe(1)
        ->and($output)->toContain('FILESYSTEM_PRIVATE_ALIASES')
        ->not->toContain('private-storage-edge-marker')
        ->not->toContain($this->privateStorageSandbox);
})->with(['scoped private', 'custom driver', 'local prefix', 'relative root', 'control character', 'ambiguous traversal', 'malformed root']);

it('rejects aliases through existing or dangling symbolic links to confidential storage', function (bool $dangling): void {
    $link = $this->privateStorageSandbox.'/outside/private-storage-edge-marker';
    $target = storage_path($dangling ? 'app/private/not-created' : 'app/private');
    privateStorageLink($target, $link);
    withPrivateStoragePreflight();
    config(['filesystems.disks.extra' => ['driver' => 'local', 'root' => $link.'/child', 'serve' => true]]);

    [$status, $output] = runPrivateStoragePreflight();

    expect($status)->toBe(1)
        ->and($output)->toContain('FILESYSTEM_PRIVATE_ALIASES')
        ->not->toContain('private-storage-edge-marker')
        ->and(is_link($link))->toBeTrue();
})->with(['existing destination' => [false], 'dangling destination' => [true]]);

it('preserves disjoint local aliases without path overrides', function (): void {
    withPrivateStoragePreflight();
    config(['filesystems.disks.extra' => [
        'driver' => 'local',
        'root' => $this->privateStorageSandbox.'/outside',
        'serve' => false,
    ]]);

    [$status] = runPrivateStoragePreflight();

    expect($status)->toBe(0);
});

it('rejects public disk prefix and serving overrides', function (string $key, mixed $value): void {
    withPrivateStoragePreflight();
    config(['filesystems.disks.public.'.$key => $value]);

    [$status, $output] = runPrivateStoragePreflight();

    expect($status)->toBe(1)
        ->and($output)->toContain('FILESYSTEM_PUBLIC_OPTIONS')
        ->not->toContain('private-storage-edge-marker');
})->with([
    'prefix' => ['prefix', '../private-storage-edge-marker'],
    'links' => ['links', 'private-storage-edge-marker'],
    'generic serving' => ['serve', true],
]);

it('rejects a replaced storage ancestor even when the configured roots have not changed', function (): void {
    $appDirectory = storage_path('app');
    File::moveDirectory($appDirectory, storage_path('app-original'));
    privateStorageLink(storage_path('app-original'), $appDirectory);
    withPrivateStoragePreflight();

    [$status, $output] = runPrivateStoragePreflight();

    expect($status)->toBe(1)
        ->and($output)->toContain('FILESYSTEM_LOCAL_ROOT', 'FILESYSTEM_STUDENT_DOCUMENTS_ROOT', 'FILESYSTEM_PUBLIC_ROOT')
        ->not->toContain($this->privateStorageSandbox);
});

it('rejects a regular file in place of a private root without removing it', function (): void {
    $root = storage_path('app/private/student-documents');
    File::deleteDirectory($root);
    File::put($root, 'private-storage-edge-marker');
    withPrivateStoragePreflight();

    [$status, $output] = runPrivateStoragePreflight();

    expect($status)->toBe(1)
        ->and($output)->toContain('FILESYSTEM_STUDENT_DOCUMENTS_ROOT')
        ->not->toContain('private-storage-edge-marker')
        ->and(File::get($root))->toBe('private-storage-edge-marker');
});

it('does not treat filesystem inspection restrictions as missing directories or disclose paths', function (): void {
    $script = <<<'PHP'
require 'vendor/autoload.php';
$app = require 'bootstrap/app.php';
$app->useStoragePath($argv[1].'/storage');
$app->usePublicPath($argv[1].'/public');
$repository = new Illuminate\Config\Repository;
foreach (json_decode($argv[2], true, 512, JSON_THROW_ON_ERROR) as $key => $value) {
    $repository->set($key, $value);
}
$policy = new App\Services\ProductionPrivateStorageConfiguration($repository);
ini_set('display_errors', 'stderr');
error_reporting(E_ALL);
if (ini_set('open_basedir', getcwd()) === false) {
    exit(2);
}
echo json_encode(array_keys($policy->violations()), JSON_THROW_ON_ERROR);
PHP;

    $process = new Process([PHP_BINARY, '-r', $script, $this->privateStorageSandbox, json_encode(privateStorageProfile(), JSON_THROW_ON_ERROR)], base_path());
    $process->mustRun();

    expect(json_decode($process->getOutput(), true, 512, JSON_THROW_ON_ERROR))->toContain('FILESYSTEM_LOCAL_ROOT', 'FILESYSTEM_STUDENT_DOCUMENTS_ROOT', 'FILESYSTEM_PUBLIC_ROOT')
        ->and($process->getOutput())->not->toContain($this->privateStorageSandbox)
        ->and($process->getErrorOutput())->toBe('');
});

it('rejects physical hardlinks to private records and public asset trees', function (string $type): void {
    $actor = User::factory()->create(['role' => User::ROLE_STAFF, 'is_active' => true]);
    $this->actingAs($actor);
    $record = privateStorageAccessRecord($type, $actor);
    $absolute = config('filesystems.disks.'.$record[0].'.root').'/'.$record[1];
    File::ensureDirectoryExists(dirname($absolute));
    File::put($absolute, '%PDF-1.4 private-storage-edge-marker');
    $link = storage_path('app/public/synthetic.pdf');

    if (! function_exists('link') || ! @link($absolute, $link)) {
        $this->markTestSkipped('Hardlink creation is not available in this test runtime.');
    }

    withPrivateStoragePreflight();
    [$status, $output] = runPrivateStoragePreflight();
    expect($status)->toBe(1)
        ->and($output)->toContain('FILESYSTEM_PUBLIC_TREE')
        ->not->toContain('private-storage-edge-marker');

    config(['database.default' => 'sqlite']);
    [$status, $message] = privateStorageDownload($record, $actor);
    expect($status)->toBe(404)
        ->and($message)->not->toContain('private-storage-edge-marker')
        ->and(File::get($link))->toBe('%PDF-1.4 private-storage-edge-marker');

    expect(AuditLog::query()->where('event', 'reports.export.downloaded')->exists())->toBeFalse();
})->with(['document', 'report']);

it('closes rejected streams when a file or directory is replaced during access', function (string $type, string $mutation): void {
    if ($mutation !== 'wrong stream' && DIRECTORY_SEPARATOR === '\\') {
        $this->markTestSkipped('Concurrent replacement of an open file requires POSIX rename semantics.');
    }

    if ($mutation === 'file symlink replacement') {
        $probe = $this->privateStorageSandbox.'/probe';
        privateStorageLink(storage_path('app/private'), $probe);
        unlink($probe);
    }

    $actor = User::factory()->create(['role' => User::ROLE_STAFF, 'is_active' => true]);
    $this->actingAs($actor);
    $record = privateStorageAccessRecord($type, $actor);
    $root = config('filesystems.disks.'.$record[0].'.root');
    $absolute = $root.'/'.$record[1];
    File::ensureDirectoryExists(dirname($absolute));
    File::put($absolute, '%PDF-1.4 synthetic private content');
    $outside = $this->privateStorageSandbox.'/outside/synthetic.pdf';
    File::put($outside, '%PDF-1.4 private-storage-edge-marker');
    config(['app.env' => 'production']);

    $stream = fopen($mutation === 'wrong stream' ? $outside : $absolute, 'rb');
    $disk = Mockery::mock(FilesystemAdapter::class);
    Storage::shouldReceive('disk')->with($record[0])->once()->andReturn($disk);
    $disk->shouldReceive('path')->with('')->once()->andReturn($root);
    $disk->shouldReceive('exists')->with($record[1])->once()->andReturnTrue();
    $disk->shouldReceive('readStream')->with($record[1])->once()->andReturnUsing(function () use ($mutation, $stream, $absolute, $outside) {
        if ($mutation === 'file replacement') {
            rename($absolute, $absolute.'.previous');
            File::put($absolute, '%PDF-1.4 replacement');
        }

        if ($mutation === 'file symlink replacement') {
            rename($absolute, $absolute.'.previous');
            symlink($outside, $absolute);
        }

        if ($mutation === 'directory replacement') {
            rename(dirname($absolute), dirname($absolute).'-previous');
            File::ensureDirectoryExists(dirname($absolute));
            File::put($absolute, '%PDF-1.4 replacement');
        }

        return $stream;
    });

    try {
        [$status, $message] = privateStorageDownload($record, $actor);

        expect($status)->toBe(404)
            ->and($message)->not->toContain('private-storage-edge-marker')
            ->and(is_resource($stream))->toBeFalse();

        expect(AuditLog::query()->where('event', 'reports.export.downloaded')->exists())->toBeFalse();
    } finally {
        PrivateFileAccess::close($stream);
    }
})->with(['document', 'report'])->with(['wrong stream', 'file replacement', 'directory replacement', 'file symlink replacement']);

it('fails closed if a storage anchor is replaced by a symbolic link after policy validation', function (string $type): void {
    $actor = User::factory()->create(['role' => User::ROLE_STAFF, 'is_active' => true]);
    $this->actingAs($actor);
    $record = privateStorageAccessRecord($type, $actor);
    $root = config('filesystems.disks.'.$record[0].'.root');
    $absolute = $root.'/'.$record[1];
    File::ensureDirectoryExists(dirname($absolute));
    File::put($absolute, '%PDF-1.4 private-storage-edge-marker');

    // Check symlink capability before introducing a mocked filesystem.
    $probe = $this->privateStorageSandbox.'/probe';
    privateStorageLink(storage_path('app'), $probe);
    unlink($probe);
    config(['app.env' => 'production']);

    $disk = Mockery::mock(FilesystemAdapter::class);
    Storage::shouldReceive('disk')->with($record[0])->once()->andReturn($disk);
    $disk->shouldReceive('path')->with('')->once()->andReturnUsing(function () use ($root) {
        rename(storage_path('app'), storage_path('app-original'));
        symlink(storage_path('app-original'), storage_path('app'));

        return $root;
    });
    $disk->shouldNotReceive('exists');
    $disk->shouldNotReceive('readStream');

    [$status, $message] = privateStorageDownload($record, $actor);

    expect($status)->toBe(404)
        ->and($message)->not->toContain('private-storage-edge-marker');

    expect(AuditLog::query()->where('event', 'reports.export.downloaded')->exists())->toBeFalse();
})->with(['document', 'report']);

it('keeps storage and logging failures confidential when a backend returns no readable stream', function (string $type): void {
    $actor = User::factory()->create(['role' => User::ROLE_STAFF, 'is_active' => true]);
    $this->actingAs($actor);
    $record = privateStorageAccessRecord($type, $actor);
    $root = config('filesystems.disks.'.$record[0].'.root');
    $absolute = $root.'/'.$record[1];
    File::ensureDirectoryExists(dirname($absolute));
    File::put($absolute, '%PDF-1.4 synthetic private content');
    config(['app.env' => 'production']);

    $disk = Mockery::mock(FilesystemAdapter::class);
    Storage::shouldReceive('disk')->with($record[0])->once()->andReturn($disk);
    $disk->shouldReceive('path')->with('')->once()->andReturn($root);
    $disk->shouldReceive('exists')->with($record[1])->once()->andReturnTrue();
    $disk->shouldReceive('readStream')->with($record[1])->once()->andReturn(null);
    Log::shouldReceive('warning')->with('Private file access failed.')->once()->andThrow(new RuntimeException('private-storage-edge-marker'));

    [$status, $message] = privateStorageDownload($record, $actor);

    expect($status)->toBe(503)
        ->and($message)->toBe('Private file storage is temporarily unavailable.');

    expect(AuditLog::query()->where('event', 'reports.export.downloaded')->exists())->toBeFalse();
})->with(['document', 'report']);

it('does not expose late stream or logging failures after attachment headers have been sent', function (): void {
    $stream = fopen('php://temp', 'w+b');
    fclose($stream);
    Log::shouldReceive('warning')->with('Private file access failed.')->once()->andThrow(new RuntimeException('private-storage-edge-marker'));

    ob_start();
    try {
        PrivateFileAccess::send($stream);
    } finally {
        $output = ob_get_clean();
    }

    expect($output)->toBe('');
});

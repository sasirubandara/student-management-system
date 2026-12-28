<?php

use App\Services\DeploymentArtifactValidator;
use Illuminate\Foundation\Application;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;
use Tests\Support\ProductionPreflightFixture;
use Tests\Support\ProductionSessionFixture;

beforeEach(function (): void {
    $this->releaseRoot = sys_get_temp_dir().'/sms-release-'.Str::uuid();
    $this->releasePublic = $this->releaseRoot.'/public';
    File::ensureDirectoryExists($this->releasePublic.'/build/assets');
    File::ensureDirectoryExists($this->releaseRoot.'/cache');

    foreach (['config', 'routes', 'events'] as $cache) {
        File::put($this->releaseRoot.'/cache/'.$cache.'.php', '<?php return [];');
    }

    File::put($this->releasePublic.'/build/assets/app-Ab12.css', 'body{}');
    File::put($this->releasePublic.'/build/assets/app-Xy34.js', 'export {};');
    File::put($this->releasePublic.'/build/assets/shared-Zz56.js', 'export {};');
    $this->releaseManifest = [
        'resources/css/app.css' => ['file' => 'assets/app-Ab12.css', 'isEntry' => true],
        'resources/js/app.js' => ['file' => 'assets/app-Xy34.js', 'isEntry' => true, 'imports' => ['_shared.js'], 'css' => ['assets/app-Ab12.css']],
        '_shared.js' => ['file' => 'assets/shared-Zz56.js'],
    ];
    writeReleaseManifest($this->releasePublic, $this->releaseManifest);

    config([
        'app.env' => 'production',
        'app.debug' => false,
        'app.key' => 'base64:'.base64_encode(str_repeat('k', 32)),
        'app.cipher' => 'AES-256-CBC',
        'app.previous_keys' => [],
        'app.url' => 'https://student-management.example.test',
        ...ProductionSessionFixture::configuration(),
    ]);
});

afterEach(function (): void {
    File::deleteDirectory($this->releaseRoot);
});

function writeReleaseManifest(string $public, array $manifest): void
{
    File::put($public.'/build/manifest.json', json_encode($manifest, JSON_THROW_ON_ERROR));
}

function runReleaseVerification(string $root): array
{
    $application = Mockery::mock(Application::class);
    $application->shouldReceive('getCachedConfigPath')->andReturn($root.'/cache/config.php');
    $application->shouldReceive('getCachedRoutesPath')->andReturn($root.'/cache/routes.php');
    $application->shouldReceive('getCachedEventsPath')->andReturn($root.'/cache/events.php');
    $application->shouldReceive('publicPath')->andReturnUsing(fn (string $path = ''): string => $root.'/public'.($path === '' ? '' : '/'.$path));

    app()->instance(DeploymentArtifactValidator::class, new DeploymentArtifactValidator($application));

    $status = ProductionPreflightFixture::withConfiguration(fn (): int => Artisan::call('security:verify-deployment'));

    return [$status, Artisan::output()];
}

it('verifies a prepared production release without mutating configuration or assets', function (): void {
    $before = config()->all();
    $manifest = File::get($this->releasePublic.'/build/manifest.json');

    [$status, $output] = runReleaseVerification($this->releaseRoot);

    expect($status)->toBe(0)
        ->and($output)->toContain('Deployment verification passed.')
        ->not->toContain(config('app.key'), $this->releaseRoot, 'synthetic-db-password-only!')
        ->and(config()->all())->toBe($before)
        ->and(File::get($this->releasePublic.'/build/manifest.json'))->toBe($manifest);
});

it('fails deployment verification outside production rather than silently skipping', function (mixed $environment): void {
    config(['app.env' => $environment]);

    [$status, $output] = runReleaseVerification($this->releaseRoot);

    expect($status)->toBe(1)
        ->and($output)->toContain('APP_ENV')
        ->not->toContain('private-release-env-marker');
})->with(['local', 'testing', 'private-release-env-marker', null]);

it('reports unsafe resolved production configuration using confidential setting labels', function (): void {
    config(['app.debug' => true, 'app.key' => 'private-release-key-marker']);

    [$status, $output] = runReleaseVerification($this->releaseRoot);

    expect($status)->toBe(1)
        ->and($output)->toContain('APP_DEBUG', 'APP_KEY')
        ->not->toContain('private-release-key-marker', $this->releaseRoot);
});

it('rejects absent release caches without creating or clearing them', function (string $cache, string $label): void {
    $path = $this->releaseRoot.'/cache/'.$cache.'.php';
    File::delete($path);

    [$status, $output] = runReleaseVerification($this->releaseRoot);

    expect($status)->toBe(1)
        ->and($output)->toContain($label)
        ->not->toContain($this->releaseRoot)
        ->and(is_file($path))->toBeFalse();
})->with([
    ['config', 'CONFIG_CACHE'],
    ['routes', 'ROUTE_CACHE'],
    ['events', 'EVENT_CACHE'],
]);

it('rejects empty or directory cache artifacts', function (string $shape): void {
    $path = $this->releaseRoot.'/cache/config.php';
    File::delete($path);

    if ($shape === 'directory') {
        File::ensureDirectoryExists($path);
    } else {
        File::put($path, '');
    }

    [$status, $output] = runReleaseVerification($this->releaseRoot);

    expect($status)->toBe(1)->and($output)->toContain('CONFIG_CACHE');
})->with(['directory', 'empty']);

it('rejects a stale Vite development hot file without printing its contents', function (): void {
    $path = $this->releasePublic.'/hot';
    File::put($path, 'http://private-hot-marker.example.test');

    [$status, $output] = runReleaseVerification($this->releaseRoot);

    expect($status)->toBe(1)
        ->and($output)->toContain('VITE_HOT_FILE')
        ->not->toContain('private-hot-marker')
        ->and(File::get($path))->toBe('http://private-hot-marker.example.test');
});

it('rejects missing malformed empty and oversized Vite manifests', function (string $shape): void {
    $path = $this->releasePublic.'/build/manifest.json';

    match ($shape) {
        'missing' => File::delete($path),
        'malformed' => File::put($path, '{"private-manifest-marker":'),
        'empty' => File::put($path, '{}'),
        'oversized' => File::put($path, str_repeat(' ', 1048577)),
    };

    [$status, $output] = runReleaseVerification($this->releaseRoot);

    expect($status)->toBe(1)
        ->and($output)->toContain('VITE_MANIFEST')
        ->not->toContain('private-manifest-marker', $this->releaseRoot);
})->with(['missing', 'malformed', 'empty', 'oversized']);

it('requires both configured Vite entrypoints and their generated files', function (string $entry): void {
    unset($this->releaseManifest[$entry]);
    writeReleaseManifest($this->releasePublic, $this->releaseManifest);

    [$status, $output] = runReleaseVerification($this->releaseRoot);

    expect($status)->toBe(1)->and($output)->toContain('VITE_MANIFEST');
})->with(['resources/css/app.css', 'resources/js/app.js']);

it('rejects missing referenced build assets including imported chunks', function (string $file): void {
    File::delete($this->releasePublic.'/build/'.$file);

    [$status, $output] = runReleaseVerification($this->releaseRoot);

    expect($status)->toBe(1)
        ->and($output)->toContain('VITE_MANIFEST')
        ->not->toContain($this->releaseRoot);
})->with(['assets/app-Ab12.css', 'assets/app-Xy34.js', 'assets/shared-Zz56.js']);

it('rejects unsafe or malformed manifest paths without disclosing manifest content', function (mixed $file): void {
    $this->releaseManifest['resources/js/app.js']['file'] = $file;
    writeReleaseManifest($this->releasePublic, $this->releaseManifest);

    [$status, $output] = runReleaseVerification($this->releaseRoot);

    expect($status)->toBe(1)
        ->and($output)->toContain('VITE_MANIFEST')
        ->not->toContain('private-path-marker');
})->with([
    '../private-path-marker',
    'assets/../private-path-marker',
    '/private-path-marker',
    'https://private-path-marker.example.test/file.js',
    'assets/private-path-marker.js?secret=1',
    'assets\\private-path-marker.js',
    'assets/%2e%2e/private-path-marker.js',
    '',
    null,
]);

it('rejects asset references that resolve outside the build directory', function (): void {
    $outside = $this->releaseRoot.'/private-symlink-marker.js';
    File::put($outside, 'export {};');
    $link = $this->releasePublic.'/build/assets/app-Xy34.js';
    File::delete($link);

    if (! function_exists('symlink') || ! @symlink($outside, $link)) {
        $this->markTestSkipped('Symbolic links are unavailable in this environment.');
    }

    [$status, $output] = runReleaseVerification($this->releaseRoot);

    expect($status)->toBe(1)
        ->and($output)->toContain('VITE_MANIFEST')
        ->not->toContain('private-symlink-marker', $this->releaseRoot);
});

it('rejects dangling Vite import dependencies', function (): void {
    $this->releaseManifest['resources/js/app.js']['imports'] = ['private-import-marker.js'];
    writeReleaseManifest($this->releasePublic, $this->releaseManifest);

    [$status, $output] = runReleaseVerification($this->releaseRoot);

    expect($status)->toBe(1)
        ->and($output)->toContain('VITE_MANIFEST')
        ->not->toContain('private-import-marker');
});

it('collects independent artifact failures without revealing their paths', function (): void {
    File::delete($this->releaseRoot.'/cache/routes.php');
    File::delete($this->releaseRoot.'/cache/events.php');
    File::delete($this->releasePublic.'/build/manifest.json');

    [$status, $output] = runReleaseVerification($this->releaseRoot);

    expect($status)->toBe(1)
        ->and($output)->toContain('ROUTE_CACHE', 'EVENT_CACHE', 'VITE_MANIFEST')
        ->not->toContain($this->releaseRoot);
});

it('accepts a generated empty JavaScript bundle without requiring content that Vite omits', function (): void {
    File::put($this->releasePublic.'/build/assets/app-Xy34.js', '');

    [$status, $output] = runReleaseVerification($this->releaseRoot);

    expect($status)->toBe(0)->and($output)->toContain('Deployment verification passed.');
});

it('still rejects empty stylesheet artifacts', function (): void {
    File::put($this->releasePublic.'/build/assets/app-Ab12.css', '');

    [$status, $output] = runReleaseVerification($this->releaseRoot);

    expect($status)->toBe(1)->and($output)->toContain('VITE_MANIFEST');
});

it('accepts valid dynamic imports and local font assets', function (): void {
    File::put($this->releasePublic.'/build/assets/font-abc.woff2', 'synthetic font fixture');
    $this->releaseManifest['resources/js/app.js']['dynamicImports'] = ['_shared.js'];
    $this->releaseManifest['resources/css/app.css']['assets'] = ['assets/font-abc.woff2'];
    writeReleaseManifest($this->releasePublic, $this->releaseManifest);

    [$status, $output] = runReleaseVerification($this->releaseRoot);

    expect($status)->toBe(0)->and($output)->toContain('Deployment verification passed.');
});

it('rejects malformed manifest reference lists without echoing their values', function (string $field, mixed $value): void {
    $this->releaseManifest['resources/js/app.js'][$field] = $value;
    writeReleaseManifest($this->releasePublic, $this->releaseManifest);

    [$status, $output] = runReleaseVerification($this->releaseRoot);

    expect($status)->toBe(1)
        ->and($output)->toContain('VITE_MANIFEST')
        ->not->toContain('private-reference-marker');
})->with([
    ['css', 'private-reference-marker'],
    ['assets', ['private-reference-marker' => 'assets/app-Ab12.css']],
    ['imports', [false]],
    ['dynamicImports', ['private-reference-marker']],
    ['assets', ['assets/private-reference-marker.woff2']],
]);

it('rejects entrypoints whose entry flag or asset extension does not match the release contract', function (string $shape): void {
    if ($shape === 'invalid flag') {
        $this->releaseManifest['resources/js/app.js']['isEntry'] = 'true';
    } else {
        $this->releaseManifest['resources/js/app.js']['file'] = 'assets/app-Ab12.css';
    }

    writeReleaseManifest($this->releasePublic, $this->releaseManifest);

    [$status, $output] = runReleaseVerification($this->releaseRoot);

    expect($status)->toBe(1)->and($output)->toContain('VITE_MANIFEST');
})->with(['invalid flag', 'wrong extension']);

it('contains unexpected artifact inspection failures with a fixed confidential diagnostic', function (): void {
    $validator = Mockery::mock(DeploymentArtifactValidator::class);
    $validator->shouldReceive('violations')->once()->andThrow(new RuntimeException('private-release-inspection-marker'));
    app()->instance(DeploymentArtifactValidator::class, $validator);

    $status = ProductionPreflightFixture::withConfiguration(fn (): int => Artisan::call('security:verify-deployment'));

    expect($status)->toBe(1)
        ->and(Artisan::output())->toContain('DEPLOYMENT_ARTIFACTS')
        ->not->toContain('private-release-inspection-marker', $this->releaseRoot);
});

it('collects configuration and artifact failures together', function (): void {
    config(['app.debug' => true]);
    File::delete($this->releaseRoot.'/cache/events.php');

    [$status, $output] = runReleaseVerification($this->releaseRoot);

    expect($status)->toBe(1)->and($output)->toContain('APP_DEBUG', 'EVENT_CACHE');
});

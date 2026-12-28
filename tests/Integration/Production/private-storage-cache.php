<?php

use App\Services\PrivateStorageMutation;
use App\Services\PrivateStorageMutationException;
use App\Services\ProductionPrivateStorageConfiguration;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

require __DIR__.'/../../../vendor/autoload.php';
$app = require __DIR__.'/../../../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

function requireStorageCacheCondition(bool $condition): void
{
    if (! $condition) {
        fwrite(STDERR, "Cached private storage verification failed.\n");
        exit(1);
    }
}

requireStorageCacheCondition($app->configurationIsCached());
requireStorageCacheCondition(config('app.env') === 'production');
requireStorageCacheCondition(config('filesystems.default') === 'local');

foreach (['local', 'student_documents'] as $disk) {
    requireStorageCacheCondition(config('filesystems.disks.'.$disk.'.serve') === false);
    requireStorageCacheCondition(config('filesystems.disks.'.$disk.'.visibility') === 'private');
    requireStorageCacheCondition(config('filesystems.disks.'.$disk.'.directory_visibility') === 'private');
    requireStorageCacheCondition(config('filesystems.disks.'.$disk.'.throw') === true);
    requireStorageCacheCondition(config('filesystems.disks.'.$disk.'.report') === false);
}

$filesystemResolved = $app->resolved('filesystem');
requireStorageCacheCondition($app->make(ProductionPrivateStorageConfiguration::class)->violations() === []);
requireStorageCacheCondition($app->resolved('filesystem') === $filesystemResolved);

$routes = $app['router']->getRoutes();

foreach (['storage.local', 'storage.local.upload', 'storage.student_documents', 'storage.student_documents.upload'] as $name) {
    requireStorageCacheCondition($routes->getByName($name) === null);
}

foreach (['students.documents.download', 'reports.exports.download'] as $name) {
    requireStorageCacheCondition($routes->getByName($name) !== null);
}

$mutation = $app->make(PrivateStorageMutation::class);

foreach (['local', 'student_documents'] as $name) {
    $directory = 'cache-verification-'.Str::uuid();
    $path = $directory.'/probe.pdf';
    $disk = Storage::disk($name);
    $cleanupFailed = false;
    $snapshot = null;

    try {
        $snapshot = $mutation->put($name, $path, 'synthetic cached storage probe', function () use (&$cleanupFailed): void {
            $cleanupFailed = true;
        });
        requireStorageCacheCondition(! $cleanupFailed);
        requireStorageCacheCondition($disk->get($path) === 'synthetic cached storage probe');
        requireStorageCacheCondition($mutation->capture($name, $path) === $snapshot);

        try {
            $mutation->put($name, $path, 'replacement', static fn () => null);
            requireStorageCacheCondition(false);
        } catch (PrivateStorageMutationException) {
            requireStorageCacheCondition($disk->get($path) === 'synthetic cached storage probe');
        }

        $mutation->remove($name, $path, $snapshot);
        requireStorageCacheCondition(! $disk->exists($path));
    } finally {
        if ($snapshot !== null) {
            $mutation->remove($name, $path, $snapshot);
        }

        @rmdir($disk->path($directory));
    }
}

echo "Cached production private storage verification passed.\n";

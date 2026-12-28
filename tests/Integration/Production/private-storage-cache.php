<?php

use App\Services\ProductionPrivateStorageConfiguration;
use Illuminate\Contracts\Console\Kernel;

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

echo "Cached production private storage verification passed.\n";

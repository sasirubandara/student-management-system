<?php

use App\Models\ReportExportRequest;
use App\Services\PrivateFileAccess;
use App\Services\Reports\ReportExportContent;
use App\Services\Reports\ReportExportPath;
use Illuminate\Support\Facades\Storage;

function browserExportProbe(): array
{
    $root = getenv('BROWSER_FIXTURE_ROOT');
    $result = [
        'isolated_storage' => config('filesystems.disks.local.root') === $root.'/storage/app/private',
        'completed' => false,
        'metadata' => false,
        'regular_file' => false,
        'adapter_exists' => false,
        'private_stream' => false,
        'signature' => false,
    ];

    try {
        $export = ReportExportRequest::query()->sole();
        $result['completed'] = $export->status === ReportExportRequest::STATUS_COMPLETED;
        $path = ReportExportPath::file($export->uuid, $export->processing_token, $export->format);
        $result['metadata'] = $export->storage_disk === 'local' && $export->storage_path === $path;
        $result['regular_file'] = is_file($root.'/storage/app/private/'.$path);
        $result['adapter_exists'] = Storage::disk('local')->exists($path);
        $stream = app(PrivateFileAccess::class)->open('local', $path);
        $result['private_stream'] = is_resource($stream);
        try {
            $result['signature'] = ReportExportContent::validateStream($stream, $export->format);
        } finally {
            PrivateFileAccess::close($stream);
        }
    } catch (Throwable) {
        // Never print exceptions, fixture paths, tokens, or student data.
    }

    return $result;
}

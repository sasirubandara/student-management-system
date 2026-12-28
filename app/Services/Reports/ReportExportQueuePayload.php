<?php

namespace App\Services\Reports;

use App\Jobs\GenerateReportExport;
use RuntimeException;

class ReportExportQueuePayload
{
    /**
     * Include only the internal request ID, never report filters or content.
     *
     * @return array<string, int>
     */
    public static function metadata(?string $connection, ?string $queue, array $payload): array
    {
        $job = $payload['data']['command'] ?? null;

        return $job instanceof GenerateReportExport
            ? ['report_export_request_id' => $job->exportRequestId]
            : [];
    }

    /**
     * Identify an outstanding report job without deserializing its payload.
     */
    public static function requestId(string $payload): ?int
    {
        $decoded = json_decode($payload, true);

        if (! is_array($decoded)) {
            throw new RuntimeException('Unreadable report queue payload.');
        }

        $hasIdentity = array_key_exists('report_export_request_id', $decoded);

        if (($decoded['data']['commandName'] ?? null) !== GenerateReportExport::class) {
            if ($hasIdentity) {
                throw new RuntimeException('Unexpected report queue identity.');
            }

            return null;
        }

        // Verify newly generated metadata against the known integer property.
        // Legacy payloads have no metadata, so use the same narrow parser.
        $command = $decoded['data']['command'] ?? null;
        $class = GenerateReportExport::class;
        $header = 'O:'.strlen($class).':"'.$class.'":';

        if (! is_string($command) || ! str_starts_with($command, $header)
            || preg_match_all('/(?<=[;{}])s:15:"exportRequestId";i:([1-9][0-9]*);/', $command, $matches) !== 1) {
            throw new RuntimeException('Unrecognized report queue identity.');
        }

        $id = filter_var($matches[1][0], FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);

        if ($id === false || ($hasIdentity && $decoded['report_export_request_id'] !== $id)) {
            throw new RuntimeException('Invalid report queue identity.');
        }

        return $id;
    }
}

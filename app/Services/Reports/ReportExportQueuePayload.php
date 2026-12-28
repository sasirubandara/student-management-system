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

        if (($decoded['data']['commandName'] ?? null) !== GenerateReportExport::class) {
            return null;
        }

        if (array_key_exists('report_export_request_id', $decoded)) {
            $id = $decoded['report_export_request_id'];

            if (is_int($id) && $id > 0) {
                return $id;
            }

            throw new RuntimeException('Invalid report queue identity.');
        }

        // Compatibility with jobs queued before the metadata was introduced.
        // Match only the known integer property of this exact job type.
        $command = $decoded['data']['command'] ?? null;

        if (is_string($command) && preg_match('/(?:^|[;{}])s:15:"exportRequestId";i:([1-9][0-9]*);/', $command, $matches) === 1) {
            $id = filter_var($matches[1], FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);

            if ($id !== false) {
                return $id;
            }
        }

        throw new RuntimeException('Unrecognized report queue identity.');
    }
}

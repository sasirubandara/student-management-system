<?php

namespace App\Services\Reports;

use Illuminate\Support\Facades\DB;

class ReportExportQueueIndex
{
    private int $lastId = 0;

    /** @var array<int, true> */
    private array $outstanding = [];

    public function refresh(): void
    {
        $jobs = DB::connection(config('queue.connections.database.connection'))
            ->table('jobs')
            ->where('queue', 'report-exports')
            ->where('id', '>', $this->lastId)
            ->select(['id', 'payload'])
            ->lazyById(100);

        foreach ($jobs as $job) {
            $id = ReportExportQueuePayload::requestId($job->payload);

            if ($id !== null) {
                $this->outstanding[$id] = true;
            }

            $this->lastId = (int) $job->id;
        }
    }

    public function contains(int $requestId): bool
    {
        return isset($this->outstanding[$requestId]);
    }
}

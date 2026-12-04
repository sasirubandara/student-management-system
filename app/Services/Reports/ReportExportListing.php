<?php

namespace App\Services\Reports;

use App\Models\ReportExportRequest;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpKernel\Exception\HttpException;

class ReportExportListing
{
    private const PAGE_SIZE = 15;

    private const BATCH_SIZE = 50;

    private const MAX_SCANNED = 300;

    public function __construct(
        private readonly ReportExportAccess $access
    ) {}

    /**
     * @return array{
     *     exports: Collection<int, ReportExportRequest>,
     *     olderCursor: ?int,
     *     newerCursor: ?int
     * }
     */
    public function forUser(
        User $user,
        ?int $before = null,
        ?int $after = null
    ): array {
        abort_unless($user->isActive(), 403);
        abort_if($before !== null && $after !== null, 422);

        $movingNewer = $after !== null;
        $cursor = $after ?? $before;

        $visible = new Collection;
        $scanned = 0;

        while (
            $scanned < self::MAX_SCANNED
            && $visible->count() < self::PAGE_SIZE
        ) {
            $query = ReportExportRequest::query()
                ->where('requested_by', $user->id);

            if ($cursor !== null) {
                $query->where(
                    'id',
                    $movingNewer ? '>' : '<',
                    $cursor
                );
            }

            $batch = $query
                ->orderBy(
                    'id',
                    $movingNewer ? 'asc' : 'desc'
                )
                ->limit(min(
                    self::BATCH_SIZE,
                    self::MAX_SCANNED - $scanned
                ))
                ->get();

            if ($batch->isEmpty()) {
                break;
            }

            foreach ($batch as $export) {
                $cursor = $export->id;
                $scanned++;

                try {
                    $this->access->authorizeExport(
                        $user,
                        $export
                    );
                } catch (
                    AuthorizationException|
                    ModelNotFoundException|
                    HttpException $exception
                ) {
                    continue;
                }

                $visible->push($export);

                if ($visible->count() >= self::PAGE_SIZE) {
                    break;
                }
            }
        }

        // Display newest records first, regardless of navigation.
        if ($movingNewer) {
            $visible = new Collection(
                $visible->reverse()->values()->all()
            );
        }

        $firstId = $visible->first()?->id;
        $lastId = $visible->last()?->id;

        $hasRows = function (
            string $operator,
            int $id
        ) use ($user): bool {
            return DB::table('report_export_requests')
                ->where('requested_by', $user->id)
                ->where('id', $operator, $id)
                ->exists();
        };

        if ($movingNewer) {
            $newerCursor = $cursor !== null
                && $hasRows('>', $cursor)
                    ? $cursor
                    : null;

            $olderCursor = $lastId !== null
                && $hasRows('<', $lastId)
                    ? $lastId
                    : null;
        } else {
            $olderCursor = $cursor !== null
                && $hasRows('<', $cursor)
                    ? $cursor
                    : null;

            $newerCursor = $firstId !== null
                && $hasRows('>', $firstId)
                    ? $firstId
                    : null;
        }

        return [
            'exports' => $visible,
            'olderCursor' => $olderCursor,
            'newerCursor' => $newerCursor,
        ];
    }
}

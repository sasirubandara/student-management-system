<?php

namespace App\Http\Controllers;

use App\Services\Operations\OperationalSignals;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class OperationalHealthController extends Controller
{
    public function __invoke(Request $request, OperationalSignals $signals): JsonResponse
    {
        abort_unless($request->user()->isAdmin(), 403);

        $snapshot = $signals->snapshot();

        if ($snapshot === null) {
            return response()->json(['status' => 'unavailable'], 503)
                ->header('Cache-Control', 'private, no-store');
        }

        $healthy = $signals->healthy($snapshot['checks']);

        return response()->json([
            'status' => $healthy ? 'healthy' : 'degraded',
            ...$snapshot,
        ], $healthy ? 200 : 503)->header('Cache-Control', 'private, no-store');
    }
}

<?php

namespace App\Http\Controllers;

use App\Services\Reports\ReportExportListing;
use Illuminate\Contracts\View\View;
use Illuminate\Http\Request;

class ReportExportCenterController extends Controller
{
    public function index(
        Request $request,
        ReportExportListing $listing
    ): View {
        $validated = $request->validate([
            'before' => [
                'nullable',
                'integer',
                'min:1',
                'prohibits:after',
            ],
            'after' => [
                'nullable',
                'integer',
                'min:1',
                'prohibits:before',
            ],
        ]);

        $page = $listing->forUser(
            $request->user(),
            isset($validated['before'])
                ? (int) $validated['before']
                : null,
            isset($validated['after'])
                ? (int) $validated['after']
                : null
        );

        return view('reports.exports.index', $page);
    }
}

<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">

    <title>Academic Report Export Center</title>

    @vite(['resources/css/app.css', 'resources/js/app.js'])
</head>
<body>
    <x-authenticated-navigation />

    <main class="reports-page" id="main-content" tabindex="-1">
        <header class="report-header">
            <div>
                <h1>Academic Report Export Center</h1>

                <p>
                    Track your background report exports
                    and download completed files.
                </p>
            </div>

            <div class="report-actions">
                <a
                    href="{{ route('reports.index') }}"
                    class="report-back-link"
                >
                    Back to Reports
                </a>
            </div>
        </header>

        @if (session('success'))
            <div class="report-panel" role="status">
                <p>{{ session('success') }}</p>
            </div>
        @endif

        <section class="report-panel">
            <h2>Your Export Requests</h2>

            <p class="export-center-refresh-note" id="export-refresh-message">
                <span data-export-refresh-status role="status" aria-live="polite">Active exports update automatically while this page is open.</span>
                <a href="{{ request()->fullUrl() }}">
                    Refresh now
                </a>
            </p>

            <div class="report-table-wrapper" role="region" aria-label="Export requests" tabindex="0">
                <table class="students-table">
                    <thead>
                        <tr>
                            <th scope="col">Report</th>
                            <th scope="col">Format</th>
                            <th scope="col">Status</th>
                            <th scope="col">Requested</th>
                            <th scope="col">Download</th>
                        </tr>
                    </thead>

                    <tbody>
                        @forelse ($exports as $export)
                            @php
                                $status = $export->status;

                                $isExpired = $status ===
                                    \App\Models\ReportExportRequest::STATUS_EXPIRED
                                    || (
                                        $status === \App\Models\ReportExportRequest::STATUS_COMPLETED
                                        && (
                                            $export->expires_at === null
                                            || $export->expires_at->isPast()
                                        )
                                    );

                                $canDownload = $status ===
                                    \App\Models\ReportExportRequest::STATUS_COMPLETED
                                    && ! $isExpired;

                                $statusLabel = match (true) {
                                    $isExpired => 'Expired',
                                    $status === \App\Models\ReportExportRequest::STATUS_PENDING
                                        => 'Waiting for processing',
                                    $status === \App\Models\ReportExportRequest::STATUS_PROCESSING
                                        => 'Generating report',
                                    $status === \App\Models\ReportExportRequest::STATUS_COMPLETED
                                        => 'Ready to download',
                                    $status === \App\Models\ReportExportRequest::STATUS_FAILED
                                        => 'Generation failed',
                                    default => 'Status unavailable',
                                };

                                $statusDescription = match (true) {
                                    $isExpired
                                        => 'This report is no longer available. Request a new export.',
                                    $status === \App\Models\ReportExportRequest::STATUS_PENDING
                                        => 'Your request is waiting for an export worker.',
                                    $status === \App\Models\ReportExportRequest::STATUS_PROCESSING
                                        => 'Your report is being generated.',
                                    $status === \App\Models\ReportExportRequest::STATUS_COMPLETED
                                        => 'Your report is available for download.',
                                    $status === \App\Models\ReportExportRequest::STATUS_FAILED
                                        => 'The report could not be generated. Please try a new request.',
                                    default
                                        => 'The current state could not be determined.',
                                };
                            @endphp

                            <tr
                                data-export-row
                                data-status-url="{{ route('reports.exports.show', $export->uuid) }}"
                                data-export-status="{{ $isExpired ? 'expired' : $export->status }}"
                                @if ($export->expires_at)
                                    data-expires-at="{{ $export->expires_at->toIso8601String() }}"
                                @endif
                                data-report-type="{{ $export->report_type }}"
                                data-report-format="{{ $export->format }}"
                                @if ($canDownload)
                                    data-download-url="{{ route('reports.exports.download', $export->uuid) }}"
                                @endif
                            >
                                <td>
                                    <strong>
                                        {{ match ($export->report_type) {
                                            'student' => 'Student Academic Report',
                                            'attendance' => 'Attendance Report',
                                            'examination' => 'Examination Report',
                                            default => 'Academic Report',
                                        } }}
                                    </strong>
                                </td>

                                <td>
                                    {{ strtoupper($export->format) }}
                                </td>

                                <td>
                                    <div class="export-center-status" role="status" aria-live="polite" aria-atomic="true" tabindex="-1">
                                        <strong data-export-status-label>{{ $statusLabel }}</strong>

                                        <span
                                            class="export-center-status__description"
                                            data-export-status-description
                                        >
                                            {{ $statusDescription }}
                                        </span>
                                    </div>
                                </td>

                                <td>
                                    @if ($export->created_at)
                                        <time datetime="{{ $export->created_at->toIso8601String() }}">
                                            {{ $export->created_at->format('Y-m-d H:i') }}
                                        </time>
                                    @else
                                        <span>Unavailable</span>
                                    @endif
                                </td>

                                <td data-export-download>
                                    @if ($canDownload)
                                        <a
                                            href="{{ route('reports.exports.download', $export->uuid) }}"
                                            class="report-view-link"
                                            aria-label="Download {{ $export->report_type }} report as {{ strtoupper($export->format) }}"
                                        >
                                            Download
                                        </a>
                                    @elseif ($status === \App\Models\ReportExportRequest::STATUS_PENDING
                                        || $status === \App\Models\ReportExportRequest::STATUS_PROCESSING)
                                        <span>Not ready</span>
                                    @else
                                        <span>Unavailable</span>
                                    @endif
                                </td>
                            </tr>
                        @empty
                            <tr>
                                <td colspan="5">
                                    <div class="export-center-empty">
                                        <h3>No export requests to display</h3>

                                        <p>
                                            Your accessible background report requests
                                            will appear here.
                                        </p>

                                        <a
                                            href="{{ route('reports.index') }}"
                                            class="report-view-link"
                                        >
                                            Browse Academic Reports
                                        </a>
                                    </div>
                                </td>
                            </tr>
                        @endforelse
                    </tbody>
                </table>
            </div>

            <nav class="report-pagination" aria-label="Export request pages">
                @if ($newerCursor !== null)
                    <a href="{{ route('reports.exports.index', ['after' => $newerCursor]) }}">
                        ← Newer exports
                    </a>
                @endif

                @if ($olderCursor !== null)
                    <a href="{{ route('reports.exports.index', ['before' => $olderCursor]) }}">
                        Older exports →
                    </a>
                @endif

                @if ($newerCursor !== null || $olderCursor !== null)
                    <a href="{{ route('reports.exports.index') }}">
                        Back to latest
                    </a>
                @endif
            </nav>
        </section>
    </main>
</body>
</html>
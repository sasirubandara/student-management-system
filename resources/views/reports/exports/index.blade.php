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

    <main class="reports-page">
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
                Active exports update automatically while this page is open.
                <a href="{{ request()->fullUrl() }}">
                    Refresh now
                </a>
            </p>

            <div class="report-table-wrapper">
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
                                    <div class="export-center-status">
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

<script>
document.addEventListener('DOMContentLoaded', () => {
    const rows = Array.from(
        document.querySelectorAll('[data-export-row]')
    );

    const message = document.getElementById(
        'export-refresh-message'
    );

    const pendingStatuses = new Set([
        'pending',
        'processing',
    ]);

    const descriptions = {
        pending: [
            'Waiting for processing',
            'Your request is waiting for an export worker.',
        ],
        processing: [
            'Generating report',
            'Your report is being generated.',
        ],
        completed: [
            'Ready to download',
            'Your report is available for download.',
        ],
        failed: [
            'Generation failed',
            'The report could not be generated. Please try a new request.',
        ],
        expired: [
            'Expired',
            'This report is no longer available. Request a new export.',
        ],
    };

    const POLL_INTERVAL_MS = 2500;
    const MAX_POLL_DURATION_MS = 10 * 60 * 1000;
    const MAX_BACKOFF_MS = 60000;

    const startedAt = Date.now();

    let nextIndex = 0;
    let stopped = false;
    let requestInFlight = false;
    let consecutiveFailures = 0;
    let nextAllowedPollAt = 0;

    function activeRows() {
        return rows.filter(row =>
            pendingStatuses.has(row.dataset.exportStatus)
        );
    }

    function stopPolling(text) {
        stopped = true;

        if (message && text) {
            message.firstChild.textContent = text + ' ';
        }
    }

    function updateRow(row, data) {
        if (!data || !descriptions[data.status]) {
            return;
        }

        row.dataset.expiresAt = data.expires_at || '';

        const expiresAt = data.expires_at
            ? Date.parse(data.expires_at)
            : NaN;

        const expiredCompleted =
            data.status === 'completed'
            && (
                !Number.isFinite(expiresAt)
                || expiresAt <= Date.now()
            );

        const status = expiredCompleted
            ? 'expired'
            : data.status;

        row.dataset.exportStatus = status;

        const label = row.querySelector(
            '[data-export-status-label]'
        );

        const description = row.querySelector(
            '[data-export-status-description]'
        );

        const downloadCell = row.querySelector(
            '[data-export-download]'
        );

        if (label) {
            label.textContent = descriptions[status][0];
        }

        if (description) {
            description.textContent = descriptions[status][1];
        }

        if (!downloadCell) {
            return;
        }

        downloadCell.replaceChildren();

        if (status === 'completed') {
            const link = document.createElement('a');

            link.href = row.dataset.statusUrl.replace(/\/$/, '') + '/download';
            link.className = 'report-view-link';

            link.textContent = 'Download';

            link.setAttribute(
                'aria-label',
                `Download ${row.dataset.reportType} report as ${row.dataset.reportFormat.toUpperCase()}`
            );

            downloadCell.appendChild(link);

            return;
        }

        const text = document.createElement('span');

        text.textContent = pendingStatuses.has(status)
            ? 'Not ready'
            : 'Unavailable';

        downloadCell.appendChild(text);
    }

    function expireCompletedRows() {
        for (const row of rows) {
            if (row.dataset.exportStatus !== 'completed') {
                continue;
            }

            const expiresAt = Date.parse(
                row.dataset.expiresAt || ''
            );

            if (
                !Number.isFinite(expiresAt)
                || expiresAt <= Date.now()
            ) {
                row.dataset.exportStatus = 'expired';

                const label = row.querySelector(
                    '[data-export-status-label]'
                );

                const description = row.querySelector(
                    '[data-export-status-description]'
                );

                const downloadCell = row.querySelector(
                    '[data-export-download]'
                );

                if (label) {
                    label.textContent = descriptions.expired[0];
                }

                if (description) {
                    description.textContent = descriptions.expired[1];
                }

                if (downloadCell) {
                    const unavailable = document.createElement('span');

                    unavailable.textContent = 'Unavailable';

                    downloadCell.replaceChildren(unavailable);
                }
            }
        }
    }

    async function pollNext() {
        if (stopped || requestInFlight) {
            return;
        }

        if (Date.now() < nextAllowedPollAt) {
            return;
        }

        if (Date.now() - startedAt >= MAX_POLL_DURATION_MS) {
            stopPolling(
                'Automatic updates have paused. Use Refresh now to check again.'
            );
            return;
        }

        if (document.hidden) {
            return;
        }

        const active = activeRows();

        if (active.length === 0) {
            stopPolling('All visible export requests have finished updating.');
            return;
        }

        const row = active[nextIndex % active.length];

        nextIndex++;
        requestInFlight = true;

        const controller = new AbortController();

        const timeout = setTimeout(
            () => controller.abort(),
            10000
        );

        try {
            const response = await fetch(
                row.dataset.statusUrl,
                {
                    method: 'GET',
                    credentials: 'same-origin',
                    headers: {
                        Accept: 'application/json',
                    },
                    cache: 'no-store',
                    signal: controller.signal,
                }
            );

            if (response.status === 401
                || response.status === 403
                || response.status === 404) {
                stopPolling(
                    'Access to an export may have changed. Refresh this page.'
                );
                return;
            }

            if (response.status === 429) {
                stopPolling(
                    'Status checks were temporarily limited. Refresh later.'
                );
                return;
            }

            if (!response.ok) {
                throw new Error('Status request failed.');
            }

            const result = await response.json();

            if (
                !result.data
                || !descriptions[result.data.status]
            ) {
                throw new Error('Invalid export status response.');
            }

            updateRow(row, result.data);

            consecutiveFailures = 0;
            nextAllowedPollAt = 0;
        } catch (error) {
            consecutiveFailures++;

            const backoff = Math.min(
                POLL_INTERVAL_MS * (2 ** Math.min(consecutiveFailures, 5)),
                MAX_BACKOFF_MS
            );

            nextAllowedPollAt = Date.now() + backoff;

            if (message) {
                message.firstChild.textContent =
                    'Unable to refresh export status. Retrying automatically. ';
            }
        } finally {
            clearTimeout(timeout);
            requestInFlight = false;
        }
    }

    expireCompletedRows();

    const hasActiveRows = activeRows().length > 0;

    if (!hasActiveRows) {
        stopped = true;
    }

    setInterval(() => {
        // Expiry tracking continues even after polling stops.
        expireCompletedRows();

        if (!stopped) {
            void pollNext();
        }
    }, POLL_INTERVAL_MS);

    if (hasActiveRows) {
        void pollNext();
    }
});
</script>
</body>
</html>
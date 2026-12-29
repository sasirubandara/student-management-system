document.addEventListener('DOMContentLoaded', () => {
    const rows = Array.from(
        document.querySelectorAll('[data-export-row]')
    );

    if (rows.length === 0) return;

    function sameOriginUrl(value) {
        if (typeof value !== 'string' || value.trim() === '') return null;
        try {
            const url = new URL(value, window.location.href);
            return url.origin === window.location.origin && !url.username && !url.password
                && ['http:', 'https:'].includes(url.protocol) ? url : null;
        } catch {
            return null;
        }
    }

    const message = document.getElementById(
        'export-refresh-message'
    );

    const refreshStatus = message?.querySelector('[data-export-refresh-status]');

    function announce(text) {
        if (refreshStatus && refreshStatus.textContent !== text) {
            refreshStatus.textContent = text;
        }
    }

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

        if (text) announce(text);
    }

    function updateRow(row, data) {
        if (!data || !Object.hasOwn(descriptions, data.status)) {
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

        // Do not repeatedly announce or rebuild an unchanged status.
        if (row.dataset.exportStatus === status) return;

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

            const url = sameOriginUrl(row.dataset.statusUrl);
            if (!url) return;
            url.pathname = url.pathname.replace(/\/$/, '') + '/download';
            url.search = '';
            url.hash = '';
            link.href = url.href;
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

                    if (downloadCell.contains(document.activeElement)) {
                        row.querySelector('.export-center-status')?.focus();
                    }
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

        const url = sameOriginUrl(row.dataset.statusUrl);
        if (!url) {
            stopPolling('Unable to refresh export status. Refresh this page.');
            return;
        }

        nextIndex++;
        requestInFlight = true;

        const controller = new AbortController();

        const timeout = setTimeout(
            () => controller.abort(),
            10000
        );

        try {
            const response = await fetch(
                url.href,
                {
                    method: 'GET',
                    credentials: 'same-origin',
                    headers: {
                        Accept: 'application/json',
                    },
                    cache: 'no-store',
                    redirect: 'error',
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
                || !Object.hasOwn(descriptions, result.data.status)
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

            announce('Unable to refresh export status. Retrying automatically.');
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

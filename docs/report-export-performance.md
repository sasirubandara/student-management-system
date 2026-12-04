# Academic Report Export Performance and Reliability

**Status:** Asynchronous export backend completed and merged under
[Issue #59](https://github.com/sasirubandara/student-management-system/issues/59).
The browser-based Export Center is implemented separately under
[Issue #60](https://github.com/sasirubandara/student-management-system/issues/60).
Linux worker and Chromium integration verification are tracked under
[Issue #62](https://github.com/sasirubandara/student-management-system/issues/62).

## Overview

The academic reporting module supports student, attendance, and examination reports in PDF and XLSX formats. The existing synchronous report downloads remain in place. This feature adds a separate asynchronous export backend for the same six combinations. A separate Export Center UI provides background export submission,
authorized request history, status updates, pagination, and secure
download links. Its implementation and usage are documented in
[Academic Report Export Center](report-export-center.md).

The asynchronous backend accepts authenticated report export requests, records them in the database, and dispatches a queue job after the request transaction commits. The job retrieves report data through existing reporting and presentation services, generates the chosen file, and stores it privately. Authorized requesters can inspect request status and download completed, unexpired exports through authenticated endpoints.

## Data and lifecycle

The migration `database/migrations/2026_11_30_164937_create_report_export_requests_table.php` creates `report_export_requests`. Fields include a unique request UUID, requester foreign key, report type, format, validated filters, status, per-attempt processing token, private file storage metadata, safe failure message, and lifecycle timestamps.

| Status | Meaning |
| --- | --- |
| `pending` | Request accepted; not yet claimed by a worker |
| `processing` | A worker claimed the request and is generating its output |
| `completed` | A private file has been recorded for authorized download |
| `failed` | Export generation or recovery failed; safe failure feedback is recorded |
| `expired` | The completed export exceeded its permitted retention period |

A database-backed worker listens on the `report-exports` queue. The job has a 60-second timeout, one attempt, and `failOnTimeout=true`; the observed database queue connection uses a 90-second `retry_after`. These values must remain internally consistent and must be reevaluated against real production-sized workloads.

Successful completion and its audit event are recorded in a database transaction. Attempt-specific storage paths and conditional status/token updates defend against duplicate or outdated jobs. These measures reduce race risks but do not guarantee instantaneous cleanup if a worker is killed unexpectedly.

## Security and output integrity

- Requests require authenticated, active accounts and validation of report category, format, student selection, and supported filters.
- The worker rechecks the requester's current eligibility and report authorization before generating a file.
- Archived student export access remains restricted to authorized administrators.
- Files are stored on the private local filesystem under an attempt-specific `report-exports/` path; they are not served through public storage URLs.
- Status and download access recheck ownership and applicable permissions; completion alone does not override later authorization changes.
- PDF/XLSX exports preserve existing report content, institution branding and date formatting, report filters, and XLSX formula-injection protections.
- Audit metadata excludes generated file contents and private storage paths.

Existing browser download routes are deliberately preserved alongside the interactive Export Center UI documented in [Academic Report Export Center](report-export-center.md).

## PDF rendering

The renderer selection for the **asynchronous** PDF path is configured in `config/report-exports.php`:

```dotenv
REPORT_EXPORT_PDF_RENDERER=dompdf
```

Supported selections are `dompdf` (default) and `chrome`. The Chromium renderer uses Spatie Laravel PDF with the Chrome PHP driver. It requires a compatible installed Chromium-based browser, configured as appropriate through `LARAVEL_PDF_CHROME_BINARY` and the published `config/laravel-pdf.php`. Do not commit machine-specific executable paths or `.env` settings.

Real student, attendance, and examination PDFs were visually inspected using Chromium on the Windows development machine and passed. Sinhala and Tamil text in the student-report diagnostic was verified. These observations do not establish identical behavior on a Linux deployment or on other installed browsers/fonts.

The synchronous export routes continue to use their existing rendering approach; configuring the asynchronous renderer does not automatically migrate those routes.

## Deployment prerequisites and worker operation

1. Use PHP **8.4.1 or later**, Composer 2, a configured database, and the required application extensions. For Chromium output, install and configure a supported browser and appropriate Unicode fonts.
2. Apply the pending database migrations using the usual reviewed deployment process, after a database backup. The new table must exist before using the asynchronous endpoints or maintenance commands:

   ```bash
   php artisan migrate --force
   ```

3. Configure a persistent queue connection (the reviewed local configuration uses the `database` connection), and operate a dedicated worker for `report-exports` under a production process supervisor. Example of the queue selection:

   ```bash
   php artisan queue:work database --queue=report-exports --tries=1 --timeout=60
   ```

4. Ensure the queue's `retry_after` exceeds the worker timeout, and keep worker memory, browser lifecycle, concurrency, and request rates within measured system limits.
5. Test worker timeouts and interrupted Chromium subprocesses on the actual Linux host or compatible staging environment. The Windows development runtime lacked PCNTL; the successful local Pest suite does not validate production job termination behavior.

A queue connection set to `sync` executes queued jobs inline and should not be interpreted as real background processing. The feature does not automatically configure a production supervisor or schedule the maintenance commands.

## Maintenance operations

These commands are **dry-run by default**:

```bash
php artisan reports:cleanup-exports
php artisan reports:redispatch-pending
```

The cleanup command identifies stale processing requests (30-minute threshold), marks eligible expired/failed records, and handles removal of private files when explicitly executed. Completed reports expire one day after generation. Pending-request redispatch is separately guarded and capped; it must not be used with a synchronous queue connection.

The mutating `--execute` flag is an explicit administrative operation and should be used only after verifying database state, worker coordination, backups, and filesystem permissions. File cleanup is eventually retried for failed and expired records; unexpected worker termination may leave temporary files until a later pass.

## Reproducible benchmarking

The benchmark test harness is located at `tests/Benchmarks/ReportExportBaselineTest.php`. Use synthetic academic records across all six combinations (student, attendance, and examination reports in PDF and XLSX formats), keeping datasets, filters, PHP settings, and renderer configuration constant for comparable measurements.

### Test environment

- **Operating system:** Windows
- **PHP version:** PHP 8.5.12
- **PHP memory limit:** `512M` (`php -d memory_limit=512M`)
- **Database backend:** SQLite testing database
- **Note on memory accounting:** Peak PHP memory reflects `memory_get_peak_usage()` for the PHP process only; separate Chromium processes consume additional OS-level memory not captured here. Percentage improvements are omitted because comparable baseline and optimized measurements under matching conditions were not recorded in the captured output.

### Benchmark results (50 synthetic records)

| Report | Format | Synthetic records | Duration (ms) | Peak PHP memory (MB) | File size (bytes) |
| --- | --- | --- | --- | --- | --- |
| Student | PDF | 50 | — | — | — |
| Student | XLSX | 50 | — | — | — |
| Attendance | PDF | 50 | — | — | — |
| Attendance | XLSX | 50 | — | — | — |
| Examination | PDF | 50 | — | — | — |
| Examination | XLSX | 50 | — | — | — |

### Benchmark results (200 synthetic records)

| Report | Format | Synthetic records | Duration (ms) | Peak PHP memory (MB) | File size (bytes) |
| --- | --- | --- | --- | --- | --- |
| Student | PDF | 200 | — | — | — |
| Student | XLSX | 200 | — | — | — |
| Attendance | PDF | 200 | — | — | — |
| Attendance | XLSX | 200 | — | — | — |
| Examination | PDF | 200 | — | — | — |
| Examination | XLSX | 200 | — | — | — |

## Verification performed locally

On **December 2, 2026**, the complete Pest suite passed **967 tests and 3,518 assertions** using:

```bash
php -d memory_limit=512M vendor/bin/pest
```

On that Windows/PHP 8.5.12 environment, Laravel Pint passed across 290 files, Composer validation and security audit passed, the frontend production Vite build passed, and `git diff --check` reported no whitespace errors. The migration was previewed against MySQL but not applied to the developer's current database at the time of review. The GitHub Actions Ubuntu/PHP 8.4 workflow and a real Linux queue-worker run remain pending verification.

The 512 MB PHP setting was needed for the local test runner and does not establish a production memory requirement. Regular synchronous exports and academic features were covered by the full regression suite. The optional Chromium visual checks were separately performed on Windows.

## Known limitations and follow-up

- Actual background operation requires worker configuration, database
  migration, and platform validation. Linux worker and Chromium
  integration verification are tracked under
  [Issue #62](https://github.com/sasirubandara/student-management-system/issues/62).
- DomPDF remains the asynchronous PDF default; Unicode-rich reports may require Chromium in the deployment environment.
- Production-sized data may exceed the current timeout or available CPU/memory. Benchmark-based capacity planning is still required.
- Linux timeout enforcement, browser cleanup under forced termination, and all interleavings of concurrency are not established by Windows/SQLite tests.
- Temporary/private files can remain after abrupt termination until cleanup runs again.

This implementation is a backend reliability foundation, not a claim that all real-world export volumes have been optimized or that it is production-certified without deployment testing.
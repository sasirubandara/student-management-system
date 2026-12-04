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

On that Windows/PHP 8.5.12 environment, Laravel Pint passed across 290 files, Composer validation and security audit passed, the frontend production Vite build passed, and `git diff --check` reported no whitespace errors. The migration was previewed against MySQL but not applied to the developer's current database at the time of review. Subsequent verification under Issue #62 added a dedicated Ubuntu 24.04/PHP 8.4 integration workflow. Real Linux queue processing, authorization failure, stale-request recovery, forced interruption, timeout-state verification, and Chromium PDF generation have been exercised through GitHub Actions. The limitations and measurement methodology are documented in the Linux integration section above.

The 512 MB PHP setting was needed for the local test runner and does not establish a production memory requirement. Regular synchronous exports and academic features were covered by the full regression suite. The optional Chromium visual checks were separately performed on Windows.

## Linux queue-worker integration verification (Issue #62)

### Test environment

A dedicated GitHub Actions workflow at `.github/workflows/report-export-linux-integration.yml` executes on Ubuntu 24.04 with PHP 8.4.

The integration harness uses:

- A temporary file-backed SQLite database.
- A real Laravel database queue named `report-exports`.
- Temporary private storage outside the repository's normal storage directory.
- Synthetic users and report requests.
- Separate PHP queue-worker processes.
- A 60-second production export-job timeout and 90-second queue `retry_after`.
- An optional Chromium renderer selected explicitly for the browser test.

The setup script rejects execution outside its designated Linux CI environment and validates the database, queue, and storage configuration before migrations.

### Verified integration scenarios

| Scenario | Verification |
| --- | --- |
| Normal PDF export | Separate worker completes the request and writes a valid private PDF |
| Authorization revocation | Inactive requester receives safe failure handling without a completed file |
| Stale processing cleanup | Dry-run preserves state; execution recovers the request and removes incomplete files |
| Worker interruption | A dedicated test worker is forcibly terminated after claiming a synthetic request |
| Reserved-job redelivery | Expired reservation cannot regenerate an already failed export |
| Native job timeout | Laravel reports a timeout and the test verifies the resulting failure state |
| Chromium PDF | Real Ubuntu worker generates and privately stores a recognizable PDF through the Chrome renderer |

The forced-interruption and short-timeout scenarios use dedicated synthetic jobs. They verify important queue and recovery mechanisms but do not reproduce every possible production export failure.

The timeout scenario previously required an external watchdog to complete worker shutdown after Laravel reported the timeout. The test therefore distinguishes timeout detection and persisted failure state from graceful worker-process termination.

### Chromium resource measurements

The script `tests/Integration/measure-report-export-worker.sh` records execution time and sampled process memory during a synthetic attendance PDF export.

The following measurements were captured on December 4, 2026, during the successful Ubuntu 24.04 GitHub Actions integration run [#47326920297](https://github.com/sasirubandara/student-management-system/actions/runs/47326920297). The workload was a synthetic attendance PDF export rendered using Chromium.

| Metric | Observed value |
| --- | --- |
| Elapsed worker execution | 6,788 ms |
| Peak sampled PHP RSS | 93,240 KiB |
| Peak sampled Chromium RSS sum | 1,642,424 KiB |
| Chromium process observations | 339 |
| Worker exit code | 0 |

The PHP and Chromium values are process-level RSS observations, not exact unique physical-memory consumption. Chromium may create multiple child processes, and summing their RSS can double-count shared pages. Periodic sampling can also miss short-lived memory peaks.

These figures represent a synthetic CI workload, not production capacity limits. Browser versions, installed fonts, dataset size, available memory, and concurrent worker counts may change results.

### Reproduction

Run the dedicated workflow through a pull request targeting `main` or the supported manual GitHub Actions trigger.

The CI workflow prepares its own isolated database and storage, validates the integration scripts, then runs the export, failure, recovery, timeout, and Chromium scenarios.

Do not run the integration harness against a development or production database. The setup script is intentionally restricted to the GitHub Actions Linux environment.

### Remaining deployment limitations

- Production-sized reports have not been benchmarked on the intended deployment host.
- Chromium child-process cleanup following every possible worker termination is not exhaustively verified.
- Graceful worker shutdown after a native timeout requires further investigation.
- Unicode font coverage and PDF visual layout require validation with the actual Linux deployment fonts and representative multilingual reports.
- Production process supervision, scheduled cleanup, monitoring, and worker concurrency remain deployment responsibilities.

The Linux integration results supplement, rather than replace, application tests and staging validation.

## Known limitations and follow-up

- Actual production operation still requires configuring a persistent queue worker under a process supervisor, applying database migrations, and validating behavior on the target Linux deployment host.
- DomPDF remains the asynchronous PDF default; Unicode-rich reports may require Chromium and validated multilingual fonts in the deployment environment.
- Production-sized workloads may exceed the current timeout or available CPU/memory. Benchmark-based capacity planning on the deployment host is still required.
- While Linux CI integration under [Issue #62](https://github.com/sasirubandara/student-management-system/issues/62) verified baseline timeout states and worker recovery, graceful worker termination after a native timeout, Chromium subprocess cleanup across all forced-termination paths, and every concurrency interleaving require further host-level validation.
- Incomplete temporary/private files can remain after abrupt worker termination until scheduled cleanup runs again.

This implementation is a backend reliability foundation, not a claim that all real-world export volumes have been optimized or that it is production-certified without deployment testing.
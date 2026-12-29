# Academic Report Export Center

**Status:** Released in v1.0.0. Implemented under [Issue #60](https://github.com/sasirubandara/student-management-system/issues/60) and merged through [PR #63](https://github.com/sasirubandara/student-management-system/pull/63).

## Overview

The Academic Report Export Center allows authorized users to request,
track, and download background academic report exports.

It builds on the asynchronous export backend introduced under Issue #59.

The existing synchronous PDF and Excel downloads remain available.

## Supported reports

| Report | Formats |
| --- | --- |
| Student academic report | PDF, XLSX |
| Attendance report | PDF, XLSX |
| Examination report | PDF, XLSX |

## Using background exports

1. Sign in with an active, authorized account.
2. Open the relevant academic report page.
3. Select the desired report filters, where applicable.
4. Choose the background PDF or Excel export action.
5. Follow the redirect to the Export Center.
6. Track the request and download it when completed.

The Export Center is available at `/reports/exports`.

## Export statuses

| Status | Meaning |
| --- | --- |
| Pending | Awaiting processing by a queue worker |
| Processing | The report is being generated |
| Completed | A downloadable report is available until expiry |
| Failed | The export could not be completed |
| Expired | The generated file is no longer available |

The interface presents safe status descriptions and does not reveal
internal exception messages or private storage paths.

## Automatic status updates

The Export Center polls the authenticated status endpoint for visible
pending and processing requests.

- One status request is processed at a time.
- Status checks normally occur at intervals of 2.5 seconds.
- Automatic polling pauses while the browser tab is hidden.
- Failed network requests use bounded exponential backoff.
- Polling stops when all visible requests reach terminal states
  or the maximum polling duration is reached.
- Completed download links are removed when their recorded expiry
  time passes.
- Users can refresh the page manually.

Polling provides status updates, not a numerical percentage of report
generation progress.

## Security

- Authentication and active-account checks are required.
- Only the request owner can view an export's status or download it.
- Existing report authorization policies remain enforced.
- Archived student reports require the relevant administrator
  permissions.
- Authorization is rechecked when accessing status or downloads.
- Export files remain in private storage.
- Downloads are rejected when files have expired or are unavailable.
- Export creation, status requests, and downloads are rate-limited.

Client-side status updates do not replace server-side authorization.

## Pagination

The Export Center uses authorization-aware, cursor-based pagination.

It returns up to 15 accessible exports per page and examines a bounded
number of stored requests in each page operation.

A page can contain fewer than 15 visible exports when inaccessible
records dominate the examined range. Navigation may be necessary to
reach older accessible records.

The interface does not expose an inaccurate total count of accessible
historical requests.

## Queue worker requirements

Background processing requires a persistent queue connection and an
active worker configured for the `report-exports` queue.

A synchronous queue connection is not equivalent to asynchronous
background processing.

See [Report Export Performance and Reliability](report-export-performance.md)
for worker configuration, PDF renderer options, maintenance operations,
storage behavior, and deployment limitations.

## Development verification

The Issue #60 feature branch was verified on December 4, 2026:

- Complete Pest suite: 985 tests passed, 3,579 assertions.
- Laravel Pint: 294 files passed.
- Composer validation: passed.
- Blade view compilation: passed.
- Vite production build: passed.
- Git whitespace validation: passed.

These checks establish local automated verification, not production
deployment certification.

Subsequent Linux worker integration was completed through [PR #64](https://github.com/sasirubandara/student-management-system/pull/64) (Issue #62); cross-browser Export Center journeys were added through [PR #98](https://github.com/sasirubandara/student-management-system/pull/98) (Issue #97). See the [browser testing and accessibility guide](browser-testing-accessibility.md) and [release readiness guide](release-readiness.md) for current verification scope. Live workload capacity and target-environment resource requirements remain unverified.
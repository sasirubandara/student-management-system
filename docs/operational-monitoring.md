# Application Monitoring, Observability and Operational Reliability

## Operational model

Monitoring is opt-in and disabled by default. The existing public `/up` endpoint remains a liveness signal; it does not disclose dependency status or prove readiness. The detailed check runs only from an authorized deployment CLI. An authenticated active administrator can view the most recent confidential snapshot at `GET /operations/health`; staff and unauthenticated callers cannot access it. The route is throttled, returns no-store responses, and never runs probes or enumerates job payloads.

## Enable and operate

Set `OPERATIONS_MONITORING_ENABLED=true` in the deployment environment and rebuild the configuration cache using the documented release procedure. Restart supervised workers so they load the new configuration. Configure an independent external scheduler or monitoring system to run the following command every minute under the authorized application identity:

```bash
php artisan operations:check --json
```

Use an external process deadline and capture exit status and stdout in protected operational monitoring. Healthy checks return exit status 0; unavailable, degraded, disabled, or failed snapshot publication returns nonzero. Independently monitor the public liveness endpoint, the worker supervisor, and absence of poll results. Do not run the poll exclusively through the application scheduler because scheduler failure would also stop polling.

The JSON output contains fixed check identifiers and states only. The cache snapshot expires after one hour and is treated as unavailable after 180 seconds by default. It is a shared-deployment sample, not a per-host dashboard. A stale or missing snapshot returns HTTP 503, as does a degraded snapshot; healthy snapshots return HTTP 200. Cache or database failure can also prevent browser authentication itself; use the external CLI monitor in that case.

## Health checks

| Check | Behavior |
| --- | --- |
| Database | Executes a minimal SELECT 1 after production configuration validation. |
| Cache | Uses a random isolated cache key with a 60-second TTL, checks round-trip equality, then removes the key. No application keys are cleared. |
| Private storage | Validates the production private storage profile without scanning public trees, checks fixed private-root directory metadata, readability and writability; does not write student files or verify every nested directory. |
| Disk capacity | Compares free space on the private storage filesystem to the configured minimum. |
| Database queues | Checks only the supported default and report-exports queues for ready-job backlog, oldest ready-job wait, and expired reservations; delayed jobs are excluded. The backlog reads at most the configured threshold of IDs and never payloads. |
| Failed jobs | Checks for presence of failed-job records without reading exception text or payloads. |
| Worker heartbeat | The database worker loop records a shared-cache timestamp for its approved queue at most every 30 seconds per process. Missing or stale markers signal degradation. |
| Scheduler heartbeat | Records successful scheduler invocation, even if no task is due. This is not proof that every scheduled task completed: continue checking existing scheduler failure logs and exit codes. |
| Backup freshness | Optional external operator-attested verification timestamp. No production backup, restore or recovery archive inspection is performed. |

Worker heartbeats are queue-level, not process-level or host-level. A long-running job or paused worker can cause a stale heartbeat, and one healthy worker can mask another failed worker. Monitor actual worker processes independently. Non-database queue drivers in development are reported as not applicable; unsupported production queue profiles are unavailable. Queue probes are bounded by returned rows, not an absolute database scan or network deadline.

After an externally managed production backup completes and is verified using the approved procedure, an authorized backup operator can record the freshness marker (only when `OPERATIONS_EXPECT_BACKUP=true`):

```bash
php artisan operations:record-verified-backup --verified
```

The marker is not independent evidence of backup verification, is stored in the shared cache, and can be lost on cache eviction or reset. Retain backup verification records in the external backup system. Never run this command to clear an alert for an unverified backup.

## Thresholds and diagnostics

All thresholds are bounded whole numbers; invalid values fall back to the safe defaults below. No request data can set these thresholds.

| Environment setting | Default |
| --- | ---: |
| OPERATIONS_SLOW_REQUEST_MS | 1000 |
| OPERATIONS_SLOW_QUERY_MS | 500 |
| OPERATIONS_QUEUE_BACKLOG_THRESHOLD | 100 |
| OPERATIONS_QUEUE_WAIT_SECONDS | 300 |
| OPERATIONS_WORKER_MAX_AGE_SECONDS | 180 |
| OPERATIONS_SCHEDULER_MAX_AGE_SECONDS | 180 |
| OPERATIONS_SNAPSHOT_MAX_AGE_SECONDS | 180 |
| OPERATIONS_MINIMUM_DISK_MB | 512 |
| OPERATIONS_EXPECT_BACKUP | false |
| OPERATIONS_BACKUP_MAX_AGE_SECONDS | 86400 |

Slow request timing covers the measured HTTP middleware path, not network transfer or streaming after response creation. Slow SQL events use the framework-reported query time. Neither records URLs, route parameters, SQL, bindings, student information, credentials, exception messages, job IDs or payloads. Slow timing logs are locally rate-limited per service lifetime (typically a request in PHP-FPM, a process for CLI workers), and durations are capped at one hour. These are coarse diagnostic signals rather than request metrics histograms or distributed traces.

The health poll emits fixed warning records for degraded or unavailable checks, deduplicated for five minutes per check through the shared cache when available. When the cache fails, the polling frequency bounds repeated alerts. The application does not deliver email or page on its own: configure the external monitoring/log processor to notify operators of nonzero exits, missing poll results and approved warnings. The existing confidential exception reporting and fallback sinks remain in effect. Monitoring failures never replace application responses, query results, worker loop outcomes or scheduler exit codes.

## Verification and limitations

Run `php -d memory_limit=512M vendor/bin/pest tests/Feature/OperationalMonitoringTest.php` for health reporting, authorization, freshness, queue checks, sanitization and failure isolation coverage. Existing production configuration, queue, scheduler, security and backup suites continue to apply.

Live database connectivity, shared cache behavior across hosts, actual worker supervision, disk mount topology, log collection, alert delivery, external backup verification and infrastructure-specific performance must be verified on the target deployment. Monitoring does not implement an external monitoring service or replace deployment preflight and disaster recovery.

# Load Testing, Capacity Planning and Stress Testing

## Scope

The load-testing harness exercises actual Laravel HTTP requests on a disposable, loopback-only PHP development server with synthetic academic data. It checks health, token-authenticated API identity, paginated student/teacher/class/subject directories, student search and filtering, authenticated dashboard rendering, and attendance and examination report rendering. It performs one synthetic web login before measurements and uses a bounded pool of read-only Sanctum tokens. It does not test login storms, write-heavy business transactions, downloads, background exports, browser rendering, or production infrastructure.

## Running the workload

Use Linux or WSL with PHP 8.4, Composer dependencies, Python 3.10+, SQLite and built frontend assets.

```bash
composer install --no-interaction
npm ci
npm run build
python3 tests/Integration/Load/test_runner.py
python3 scripts/load-test/run.py --profile smoke --size small --output load-smoke.json
python3 scripts/load-test/run.py --profile standard --size standard --output load-standard.json
python3 scripts/load-test/run.py --profile extended --size large --output load-extended.json
```

Output paths must not already exist. Never point the harness at production: it has no external URL or existing database option. The runner creates an owner-only temporary directory, sets an isolated environment, migrates a fresh SQLite database, creates synthetic accounts and data, verifies a nonce-protected server identity before sending credentials, and cleans up the process group and temporary directory. The fixture routes are not registered in the application. HTTP responses, tokens, cookies, connection strings and raw exception messages are not included in the aggregate report. Interruptions such as SIGKILL may require manual cleanup of the temporary fixture; do not publish its contents.

## Dataset sizes

| Size | Students | Classes | Teachers | Subjects | Attendance records | Examination results |
| --- | ---: | ---: | ---: | ---: | ---: | ---: |
| Small | 240 | 12 | 24 | 8 | 1,920 | 480 |
| Standard | 1,200 | 24 | 48 | 12 | 19,200 | 3,600 |
| Large | 3,600 | 36 | 72 | 12 | 86,400 | 14,400 |

The fixture uses deterministic enrollment, attendance and examination relationships. One in five students is inactive. The dates and distributions are synthetic and do not represent institutional demographics.

## Workload stages

| Profile | Warm-up | Baseline | Load | Stress | Recovery |
| --- | --- | --- | --- | --- | --- |
| Smoke | 12 / 2 | 24 / 2 | 48 / 4 | 96 / 8 | 24 / 2 |
| Standard | 24 / 2 | 96 / 4 | 192 / 8 | 384 / 16 | 96 / 4 |
| Extended | 48 / 4 | 192 / 8 | 384 / 16 | 768 / 24 | 192 / 8 |

Each cell shows request count / maximum concurrent client threads. The fixed, mixed workload uses closed-loop concurrency without a target request rate. Four extra PHP CLI workers are configured. Each request has an eight-second socket timeout; stages stop issuing new requests after 120 seconds and record skipped requests as failures. A stage passes the correctness gate only when all requests return the expected status and content contract. Recovery repeats baseline concurrency after stress. The separate warm-up is not used in the capacity estimate.

## Measurements and capacity planning

The versioned JSON report contains request counts, successes, errors, outcome categories, HTTP status counts, elapsed time, attempted and successful requests per second, nearest-rank successful-response p50/p95/p99 and maximum latency, endpoint breakdowns and fixture size. Failed requests are counted in the error rate, but excluded from successful-response latency. Per-endpoint throughput uses the full stage wall time. Latencies include real local HTTP processing, not queue wait before a client thread starts.

By default, the illustrative p95 planning budget is 1,000 ms (adjust using the p95-budget option). Only zero-error baseline/load/stress stages within this budget qualify for the report's suggested capacity envelope. It reports the highest qualifying tested concurrency, best observed qualifying throughput and 70% of that throughput as an illustrative same-environment planning envelope. If no stage qualifies, the envelope is null. Recovery additionally reports whether the original latency budget was met. The CI gate checks correctness rather than enforcing an absolute latency threshold on shared runners.

Do not multiply local throughput by production worker count or treat this envelope as a service-level commitment. Before deployment:

- Establish the target peak arrival rate, concurrent users, read/write mix, data growth, latency objective and error budget.
- Run representative tests in a separately provisioned staging environment, with production-like PHP-FPM, MySQL, cache, queue, TLS and network topology. Obtain permission and set explicit limits before testing any shared environment.
- Observe resource saturation, database locks and slow queries, CPU, memory, worker utilization, queue age and storage throughput. Use the existing operational monitoring and report-export benchmark guidance.
- Verify sustained load, overload behavior, recovery, write concurrency, and export worker isolation. Compare a repeated baseline on equivalent infrastructure before attributing changes to code.
- Choose an operating envelope with explicit headroom; scale and remeasure as data and workload evolve.

SQLite and a local PHP development server are deliberately used for isolation and repeatability, not as production performance substitutes. Short stages cannot establish long-duration stability, real capacity, autoscaling behavior or production availability. The existing MySQL integration workflows and report export benchmarks cover separate correctness and resource boundaries.

## Continuous integration

The Load Testing and Capacity Planning workflow runs harness tests and the standard synthetic HTTP workload on pull requests to main, pushes to main and manual dispatch. Its aggregate-only JSON artifact is retained for 14 days. Review the workflow log for pass/fail and the artifact for endpoint metrics and capacity classification. A failed contract or transport request fails the workflow, even during stress; the JSON retains the failure counts.

Related documentation: [Application Performance and Scalability](application-performance.md), [Report Export Performance](report-export-performance.md), [Operational Monitoring](operational-monitoring.md), and [Deployment Automation](deployment-automation.md).

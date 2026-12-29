# Application Performance and Scalability

## Scope

The read-path improvements retain existing authorization, soft-delete visibility, pagination metadata, report calculations, and REST API response fields.

| Operation | Previous query count | Regression budget |
| --- | ---: | ---: |
| Administrator dashboard directory aggregates | 14 | 6 |
| Staff dashboard directory aggregates | 12 | 4 |
| Dashboard enrollment aggregates | 2 | 1 |
| Attendance or examination report pagination totals | 2 | 1 |

These are isolated SQL aggregate counts, not total HTTP request queries or latency measurements. The dashboard consolidates directory counts with conditional aggregates and derives enrollment totals from the grouped enrollment counts. Archived counts remain administrator-only. Report totals reuse the length-aware paginator; global summaries still cover all matching records.

## Database read paths

- API directory endpoints select only the fields needed for their existing resources. Page size limits and ordering are unchanged.
- Attendance and examination calendar filters use direct lower bounds and exclusive next-day upper bounds for canonical date values, preserving inclusive end dates. Noncanonical filter values retain the original date predicate. This optimization assumes canonical stored SQL dates, as produced by the academic models.
- Individual student report queries use integer enrollment ID lists derived from the authorized student's already-loaded enrollment records, avoiding a parameter per ID without changing the set of selected enrollments.
- Six named indexes support live directory status filtering, attendance date ordering, and attendance session status counts. Existing unique constraints and indexes remain in place.

## Verification

Run the focused deterministic regression suite:

```bash
php -d memory_limit=512M vendor/bin/pest tests/Feature/ApplicationPerformanceTest.php
```

The suite checks aggregate query budgets, inclusive date boundaries, legacy date predicates, index availability, and SQLite index selection. Existing dashboard, report, API, authorization, backup and MySQL integration tests provide broader regression coverage.

## Deployment and scaling considerations

Apply the additive migration through the standard deployment process. Index creation increases disk consumption and write maintenance and may acquire locks; schedule it according to database size and operational requirements. Rollback removes only the six new indexes. Check query plans and monitor database duration, memory, error rates and queue backlog on representative data before and after deployment.

No cross-user or stale academic data cache is introduced. Offset pagination and leading-wildcard search retain their current contracts and can become expensive at high cardinality. Full exports remain subject to the separate documented export limits. Synthetic query counts and SQLite plans do not establish production throughput or MySQL optimizer behavior; production load testing and infrastructure capacity planning remain environment-specific.

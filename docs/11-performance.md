# Phase 5 · Local performance and operations

[Interactive timing report](../benchmarks/results/report.html) · [Summary and raw-file SHA-256 hashes](../benchmarks/results/summary.json) · [Reproduction guide](../benchmarks/README.md)

Measured 30 December 2026 on Windows, Intel Core i7-7820HQ (8 logical processors), local temporary storage, PHP 8.5.13 CLI, OPcache CLI off, SQLite 3.54.1, Laravel 13.49.0 for package operations. The worker and SDK workload used a separate Laravel 13.50.0 consumer with Laravel AI 1.7.0. The package code is Phase 4 commit `db74de5`. The benchmark harness is in this branch. The registry used SQLite DELETE journaling with FULL synchronization. Tenants used WAL, NORMAL, foreign keys on and a 5,000 ms busy timeout.

The numbers describe a single developer machine under variable load. There was one full run per registry size, five repetitions per lifecycle fixture and four paired writer trials. Benchmarks ran sequentially. Other activity on the machine was not controlled. No outliers were dropped. Use these observations for choosing follow-up experiments, not as service guarantees, tenant limits or comparisons between Laravel versions.

## Maintenance windows

| Sequential operation | 100 tenants | 1,000 tenants |
|---|---:|---:|
| Provision all files | 3.22 s | 24.69 s |
| First tenant migration | 5.87 s | 118.49 s |
| Add one index via batch command | 4.75 s | 105.12 s |
| Batch command with no pending migrations | 1.74 s | 106.01 s |

Provision and first migration totals sum individual facade timings. Batch times include command dispatch, enumeration and progress rendering into a buffer. The index was added before inserting application rows. Every tenant had the index when checked. The final row count was 3,000 for the larger population, one seed per file plus 2,000 timed writes.

**Use a maintenance job with progress and per-tenant outcomes.** A no-op sweep still visited every active tenant. A migration ledger that avoids redundant visits is worth testing, provided it can detect stale or replaced databases. Retain an explicit full reconciliation path. These measurements cannot attribute the near-tie between the two passes to any single internal operation.

The 1,000 first migrations had a median of 34.85 ms and p95 of 666.43 ms. The slowest 50 accounted for 49.6% of elapsed migration time. In execution order, migrations 701–800 took 37.96 seconds while 901–1,000 took 3.84 seconds. This clustering argues against a simple scaling formula. A repeat on the intended deployment filesystem with disk and scheduler telemetry should precede tuning the migrator.

## Storage

The empty file was 4 KiB per tenant, growing to 16 KiB with the migrations and notes tables and 20 KiB after adding the index. For 1,000 upgraded files that was 19.53 MiB plus 340 KiB for the registry. File lengths exclude filesystem allocation overhead, directories, journals, archives and rollback copies. The fixture had no application rows at that point.

## Eloquent and connection switching

| Operation with 1,000 registered tenants | p50 ms | p95 ms | p99 ms |
|---|---:|---:|---:|
| Empty tenant scope | 9.63 | 15.90 | 155.71 |
| Fresh scope and read | 10.17 | 28.23 | 149.26 |
| Fresh scope and insert | 17.84 | 74.45 | 250.18 |
| Read inside one open scope | 0.72 | 1.39 | 4.03 |
| Insert inside one open scope | 0.80 | 2.25 | 13.13 |

Each row contains 1,000 timings. The open scope reused one file, while fresh scopes rotated through the full registry. Scope timing includes resolution, registration checks, connection setup and cleanup. No transaction was added to group writes.

## Recovery and portability

| Operation, median of five | 500 notes, 0.99 MiB | 5,000 notes, 9.80 MiB |
|---|---:|---:|
| Plain snapshot | 68.7 ms | 233.1 ms |
| ZIP backup | 188.8 ms | 940.2 ms |
| Portable export | 274.5 ms | 1,473.9 ms |
| Verify snapshot | 56.2 ms | 224.7 ms |
| Verify ZIP | 68.4 ms | 385.6 ms |
| Verify export | 86.6 ms | 374.1 ms |
| Restore snapshot | 64.1 ms | 251.3 ms |
| Import portable export | 104.7 ms | 357.1 ms |

All ten restore/import pairs passed independent ordered note digest checks. The larger export ranged from 723 ms to 3.20 s. A plain snapshot is the lowest-latency option measured for local recovery. Portable exports add the manifest, compression and an independent verification pass. Schedule them away from response-critical work.

At 5,000 notes the portable ZIP occupied about 34.4% of the raw snapshot size. Each synthetic note was half repetitive text and half deterministic base64. Compression ratios will change with content. Budget roughly 23 MiB of additional coexisting payloads for this 9.80 MiB export, plus headroom for journals and scratch space. This is an estimate from file sizes, not measured peak disk usage. Restoration retained a full previous database. Recovery timings exclude application downtime, data seeding, external files and post-operation digest comparisons.

## Scope lifetime

For ten reads of the same record, opening a scope per read took 58.97 ms at p50 and 119.95 ms at p99. Grouping the reads took 8.30 ms and 17.88 ms respectively across 100 paired trials with alternating order. Group related queries inside one tenant callback. Keep remote calls and unrelated work outside database transactions.

## Queue and AI memory

The worker persisted 500 rows per tenant across 1,000 alternating jobs. Median processing time was 23.61 ms, p95 was 35.64 ms and p99 was 58.60 ms. One job took 2.18 s. Dispatch and time waiting in the queue were excluded. Track the oldest waiting job and slow individual executions alongside throughput.

Live PHP memory rose from 29,994,704 to 31,259,088 bytes and fell to 30,011,280 after garbage collection. The allocator retained 32 MiB versus 30 MiB initially. This short run cannot establish long-term memory stability. Measure process RSS over a full worker lifetime before choosing a recycle interval.

| SDK fake, 100 prompts each | Median | p95 | Completed messages |
|---|---:|---:|---:|
| Stateless | 5.53 ms | 7.44 ms | 0 |
| Fresh conversation each time | 12.83 ms | 15.71 ms | 200 |
| One continuing conversation | 15.38 ms | 20.09 ms | 200 |

The continuing thread rose from a median of 10.52 ms for the first 20 turns to 17.43 ms for the last 20. History length and elapsed time changed together. Test representative conversation lengths before setting retention policies. These measurements cover local SDK and application work only. They exclude provider latency, cost and model behavior.

## Concurrent writers

Four trials per configuration used 2,000 inserts per writer per trial. Each column except the last shows the median trial statistic. The last shows the slowest single successful insert across all trials.

| Writers and files | Writes/s | p99 | Worst insert |
|---|---:|---:|---:|
| One, control A | 13,013 | 0.215 ms | 6.99 ms |
| One, control B | 13,296 | 0.221 ms | 11.04 ms |
| Four sharing one file | 14,378 | 0.184 ms | 485.01 ms |
| Four on separate files | 37,515 | 0.370 ms | 19.52 ms |

All 80,000 inserts were verified with zero lock errors. All four workers overlapped for at least 194 ms on the shared file and 163 ms on separate files. The four-file configuration sustained 2.61 times the shared throughput. Its p99 was higher, yet the worst shared-file stall was almost 25 times longer. A low p99 and zero timeouts can hide individual writers waiting for access.

Prefer concurrency across tenants. For write-heavy tenants, keep transactions short and test a per-tenant queue before increasing worker counts. This control measures prepared PDO inserts. It cannot predict Laravel requests per second or the limit for a hot tenant.

## Deployment decision

The strongest measured gains came from grouping queries and distributing writes across tenant files. Prioritize profiling migration setup on the target host before optimizing SQL. Rehearse both a no-op and a real upgrade against a representative copy, time recovery under expected load and compare slow jobs and write stalls with application deadlines. Repeat on the deployment filesystem before setting capacity or maintenance windows.

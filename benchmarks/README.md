# Tenant SQLite benchmark harness

Run in the package checkout after `composer install`. The development-only launcher creates a disposable Laravel application under the operating system temporary directory. It registers a private Artisan command for this process only. The normal package provider does not expose a load generator in consuming applications.

## Quick run

~~~sh
php benchmarks/artisan tenant-database:benchmark --tenants=100 --iterations=1000 --output=core.json
php benchmarks/artisan tenant-database:benchmark --suite=scope --iterations=100 --output=scope.json
php benchmarks/artisan tenant-database:benchmark --suite=lifecycle --iterations=5 --output=lifecycle.json
php benchmarks/contention.php --workers=4 --iterations=2000
~~~

Use new output paths. Core requires the checkout's development autoloader and test fixtures. Lifecycle additionally requires ext-zip. The writer control needs proc_open and prints its JSON to stdout. Use a quiet local disk with space for the temporary databases, exports and retained rollback files. Do not point the runner at production applications. Avoid environment variables overriding Laravel cache and storage locations. Run timing workloads serially on an idle machine, with the same power settings, storage and software for comparisons.

## Full reproduction and smoke mode

First prepare a disposable Laravel 13 consumer with the [Phase 4 installation command](../docs/10-laravel-ai.md). Copy the printed application directory into the second argument below. It must have the Laravel skeleton's users and jobs migrations, the local package and the AI SDK. The runner reuses its autoloader, SDK and migration files while creating a separate application, registry, queue and tenant files. No API key is used.

~~~sh
php tests/Consumer/smoke.php 13 --ai
php benchmarks/run.php /path/to/new-smoke /path/to/disposable-consumer --smoke
php benchmarks/run.php /path/to/new-results /path/to/disposable-consumer
~~~

The full runner starts one PHP process at a time with a 512 MiB memory limit, stopping on failure. The short smoke exercises each workload without generating aggregate statistics. Only the jobs process receives BENCH_APP. To rerun jobs separately, set BENCH_APP to the disposable consumer directory and run `php benchmarks/artisan tenant-database:benchmark --suite=jobs --iterations=1000 --output=jobs.json`. Unset BENCH_APP before running core.

The checked-in [measurements](results/) and [evaluation](../docs/11-performance.md) are a local snapshot. A complete run creates 13 raw JSON files plus summary.json and report.html. The HTML contains aggregate measurements and works offline. To regenerate from raw output, use the commands below in a shell with UTF-8 redirection.

~~~sh
php benchmarks/summarize.php benchmarks/results > summary.json
php benchmarks/report.php summary.json > report.html
~~~

## Measurement definitions

- **Core.** Create opaque string keys, one SQLite file per key, central registry on disk. Time provisioning and first migrations individually. Add a new index migration and invoke the real sequential batch command, followed by a no-op batch. Check the index in every file. Seed one note in each. After up to ten warmup reads, cycle tenants in fixed order for an empty scope, a scoped lookup and a scoped insert. Compare with reads and inserts inside a single open scope on one file. The two patterns differ in locality, cache state and open/close frequency. Report logical file lengths before seeding, excluding directory and filesystem allocation overhead. Count all rows afterward.
- **Paired scope control.** Compare ten Eloquent reads of the same primary key in the same file, reopening the scope ten times or opening it once around all ten. Warm each arm once and alternate execution order every round. Both include activation and teardown.
- **Recovery.** Seed 500 and 5,000 deterministic notes of 1,800 bytes each. Measure each operation on idle databases. ZIP creation uses a pre-resolved service. Cross-check payload hashes. Mutate before restore and compare the ordered note digest after both restore and import. Additional disk figures are estimates of coexisting payloads, excluding journals and scratch space.
- **Worker.** Warm once, then push a job and time Worker::runNextJob, including reservation, tenant middleware, one insert and acknowledgement, excluding dispatch. Check A/B contents and cleanup. PHP memory samples are process heap measurements including framework state and benchmark instrumentation. They do not measure RSS. Timing buffers are preallocated.
- **SDK.** Use deterministic fakes with the same central user lookup, instructions, prompt, response and scope. Rotate stateless, new conversation and one growing thread. The comparison includes SDK orchestration, ownership checks and history loading, not only SQL. Verify conversation and completed message counts. No network or inference time is included.
- **Writer control.** Persistent PDO processes insert 256-byte payloads in autocommit mode with a prepared statement and a shared monotonic start deadline. Use a 5 s busy timeout, WAL, NORMAL synchronous mode and a 1,000-page auto-checkpoint. Process startup and verification are outside the timer. Throughput counts successful writes from first start to last finish. Failed lock attempts are recorded separately. Verify per-writer database counts. Reverse shared/independent order every other trial. One worker uses one file in both modes.
- **Summary.** Times use hrtime and milliseconds. Within a sample series, percentiles use nearest rank. Only series of at least 100 observations receive p95 and p99. For one batch pass use the elapsed total. Writer summaries take the median of four trial statistics and show their ranges. They do not pool independent runs or imply confidence intervals.

The CI smoke checks correctness on small inputs. Never fail shared CI based on local wall-clock thresholds.

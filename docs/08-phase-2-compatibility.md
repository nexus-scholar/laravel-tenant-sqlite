# Phase 2 compatibility record

Local Windows verification on 29 December 2026, based on Phase 1 commit `888803b`.

| Laravel | Testbench | PHP versions executed | Result on each runtime |
| --- | --- | --- | --- |
| 12.78.0 | 10.15.1 | 8.3.38, 8.4.29, 8.5.13 | 53 tests passed, 273 assertions |
| 13.49.0 | 11.5.1 | 8.3.38, 8.4.29, 8.5.13, 8.6.0 | 53 tests passed, 273 assertions |

Each framework had an isolated dependency tree resolved on PHP 8.3 and reused across its listed runtimes. The repository lock was also resolved on PHP 8.3 and verified on PHP 8.5. The CI workflow separately resolves dependencies for each Linux job. Local results do not establish hosted CI results or compatibility with every historical minor release.

## Reproduce

Run these commands in the checkout with PHP 8.5, Composer, PDO SQLite and ZIP. The application smoke scripts require network access and create unique apps in the system temporary directory. Each prints its working path and leaves the app available for inspection.

~~~sh
composer validate --strict
composer install
composer analyse
composer format:check
composer test
php tests/Consumer/smoke.php 12
php tests/Consumer/smoke.php 13
~~~

PHPStan runs at level 5 over source and fixtures. Pint checks the PHP files. In a disposable checkout, use the version constraints in [the workflow](../.github/workflows/tests.yml) for a fresh resolution. Keep Pest 4 to exercise PHP 8.3 and Laravel 12.

## Application checks

Both fresh applications on PHP 8.5.13 discovered the local package, installed resources, migrated the central database, cached configuration and performed CRUD in two tenant databases. The consumer verification also processed three serialized database queue jobs for A, B and A through one Laravel worker instance per framework. It checked the stored rows and connection cleanup. These checks do not simulate simultaneous requests or a process supervisor.

## Behavior changes

See [runtime configuration](03-config-and-data-model.md#runtime-configuration-and-worker-behavior). Applications overriding resolver, path builder or automatic provisioning should review their published configuration. Activation events now fire after the current context is assigned. Listeners no longer run again during restoration. The original live WAL regression and the permanent plain/ZIP recovery cases remained green.

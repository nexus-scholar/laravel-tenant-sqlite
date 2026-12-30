# Laravel Tenant SQLite

[![Latest Version on Packagist](https://img.shields.io/packagist/v/nexus-scholar/laravel-tenant-sqlite.svg?style=flat-square)](https://packagist.org/packages/nexus-scholar/laravel-tenant-sqlite)
[![Total Downloads](https://img.shields.io/packagist/dt/nexus-scholar/laravel-tenant-sqlite.svg?style=flat-square)](https://packagist.org/packages/nexus-scholar/laravel-tenant-sqlite)
[![Tests](https://github.com/nexus-scholar/laravel-tenant-sqlite/actions/workflows/tests.yml/badge.svg)](https://github.com/nexus-scholar/laravel-tenant-sqlite/actions/workflows/tests.yml)
[![PHP Version Require](https://img.shields.io/badge/php-8.3+-blue.svg)](https://php.net)

**[Website](https://tenant.mouadh.info/) · [Documentation](https://tenant.mouadh.info/docs.html) · [الدليل بالعربية](https://tenant.mouadh.info/docs.html?lang=ar) · [v1.1.0 release notes](https://github.com/nexus-scholar/laravel-tenant-sqlite/releases/tag/v1.1.0) · [Laravel Go](https://tenant.mouadh.info/go.html) · [mouadh.info](https://mouadh.info/)**

Give each user or workspace its own SQLite file in Laravel 12 or 13. Keep accounts and the tenant registry in your central database. After your app authorizes access, Eloquent models using `UsesTenantConnection` read and write the selected tenant’s file.

[Try the interactive demo](https://tenant.mouadh.info/#demo) to see how switching workspaces changes the results of the same Eloquent query.

## What’s new in v1.1.0

- **Live backups** use SQLite `VACUUM INTO` to include committed changes still in the write-ahead log.
- **Workspace recovery** lets you verify an export, restore an offline tenant or import an independent copy.
- **Tenant switching** restores the previous connection after nested callbacks and clears tenant state between queue jobs.
- **Optional Laravel AI examples** show how to keep conversation history in the workspace database.

Upgrading from v1.0.0? [Follow the upgrade guide](https://tenant.mouadh.info/docs.html#upgrade) and [review the recovery steps](https://tenant.mouadh.info/docs.html#recovery) before replacing a database.

## Documentation

Start with the [illustrated developer guide](https://tenant.mouadh.info/docs.html). It walks through creating tenant tables, binding Eloquent models and switching between workspaces. For implementation details, see the [architecture and API reference](docs/README.md).

## Quick Start

Requires PHP 8.3+, Laravel 12 or 13 and PDO SQLite. Snapshots require SQLite 3.27+. Install `ext-zip` for compressed backups and portable workspace exports.

### Installation

```bash
composer require nexus-scholar/laravel-tenant-sqlite
php artisan tenant-database:install
php artisan migrate
```

### Basic Usage

1. Create a tenant migration in `database/migrations/tenant/0001_create_projects_table.php`.
2. Use the `UsesTenantConnection` trait on your models:

```php
use Illuminate\Database\Eloquent\Model;
use NexusScholar\LaravelTenantSqlite\Concerns\UsesTenantConnection;

class Project extends Model
{
    use UsesTenantConnection;
}
```

3. Provision a tenant and run their migrations:

```php
use NexusScholar\LaravelTenantSqlite\Facades\TenantDatabase;

$user = \App\Models\User::findOrFail(1);
TenantDatabase::provision($user);
TenantDatabase::migrate($user);
```

4. Use the middleware to automatically route requests to the correct database:

```php
// routes/web.php
use Illuminate\Support\Facades\Route;
use NexusScholar\LaravelTenantSqlite\Http\Middleware\ActivateTenantDatabase;

Route::middleware(['auth', ActivateTenantDatabase::class])->group(function () {
    Route::get('/projects', function () {
        // This automatically queries the authenticated user's SQLite file!
        return App\Models\Project::all();
    });
});
```

## Operating safely

- Backups require SQLite 3.27+ and sufficient temporary disk space. Add the PHP ZIP extension for `--compress`. Use `php artisan tenant-database:backup 1` for owner ID 1. Copying a live database file can omit committed WAL changes.
- Ordinary migrations can run across active tenants. A destructive `--fresh` reset requires both explicit `--tenant` selections and `--force`. A missing registered database requires recovery.
- Stop requests and workers for the tenant and close all SQLite connections before archiving or purging. Never remove SQLite sidecars manually to bypass a refusal.

See [operations and manual recovery](docs/04-console-and-operations.md#backup-strategy).

## Workspace recovery

Use `tenant-database:verify` to check a snapshot, `tenant-database:export` to create a portable ZIP, and `tenant-database:stats` to identify missing files. Restore requires an offline registered destination and explicit confirmation. Import creates a new workspace.

Read [workspace recovery and transfer](docs/09-workspace-recovery.md) before replacing a database.

## Optional Laravel AI integration

The [research assistant example](examples/ai/ResearchAssistant.php) stores conversation history in each workspace database. The SDK is installed only in the consuming application. See the [setup and portability guide](docs/10-laravel-ai.md) or run `php tests/Consumer/smoke.php 13 --ai` with SDK fakes.

[Performance benchmarks and operational guidance](docs/11-performance.md)

## Testing

See [tested PHP and Laravel combinations](docs/08-phase-2-compatibility.md) and [worker and configuration behavior](docs/03-config-and-data-model.md#runtime-configuration-and-worker-behavior).


```bash
composer install
composer analyse
composer format:check
composer test
```

## License

The MIT License (MIT). Please see [License File](LICENSE.md) for more information.

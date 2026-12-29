# Workspace recovery and transfer

Choose **restore** to recover a registered tenant and **import** to give a new tenant an independent copy. Before either operation, put the destination offline, stop its queue workers and close SQLite connections. Only use files from trusted sources. A checksum detects changes to the payload relative to its manifest. It cannot prove authorship or tenant ownership.

## Operator workflow

The examples use a tenant key named `alpha`. Replace it with the exact registered key. Prefer keys over numeric owner IDs. The commands reject ambiguous numeric IDs.

~~~sh
php artisan tenant-database:stats
php artisan tenant-database:export alpha
php artisan tenant-database:verify "/path/to/export.zip"
~~~

Export prints the artifact path. It takes a live snapshot with SQLite 3.27+ and writes a ZIP in the configured per-tenant backup directory. ZIP operations require ext-zip. Allow disk space for a snapshot, the ZIP, and an independent verification copy. The export contains only the SQLite database and a manifest. Central accounts, ownership, attachments and external indexes are outside the archive.

Verification stages a copy, checks SQLite integrity and reports the number of application tables, SQLite byte size and SHA-256. The ZIP reader streams one database entry into a new file and checks its byte count and CRC. A portable export contains exactly `database.sqlite` and `manifest.json`. The manifest fields are `format` (tenant-sqlite/v1), `tenant_key`, `bytes` and `sha256`. The digest covers the uncompressed SQLite bytes. Verify application schema compatibility and expected records separately.

### Recover an existing tenant

~~~sh
php artisan tenant-database:restore alpha "/path/to/export.zip" --force
~~~

The command requires explicit confirmation even if the registered file is missing. A portable export must name the target tenant. A plain SQLite backup or legacy single-entry ZIP has no embedded owner identity. Restore it from the tenant's own configured backup directory after independently checking provenance. Moving a different tenant's raw backup into that directory defeats the location check.

For an archived registration, omit the path to use the recorded archive. The original archive remains available. Purged registrations cannot be reactivated through restore.

~~~sh
php artisan tenant-database:restore alpha --force
~~~

Before reopening traffic, inspect the restored records and review the migration history. Recovery clears the registry's cached schema version and migration timestamp. Apply any required migrations deliberately. Recovery does not run migrations or seeders automatically.

### Copy into a new workspace

~~~sh
php artisan tenant-database:import new-workspace "/path/to/export.zip"
~~~

Import accepts only the versioned export and rejects an existing registration or file. The destination resolver determines the new key and owner. Use the application API with the destination model when ownership is model-based. Import preserves all values inside the tenant database, including any application-level references to the old workspace. Reconcile those references in your application.

### Rollback and interruptions

The recovery lock serializes recoveries on the same destination path. It does not coordinate with normal writers, provisioning or other maintenance commands. The empty lock file may remain after the OS lock is released. SQLite WAL, shared-memory and rollback-journal sidecars cause refusal. Let SQLite complete recovery instead of deleting sidecars.

A staged copy is verified before replacement. If a live file exists, recovery saves it alongside the destination using a unique `.previous` suffix. The success output includes its path. To undo the latest replacement, use that exact file as the source for another confirmed restore. The old archive and rollback copies are retained independently of the active file. Include them in retention and deletion procedures.

If installation or registration fails, the service attempts to put the previous file back. A process crash or failed rollback can leave the filesystem and registry out of sync. Keep traffic stopped, preserve all files, compare the registered path, the last recovery metadata and the actual files, then verify candidate snapshots before resuming. The central transaction cannot make filesystem operations atomic. A listener failure after publication can also report an error after a successful change. Inspect the state before retrying.

`tenant-database:stats` reports registrations by state, the aggregate main-file size of active and archived databases, and missing files. Missing files cause a nonzero exit code. The total excludes sidecars, backups and rollback copies.

## PHP API

~~~php
use NexusScholar\LaravelTenantSqlite\Facades\TenantDatabase;

$backup = TenantDatabase::snapshot($workspace);
$check = TenantDatabase::verifyBackup($backup->path);
$export = TenantDatabase::export($workspace);
$portable = TenantDatabase::verify($export->path);
$imported = TenantDatabase::import($newWorkspace, $export->path);

// During an offline maintenance window, outside any active tenant scope.
$restored = TenantDatabase::restore($workspace, $backup->path, force: true);
~~~

`snapshot` delegates to the existing backup method. `verifyBackup` delegates to `verify`. The separate `ManagesTenantRecovery` contract exposes these additions without changing the original manager interface. The default manager implements both contracts. Custom manager replacements that support recovery must implement both or bind a separate recovery implementation.

Verification and export return `VerificationResult`. Restore and import return `RecoveryResult` with the destination context, verified source and nullable previous path. Successful export, restore and import dispatch `TenantDatabaseExported`, `TenantDatabaseRestored` and `TenantDatabaseImported` respectively. Each carries its result.

## Phase 3 validation

On Windows the full suite passed 64 tests and 350 assertions per combination on Laravel 12.78.0 with PHP 8.3, 8.4 and 8.5, and Laravel 13.49.0 with PHP 8.3 through 8.6. The 11 recovery cases include failed staging moves, rejected registration updates, lock contention, sidecars, altered manifests, missing files, archives and rollback. Both existing Laravel consumer applications passed the data transfer round trip on PHP 8.5. These checks do not simulate power loss, distributed writers or hosted Linux CI.

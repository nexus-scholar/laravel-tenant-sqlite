# Console Commands and Operations

Laravel packages can register Artisan commands through the package service provider, so operational tooling should ship with the package rather than being left to the host application.

## Commands

### Install

```bash
php artisan tenant-database:install
```

Responsibilities:

- publish config
- publish metadata migration
- create `database/migrations/tenant` if missing
- optionally publish a tenant migration stub
- print next steps

### Create

```bash
php artisan tenant-database:create {tenant}
```

Responsibilities:

- resolve tenant
- create metadata if missing
- provision SQLite file
- bootstrap schema
- print resulting path and status

### Migrate

```bash
php artisan tenant-database:migrate {--tenant=*} {--fresh} {--force} {--seed}
```

Responsibilities:

- resolve one or many tenants
- activate each tenant in sequence
- run tenant migrations on the configured tenant connection
- report success and failures

Ordinary migration without selectors processes all active tenants. A fresh reset deletes data. It requires both `--force` and one or more explicit `--tenant` values. Prefer tenant keys. Numeric owner IDs must be unambiguous. Duplicate selections are collapsed. Target validation happens before the first reset, but execution across files is not atomic. Check the final summary.

Provisioning and migration refuse to recreate missing registered files. Investigate storage and registration before recovery.

### Inspect

```bash
php artisan tenant-database:inspect {tenant}
```

Responsibilities:

- print tenant key
- print status
- print file path
- print size
- print writability
- print tables
- print schema version

### Backup

```bash
php artisan tenant-database:backup {tenant} {--name=} {--compress}
```

Responsibilities:

- create backup artifact
- store path or disk key
- optionally compress
- return location and checksum if implemented

### Archive

```bash
php artisan tenant-database:archive {tenant}
```

Responsibilities:

- move DB file to archive location or mark as archived
- update metadata state
- prevent accidental reactivation unless explicitly restored

### Purge

```bash
php artisan tenant-database:purge {tenant} {--force}
```

Responsibilities:

- require explicit confirmation
- delete DB file and optional archive
- mark metadata as purged or delete record depending on config

### Doctor

```bash
php artisan tenant-database:doctor
```

Responsibilities:

- verify SQLite driver availability
- verify base path exists and is writable
- verify migration paths exist
- verify published config is valid
- verify package tables exist
- optionally verify current bootstrap strategy assets exist

## Command Output Conventions

- Use clear status lines.
- Support JSON output later if desired.
- Return non-zero exit codes on failure.
- Summarize partial failures in batch operations.

## Backup Strategy

The backup service uses SQLite 3.27+ `VACUUM INTO` on a separate connection and checks the resulting file with `PRAGMA integrity_check` before publishing. The snapshot contains committed data. SQLite can renumber implicit rowids during vacuum, so use explicit primary keys for stable identities. ZIP requires ext-zip and space for both the snapshot and archive. A successful file publication followed by a metadata failure requires manual reconciliation.

Default output is `storage/app/tenant-backups/{tenant_key}/{timestamp}-{random}-{label}.sqlite` or a ZIP containing the original database filename.

### Recovery commands

Use the [workspace recovery guide](09-workspace-recovery.md) for verification, export, import, rollback and restoring an archived or active tenant.

### Manual recovery

1. Verify the tenant key and registered path. Extract ZIP backups to a clean staging folder. Check database integrity, schema version and expected records there.
2. Stop all clients, including queue workers. Preserve the original database and any journal, WAL and shared-memory files together for recovery. Never mix old sidecars with a restored file.
3. For an active registration, install the verified snapshot at the registered path with the appropriate ownership and permissions. Recheck the database before resuming traffic. Archived and purged registrations require separate explicit reconciliation.
4. Archive and purge require exclusive operational access. They refuse existing SQLite sidecars. Close all clients and let SQLite handle recovery before retrying. The file operation and central metadata update cannot form one transaction.

## Operational Concerns

### Migration fan-out

If many tenants exist, full fan-out migrations may be slow. Start with sequential execution and add chunking or queued orchestration later.

### Locked or archived tenants

Commands that write should fail fast for locked or archived tenant states unless an override is explicitly supported.

### Error logging

Every failed create, migrate, backup, archive, or purge action should:

- log the tenant key
- log the action name
- log the exception class and message
- update metadata status if relevant

## Suggested About Output

Contribute to Laravel's `about` command with:

- package version
- connection name
- base path
- resolver class
- bootstrap strategy
- number of tenant metadata records

Laravel packages can integrate with framework conventions like service providers and boot-time registration, so this kind of visibility fits the ecosystem well.

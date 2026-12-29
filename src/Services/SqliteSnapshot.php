<?php

declare(strict_types=1);

namespace NexusScholar\LaravelTenantSqlite\Services;

use NexusScholar\LaravelTenantSqlite\Exceptions\TenantBackupFailed;
use PDO;
use Pdo\Sqlite;

final class SqliteSnapshot
{
    public static function create(string $source, string $target): void
    {
        // Keep the caller's transaction untouched and never create a missing source.
        $flags = PHP_VERSION_ID >= 80400
            ? [Sqlite::ATTR_OPEN_FLAGS => Sqlite::OPEN_READWRITE]
            : [PDO::SQLITE_ATTR_OPEN_FLAGS => PDO::SQLITE_OPEN_READWRITE];
        $db = new PDO('sqlite:'.$source, options: $flags);
        $db->prepare('VACUUM INTO ?')->execute([$target]);
        $copy = new PDO('sqlite:'.$target, options: $flags);
        if ($copy->query('PRAGMA integrity_check')->fetchAll(PDO::FETCH_COLUMN) !== ['ok']) {
            throw new TenantBackupFailed('SQLite snapshot failed integrity verification.');
        }
    }
}

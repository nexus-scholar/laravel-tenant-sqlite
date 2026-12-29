<?php

declare(strict_types=1);

namespace NexusScholar\LaravelTenantSqlite\Services;

use Illuminate\Filesystem\Filesystem;
use NexusScholar\LaravelTenantSqlite\Exceptions\TenantRecoveryFailed;
use NexusScholar\LaravelTenantSqlite\Support\TenantContext;
use NexusScholar\LaravelTenantSqlite\Support\VerificationResult;
use PDO;
use ZipArchive;

final class TenantArtifacts
{
    private const FORMAT = 'tenant-sqlite/v1';

    public function __construct(private Filesystem $files) {}

    public function export(TenantContext $tenant): VerificationResult
    {
        $dir = config('tenant-database.backup.directory').DIRECTORY_SEPARATOR.$tenant->tenantKey;
        $this->files->ensureDirectoryExists($dir);
        $path = $dir.DIRECTORY_SEPARATOR.now()->format('Ymd_His').'-'.bin2hex(random_bytes(8)).'-export.zip';
        $db = $path.'.sqlite.part';
        $part = $path.'.part';
        try {
            SqliteSnapshot::create($tenant->databasePath, $db);
            $zip = $this->open($part, true);
            try {
                $manifest = json_encode(['format' => self::FORMAT, 'tenant_key' => $tenant->tenantKey, 'sha256' => hash_file('sha256', $db), 'bytes' => filesize($db)], JSON_THROW_ON_ERROR);
                if (! $zip->addFromString('manifest.json', $manifest) || ! $zip->addFile($db, 'database.sqlite')) {
                    throw new TenantRecoveryFailed('Failed to write export.');
                }
            } finally {
                if (! $zip->close()) {
                    throw new TenantRecoveryFailed('Failed to finalize export.');
                }
            }
            $check = $this->verify($part);
            if (! $this->files->move($part, $path)) {
                throw new TenantRecoveryFailed('Failed to publish export.');
            }

            return new VerificationResult($path, $check->format, $check->tenantKey, $check->sha256, $check->bytes, $check->tables);
        } finally {
            $this->cleanup($db);
            $this->cleanup($part);
        }
    }

    public function verify(string $path): VerificationResult
    {
        $stage = sys_get_temp_dir().DIRECTORY_SEPARATOR.'tenant-verify-'.bin2hex(random_bytes(16));
        try {
            return $this->stage($path, $stage);
        } finally {
            $this->cleanup($stage);
        }
    }

    public function requireOffline(string $path): void
    {
        clearstatcache();
        foreach (['-wal', '-shm', '-journal'] as $suffix) {
            if (file_exists($path.$suffix)) {
                throw new TenantRecoveryFailed('SQLite sidecars found. Close clients and resolve pending journals before recovery.');
            }
        }
    }

    public function stage(string $path, string $stage): VerificationResult
    {
        if (! is_file($path) || ! is_readable($path)) {
            throw new TenantRecoveryFailed('Snapshot is missing or unreadable.');
        }
        $this->requireOffline($path);
        $manifest = null;
        if (file_get_contents($path, false, null, 0, 16) === "SQLite format 3\0") {
            if (! $this->files->copy($path, $stage)) {
                throw new TenantRecoveryFailed('Failed to stage database.');
            }
            $format = 'sqlite';
        } else {
            $manifest = $this->unpack($path, $stage);
            $format = $manifest === null ? 'zip' : self::FORMAT;
        }
        $bytes = filesize($stage);
        $digest = hash_file('sha256', $stage);
        if (! $bytes || ! $digest || file_get_contents($stage, false, null, 0, 16) !== "SQLite format 3\0") {
            throw new TenantRecoveryFailed('Invalid SQLite snapshot.');
        }
        if ($manifest !== null && (($manifest['sha256'] ?? null) !== $digest || ($manifest['bytes'] ?? null) !== $bytes)) {
            throw new TenantRecoveryFailed('Export checksum or size mismatch.');
        }
        $pdo = new PDO('sqlite:'.$stage);
        if ($pdo->query('PRAGMA integrity_check')->fetchAll(PDO::FETCH_COLUMN) !== ['ok']) {
            throw new TenantRecoveryFailed('Database integrity check failed.');
        }
        $tables = (int) $pdo->query("SELECT count(*) FROM sqlite_master WHERE type='table' AND name NOT LIKE 'sqlite_%'")->fetchColumn();

        return new VerificationResult($path, $format, $manifest['tenant_key'] ?? null, $digest, $bytes, $tables);
    }

    private function open(string $path, bool $create): ZipArchive
    {
        if (! class_exists(ZipArchive::class)) {
            throw new TenantRecoveryFailed('ZIP recovery requires ext-zip.');
        }
        $zip = new ZipArchive;
        if ($zip->open($path, $create ? ZipArchive::CREATE | ZipArchive::EXCL : ZipArchive::RDONLY) !== true) {
            throw new TenantRecoveryFailed('Invalid or inaccessible ZIP archive.');
        }

        return $zip;
    }

    private function unpack(string $path, string $stage): ?array
    {
        $zip = $this->open($path, false);
        try {
            $manifest = null;
            $entry = 0;
            if ($zip->numFiles === 2) {
                $raw = $zip->getFromName('manifest.json', 65536);
                $manifest = json_decode($raw ?: '', true);
                if (! is_array($manifest) || ($manifest['format'] ?? null) !== self::FORMAT || ! is_string($manifest['tenant_key'] ?? null) || $manifest['tenant_key'] === '') {
                    throw new TenantRecoveryFailed('Invalid or unsupported export manifest.');
                }
                $entry = $zip->locateName('database.sqlite');
            }
            if ($entry === false || ! in_array($zip->numFiles, [1, 2], true)) {
                throw new TenantRecoveryFailed('Unexpected archive contents.');
            }
            $input = $zip->getStreamIndex($entry);
            if (! $input) {
                throw new TenantRecoveryFailed('Cannot read archived database.');
            }
            try {
                $out = fopen($stage, 'xb');
                if (! $out) {
                    throw new TenantRecoveryFailed('Cannot open staging file.');
                }
                try {
                    $size = stream_copy_to_stream($input, $out);
                    if (! $size || $size !== $zip->statIndex($entry)['size'] || ! fflush($out)) {
                        throw new TenantRecoveryFailed('Incomplete database extraction.');
                    }
                } finally {
                    fclose($out);
                }
            } finally {
                fclose($input);
            }

            $crc = $zip->statIndex($entry)['crc'];
            if (hash_file('crc32b', $stage) !== sprintf('%08x', $crc)) {
                throw new TenantRecoveryFailed('Database ZIP checksum mismatch.');
            }

            return $manifest;
        } finally {
            $zip->close();
        }
    }

    public function cleanup(string $stage): void
    {
        foreach (['', '-wal', '-shm', '-journal'] as $suffix) {
            if (is_file($stage.$suffix) && ! $this->files->delete($stage.$suffix)) {
                throw new TenantRecoveryFailed("Failed to remove staging file {$stage}{$suffix}.");
            }
        }
    }
}

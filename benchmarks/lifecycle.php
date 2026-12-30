<?php

declare(strict_types=1);

use Illuminate\Support\Facades\DB;
use NexusScholar\LaravelTenantSqlite\Contracts\BacksUpTenantDatabase;
use NexusScholar\LaravelTenantSqlite\Facades\TenantDatabase as Tenants;

// The caller supplies a disposable consumer and removes its registry, files and backups.
return static function (int $iterations): array {
    if ($iterations < 1 || Tenants::current() !== null || ! class_exists(ZipArchive::class)) {
        throw new RuntimeException('Lifecycle runs require positive repetitions, ext-zip and no active tenant.');
    }

    $measure = static function (array &$samples, string $name, callable $operation): mixed {
        $start = hrtime(true);
        $value = $operation();
        $samples[$name][] = (hrtime(true) - $start) / 1e6;

        return $value;
    };

    $verifyRows = static function (string $key, string $expected, int $rows): void {
        Tenants::run($key, static function () use ($expected, $rows) {
            $hash = hash_init('sha256');
            $count = 0;
            foreach (DB::connection('tenant')->table('notes')->orderBy('id')->cursor() as $note) {
                hash_update($hash, $note->name."\n");
                $count++;
            }
            if ($rows !== $count || $expected !== hash_final($hash)) {
                throw new RuntimeException('Recovered notes differ from the seeded data.');
            }
        });
    };

    $results = [];
    foreach ([1, 10] as $targetMiB) {
        $key = 'bench-life-'.bin2hex(random_bytes(10));
        $tenant = Tenants::provision($key)->tenant;
        Tenants::migrate($key);

        // Two 1,800-byte notes fit on a typical 4 KiB leaf page. Report actual file sizes.
        $rows = $targetMiB * 500;
        $expected = Tenants::run($key, static function () use ($rows) {
            $db = DB::connection('tenant');

            return $db->transaction(static function () use ($rows, $db) {
                $insert = $db->getPdo()->prepare('INSERT INTO notes (name) VALUES (?)');
                $hash = hash_init('sha256');
                for ($i = 1; $i <= $rows; $i++) {
                    $prose = str_repeat("Field study {$i}: observations collected before treatment and at follow-up. ", 14);
                    $binary = '';
                    for ($j = 0; $j < 12; $j++) {
                        $binary .= hash('sha512', "fixture:v1:{$i}:{$j}", true);
                    }
                    $note = substr($prose, 0, 900).substr(base64_encode($binary), 0, 900);
                    $insert->execute([$note]);
                    hash_update($hash, $note."\n");
                }

                return hash_final($hash);
            });
        });

        $verifyRows($key, $expected, $rows);
        $samples = [];
        $sizes = [];
        $backups = app(BacksUpTenantDatabase::class);
        for ($i = 0; $i < $iterations; $i++) {
            $copy = $key.'-copy-'.$i;
            clearstatcache();
            $sourceBytes = filesize($tenant->databasePath);
            $snapshot = $measure($samples, 'snapshot', fn () => Tenants::snapshot($key));
            $zip = $measure($samples, 'zip_backup', fn () => $backups->backup($tenant, null, true));
            $export = $measure($samples, 'export', fn () => Tenants::export($key));
            $plainCheck = $measure($samples, 'verify_snapshot', fn () => Tenants::verify($snapshot->path));
            $zipCheck = $measure($samples, 'verify_zip', fn () => Tenants::verify($zip->path));
            $exportCheck = $measure($samples, 'verify_export', fn () => Tenants::verify($export->path));
            if ($plainCheck->sha256 !== $zipCheck->sha256 || $export->sha256 !== $exportCheck->sha256
                || $exportCheck->sha256 !== $plainCheck->sha256 || $exportCheck->tenantKey !== $key) {
                throw new RuntimeException('Artifact payload checksums or owner differ.');
            }

            // Prove restoration replaced a changed database, rather than rereading the seed.
            Tenants::run($key, fn () => DB::connection('tenant')->table('notes')->where('id', 1)->update(['name' => 'changed']));
            $restored = $measure($samples, 'restore_snapshot', fn () => Tenants::restore($key, $snapshot->path, true));
            $verifyRows($key, $expected, $rows);
            $imported = $measure($samples, 'import_export', fn () => Tenants::import($copy, $export->path));
            $verifyRows($copy, $expected, $rows);
            if (! $restored->previousPath || ! is_file($restored->previousPath)
                || $imported->tenant->databasePath === $tenant->databasePath || Tenants::current() !== null) {
                throw new RuntimeException('Rollback copy, import isolation or context check failed.');
            }

            $raw = filesize($snapshot->path);
            $compressed = filesize($zip->path);
            $portable = filesize($export->path);
            $sizes[] = [
                'source_bytes' => $sourceBytes,
                'snapshot_bytes' => $raw,
                'zip_bytes' => $compressed,
                'export_bytes' => $portable,
                'zip_to_snapshot_ratio' => $compressed / $raw,
                'export_to_snapshot_ratio' => $portable / $raw,
                'rollback_bytes' => filesize($restored->previousPath),
                'estimated_peak_additional_payload_bytes' => [
                    'snapshot' => $raw,
                    'zip_backup' => $raw + $compressed,
                    'export' => 2 * $raw + $portable,
                    'restore_or_import' => $raw,
                ],
            ];
        }

        $results[] = [
            'target_mib' => $targetMiB,
            'notes' => $rows,
            'notes_sha256' => $expected,
            'verified_round_trips' => $iterations,
            'samples_ms' => $samples,
            'sizes' => $sizes,
        ];
    }

    return [
        'repetitions' => $iterations,
        'fixture' => 'Each note has 900 bytes of repeated prose and 900 bytes of deterministic base64 text. Databases are idle at snapshot time.',
        'timing' => 'Sequential wall times include package verification. ZIP uses the backup service with a resolved tenant. Seeding, mutation and row digest checks are outside timings.',
        'disk_estimate' => 'Sum of coexisting additional payloads, not measured peak usage. Excludes existing files, filesystem allocation, journals and library scratch space. Export stages a second snapshot during verification.',
        'datasets' => $results,
    ];
};

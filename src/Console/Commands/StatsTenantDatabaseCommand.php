<?php

declare(strict_types=1);

namespace NexusScholar\LaravelTenantSqlite\Console\Commands;

use Illuminate\Console\Command;
use NexusScholar\LaravelTenantSqlite\Models\TenantDatabaseRecord;

final class StatsTenantDatabaseCommand extends Command
{
    protected $signature = 'tenant-database:stats';

    protected $description = 'Summarize registry states, main database bytes and missing files';

    public function handle(): int
    {
        $counts = [];
        $missing = $bytes = 0;
        foreach (TenantDatabaseRecord::query()->lazyById() as $record) {
            $status = $record->status;
            $counts[$status] = ($counts[$status] ?? 0) + 1;
            if (! in_array($status, ['active', 'archived'], true)) {
                continue;
            }
            $path = $status === 'active' ? $record->database_path : ($record->meta['archived_path'] ?? '');
            if (! is_file($path)) {
                $missing++;
            } else {
                $bytes += filesize($path);
            }
        }
        ksort($counts);
        $this->line('Registered: '.array_sum($counts));
        foreach ($counts as $status => $count) {
            $this->line($status.': '.$count);
        }
        $this->line('Main file bytes: '.$bytes);
        $this->line('Missing files: '.$missing);

        return $missing ? self::FAILURE : self::SUCCESS;
    }
}

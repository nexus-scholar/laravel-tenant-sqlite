<?php

declare(strict_types=1);

namespace NexusScholar\LaravelTenantSqlite\Console\Commands;

use Illuminate\Console\Command;
use NexusScholar\LaravelTenantSqlite\Contracts\TenantDatabaseManager;
use NexusScholar\LaravelTenantSqlite\Models\TenantDatabaseRecord;
use Throwable;

class MigrateTenantDatabasesCommand extends Command
{
    protected $signature = 'tenant-database:migrate
        {--tenant=* : Tenant key or numeric owner ID, repeat for multiple tenants}
        {--fresh : Wipe selected databases and re-run migrations (requires --tenant and --force)}
        {--force : Confirm deletion of all data in the selected databases with --fresh}
        {--seed : Seed the database after migrating}';

    protected $description = 'Run migrations for tenant databases';

    public function handle(TenantDatabaseManager $tenants): int
    {
        $tenantInputs = (array) $this->option('tenant');
        $fresh = (bool) $this->option('fresh');
        $seed = (bool) $this->option('seed');

        if ($fresh) {
            if (empty($tenantInputs) || ! $this->option('force')) {
                $this->error('Fresh migrations require explicit --tenant selections and --force.');

                return self::FAILURE;
            }

            // Resolve the entire selection before wiping the first database.
            $tenantKeys = collect();
            foreach ($tenantInputs as $input) {
                $input = trim((string) $input);
                $column = ctype_digit($input) ? 'tenant_id' : 'tenant_key';
                $matches = TenantDatabaseRecord::query()->where($column, $input)->limit(2)->get();
                $record = $matches->first();

                if ($input === '' || $matches->count() !== 1 || $record->status !== 'active'
                    || ! is_file($record->database_path) || ctype_digit($record->tenant_key)
                    || $tenants->path($record->tenant_key) !== $record->database_path) {
                    $this->error("Tenant [{$input}] must identify one active database. No resets started.");

                    return self::FAILURE;
                }

                $tenantKeys->put($record->tenant_key, $record->tenant_key);
            }

            $this->warn("Resetting {$tenantKeys->count()} selected tenant database(s).");
        } elseif (empty($tenantInputs)) {
            $tenantKeys = TenantDatabaseRecord::query()
                ->where('status', 'active')
                ->pluck('tenant_key');
        } else {
            $tenantKeys = collect($tenantInputs);
        }

        if ($tenantKeys->isEmpty()) {
            $this->warn('No tenants found to migrate.');

            return self::SUCCESS;
        }

        $this->info('Starting tenant migrations...');
        $bar = $this->output->createProgressBar($tenantKeys->count());
        $bar->start();

        $success = 0;
        $failed = 0;
        $errors = [];

        foreach ($tenantKeys as $tenantKey) {
            try {
                $tenants->migrate($tenantKey, $fresh, $seed);
                $success++;
            } catch (Throwable $e) {
                $failed++;
                $errors[] = "Tenant [{$tenantKey}]: " . $e->getMessage();
            }
            $bar->advance();
        }

        $bar->finish();
        $this->newLine(2);

        $this->info("Migration completed. Success: {$success}, Failed: {$failed}");

        if (! empty($errors)) {
            $this->error('Failures:');
            foreach ($errors as $error) {
                $this->line("- {$error}");
            }

            return self::FAILURE;
        }

        return self::SUCCESS;
    }
}

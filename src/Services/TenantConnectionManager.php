<?php

declare(strict_types=1);

namespace NexusScholar\LaravelTenantSqlite\Services;

use Illuminate\Contracts\Config\Repository;
use Illuminate\Support\Facades\DB;
use NexusScholar\LaravelTenantSqlite\Contracts\ActivatesTenantConnection;
use NexusScholar\LaravelTenantSqlite\Exceptions\TenantActivationFailed;
use NexusScholar\LaravelTenantSqlite\Support\TenantContext;
use Throwable;

class TenantConnectionManager implements ActivatesTenantConnection
{
    /** @var array<string, array<string, mixed>> */
    private array $originals = [];

    public function __construct(private readonly Repository $config) {}

    public function activate(TenantContext $context): void
    {
        $name = $context->connectionName;
        foreach (DB::getConnections() as $key => $connection) {
            if (($name === $key || isset($this->originals[$key])) && $connection->transactionLevel() > 0) {
                throw new TenantActivationFailed('Cannot switch tenant connection during an active transaction.');
            }
        }

        // Keep an absent key distinct from an explicitly configured null.
        $connections = (array) $this->config->get('database.connections', []);
        $previous = array_intersect_key($connections, [$name => true]);
        $pragmas = (array) $this->config->get('tenant-database.pragmas', []);
        $connections[$name] = [
            'driver' => 'sqlite',
            'database' => $context->databasePath,
            'prefix' => '',
            'foreign_key_constraints' => $pragmas['foreign_keys'] ?? true,
            'busy_timeout' => $pragmas['busy_timeout'] ?? null,
            'journal_mode' => $pragmas['journal_mode'] ?? null,
            'synchronous' => $pragmas['synchronous'] ?? null,
        ];

        try {
            DB::purge($name);
            $this->config->set('database.connections', $connections);
            // Laravel opens PDO lazily. Verify the physical file before announcing activation.
            DB::connection($name)->getPdo();
            $this->originals[$name] ??= $previous;
        } catch (Throwable $e) {
            $this->restore($name, $previous);
            throw new TenantActivationFailed('Failed to activate tenant connection.', previous: $e);
        }
    }

    public function deactivate(?string $connectionName = null): void
    {
        $name = $connectionName ?? (string) $this->config->get('tenant-database.connection_name', 'tenant');
        if (isset($this->originals[$name])) {
            $this->restore($name, $this->originals[$name]);
            unset($this->originals[$name]);
        }
    }

    /** @param array<string, mixed> $previous */
    private function restore(string $name, array $previous): void
    {
        DB::purge($name);
        $connections = (array) $this->config->get('database.connections', []);
        if ($previous === []) {
            unset($connections[$name]);
        }
        $this->config->set('database.connections', array_replace($connections, $previous));
    }
}

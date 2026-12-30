<?php

declare(strict_types=1);

use Illuminate\Support\Facades\DB;
use NexusScholar\LaravelTenantSqlite\Contracts\ActivatesTenantConnection;
use NexusScholar\LaravelTenantSqlite\Contracts\BuildsTenantDatabasePath;
use NexusScholar\LaravelTenantSqlite\Contracts\ResolvesTenant;
use NexusScholar\LaravelTenantSqlite\Exceptions\TenantActivationFailed;
use NexusScholar\LaravelTenantSqlite\Facades\TenantDatabase;
use NexusScholar\LaravelTenantSqlite\Support\TenantContext;
use NexusScholar\LaravelTenantSqlite\Tests\Fixtures\Models\TestUser;

it('uses the configured resolver and path builder when provisioning', function (): void {
    $resolver = new class implements ResolvesTenant
    {
        public function resolve(mixed $tenant): TenantContext
        {
            return new TenantContext('workspace-key', 'workspace', $tenant, '');
        }
    };
    $builder = new class implements BuildsTenantDatabasePath
    {
        public function build(string $tenantKey): string
        {
            return config('tenant-database.base_path').DIRECTORY_SEPARATOR.$tenantKey.'.sqlite';
        }
    };
    config([
        'tenant-database.resolver' => $resolver::class,
        'tenant-database.path_builder' => $builder::class,
    ]);

    $result = TenantDatabase::provision(42);
    expect($result->tenant->ownerType)->toBe('workspace')
        ->and($result->tenant->tenantKey)->toBe('workspace-key')
        ->and($result->path)->toBe($builder->build('workspace-key'))
        ->and(is_file($result->path))->toBeTrue();
});

it('applies runtime SQLite settings on the named connection and on reconnect', function (): void {
    config(['tenant-database.connection_name' => 'workspace']);
    $user = TestUser::create(['name' => 'Custom configuration']);
    TenantDatabase::provision($user);

    // Override only after provisioning so persistent journal settings cannot mask a missing runtime option.
    config(['tenant-database.pragmas' => [
        'foreign_keys' => false,
        'journal_mode' => 'DELETE',
        'synchronous' => 'FULL',
        'busy_timeout' => 1234,
    ]]);

    TenantDatabase::run($user, function (): void {
        $assertPragmas = static function (): void {
            $db = DB::connection('workspace')->getPdo();
            expect($db->query('PRAGMA foreign_keys')->fetchColumn())->toBe(0)
                ->and($db->query('PRAGMA journal_mode')->fetchColumn())->toBe('delete')
                ->and($db->query('PRAGMA synchronous')->fetchColumn())->toBe(2)
                ->and($db->query('PRAGMA busy_timeout')->fetchColumn())->toBe(1234);
        };

        $assertPragmas();
        DB::reconnect('workspace');
        $assertPragmas();
    });

    expect(config()->has('database.connections.workspace'))->toBeFalse()
        ->and(DB::getConnections())->not->toHaveKey('workspace');
});

it('restores host configuration after the physical database fails to open', function (): void {
    $host = ['driver' => 'sqlite', 'database' => ':memory:'];
    config(['database.connections.workspace' => $host]);
    $context = new TenantContext('missing', 'workspace', 1, config('tenant-database.base_path').'/absent.sqlite', 'workspace');

    expect(fn () => app(ActivatesTenantConnection::class)->activate($context))
        ->toThrow(TenantActivationFailed::class)
        ->and(config('database.connections.workspace'))->toBe($host)
        ->and(DB::getConnections())->not->toHaveKey('workspace');
});

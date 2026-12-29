<?php

use NexusScholar\LaravelTenantSqlite\Resolvers\UserTenantResolver;
use NexusScholar\LaravelTenantSqlite\Support\DefaultPathBuilder;

return [
    'connection_name' => 'tenant',
    'base_path' => storage_path('app/tenant-databases'),
    'database_filename' => 'tenant.sqlite',

    'resolver' => UserTenantResolver::class,
    'path_builder' => DefaultPathBuilder::class,

    'tenant_migration_paths' => [
        database_path('migrations/tenant'),
    ],

    'auto_provision' => true,

    'backup' => [
        'directory' => storage_path('app/tenant-backups'),
    ],

    'archive' => [
        'directory' => storage_path('app/tenant-archives'),
    ],

    'pragmas' => [
        'foreign_keys' => true,
        'journal_mode' => 'WAL',
        'synchronous' => 'NORMAL',
        'busy_timeout' => 5000,
    ],
];

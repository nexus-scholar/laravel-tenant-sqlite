<?php

declare(strict_types=1);

namespace NexusScholar\LaravelTenantSqlite\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * @property string $tenant_type
 * @property string $tenant_id
 * @property string $tenant_key
 * @property string $database_path
 * @property string $status
 * @property array<string, mixed>|null $meta
 */
class TenantDatabaseRecord extends Model
{
    protected $table = 'tenant_databases';

    protected $guarded = [];

    protected $casts = [
        'meta' => 'array',
        'size_bytes' => 'integer',
        'last_migrated_at' => 'datetime',
        'archived_at' => 'datetime',
        'purged_at' => 'datetime',
    ];
}

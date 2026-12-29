<?php

declare(strict_types=1);

use Illuminate\Contracts\Console\Kernel;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Queue\WorkerOptions;
use Illuminate\Support\Facades\Schema;
use NexusScholar\LaravelTenantSqlite\Concerns\UsesTenantConnection;
use NexusScholar\LaravelTenantSqlite\Facades\TenantDatabase;
use NexusScholar\LaravelTenantSqlite\Queue\Middleware\ActivateTenantForJob;

require getcwd().'/vendor/autoload.php';
$app = require getcwd().'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

final class ConsumerNote extends Model
{
    use UsesTenantConnection;

    protected $table = 'notes';

    protected $fillable = ['name'];
}

function verifyConsumer(bool $result, string $message): void
{
    if (! $result) {
        throw new RuntimeException($message);
    }
}

verifyConsumer(str_starts_with($app->version(), $major.'.'), 'Unexpected framework version');
verifyConsumer($app->configurationIsCached(), 'Config was not cached');
verifyConsumer(Schema::hasTable('tenant_databases'), 'Missing central registry');
foreach (['alpha', 'beta'] as $owner) {
    TenantDatabase::provision($owner);
    TenantDatabase::migrate($owner);
    TenantDatabase::run($owner, function () use ($owner): void {
        verifyConsumer(ConsumerNote::count() === 0, 'Unexpected data in new tenant');
        ConsumerNote::create(['name' => $owner]);
    });
}

foreach (['alpha', 'beta'] as $owner) {
    TenantDatabase::run($owner, function () use ($owner): void {
        $note = ConsumerNote::sole();
        verifyConsumer($note->name === $owner, 'Incorrect tenant selected');
        $note->update(['name' => 'edited']);
        verifyConsumer($note->refresh()->name === 'edited', 'Update failed');
        $note->delete();
        verifyConsumer(ConsumerNote::count() === 0, 'Delete failed');
    });
}

verifyConsumer(! Schema::hasTable('notes'), 'Tenant table found on central connection');
verifyConsumer(TenantDatabase::current() === null, 'Tenant scope still active');
final class RecordTenantNote implements ShouldQueue
{
    public function __construct(public string $tenantKey) {}

    public function middleware(): array
    {
        return [new ActivateTenantForJob];
    }

    public function handle(): void
    {
        ConsumerNote::create(['name' => $this->tenantKey]);
    }
}

$queue = $app['queue']->connection('database');
$worker = $app['queue.worker'];
$options = new WorkerOptions(sleep: 0, maxTries: 1);
foreach (['alpha', 'beta', 'alpha'] as $owner) {
    $queue->push(new RecordTenantNote($owner), '', 'tenant-smoke');
    $worker->runNextJob('database', 'tenant-smoke', $options);
    verifyConsumer(TenantDatabase::current() === null, 'Worker retained a tenant');
    verifyConsumer(! config()->has('database.connections.tenant'), 'Worker retained connection configuration');
}
foreach (['alpha' => 2, 'beta' => 1] as $owner => $count) {
    TenantDatabase::run($owner, function () use ($owner, $count): void {
        verifyConsumer(ConsumerNote::pluck('name')->all() === array_fill(0, $count, $owner), 'Worker wrote unexpected notes');
        ConsumerNote::query()->delete();
    });
}
echo 'Database worker A/B/A passed'.PHP_EOL;
$copyKey = 'import-'.bin2hex(random_bytes(5));
TenantDatabase::run('alpha', fn () => ConsumerNote::create(['name' => 'exported']));
$artifact = TenantDatabase::export('alpha');
verifyConsumer(TenantDatabase::verify($artifact->path)->sha256 === $artifact->sha256, 'Verification failed');
TenantDatabase::import($copyKey, $artifact->path);
TenantDatabase::run('alpha', fn () => ConsumerNote::query()->delete());
TenantDatabase::restore('alpha', $artifact->path, true);
foreach (['alpha', $copyKey] as $key) {
    TenantDatabase::run($key, function () {
        verifyConsumer(ConsumerNote::sole()->name === 'exported', 'Recovery lost data');
        ConsumerNote::query()->delete();
    });
}
echo 'Export, verify, import and restore passed'.PHP_EOL;
echo 'Consumer smoke passed on Laravel '.$app->version().' / PHP '.PHP_VERSION.PHP_EOL;

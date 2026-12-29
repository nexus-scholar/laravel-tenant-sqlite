<?php

declare(strict_types=1);

use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use NexusScholar\LaravelTenantSqlite\Events\TenantDatabaseActivated;
use NexusScholar\LaravelTenantSqlite\Exceptions\TenantActivationFailed;
use NexusScholar\LaravelTenantSqlite\Facades\TenantDatabase;
use NexusScholar\LaravelTenantSqlite\Http\Middleware\ActivateTenantDatabase;
use NexusScholar\LaravelTenantSqlite\Queue\Middleware\ActivateTenantForJob;
use NexusScholar\LaravelTenantSqlite\Tests\Fixtures\Models\TestUser;
use NexusScholar\LaravelTenantSqlite\Tests\Fixtures\TenantJob;
use Symfony\Component\HttpFoundation\Response;

it('keeps each job in a sequential worker on its own file even after a job failure', function (): void {
    $worker = new ActivateTenantForJob;
    $a = TenantDatabase::provision(TestUser::create(['name' => 'A']))->tenant;
    $b = TenantDatabase::provision(TestUser::create(['name' => 'B']))->tenant;
    $original = config('database.connections');

    foreach ([$a, $b, $a] as $tenant) {
        $job = new TenantJob;
        $job->tenantKey = $tenant->tenantKey;
        $execute = fn () => $worker->handle($job, function ($job) use ($tenant, $b) {
            expect(TenantDatabase::current()?->tenantKey)->toBe($job->tenantKey)
                ->and(DB::connection('tenant')->getDatabaseName())->toBe($tenant->databasePath);
            if ($tenant === $b) {
                throw new RuntimeException('job failure');
            }

            return $job->tenantKey;
        });
        if ($tenant === $b) {
            expect($execute)->toThrow(RuntimeException::class, 'job failure');
        } else {
            expect($execute())->toBe($tenant->tenantKey);
        }
        expect(TenantDatabase::current())->toBeNull()
            ->and(config('database.connections'))->toBe($original)
            ->and(DB::getConnections())->not->toHaveKey('tenant');
    }
});

it('restores an HTTP tenant across nested synchronous jobs and unscoped middleware', function (): void {
    $user = TestUser::create(['name' => 'Request']);
    $outer = TenantDatabase::provision($user)->tenant;
    $inner = TenantDatabase::provision(TestUser::create(['name' => 'Job']))->tenant;
    $request = Request::create('/');
    $request->setUserResolver(fn () => $user);
    $http = new ActivateTenantDatabase;
    $worker = new ActivateTenantForJob;
    $original = ['driver' => 'sqlite', 'database' => ':memory:'];
    config(['database.connections.tenant' => $original]);

    $response = $http->handle($request, function () use ($outer, $inner, $http, $worker) {
        $job = (object) ['tenantKey' => $inner->tenantKey];
        $worker->handle($job, function () use ($inner): void {
            expect(DB::connection('tenant')->getDatabaseName())->toBe($inner->databasePath);
        });
        $worker->handle(new stdClass, fn () => null);
        $http->handle(Request::create('/guest'), fn () => new Response);
        expect(TenantDatabase::current()?->tenantKey)->toBe($outer->tenantKey)
            ->and(DB::connection('tenant')->getDatabaseName())->toBe($outer->databasePath);

        return new Response('done');
    });

    expect($response->getContent())->toBe('done')
        ->and(TenantDatabase::current())->toBeNull()
        ->and(config('database.connections.tenant'))->toBe($original);
});

it('exposes the activated tenant to listeners and unwinds failed activation', function (): void {
    $a = TenantDatabase::provision(TestUser::create(['name' => 'A']))->tenant;
    $b = TenantDatabase::provision(TestUser::create(['name' => 'B']))->tenant;
    $original = config('database.connections');
    $seen = [];
    Event::listen(TenantDatabaseActivated::class, function (TenantDatabaseActivated $event) use ($b, &$seen) {
        $seen[] = TenantDatabase::current()?->tenantKey;
        if ($event->context->tenantKey === $b->tenantKey) {
            throw new RuntimeException('listener failure');
        }
    });

    $activate = fn () => TenantDatabase::run($b, fn () => throw new LogicException('unreachable'));
    TenantDatabase::run($a, function () use ($activate, $a) {
        expect($activate)->toThrow(TenantActivationFailed::class, 'listener failed')
            ->and(TenantDatabase::current()?->tenantKey)->toBe($a->tenantKey)
            ->and(DB::connection('tenant')->getDatabaseName())->toBe($a->databasePath);
    });

    expect($activate)->toThrow(TenantActivationFailed::class, 'listener failed')
        ->and($seen)->toBe([$a->tenantKey, $b->tenantKey, $b->tenantKey])
        ->and(TenantDatabase::current())->toBeNull()
        ->and(config('database.connections'))->toBe($original);
});

it('preserves the current transaction on re-entry and refuses a different tenant', function (): void {
    $a = TenantDatabase::provision(TestUser::create(['name' => 'A']))->tenant;
    $b = TenantDatabase::provision(TestUser::create(['name' => 'B']))->tenant;

    TenantDatabase::run($a, function () use ($a, $b) {
        $connection = DB::connection('tenant');
        $connection->transaction(function () use ($a, $b, $connection) {
            TenantDatabase::run($a, function () use ($connection) {
                expect(DB::connection('tenant'))->toBe($connection);
            });
            expect(fn () => TenantDatabase::activate($b))->toThrow(TenantActivationFailed::class)
                ->and(TenantDatabase::current()?->tenantKey)->toBe($a->tenantKey)
                ->and(DB::connection('tenant'))->toBe($connection)
                ->and($connection->getPdo()->inTransaction())->toBeTrue();
        });
    });
});

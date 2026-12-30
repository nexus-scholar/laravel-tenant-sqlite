<?php

declare(strict_types=1);

// Run from the checkout with "php tests/Consumer/smoke.php 12" or "... 13".
// Append --ai for optional SDK migrations, prompts, queue and transfer checks.
// Only the temporary application's autoloader is used. No Testbench bootstrap.
$major = $argv[1] ?? '';
if (! in_array($major, ['12', '13'], true)) {
    throw new InvalidArgumentException('Specify Laravel major 12 or 13.');
}

function runConsumerCommand(string $command): void
{
    passthru($command, $exit);
    if ($exit !== 0) {
        throw new RuntimeException("Failed with exit code $exit: $command");
    }
}

$directory = 'tenant-consumer-'.$major.'-'.bin2hex(random_bytes(6));
if (! chdir(sys_get_temp_dir())) {
    throw new RuntimeException('Cannot access temporary directory.');
}
echo 'Fresh app: '.getcwd().DIRECTORY_SEPARATOR.$directory.PHP_EOL;
runConsumerCommand("composer create-project --prefer-dist --no-interaction --no-install --no-scripts laravel/laravel $directory $major.*");
if (! chdir($directory)) {
    throw new RuntimeException('Cannot access fresh app directory.');
}
$manifest = json_decode(file_get_contents('composer.json'), true, flags: JSON_THROW_ON_ERROR);
$manifest['repositories'] = [[
    'type' => 'path',
    'url' => dirname(__DIR__, 2),
    'options' => ['versions' => ['nexus-scholar/laravel-tenant-sqlite' => 'dev-local']],
]];
$manifest['require']['nexus-scholar/laravel-tenant-sqlite'] = 'dev-local';
$withAi = ($argv[2] ?? null) === '--ai';
if ($withAi) {
    $manifest['require']['laravel/ai'] = '^1.7';
}
unset($manifest['require-dev']);
file_put_contents('composer.json', json_encode($manifest, JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR));

putenv('APP_ENV=testing');
putenv('DB_CONNECTION=sqlite');
putenv('DB_URL=');
putenv('DB_DATABASE='.getcwd().'/database/database.sqlite');
touch('database/database.sqlite');
runConsumerCommand('composer update --no-dev --prefer-dist --no-interaction --no-progress');
runConsumerCommand('php artisan tenant-database:install');
runConsumerCommand('php artisan migrate --force');
if (! is_file('config/tenant-database.php') || ! is_dir('database/migrations/tenant')) {
    throw new RuntimeException('Installation did not publish the expected resources.');
}

$migration = '2026_04_24_000001_create_notes_table.php';
copy(__DIR__.'/../Fixtures/migrations/tenant/'.$migration, 'database/migrations/tenant/'.$migration);
if ($withAi) {
    require __DIR__.'/ai/install.php';
}
runConsumerCommand('php artisan config:cache');
try {
    require __DIR__.'/verify.php';
    if ($withAi) {
        require __DIR__.'/ai/check.php';
    }
} catch (Throwable $error) {
    fwrite(STDERR, (string) $error.PHP_EOL);
    exit(1);
}

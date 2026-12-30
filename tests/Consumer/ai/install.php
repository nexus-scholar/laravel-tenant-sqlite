<?php

declare(strict_types=1);

// This installer is for a newly created disposable consumer only.
$root = 'vendor/laravel/ai';
$migrations = glob($root.'/database/migrations/*.php');
if (! $migrations || is_file('config/ai.php')) {
    throw new RuntimeException('Expected SDK migrations and a fresh consumer configuration.');
}
foreach ($migrations as $migration) {
    $target = 'database/migrations/tenant/'.basename($migration);
    if (file_exists($target) || ! copy($migration, $target)) {
        throw new RuntimeException("Cannot install $target.");
    }
}

$config = <<<'CONFIG'
<?php
$config = require base_path('vendor/laravel/ai/config/ai.php');
$config['conversations']['connection'] = 'tenant';
return $config;
CONFIG;
if (! file_put_contents('config/ai.php', $config)) {
    throw new RuntimeException('Cannot configure AI conversation storage.');
}

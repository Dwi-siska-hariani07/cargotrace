<?php

// Prepare required writable folders in /tmp for Vercel serverless environment
$dirs = [
    '/tmp/views',
    '/tmp/sessions',
    '/tmp/cache',
    '/tmp/logs',
];

foreach ($dirs as $dir) {
    if (!is_dir($dir)) {
        @mkdir($dir, 0777, true);
    }
}

// Keep the SQLite demo available until a database connection is configured.
$connection = $_SERVER['DB_CONNECTION'] ?? $_ENV['DB_CONNECTION'] ?? getenv('DB_CONNECTION');
if ($connection === false || $connection === '' || $connection === 'sqlite') {
    $_SERVER['DB_CONNECTION'] = 'sqlite';
    $database = $_SERVER['DB_DATABASE'] ?? $_ENV['DB_DATABASE'] ?? getenv('DB_DATABASE');

    if ($database === false || $database === '') {
        $database = '/tmp/database.sqlite';
    }
    $_SERVER['DB_DATABASE'] = $database;

    $demoSource = __DIR__ . '/../database/database.sqlite';
    if ($database === '/tmp/database.sqlite' && !file_exists($database) && is_file($demoSource)) {
        copy($demoSource, $database);
    }
}

// Forward Vercel requests to Laravel's public entrypoint
require __DIR__ . '/../public/index.php';

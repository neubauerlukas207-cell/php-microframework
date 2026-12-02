<?php

declare(strict_types=1);

use Mikro\App;

// Vestavěný server: php -S 127.0.0.1:8080 -t public public/index.php
// Existující soubory v public/ servíruje přímo (kromě tohoto skriptu).
if (PHP_SAPI === 'cli-server') {
    $path = parse_url(is_string($_SERVER['REQUEST_URI'] ?? null) ? $_SERVER['REQUEST_URI'] : '/', PHP_URL_PATH);
    if (is_string($path) && $path !== '/' && is_file(__DIR__ . $path) && realpath(__DIR__ . $path) !== __FILE__) {
        return false;
    }
}

require dirname(__DIR__) . '/vendor/autoload.php';

/** @var Closure(array{dsn?: string, debug?: bool}): App $createApp */
$createApp = require dirname(__DIR__) . '/app/bootstrap.php';
$createApp(['debug' => getenv('APP_DEBUG') === '1'])->run();

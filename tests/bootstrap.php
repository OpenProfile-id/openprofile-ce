<?php

use Symfony\Component\Dotenv\Dotenv;
use Symfony\Component\Filesystem\Filesystem;

require dirname(__DIR__).'/vendor/autoload.php';

if (method_exists(Dotenv::class, 'bootEnv')) {
    (new Dotenv())->bootEnv(dirname(__DIR__).'/.env');
}

// Some HTTP tests deliberately boot with debug=false so error responses do not
// expose private fixture data. A compiled router/container from an earlier
// release is then not refreshed automatically. Clear only the test cache once
// per PHPUnit invocation, before the first kernel is booted.
if (($_SERVER['APP_ENV'] ?? $_ENV['APP_ENV'] ?? null) === 'test') {
    (new Filesystem())->remove(dirname(__DIR__).'/var/cache/test');
}

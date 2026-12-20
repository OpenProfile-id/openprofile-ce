#!/usr/bin/env php
<?php

declare(strict_types=1);

// This runs before Composer installs Symfony. Never replace an operator's file.
if (PHP_SAPI !== 'cli') {
    exit(1);
}
if (!in_array(array_slice($argv, 1), [[], ['--ddev']], true)) {
    fwrite(STDERR, "Usage: php bin/init-local.php [--ddev]\n");
    exit(1);
}

$path = dirname(__DIR__).'/.env.local';
if (file_exists($path) || is_link($path)) {
    fwrite(STDOUT, "Keeping the existing .env.local.\n");
    exit(0);
}

$ddev = isset($argv[1]);
$url = $ddev ? (getenv('DDEV_PRIMARY_URL') ?: 'https://openprofile-ce.ddev.site') : 'http://localhost:8000';
if (!preg_match('~^https?://([a-z0-9.-]+)(?::[0-9]{1,5})?$~iD', $url, $matches)) {
    fwrite(STDERR, "Expected a local URL with a hostname and optional port.\n");
    exit(1);
}
$domain = $matches[1];
$dsn = $ddev
    ? 'mysql://db:db@db:3306/db?serverVersion=8.4.0&charset=utf8mb4'
    : 'mysql://openprofile:CHANGE_ME@127.0.0.1:3306/openprofile?charset=utf8mb4';
$secret = bin2hex(random_bytes(32));
$config = <<<ENV
APP_ENV=dev
APP_SECRET=$secret
APP_BASE_URL=$url
OPENPROFILE_PUBLIC_DOMAIN=$domain
OPENPROFILE_REGISTRATION_ENABLED=1
DATABASE_URL="$dsn"
MAILER_DSN=smtp://127.0.0.1:1025
ENV;

umask(0077);
$stream = fopen($path, 'xb');
if (!$stream || fwrite($stream, $config."\n") !== strlen($config) + 1 || !fclose($stream)) {
    fwrite(STDERR, "Unable to initialize .env.local. Check the directory and file permissions.\n");
    exit(1);
}
fwrite(STDOUT, "Created .env.local with a new secret.\n");
if (!$ddev) {
    fwrite(STDOUT, "Set DATABASE_URL and MAILER_DSN before starting the application.\n");
}

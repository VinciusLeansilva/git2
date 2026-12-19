<?php

declare(strict_types=1);

// Servidor de desenvolvimento: php -S 127.0.0.1:8080 -t public bin/dev-router.php
$path = (string) parse_url((string) ($_SERVER['REQUEST_URI'] ?? '/'), PHP_URL_PATH);
$file = __DIR__ . '/../public' . $path;
if ($path !== '/' && is_file($file) && !str_ends_with($path, '.php')) {
    return false;
}
require __DIR__ . '/../public/index.php';

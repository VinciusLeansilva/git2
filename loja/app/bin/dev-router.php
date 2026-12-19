<?php
// Roteador para o servidor embutido do PHP (somente desenvolvimento):
// php -S 127.0.0.1:8080 -t public app/bin/dev-router.php
$path = (string) parse_url((string) ($_SERVER['REQUEST_URI'] ?? '/'), PHP_URL_PATH);
$file = dirname(__DIR__, 2) . '/public' . $path;
if ($path !== '/' && is_file($file) && !str_ends_with($path, '.php')) {
    return false;
}
require dirname(__DIR__, 2) . '/public/index.php';

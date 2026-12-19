<?php

declare(strict_types=1);

define('APP_DIR', dirname(__DIR__) . '/app');
define('ROOT_DIR', dirname(__DIR__));

require APP_DIR . '/vendor/autoload.php';

$storage = sys_get_temp_dir() . '/loja-test-storage';
$public = sys_get_temp_dir() . '/loja-test-public';
foreach ([$storage . '/logs', $storage . '/private/files', $storage . '/sessions', $public . '/uploads', $public . '/assets'] as $dir) {
    if (!is_dir($dir)) {
        mkdir($dir, 0775, true);
    }
}

Loja\Core\App::boot([
    'app' => ['url' => 'https://loja.test', 'env' => 'testing', 'debug' => true, 'key' => str_repeat('ab', 32)],
    'db' => [
        'host' => getenv('LOJA_TEST_DB_HOST') ?: '127.0.0.1',
        'port' => 3306,
        'name' => getenv('LOJA_TEST_DB_NAME') ?: 'loja_test',
        'user' => getenv('LOJA_TEST_DB_USER') ?: 'loja',
        'pass' => getenv('LOJA_TEST_DB_PASS') ?: 'loja_dev_pw',
    ],
    'mail' => ['transport' => 'log'],
    'paths' => ['storage' => $storage, 'public' => $public],
    'setup_code_hash' => hash('sha256', 'TEST-SETUP'),
]);

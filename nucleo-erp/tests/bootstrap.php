<?php

declare(strict_types=1);

/*
 * Testes usam um banco próprio (config/config.testing.php ou variável ERP_CONFIG).
 * O banco é recriado do zero a cada execução da suíte.
 */
define('APP_DIR', dirname(__DIR__) . '/app');
define('ROOT_DIR', dirname(__DIR__));

require ROOT_DIR . '/app/vendor/autoload.php';

$configFile = getenv('ERP_CONFIG') ?: ROOT_DIR . '/config/config.testing.php';
if (!is_file($configFile)) {
    fwrite(STDERR, "Crie config/config.testing.php (veja config/config.example.php) apontando para um banco de testes.\n");
    exit(1);
}
$config = require $configFile;
$config['app']['env'] = 'testing';
\Erp\Core\App::boot($config);

$db = (array) $config['db'];
$pdo = new PDO('mysql:host=' . $db['host'] . ';port=' . (int) ($db['port'] ?? 3306) . ';charset=utf8mb4', (string) $db['user'], (string) $db['pass'], [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
if (!preg_match('/test/i', (string) $db['name'])) {
    fwrite(STDERR, "Por segurança o banco de testes precisa ter 'test' no nome.\n");
    exit(1);
}
$pdo->exec('DROP DATABASE IF EXISTS `' . $db['name'] . '`');
$pdo->exec('CREATE DATABASE `' . $db['name'] . '` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci');
\Erp\Core\Migrator::migrate();
\Erp\Platform\Perfis::sincronizar();

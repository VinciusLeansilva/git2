<?php

declare(strict_types=1);

/**
 * Aplica migrações e dados iniciais (páginas legais, frete padrão).
 * Uso: php app/bin/migrate.php [--demo]
 */
if (PHP_SAPI !== 'cli') {
    exit(1);
}
require dirname(__DIR__) . '/bootstrap.php';

use Loja\Core\Migrator;
use Loja\Seed\Seeder;

$ran = Migrator::migrate();
echo $ran ? 'Migrações aplicadas: ' . implode(', ', $ran) . PHP_EOL : 'Banco já está atualizado.' . PHP_EOL;
$seeded = Seeder::defaults();
if ($seeded) {
    echo 'Dados iniciais: ' . implode(', ', $seeded) . PHP_EOL;
}
if (in_array('--demo', $argv, true)) {
    echo 'Demonstração: ' . Seeder::demo() . ' produtos (visíveis só para administradores).' . PHP_EOL;
}

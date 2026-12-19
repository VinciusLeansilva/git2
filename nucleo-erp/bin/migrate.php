<?php

declare(strict_types=1);

/**
 * Aplica as migrações pendentes (app/migrations/*.sql) e sincroniza os perfis padrão.
 * Uso: php bin/migrate.php
 */
require __DIR__ . '/../app/bootstrap.php';

use Erp\Core\DB;
use Erp\Core\Migrator;
use Erp\Platform\Perfis;

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

$ran = Migrator::migrate();
foreach ($ran as $m) {
    fwrite(STDOUT, "aplicada: {$m}\n");
}
if (!$ran) {
    fwrite(STDOUT, "nenhuma migração pendente\n");
}
$n = Perfis::sincronizar();
if ($n > 0) {
    fwrite(STDOUT, "perfis padrão criados: {$n}\n");
}
fwrite(STDOUT, 'banco: ' . DB::val('SELECT DATABASE()') . "\n");

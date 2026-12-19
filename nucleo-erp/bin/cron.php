<?php

declare(strict_types=1);

/**
 * Tarefas periódicas. Configure no painel da hospedagem para rodar a cada 5 minutos:
 *   php /caminho/para/bin/cron.php
 * Opções: --force (ignora intervalos)  --only=nome
 */
require __DIR__ . '/../app/bootstrap.php';

use Erp\Jobs\Scheduler;

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

$force = in_array('--force', $argv, true);
$only = null;
foreach ($argv as $a) {
    if (str_starts_with($a, '--only=')) {
        $only = substr($a, 7);
    }
}
foreach (Scheduler::runDue($force, $only) as $job => $status) {
    fwrite(STDOUT, str_pad($job, 24) . $status . "\n");
}

<?php

declare(strict_types=1);

/**
 * Tarefas periódicas. Agende a cada 5 minutos: php /caminho/app/bin/cron.php
 */
if (PHP_SAPI !== 'cli') {
    exit(1);
}
require dirname(__DIR__) . '/bootstrap.php';

$force = in_array('--force', $argv, true);
foreach (Loja\Jobs\Scheduler::runDue($force) as $job => $status) {
    echo date('Y-m-d H:i:s') . ' ' . $job . ': ' . $status . PHP_EOL;
}

<?php

declare(strict_types=1);

/** Verifica a integridade da trilha de auditoria encadeada. Uso: php bin/audit-verify.php */
require __DIR__ . '/../app/bootstrap.php';

use Erp\Platform\Audit;

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}
$r = Audit::verify();
fwrite(STDOUT, ($r['ok'] ? 'ÍNTEGRA' : 'INCONSISTENTE') . " · {$r['verificados']} registros verificados\n");
if (!$r['ok']) {
    fwrite(STDOUT, "primeiro problema no registro #{$r['primeiro_erro']}: {$r['detalhe']}\n");
    exit(1);
}
fwrite(STDOUT, "hash final: {$r['ultimo_hash']}\n");

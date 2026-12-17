<?php

declare(strict_types=1);

use Erp\Core\Router;

/**
 * Rotas. Cada módulo tem seu arquivo em app/routes/ (retorna uma função que recebe o Router).
 * Opções: public, perm (string ou lista "qualquer uma"), stateless, csrf_exempt.
 */
return static function (Router $r): void {
    foreach (glob(__DIR__ . '/routes/*.php') ?: [] as $file) {
        (require $file)($r);
    }
};

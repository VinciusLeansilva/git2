<?php

declare(strict_types=1);

use Erp\Core\Router;
use Erp\Http\Relatorios\RelatoriosController as R;

/** Relatórios gerenciais (hub e relatórios; ?formato=csv exporta). */
return static function (Router $r): void {
    $r->get('/relatorios', [R::class, 'index'], ['perm' => 'relatorios.ver']);
    $r->get('/relatorios/{relatorio:[a-z]+}', [R::class, 'ver'], ['perm' => 'relatorios.ver']);
};

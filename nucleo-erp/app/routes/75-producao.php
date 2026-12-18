<?php

declare(strict_types=1);

use Erp\Core\Router;
use Erp\Http\Producao\RecursosController as Rec;

/** Produção: recursos, ordens, ficha da OP, apontamentos e programação. */
return static function (Router $r): void {
    // Recursos (máquinas, postos, terceiros)
    $r->get('/producao/recursos', [Rec::class, 'index'], ['perm' => 'producao.ver']);
    $r->get('/producao/recursos/novo', [Rec::class, 'novo'], ['perm' => 'producao.editar']);
    $r->post('/producao/recursos', [Rec::class, 'criar'], ['perm' => 'producao.editar']);
    $r->get('/producao/recursos/{id:\d+}', [Rec::class, 'ver'], ['perm' => 'producao.ver']);
    $r->get('/producao/recursos/{id:\d+}/editar', [Rec::class, 'editar'], ['perm' => 'producao.editar']);
    $r->post('/producao/recursos/{id:\d+}', [Rec::class, 'atualizar'], ['perm' => 'producao.editar']);
    $r->post('/producao/recursos/{id:\d+}/adotar-custo', [Rec::class, 'adotar'], ['perm' => ['producao.editar']]);
    $r->post('/producao/recursos/{id:\d+}/inativar', [Rec::class, 'inativar'], ['perm' => 'producao.editar']);
    $r->post('/producao/recursos/{id:\d+}/reativar', [Rec::class, 'reativar'], ['perm' => 'producao.editar']);
};

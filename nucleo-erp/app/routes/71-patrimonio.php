<?php

declare(strict_types=1);

use Erp\Core\Router;
use Erp\Http\Patrimonio\BensController as B;

/** Patrimônio: bens (máquinas, ferramentas, instrumentos), ficha com depreciação, baixa e etiqueta QR. */
return static function (Router $r): void {
    $r->get('/patrimonio', [B::class, 'index'], ['perm' => 'patrimonio.ver']);
    $r->get('/patrimonio/bens', [B::class, 'index'], ['perm' => 'patrimonio.ver']);
    $r->get('/patrimonio/bens/exportar.csv', [B::class, 'exportar'], ['perm' => 'patrimonio.ver']);
    $r->get('/patrimonio/bens/novo', [B::class, 'novo'], ['perm' => 'patrimonio.editar']);
    $r->post('/patrimonio/bens', [B::class, 'criar'], ['perm' => 'patrimonio.editar']);
    $r->get('/patrimonio/bens/{id:\d+}', [B::class, 'ver'], ['perm' => 'patrimonio.ver']);
    $r->get('/patrimonio/bens/{id:\d+}/editar', [B::class, 'editar'], ['perm' => 'patrimonio.editar']);
    $r->post('/patrimonio/bens/{id:\d+}', [B::class, 'atualizar'], ['perm' => 'patrimonio.editar']);
    $r->post('/patrimonio/bens/{id:\d+}/baixar', [B::class, 'baixar'], ['perm' => 'patrimonio.editar']);
    $r->get('/patrimonio/bens/{id:\d+}/etiqueta', [B::class, 'etiquetas'], ['perm' => 'patrimonio.ver']);
    $r->get('/patrimonio/etiquetas', [B::class, 'etiquetas'], ['perm' => 'patrimonio.ver']);
};

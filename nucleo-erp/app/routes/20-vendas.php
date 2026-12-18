<?php

declare(strict_types=1);

use Erp\Core\Router;
use Erp\Http\Vendas\FichaController as V;
use Erp\Http\Vendas\FormController as F;
use Erp\Http\Vendas\ListaController as L;

/** Vendas: propostas técnicas (orçamentos), pedidos e faturamento. */
return static function (Router $r): void {
    $r->get('/vendas', [L::class, 'index'], ['perm' => 'vendas.ver']);
    $r->get('/vendas/exportar.csv', [L::class, 'exportar'], ['perm' => 'vendas.ver']);

    $r->get('/vendas/nova', [F::class, 'nova'], ['perm' => 'vendas.criar']);
    $r->post('/vendas', [F::class, 'criar'], ['perm' => 'vendas.criar']);
    $r->get('/vendas/{id:\d+}/editar', [F::class, 'editar'], ['perm' => 'vendas.criar']);
    $r->post('/vendas/{id:\d+}', [F::class, 'atualizar'], ['perm' => 'vendas.criar']);
    $r->post('/vendas/previa', [F::class, 'previa'], ['perm' => 'vendas.criar']);
    $r->get('/vendas/clientes/{id:\d+}/situacao', [F::class, 'situacaoCliente'], ['perm' => 'vendas.criar']);
    // Reserva enquanto GET /api/produtos (frente cadastros) não estiver no ar; o JS só usa se a API responder 404.
    $r->get('/vendas/produtos', [F::class, 'produtos'], ['perm' => 'vendas.criar']);

    $r->get('/vendas/{id:\d+}', [V::class, 'ver'], ['perm' => 'vendas.ver']);
    $r->get('/vendas/{id:\d+}/imprimir', [V::class, 'imprimir'], ['perm' => 'vendas.ver']);
    $r->post('/vendas/{id:\d+}/aprovar', [V::class, 'aprovar'], ['perm' => 'vendas.criar']);
    $r->post('/vendas/{id:\d+}/entregar', [V::class, 'entregar'], ['perm' => 'vendas.faturar']);
    $r->post('/vendas/{id:\d+}/duplicar', [V::class, 'duplicar'], ['perm' => 'vendas.criar']);
    $r->post('/vendas/{id:\d+}/perder', [V::class, 'perder'], ['perm' => 'vendas.criar']);
    $r->post('/vendas/{id:\d+}/cancelar', [V::class, 'cancelar'], ['perm' => ['vendas.criar', 'vendas.cancelar']]);
};

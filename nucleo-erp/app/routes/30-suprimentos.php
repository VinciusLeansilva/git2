<?php

declare(strict_types=1);

use Erp\Core\Router;
use Erp\Http\Compras\ComprasController as C;

/** Suprimentos: pedidos de compra, recebimento e estoque (posição, kardex e movimentações). */
return static function (Router $r): void {
    // Pedidos de compra
    $r->get('/compras', [C::class, 'index'], ['perm' => 'compras.ver']);
    $r->get('/compras/exportar.csv', [C::class, 'exportar'], ['perm' => 'compras.ver']);
    $r->get('/compras/nova', [C::class, 'nova'], ['perm' => 'compras.criar']);
    $r->post('/compras', [C::class, 'criar'], ['perm' => 'compras.criar']);
    $r->get('/compras/{id:\d+}', [C::class, 'ver'], ['perm' => 'compras.ver']);
    $r->get('/compras/{id:\d+}/editar', [C::class, 'editar'], ['perm' => 'compras.criar']);
    $r->post('/compras/{id:\d+}', [C::class, 'atualizar'], ['perm' => 'compras.criar']);
    $r->post('/compras/{id:\d+}/enviar', [C::class, 'enviar'], ['perm' => 'compras.criar']);
    $r->post('/compras/{id:\d+}/devolver', [C::class, 'devolver'], ['perm' => 'compras.aprovar']);
    $r->post('/compras/{id:\d+}/aprovar', [C::class, 'aprovar'], ['perm' => 'compras.aprovar']);
    $r->post('/compras/{id:\d+}/receber', [C::class, 'receber'], ['perm' => 'compras.receber']);
    $r->post('/compras/{id:\d+}/cancelar', [C::class, 'cancelar'], ['perm' => ['compras.criar', 'compras.aprovar']]);
    // Prévia do pedido (cálculo do servidor) e custos de referência dos itens
    $r->post('/api/compras/calcular', [C::class, 'calcular'], ['perm' => 'compras.criar']);
    $r->get('/api/compras/custos', [C::class, 'custos'], ['perm' => 'compras.criar']);
};

<?php

declare(strict_types=1);

use Erp\Core\Router;
use Erp\Http\Compras\ComprasController as C;
use Erp\Http\Compras\ImportacaoController as I;
use Erp\Http\Estoque\EstoqueController as E;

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
    // Importação do XML da NF-e do fornecedor (comprador ou quem recebe mercadoria no almoxarifado).
    $imp = ['perm' => ['compras.criar', 'compras.receber']];
    $r->get('/compras/importar-xml', [I::class, 'index'], $imp);
    $r->post('/compras/importar-xml', [I::class, 'enviar'], $imp);
    $r->get('/compras/importar-xml/{id:\d+}', [I::class, 'conferir'], $imp);
    $r->get('/compras/importar-xml/{id:\d+}/xml', [I::class, 'xml'], $imp);
    $r->post('/compras/importar-xml/{id:\d+}/confirmar', [I::class, 'confirmar'], $imp);
    $r->post('/compras/importar-xml/{id:\d+}/descartar', [I::class, 'descartar'], $imp);

    // Estoque: posição e kardex.
    $r->get('/estoque', [E::class, 'index'], ['perm' => 'estoque.ver']);
    $r->get('/estoque/exportar.csv', [E::class, 'exportar'], ['perm' => 'estoque.ver']);
    $r->get('/estoque/produtos/{id:\d+}', [E::class, 'kardex'], ['perm' => 'estoque.ver']);
    $r->get('/estoque/produtos/{id:\d+}/kardex.csv', [E::class, 'exportarKardex'], ['perm' => 'estoque.ver']);

    $r->post('/api/compras/calcular', [C::class, 'calcular'], ['perm' => 'compras.criar']);
    $r->get('/api/compras/custos', [C::class, 'custos'], ['perm' => 'compras.criar']);
};

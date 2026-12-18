<?php

declare(strict_types=1);

use Erp\Core\Router;
use Erp\Http\Compras\ComprasController as C;

/** Suprimentos: pedidos de compra, recebimento e estoque (posição, kardex e movimentações). */
return static function (Router $r): void {
    // Pedidos de compra
    $r->get('/compras', [C::class, 'index'], ['perm' => 'compras.ver']);
    $r->get('/compras/exportar.csv', [C::class, 'exportar'], ['perm' => 'compras.ver']);
};

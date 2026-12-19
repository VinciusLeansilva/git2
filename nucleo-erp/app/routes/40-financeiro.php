<?php

declare(strict_types=1);

use Erp\Core\Router;
use Erp\Http\Financeiro\AnexosController as A;
use Erp\Http\Financeiro\BaixasController as B;
use Erp\Http\Financeiro\TitulosController as T;

/** Financeiro: contas a receber e a pagar, baixas e anexos. */
return static function (Router $r): void {
    $tipo = '/financeiro/{tipo:receber|pagar}';
    $r->get($tipo, [T::class, 'index'], ['perm' => 'financeiro.ver']);
    $r->get($tipo . '/exportar.csv', [T::class, 'exportar'], ['perm' => 'financeiro.ver']);
    $r->get($tipo . '/novo', [T::class, 'novo'], ['perm' => 'financeiro.lancar']);
    $r->post($tipo, [T::class, 'criar'], ['perm' => 'financeiro.lancar']);
    $r->post($tipo . '/solicitar-aprovacao', [T::class, 'solicitarAprovacao'], ['perm' => 'financeiro.lancar']);
    $r->post($tipo . '/baixar-lote', [B::class, 'lote'], ['perm' => 'financeiro.baixar']);
    $r->get($tipo . '/{id:\d+}', [T::class, 'ver'], ['perm' => 'financeiro.ver']);
    $r->get($tipo . '/{id:\d+}/editar', [T::class, 'editar'], ['perm' => 'financeiro.lancar']);
    $r->post($tipo . '/{id:\d+}', [T::class, 'atualizar'], ['perm' => 'financeiro.lancar']);
    $r->post($tipo . '/{id:\d+}/cancelar', [T::class, 'cancelar'], ['perm' => 'financeiro.lancar']);
    $r->post($tipo . '/{id:\d+}/estornar', [T::class, 'estornar'], ['perm' => 'financeiro.estornar']);
    $r->post($tipo . '/{id:\d+}/baixar', [B::class, 'baixar'], ['perm' => 'financeiro.baixar']);
    $r->post($tipo . '/{id:\d+}/anexos', [A::class, 'enviar'], ['perm' => 'financeiro.lancar']);

    $r->post('/financeiro/baixas/{id:\d+}/estornar', [B::class, 'estornar'], ['perm' => 'financeiro.estornar']);
    $r->get('/financeiro/anexos/{id:\d+}', [A::class, 'abrir'], ['perm' => 'financeiro.ver']);
    $r->post('/financeiro/anexos/{id:\d+}/remover', [A::class, 'remover'], ['perm' => 'financeiro.lancar']);
    $r->get('/api/financeiro/taxa', [B::class, 'taxa'], ['perm' => 'financeiro.baixar']);
};

<?php

declare(strict_types=1);

use Erp\Core\Router;
use Erp\Http\Producao\ApiController as Api;
use Erp\Http\Producao\ApontamentosController as Apo;
use Erp\Http\Producao\OrdensController as Ord;
use Erp\Http\Producao\ProgramacaoController as Prog;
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

    // Ordens de produção
    $r->get('/producao', [Ord::class, 'index'], ['perm' => 'producao.ver']);
    $r->get('/producao/ordens/nova', [Ord::class, 'nova'], ['perm' => 'producao.editar']);
    $r->post('/producao/ordens', [Ord::class, 'criar'], ['perm' => 'producao.editar']);
    $r->get('/producao/ordens/{id:\d+}', [Ord::class, 'ver'], ['perm' => 'producao.ver']);
    $r->get('/producao/ordens/{id:\d+}/editar', [Ord::class, 'editar'], ['perm' => 'producao.editar']);
    $r->post('/producao/ordens/{id:\d+}', [Ord::class, 'atualizar'], ['perm' => 'producao.editar']);
    $r->get('/producao/ordens/{id:\d+}/ficha', [Ord::class, 'ficha'], ['perm' => 'producao.ver']);
    $r->post('/producao/ordens/{id:\d+}/{acao:liberar|pausar|retomar|tryout|concluir|cancelar}', [Ord::class, 'acao'], ['perm' => 'producao.editar']);
    $r->post('/producao/etapas/{id:\d+}/{acao:concluir|reabrir}', [Ord::class, 'etapa'], ['perm' => 'producao.apontar']);
    $r->post('/producao/ordens/{id:\d+}/requisicoes', [Ord::class, 'requisitar'], ['perm' => 'producao.apontar']);
    $r->post('/producao/requisicoes/{id:\d+}/estornar', [Ord::class, 'estornarRequisicao'], ['perm' => 'producao.apontar']);
    $r->post('/producao/apontamentos/{id:\d+}/estornar', [Ord::class, 'estornarApontamento'], ['perm' => 'producao.apontar']);
    $r->post('/producao/ordens/{id:\d+}/terceiros', [Ord::class, 'terceiro'], ['perm' => 'producao.custos']);
    $r->post('/producao/ordens/{id:\d+}/terceiros/{titulo:\d+}/cancelar', [Ord::class, 'cancelarTerceiro'], ['perm' => 'producao.custos']);
    $r->get('/producao/ordens/{id:\d+}/custos.json', [Api::class, 'custos'], ['perm' => 'producao.custos']);

    // Apontamentos (chão de fábrica)
    $r->get('/producao/apontamentos', [Apo::class, 'index'], ['perm' => ['producao.apontar', 'producao.ver']]);
    $r->post('/producao/apontamentos/iniciar', [Apo::class, 'iniciar'], ['perm' => 'producao.apontar']);
    $r->post('/producao/apontamentos/manual', [Apo::class, 'manual'], ['perm' => 'producao.apontar']);
    $r->post('/producao/apontamentos/{id:\d+}/parar', [Apo::class, 'parar'], ['perm' => 'producao.apontar']);

    // Programação e carga
    $r->get('/producao/programacao', [Prog::class, 'index'], ['perm' => 'producao.ver']);
    $r->post('/producao/etapas/{id:\d+}/mover', [Prog::class, 'mover'], ['perm' => 'producao.editar']);

    // JSON
    $r->get('/api/producao/ordens', [Api::class, 'ordens'], ['perm' => ['producao.ver', 'producao.apontar', 'vendas.ver']]);
    $r->get('/api/producao/materiais', [Api::class, 'materiais'], ['perm' => ['producao.apontar', 'producao.editar']]);
};

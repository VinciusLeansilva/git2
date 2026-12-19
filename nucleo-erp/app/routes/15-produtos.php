<?php

declare(strict_types=1);

use Erp\Core\Router;
use Erp\Http\Cadastros\ProdutosController as P;

/** Produtos e serviços: catálogo, importação, cadastro, ficha e a busca usada por vendas, PDV, compras, estoque, CRM e produção. */
return static function (Router $r): void {
    $r->get('/cadastros/produtos', [P::class, 'index'], ['perm' => 'cadastros.ver']);
    $r->get('/cadastros/produtos/exportar.csv', [P::class, 'exportar'], ['perm' => 'cadastros.ver']);

    $r->get('/cadastros/produtos/importar', [P::class, 'importar'], ['perm' => 'produtos.editar']);
    $r->post('/cadastros/produtos/importar', [P::class, 'enviar'], ['perm' => 'produtos.editar']);
    $r->get('/cadastros/produtos/importar/modelo.csv', [P::class, 'modelo'], ['perm' => 'produtos.editar']);
    $r->get('/cadastros/produtos/importar/previa', [P::class, 'previa'], ['perm' => 'produtos.editar']);
    $r->post('/cadastros/produtos/importar/confirmar', [P::class, 'confirmar'], ['perm' => 'produtos.editar']);
    $r->post('/cadastros/produtos/importar/cancelar', [P::class, 'cancelarImportacao'], ['perm' => 'produtos.editar']);
    $r->get('/cadastros/produtos/importar/resultado', [P::class, 'resultado'], ['perm' => 'produtos.editar']);
    $r->get('/cadastros/produtos/importar/erros.csv', [P::class, 'relatorioErros'], ['perm' => 'produtos.editar']);

    $r->get('/cadastros/produtos/novo', [P::class, 'novo'], ['perm' => 'produtos.editar']);
    $r->post('/cadastros/produtos', [P::class, 'criar'], ['perm' => 'produtos.editar']);
    $r->get('/cadastros/produtos/{id:\d+}', [P::class, 'ver'], ['perm' => 'cadastros.ver']);
    $r->get('/cadastros/produtos/{id:\d+}/editar', [P::class, 'editar'], ['perm' => 'produtos.editar']);
    $r->post('/cadastros/produtos/{id:\d+}', [P::class, 'atualizar'], ['perm' => 'produtos.editar']);
    $r->post('/cadastros/produtos/{id:\d+}/inativar', [P::class, 'inativar'], ['perm' => 'produtos.editar']);
    $r->post('/cadastros/produtos/{id:\d+}/reativar', [P::class, 'reativar'], ['perm' => 'produtos.editar']);

    // Autocompletar e leitor de código de barras (contrato entre frentes: gan-harness/spec-comum.md).
    $busca = ['cadastros.ver', 'vendas.criar', 'pdv.operar', 'compras.criar', 'estoque.ver', 'crm.editar', 'producao.ver', 'producao.editar', 'producao.apontar'];
    $r->get('/api/produtos', [P::class, 'buscar'], ['perm' => $busca]);
    $r->get('/api/produtos/codigo/{codigo:[^/]+}', [P::class, 'porCodigo'], ['perm' => $busca]);
    // Apoio ao formulário de cadastro.
    $r->get('/api/produtos/sugestoes', [P::class, 'sugestoes'], ['perm' => 'produtos.editar']);
    $r->get('/api/produtos/preco', [P::class, 'calcularPreco'], ['perm' => 'produtos.editar']);
};

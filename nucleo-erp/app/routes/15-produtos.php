<?php

declare(strict_types=1);

use Erp\Core\Router;
use Erp\Http\Cadastros\ProdutosController as P;

/** Produtos e serviços: catálogo, cadastro e a busca usada por vendas, PDV, compras, estoque, CRM e produção. */
return static function (Router $r): void {
    // Autocompletar e leitor de código de barras (contrato entre frentes: gan-harness/spec-comum.md).
    $busca = ['cadastros.ver', 'vendas.criar', 'pdv.operar', 'compras.criar', 'estoque.ver', 'crm.editar', 'producao.ver', 'producao.editar', 'producao.apontar'];
    $r->get('/api/produtos', [P::class, 'buscar'], ['perm' => $busca]);
    $r->get('/api/produtos/codigo/{codigo:[^/]+}', [P::class, 'porCodigo'], ['perm' => $busca]);
};

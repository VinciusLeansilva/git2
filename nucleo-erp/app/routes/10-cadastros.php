<?php

declare(strict_types=1);

use Erp\Core\Router;
use Erp\Http\Cadastros\ParceirosController as P;

/** Clientes, fornecedores e transportadoras (um cadastro, três visões). */
return static function (Router $r): void {
    $visao = '{visao:clientes|fornecedores|transportadoras}';
    $r->get('/cadastros/' . $visao, [P::class, 'index'], ['perm' => 'cadastros.ver']);
    $r->get('/cadastros/' . $visao . '/exportar.csv', [P::class, 'exportar'], ['perm' => 'cadastros.ver']);
    $r->get('/cadastros/' . $visao . '/novo', [P::class, 'novo'], ['perm' => ['clientes.editar', 'fornecedores.editar']]);
    $r->post('/cadastros/' . $visao, [P::class, 'criar'], ['perm' => ['clientes.editar', 'fornecedores.editar']]);

    $r->get('/cadastros/parceiros/{id:\d+}', [P::class, 'ver'], ['perm' => 'cadastros.ver']);
    $r->get('/cadastros/parceiros/{id:\d+}/editar', [P::class, 'editar'], ['perm' => ['clientes.editar', 'fornecedores.editar']]);
    $r->post('/cadastros/parceiros/{id:\d+}', [P::class, 'atualizar'], ['perm' => ['clientes.editar', 'fornecedores.editar']]);
    $r->post('/cadastros/parceiros/{id:\d+}/inativar', [P::class, 'inativar'], ['perm' => ['clientes.editar', 'fornecedores.editar']]);
    $r->post('/cadastros/parceiros/{id:\d+}/reativar', [P::class, 'reativar'], ['perm' => ['clientes.editar', 'fornecedores.editar']]);

    // Autocompletar (vendas, compras, financeiro): ?q=texto&papel=cliente|fornecedor|transportadora
    $r->get('/api/parceiros', [P::class, 'buscar'], ['perm' => ['cadastros.ver', 'vendas.criar', 'compras.criar', 'financeiro.lancar', 'pdv.operar']]);
};

<?php

declare(strict_types=1);

namespace Erp\Platform;

/**
 * Navegação principal. Cada item declara a permissão necessária; grupos sem itens visíveis somem.
 */
final class Menu
{
    /**
     * @return list<array{grupo:string,itens:list<array{rotulo:string,url:string,icone:string,perm:string|list<string>,ativo?:list<string>}>}>
     */
    public static function definicao(): array
    {
        return [
            ['grupo' => '', 'itens' => [
                ['rotulo' => 'Painel', 'url' => '/', 'icone' => 'home', 'perm' => 'painel.ver', 'ativo' => ['=/']],
            ]],
            ['grupo' => 'Comercial', 'itens' => [
                ['rotulo' => 'PDV', 'url' => '/pdv', 'icone' => 'cash', 'perm' => 'pdv.operar'],
                ['rotulo' => 'Vendas', 'url' => '/vendas', 'icone' => 'cart', 'perm' => 'vendas.ver', 'ativo' => ['/vendas']],
                ['rotulo' => 'CRM', 'url' => '/crm', 'icone' => 'kanban', 'perm' => 'crm.ver'],
                ['rotulo' => 'Clientes', 'url' => '/cadastros/clientes', 'icone' => 'users', 'perm' => 'cadastros.ver'],
            ]],
            ['grupo' => 'Produção', 'itens' => [
                ['rotulo' => 'Ordens de produção', 'url' => '/producao', 'icone' => 'clipboard', 'perm' => 'producao.ver', 'ativo' => ['=/producao', '/producao/ordens']],
                ['rotulo' => 'Programação e carga', 'url' => '/producao/programacao', 'icone' => 'calendar', 'perm' => 'producao.ver'],
                ['rotulo' => 'Apontamentos', 'url' => '/producao/apontamentos', 'icone' => 'clock', 'perm' => ['producao.apontar', 'producao.ver']],
                ['rotulo' => 'Máquinas e recursos', 'url' => '/producao/recursos', 'icone' => 'cog', 'perm' => 'producao.ver'],
            ]],
            ['grupo' => 'Suprimentos', 'itens' => [
                ['rotulo' => 'Produtos', 'url' => '/cadastros/produtos', 'icone' => 'box', 'perm' => 'cadastros.ver'],
                ['rotulo' => 'Estoque', 'url' => '/estoque', 'icone' => 'layers', 'perm' => 'estoque.ver'],
                ['rotulo' => 'Compras', 'url' => '/compras', 'icone' => 'truck', 'perm' => 'compras.ver'],
                ['rotulo' => 'Fornecedores', 'url' => '/cadastros/fornecedores', 'icone' => 'building', 'perm' => 'cadastros.ver'],
            ]],
            ['grupo' => 'Financeiro', 'itens' => [
                ['rotulo' => 'Contas a receber', 'url' => '/financeiro/receber', 'icone' => 'trending-up', 'perm' => 'financeiro.ver'],
                ['rotulo' => 'Contas a pagar', 'url' => '/financeiro/pagar', 'icone' => 'trending-down', 'perm' => 'financeiro.ver'],
                ['rotulo' => 'Bancos e caixa', 'url' => '/financeiro/contas', 'icone' => 'bank', 'perm' => 'financeiro.ver'],
                ['rotulo' => 'Conciliação', 'url' => '/financeiro/conciliacao', 'icone' => 'check-circle', 'perm' => 'financeiro.conciliar'],
            ]],
            ['grupo' => 'Controladoria', 'itens' => [
                ['rotulo' => 'DRE gerencial', 'url' => '/controladoria/dre', 'icone' => 'chart', 'perm' => 'controladoria.ver'],
                ['rotulo' => 'Fluxo de caixa', 'url' => '/controladoria/dfc', 'icone' => 'arrows', 'perm' => 'controladoria.ver'],
                ['rotulo' => 'Orçado x realizado', 'url' => '/controladoria/orcamento', 'icone' => 'target', 'perm' => 'controladoria.ver'],
                ['rotulo' => 'Solicitações de despesa', 'url' => '/controladoria/orcamento/solicitacoes', 'icone' => 'inbox', 'perm' => ['controladoria.aprovar', 'controladoria.orcamento']],
                ['rotulo' => 'Indicadores', 'url' => '/controladoria/indicadores', 'icone' => 'pie', 'perm' => 'controladoria.ver'],
                ['rotulo' => 'Plano de contas', 'url' => '/controladoria/plano-contas', 'icone' => 'list', 'perm' => ['controladoria.plano_contas', 'controladoria.ver']],
                ['rotulo' => 'Centros de custo', 'url' => '/controladoria/centros-custo', 'icone' => 'grid', 'perm' => ['controladoria.plano_contas', 'controladoria.ver']],
                ['rotulo' => 'Fechamento', 'url' => '/controladoria/fechamento', 'icone' => 'lock', 'perm' => 'controladoria.fechar'],
            ]],
            ['grupo' => 'Fiscal e patrimônio', 'itens' => [
                ['rotulo' => 'Notas fiscais', 'url' => '/fiscal/nfe', 'icone' => 'receipt', 'perm' => 'fiscal.ver', 'ativo' => ['/fiscal']],
                ['rotulo' => 'Patrimônio', 'url' => '/patrimonio', 'icone' => 'wrench', 'perm' => 'patrimonio.ver'],
                ['rotulo' => 'Relatórios', 'url' => '/relatorios', 'icone' => 'doc', 'perm' => 'relatorios.ver'],
            ]],
            ['grupo' => 'Administração', 'itens' => [
                ['rotulo' => 'Cadastros auxiliares', 'url' => '/cadastros', 'icone' => 'clipboard', 'perm' => 'cadastros.editar', 'ativo' => ['=/cadastros', '/cadastros/formas', '/cadastros/depositos', '/cadastros/categorias', '/cadastros/unidades', '/cadastros/vendedores', '/cadastros/tabelas']],
                ['rotulo' => 'Usuários e perfis', 'url' => '/admin/usuarios', 'icone' => 'shield', 'perm' => 'admin.usuarios', 'ativo' => ['/admin/usuarios', '/admin/perfis']],
                ['rotulo' => 'Empresas', 'url' => '/admin/empresas', 'icone' => 'building', 'perm' => 'admin.empresas'],
                ['rotulo' => 'Auditoria', 'url' => '/admin/auditoria', 'icone' => 'eye', 'perm' => 'admin.auditoria'],
                ['rotulo' => 'Configurações', 'url' => '/admin/configuracoes', 'icone' => 'cog', 'perm' => 'admin.configuracoes'],
            ]],
        ];
    }

    /** @return list<array{grupo:string,itens:list<array<string,mixed>>}> */
    public static function visivel(string $path): array
    {
        $out = [];
        foreach (self::definicao() as $grupo) {
            $itens = [];
            foreach ($grupo['itens'] as $item) {
                if (!Auth::canAny((array) $item['perm'])) {
                    continue;
                }
                $item['is_active'] = self::ativo($item, $path);
                $itens[] = $item;
            }
            if ($itens) {
                $out[] = ['grupo' => $grupo['grupo'], 'itens' => $itens];
            }
        }
        return $out;
    }

    /** @param array<string,mixed> $item */
    private static function ativo(array $item, string $path): bool
    {
        $patterns = $item['ativo'] ?? [$item['url']];
        foreach ($patterns as $p) {
            if (str_starts_with($p, '=')) {
                if ($path === substr($p, 1)) {
                    return true;
                }
            } elseif ($path === $p || str_starts_with($path, rtrim($p, '/') . '/')) {
                return true;
            }
        }
        return false;
    }

    /**
     * Atalhos de criação rápida (botão "+ Novo" do topo).
     * @return list<array{rotulo:string,url:string,icone:string,atalho?:string}>
     */
    public static function criarRapido(): array
    {
        $all = [
            ['rotulo' => 'Venda no PDV', 'url' => '/pdv', 'icone' => 'cash', 'perm' => 'pdv.operar'],
            ['rotulo' => 'Orçamento / pedido', 'url' => '/vendas/nova', 'icone' => 'cart', 'perm' => 'vendas.criar'],
            ['rotulo' => 'Cliente', 'url' => '/cadastros/clientes/novo', 'icone' => 'user', 'perm' => 'clientes.editar'],
            ['rotulo' => 'Produto', 'url' => '/cadastros/produtos/novo', 'icone' => 'box', 'perm' => 'produtos.editar'],
            ['rotulo' => 'Pedido de compra', 'url' => '/compras/nova', 'icone' => 'truck', 'perm' => 'compras.criar'],
            ['rotulo' => 'Importar XML de NF-e', 'url' => '/compras/importar-xml', 'icone' => 'upload', 'perm' => 'compras.receber'],
            ['rotulo' => 'Conta a receber', 'url' => '/financeiro/receber/novo', 'icone' => 'trending-up', 'perm' => 'financeiro.lancar'],
            ['rotulo' => 'Conta a pagar', 'url' => '/financeiro/pagar/novo', 'icone' => 'trending-down', 'perm' => 'financeiro.lancar'],
            ['rotulo' => 'Oportunidade (CRM)', 'url' => '/crm/nova', 'icone' => 'target', 'perm' => 'crm.editar'],
        ];
        return array_values(array_filter($all, static fn (array $i): bool => Auth::can($i['perm'])));
    }
}

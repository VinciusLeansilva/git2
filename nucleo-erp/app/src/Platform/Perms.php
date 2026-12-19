<?php

declare(strict_types=1);

namespace Erp\Platform;

/**
 * Catálogo de permissões e perfis padrão.
 *
 * Uma permissão é "modulo.acao". Perfis guardam uma lista JSON de permissões; "*" concede tudo
 * e "modulo.*" concede todas as ações de um módulo.
 */
final class Perms
{
    /** @var array<string,array<string,string>> grupo => [permissão => descrição] */
    public const CATALOGO = [
        'Painel e relatórios' => [
            'painel.ver' => 'Ver o painel com indicadores do dia',
            'relatorios.ver' => 'Ver relatórios gerenciais e exportações',
        ],
        'Cadastros' => [
            'cadastros.ver' => 'Consultar cadastros',
            'clientes.editar' => 'Criar e editar clientes',
            'fornecedores.editar' => 'Criar e editar fornecedores',
            'produtos.editar' => 'Criar e editar produtos, preços e categorias',
            'produtos.ver_custos' => 'Ver custo médio e margem dos produtos',
            'cadastros.editar' => 'Editar tabelas auxiliares (formas de pagamento, depósitos, unidades...)',
        ],
        'Vendas e PDV' => [
            'vendas.ver' => 'Consultar orçamentos e pedidos',
            'vendas.criar' => 'Criar orçamentos e pedidos',
            'vendas.todas' => 'Ver vendas de todos os vendedores',
            'vendas.faturar' => 'Faturar pedidos (baixa estoque e gera contas a receber)',
            'vendas.cancelar' => 'Cancelar vendas faturadas (estorno)',
            'vendas.desconto_livre' => 'Conceder desconto acima do limite',
            'pdv.operar' => 'Operar a frente de caixa (PDV)',
            'pdv.gerenciar' => 'Gerenciar caixas de outros operadores',
            'crm.ver' => 'Ver funil de oportunidades e atividades',
            'crm.editar' => 'Criar e mover oportunidades',
        ],
        'Produção' => [
            'producao.ver' => 'Consultar ordens de produção, programação e carga de máquinas',
            'producao.editar' => 'Criar, programar e encerrar ordens de produção',
            'producao.apontar' => 'Apontar horas de máquina e mão de obra e consumo de material',
            'producao.custos' => 'Ver custo-hora dos recursos e custo real das ordens',
        ],
        'Compras e estoque' => [
            'compras.ver' => 'Consultar pedidos de compra',
            'compras.criar' => 'Criar pedidos de compra',
            'compras.aprovar' => 'Aprovar pedidos de compra',
            'compras.receber' => 'Receber mercadorias e importar XML de NF-e',
            'estoque.ver' => 'Consultar saldos e movimentações',
            'estoque.movimentar' => 'Ajustar, transferir e lançar movimentações',
            'estoque.inventario' => 'Executar inventário',
        ],
        'Financeiro' => [
            'financeiro.ver' => 'Consultar contas a pagar e a receber',
            'financeiro.lancar' => 'Lançar e editar títulos',
            'financeiro.baixar' => 'Baixar (liquidar) títulos',
            'financeiro.estornar' => 'Estornar lançamentos e baixas',
            'financeiro.conciliar' => 'Importar extratos e conciliar',
            'financeiro.contas' => 'Gerenciar contas bancárias e caixas',
        ],
        'Controladoria' => [
            'controladoria.ver' => 'Ver DRE, DFC, indicadores e orçado x realizado',
            'controladoria.todos_centros' => 'Ver todos os centros de custo (sem isso, só os que gerencia)',
            'controladoria.orcamento' => 'Elaborar orçamento',
            'controladoria.aprovar' => 'Aprovar despesas acima do orçamento',
            'controladoria.plano_contas' => 'Manter plano de contas e centros de custo',
            'controladoria.fechar' => 'Fechar períodos contábeis',
        ],
        'Fiscal' => [
            'fiscal.ver' => 'Consultar notas fiscais',
            'fiscal.emitir' => 'Emitir e assinar NF-e',
            'fiscal.cancelar' => 'Cancelar/inutilizar NF-e',
            'fiscal.configurar' => 'Configurar certificado digital e tributação',
        ],
        'Patrimônio' => [
            'patrimonio.ver' => 'Consultar bens e ferramentas',
            'patrimonio.editar' => 'Cadastrar bens, empréstimos, manutenções e depreciação',
        ],
        'Administração' => [
            'admin.usuarios' => 'Gerenciar usuários e perfis',
            'admin.empresas' => 'Gerenciar empresas e filiais',
            'admin.configuracoes' => 'Alterar configurações do sistema',
            'admin.auditoria' => 'Consultar e verificar a trilha de auditoria',
        ],
    ];

    /** @var array<string,array{nome:string,descricao:string,permissoes:list<string>}> */
    public const PERFIS_PADRAO = [
        'ADMINISTRADOR' => [
            'nome' => 'Administrador',
            'descricao' => 'Acesso total, inclusive usuários, empresas e configurações.',
            'permissoes' => ['*'],
        ],
        'CONTROLLER' => [
            'nome' => 'Controller',
            'descricao' => 'Controladoria e financeiro completos; consulta os demais módulos.',
            'permissoes' => [
                'painel.ver', 'relatorios.ver', 'cadastros.ver', 'clientes.editar', 'fornecedores.editar', 'produtos.ver_custos',
                'vendas.ver', 'vendas.todas', 'compras.ver', 'estoque.ver', 'financeiro.*', 'controladoria.*',
                'fiscal.ver', 'patrimonio.*', 'crm.ver', 'admin.auditoria', 'producao.ver', 'producao.custos',
            ],
        ],
        'GESTOR_AREA' => [
            'nome' => 'Gestor de Área',
            'descricao' => 'Acompanha e orça os centros de custo que gerencia.',
            'permissoes' => [
                'painel.ver', 'relatorios.ver', 'cadastros.ver', 'controladoria.ver', 'controladoria.orcamento',
                'financeiro.ver', 'compras.ver', 'compras.criar', 'estoque.ver', 'patrimonio.ver', 'producao.ver',
            ],
        ],
        'VISUALIZADOR' => [
            'nome' => 'Visualizador',
            'descricao' => 'Somente leitura (diretoria, auditoria externa).',
            'permissoes' => [
                'painel.ver', 'relatorios.ver', 'cadastros.ver', 'vendas.ver', 'vendas.todas', 'crm.ver', 'compras.ver',
                'estoque.ver', 'financeiro.ver', 'controladoria.ver', 'controladoria.todos_centros', 'fiscal.ver', 'patrimonio.ver',
                'producao.ver',
            ],
        ],
        'VENDEDOR' => [
            'nome' => 'Vendedor',
            'descricao' => 'Orçamentos, pedidos, PDV e CRM.',
            'permissoes' => [
                'painel.ver', 'cadastros.ver', 'clientes.editar', 'vendas.ver', 'vendas.criar', 'pdv.operar',
                'crm.ver', 'crm.editar', 'estoque.ver',
            ],
        ],
        'FINANCEIRO' => [
            'nome' => 'Financeiro',
            'descricao' => 'Contas a pagar e receber, baixas e conciliação bancária.',
            'permissoes' => [
                'painel.ver', 'relatorios.ver', 'cadastros.ver', 'clientes.editar', 'fornecedores.editar',
                'financeiro.ver', 'financeiro.lancar', 'financeiro.baixar', 'financeiro.conciliar', 'vendas.ver', 'vendas.todas',
                'compras.ver', 'fiscal.ver', 'controladoria.todos_centros',
            ],
        ],
        'ESTOQUISTA' => [
            'nome' => 'Estoquista',
            'descricao' => 'Recebimento, movimentação e inventário.',
            'permissoes' => [
                'painel.ver', 'cadastros.ver', 'produtos.editar', 'estoque.*', 'compras.ver', 'compras.receber', 'vendas.ver', 'vendas.todas',
            ],
        ],
        'PRODUCAO' => [
            'nome' => 'Encarregado de produção',
            'descricao' => 'Ordens de produção, programação de máquinas, apontamentos, consumo de material e ferramentas.',
            'permissoes' => [
                'painel.ver', 'cadastros.ver', 'producao.*', 'estoque.ver', 'estoque.movimentar', 'compras.ver', 'compras.criar',
                'vendas.ver', 'vendas.todas', 'patrimonio.*',
            ],
        ],
        'OPERADOR' => [
            'nome' => 'Operador de máquina',
            'descricao' => 'Aponta horas e consumo nas ordens em que trabalha e retira ferramentas.',
            'permissoes' => ['producao.ver', 'producao.apontar', 'patrimonio.ver'],
        ],
        'COMPRADOR' => [
            'nome' => 'Comprador',
            'descricao' => 'Cotação, pedidos de compra e cadastro de fornecedores.',
            'permissoes' => [
                'painel.ver', 'relatorios.ver', 'cadastros.ver', 'fornecedores.editar', 'produtos.editar', 'produtos.ver_custos',
                'compras.*', 'estoque.ver', 'financeiro.ver',
            ],
        ],
    ];

    /** @return list<string> */
    public static function todas(): array
    {
        $all = [];
        foreach (self::CATALOGO as $perms) {
            foreach (array_keys($perms) as $p) {
                $all[] = $p;
            }
        }
        return $all;
    }

    public static function descricao(string $perm): string
    {
        foreach (self::CATALOGO as $perms) {
            if (isset($perms[$perm])) {
                return $perms[$perm];
            }
        }
        return $perm;
    }

    /** @param list<string> $granted */
    public static function grants(array $granted, string $perm): bool
    {
        if (in_array('*', $granted, true) || in_array($perm, $granted, true)) {
            return true;
        }
        $dot = strpos($perm, '.');
        return $dot !== false && in_array(substr($perm, 0, $dot) . '.*', $granted, true);
    }

    /**
     * Normaliza uma lista vinda de formulário: só permissões conhecidas, curingas de módulo e "*".
     * @param array<mixed> $input
     * @return list<string>
     */
    public static function sanitize(array $input): array
    {
        $known = self::todas();
        $modules = array_unique(array_map(static fn (string $p): string => substr($p, 0, (int) strpos($p, '.')) . '.*', $known));
        $out = [];
        foreach ($input as $p) {
            $p = (string) $p;
            if ($p === '*' || in_array($p, $known, true) || in_array($p, $modules, true)) {
                $out[] = $p;
            }
        }
        $out = array_values(array_unique($out));
        sort($out);
        return $out;
    }
}

<?php

declare(strict_types=1);

namespace Erp\Domain;

use Erp\Core\DB;
use Erp\Core\HttpException;
use Erp\Core\ValidationException;
use Erp\Platform\Empresa;

/**
 * Plano de contas gerencial (da matriz). Contas com "papel" são usadas pelos lançamentos
 * automáticos (CMV, receita de vendas, juros...). O papel é único por matriz.
 */
final class PlanoContas
{
    public const TIPOS = [
        'RECEITA' => 'Receita',
        'DEDUCAO' => 'Dedução da receita',
        'CUSTO_VARIAVEL' => 'Custo variável',
        'DESPESA_VARIAVEL' => 'Despesa variável',
        'DESPESA_FIXA' => 'Despesa fixa',
        'DEPRECIACAO' => 'Depreciação e amortização',
        'RECEITA_FINANCEIRA' => 'Receita financeira',
        'DESPESA_FINANCEIRA' => 'Despesa financeira',
        'IMPOSTO_LUCRO' => 'IR e CSLL',
        'INVESTIMENTO' => 'Investimento',
        'NAO_OPERACIONAL' => 'Não operacional',
        'PATRIMONIAL' => 'Patrimonial (fora da DRE)',
    ];

    /** Tipos de conta que, lançados a débito, consomem orçamento. */
    public const TIPOS_DESPESA = ['DEDUCAO', 'CUSTO_VARIAVEL', 'DESPESA_VARIAVEL', 'DESPESA_FIXA', 'DEPRECIACAO', 'DESPESA_FINANCEIRA', 'IMPOSTO_LUCRO', 'INVESTIMENTO'];

    public const PAPEIS = [
        'receita_vendas' => 'Receita de venda de mercadorias',
        'receita_servicos' => 'Receita de serviços',
        'impostos_vendas' => 'Impostos sobre vendas',
        'devolucoes' => 'Devoluções e cancelamentos',
        'cmv' => 'Custo das mercadorias vendidas (CMV)',
        'comissoes' => 'Comissões sobre vendas',
        'taxas_cartao' => 'Taxas de cartão e meios de pagamento',
        'fretes_vendas' => 'Fretes sobre vendas',
        'juros_recebidos' => 'Juros e multas recebidos',
        'descontos_obtidos' => 'Descontos obtidos',
        'juros_pagos' => 'Juros e multas pagos',
        'descontos_concedidos' => 'Descontos concedidos',
        'tarifas_bancarias' => 'Tarifas bancárias',
        'perdas_estoque' => 'Perdas e quebras de estoque',
        'sobras_estoque' => 'Sobras de estoque',
        'quebra_caixa' => 'Diferenças de caixa',
        'depreciacao' => 'Depreciação',
        'clientes' => 'Clientes — vendas a receber',
        'estoque_compras' => 'Compras para estoque',
        'impostos_recolher' => 'Impostos a recolher',
        'comissoes_pagar' => 'Comissões a pagar',
        'imobilizado' => 'Aquisição de imobilizado',
        'emprestimos' => 'Empréstimos e financiamentos',
        'aportes' => 'Aportes de sócios',
        'distribuicao_lucros' => 'Distribuição de lucros',
    ];

    /** @var array<string,int> */
    private static array $cache = [];

    /** Id da conta com o papel informado na matriz da empresa. Lança erro explicativo se não existir. */
    public static function papel(string $papel, ?int $empresaId = null): int
    {
        $id = self::papelOuNull($papel, $empresaId);
        if ($id === null) {
            throw new HttpException(409, sprintf(
                'Não há conta gerencial configurada para "%s". Defina-a em Controladoria › Plano de contas (campo "Função automática").',
                self::PAPEIS[$papel] ?? $papel
            ));
        }
        return $id;
    }

    public static function papelOuNull(string $papel, ?int $empresaId = null): ?int
    {
        $raiz = Empresa::raiz($empresaId);
        $key = $raiz . '|' . $papel;
        if (!isset(self::$cache[$key])) {
            $id = DB::val('SELECT id FROM plano_contas WHERE empresa_id = ? AND papel = ? AND ativo = 1', [$raiz, $papel]);
            if (!$id) {
                return null;
            }
            self::$cache[$key] = (int) $id;
        }
        return self::$cache[$key];
    }

    public static function limparCache(): void
    {
        self::$cache = [];
    }

    /**
     * Valida que a conta aceita lançamentos da empresa: analítica, ativa e do plano da matriz.
     * @return array<string,mixed>
     */
    public static function lancavel(int $id, int $empresaId, string $campo = 'plano_conta_id'): array
    {
        $c = DB::one('SELECT * FROM plano_contas WHERE id = ?', [$id]);
        if (!$c || (int) $c['empresa_id'] !== Empresa::raiz($empresaId)) {
            throw ValidationException::one($campo, 'Conta gerencial inválida para esta empresa.');
        }
        if (!(int) $c['ativo']) {
            throw ValidationException::one($campo, 'A conta "' . $c['codigo'] . ' ' . $c['nome'] . '" está inativa.');
        }
        if (!(int) $c['analitica']) {
            throw ValidationException::one($campo, 'A conta "' . $c['codigo'] . ' ' . $c['nome'] . '" é sintética (agrupadora); escolha uma conta analítica.');
        }
        return $c;
    }

    /**
     * Contas analíticas para selects, agrupadas pelo nome da conta-pai.
     * @param list<string>|null $tipos
     * @return list<array<string,mixed>>
     */
    public static function analiticas(?int $empresaId = null, ?array $tipos = null): array
    {
        $raiz = Empresa::raiz($empresaId);
        $sql = 'SELECT c.id, c.codigo, c.nome, c.tipo, c.papel, p.nome AS grupo FROM plano_contas c
                LEFT JOIN plano_contas p ON p.id = c.parent_id
                WHERE c.empresa_id = ? AND c.ativo = 1 AND c.analitica = 1';
        $params = [$raiz];
        if ($tipos) {
            $sql .= ' AND c.tipo IN (' . DB::in($tipos) . ')';
            array_push($params, ...$tipos);
        }
        return DB::all($sql . ' ORDER BY c.codigo', $params);
    }

    /**
     * Árvore completa ordenada por código, com nível de indentação.
     * @return list<array<string,mixed>>
     */
    public static function arvore(?int $empresaId = null, bool $incluirInativas = true): array
    {
        $raiz = Empresa::raiz($empresaId);
        $rows = DB::all(
            'SELECT * FROM plano_contas WHERE empresa_id = ?' . ($incluirInativas ? '' : ' AND ativo = 1') . ' ORDER BY codigo',
            [$raiz]
        );
        foreach ($rows as &$r) {
            $r['nivel'] = substr_count((string) $r['codigo'], '.');
        }
        return $rows;
    }

    /** Sugere o próximo código filho (ex.: 3.1 → 3.1.4). */
    public static function proximoCodigo(?int $parentId, ?int $empresaId = null): string
    {
        $raiz = Empresa::raiz($empresaId);
        if ($parentId === null) {
            $codigos = DB::col("SELECT codigo FROM plano_contas WHERE empresa_id = ? AND parent_id IS NULL", [$raiz]);
            $max = 0;
            foreach ($codigos as $c) {
                $max = max($max, (int) $c);
            }
            return (string) ($max + 1);
        }
        $pai = (string) DB::val('SELECT codigo FROM plano_contas WHERE id = ? AND empresa_id = ?', [$parentId, $raiz]);
        $codigos = DB::col('SELECT codigo FROM plano_contas WHERE parent_id = ?', [$parentId]);
        $max = 0;
        foreach ($codigos as $c) {
            $parts = explode('.', (string) $c);
            $max = max($max, (int) end($parts));
        }
        return $pai . '.' . ($max + 1);
    }
}

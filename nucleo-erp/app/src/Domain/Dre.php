<?php

declare(strict_types=1);

namespace Erp\Domain;

use Erp\Core\DB;
use Erp\Platform\Auth;
use Erp\Platform\Empresa;
use Erp\Support\Dec;

/**
 * DRE gerencial pelo regime de competência, com margem de contribuição, EBITDA e ponto de
 * equilíbrio. Valores com sinal econômico: receitas positivas, custos e despesas negativos.
 */
final class Dre
{
    /** Estrutura: chave => [rótulo, tipos de conta (grupo) ou fórmula (subtotal)]. */
    public const ESTRUTURA = [
        'receita_bruta' => ['Receita bruta', ['RECEITA']],
        'deducoes' => ['(−) Deduções e impostos sobre vendas', ['DEDUCAO']],
        'receita_liquida' => ['= Receita líquida', '+receita_bruta +deducoes'],
        'custos_variaveis' => ['(−) Custos de produção e CPV', ['CUSTO_VARIAVEL']],
        'despesas_variaveis' => ['(−) Despesas variáveis', ['DESPESA_VARIAVEL']],
        'margem_contribuicao' => ['= Margem de contribuição', '+receita_liquida +custos_variaveis +despesas_variaveis'],
        'despesas_fixas' => ['(−) Despesas fixas', ['DESPESA_FIXA']],
        'ebitda' => ['= EBITDA', '+margem_contribuicao +despesas_fixas'],
        'depreciacao' => ['(−) Depreciação e amortização', ['DEPRECIACAO']],
        'ebit' => ['= Resultado operacional (EBIT)', '+ebitda +depreciacao'],
        'receitas_financeiras' => ['(+) Receitas financeiras', ['RECEITA_FINANCEIRA']],
        'despesas_financeiras' => ['(−) Despesas financeiras', ['DESPESA_FINANCEIRA']],
        'nao_operacional' => ['(±) Resultado não operacional', ['NAO_OPERACIONAL']],
        'lair' => ['= Resultado antes do IR e CSLL', '+ebit +receitas_financeiras +despesas_financeiras +nao_operacional'],
        'ir_csll' => ['(−) IR e CSLL', ['IMPOSTO_LUCRO']],
        'lucro_liquido' => ['= Lucro líquido', '+lair +ir_csll'],
        'investimentos' => ['(−) Investimentos', ['INVESTIMENTO']],
        'resultado_caixa' => ['= Resultado após investimentos', '+lucro_liquido +investimentos'],
    ];

    /**
     * @param array{de:string,ate:string,empresas?:list<int>|null,centros?:list<int>|null,unidade_id?:int|null} $f
     * @return array<string,mixed>
     */
    public static function gerar(array $f, bool $comparar = false): array
    {
        $dados = self::dados($f);
        $porConta = [];
        foreach ($dados as $r) {
            $porConta[$r['id']] = ($porConta[$r['id']] ?? 0) + $r['valor'];
        }
        $res = self::montar($porConta);
        $res['periodo'] = ['de' => $f['de'], 'ate' => $f['ate']];
        if ($comparar) {
            $dias = (int) ((strtotime($f['ate']) - strtotime($f['de'])) / 86400) + 1;
            $antF = $f;
            [$antF['de'], $antF['ate']] = self::periodoAnterior($f['de'], $f['ate']);
            $ant = self::gerar($antF);
            $res['anterior'] = ['periodo' => $ant['periodo'], 'totais' => $ant['totais'], 'indicadores' => $ant['indicadores']];
            foreach ($res['linhas'] as &$l) {
                $a = $ant['totais'][$l['chave']] ?? 0;
                $l['anterior'] = $a;
                $l['ah'] = $a !== 0 ? Dec::mulDiv($l['valor'] - $a, 1_000_000, abs($a)) : null;
            }
            unset($l, $dias);
        }
        return $res;
    }

    /**
     * DRE mês a mês do ano (colunas 1..12 e total).
     * @param array{empresas?:list<int>|null,centros?:list<int>|null,unidade_id?:int|null} $f
     * @return array<string,mixed>
     */
    public static function mensal(int $ano, array $f = []): array
    {
        $f['de'] = sprintf('%04d-01-01', $ano);
        $f['ate'] = sprintf('%04d-12-31', $ano);
        $dados = self::dados($f, true);
        $porMes = array_fill(1, 12, []);
        foreach ($dados as $r) {
            $porMes[$r['mes']][$r['id']] = ($porMes[$r['mes']][$r['id']] ?? 0) + $r['valor'];
        }
        $meses = [];
        $total = [];
        for ($m = 1; $m <= 12; $m++) {
            $meses[$m] = self::montar($porMes[$m]);
            foreach ($porMes[$m] as $id => $v) {
                $total[$id] = ($total[$id] ?? 0) + $v;
            }
        }
        $geral = self::montar($total);
        foreach ($geral['linhas'] as $i => &$l) {
            $l['meses'] = [];
            for ($m = 1; $m <= 12; $m++) {
                $l['meses'][$m] = $meses[$m]['linhas'][$i]['valor'];
            }
            foreach ($l['contas'] as $j => &$c) {
                $c['meses'] = [];
                for ($m = 1; $m <= 12; $m++) {
                    $c['meses'][$m] = $porMes[$m][$c['id']] ?? 0;
                }
            }
        }
        unset($l, $c);
        $geral['ano'] = $ano;
        $geral['indicadores_mes'] = array_map(static fn (array $x): array => $x['indicadores'], $meses);
        return $geral;
    }

    /**
     * Soma por conta (e mês) das contribuições ao resultado.
     * @return list<array{id:int,mes:int,valor:int}>
     */
    private static function dados(array $f, bool $porMes = false): array
    {
        $empresas = $f['empresas'] ?? null;
        $empresas = $empresas ?: Empresa::grupo();
        $params = $empresas;
        $sql = "SELECT l.plano_conta_id AS id, " . ($porMes ? 'MONTH(l.data_competencia)' : '0') . " AS mes,
                       SUM(CASE WHEN l.natureza = 'C' THEN 1 ELSE -1 END * l.sinal * r.valor) AS v
                FROM lancamentos l
                JOIN lancamentos_rateio r ON r.lancamento_id = l.id
                JOIN plano_contas pc ON pc.id = l.plano_conta_id
                WHERE l.empresa_id IN (" . DB::in($empresas) . ") AND l.status <> 'CANCELADO'
                  AND l.data_competencia BETWEEN ? AND ? AND pc.tipo <> 'PATRIMONIAL'";
        $params[] = $f['de'];
        $params[] = $f['ate'];
        $centros = self::centros($f['centros'] ?? null);
        if ($centros !== null) {
            $sql .= ' AND r.centro_custo_id IN (' . DB::in($centros) . ')';
            array_push($params, ...$centros);
        }
        if (!empty($f['unidade_id'])) {
            $sql .= ' AND r.unidade_id = ?';
            $params[] = (int) $f['unidade_id'];
        }
        $sql .= ' GROUP BY l.plano_conta_id' . ($porMes ? ', MONTH(l.data_competencia)' : '');
        return array_map(static fn (array $r): array => ['id' => (int) $r['id'], 'mes' => (int) $r['mes'], 'valor' => Dec::cents((string) $r['v'])], DB::all($sql, $params));
    }

    /** Centros filtrados pelo que o usuário pode ver (gestor de área). @return list<int>|null */
    public static function centros(?array $pedidos): ?array
    {
        $permitidos = Auth::centrosPermitidos();
        $pedidos = $pedidos ? array_values(array_unique(array_map('intval', $pedidos))) : null;
        if ($pedidos !== null) {
            $exp = [];
            foreach ($pedidos as $id) {
                $exp = array_merge($exp, CentrosCusto::descendentes($id));
            }
            $pedidos = array_values(array_unique($exp));
        }
        if ($permitidos === null) {
            return $pedidos;
        }
        $r = $pedidos === null ? $permitidos : array_values(array_intersect($pedidos, $permitidos));
        return $r ?: [0];
    }

    /**
     * @param array<int,int> $porConta conta => valor
     * @return array{linhas:list<array<string,mixed>>,totais:array<string,int>,indicadores:array<string,int|null>}
     */
    private static function montar(array $porConta): array
    {
        static $contas = null;
        $raiz = Empresa::raiz();
        if ($contas === null || ($contas['_raiz'] ?? 0) !== $raiz) {
            $contas = ['_raiz' => $raiz];
            foreach (DB::all('SELECT id, codigo, nome, tipo, parent_id FROM plano_contas WHERE empresa_id = ? ORDER BY codigo', [$raiz]) as $c) {
                $contas[(int) $c['id']] = $c;
            }
        }
        $totais = [];
        $linhas = [];
        foreach (self::ESTRUTURA as $chave => [$rotulo, $regra]) {
            if (is_array($regra)) {
                $itens = [];
                $soma = 0;
                foreach ($porConta as $id => $v) {
                    $c = $contas[$id] ?? null;
                    if ($c && in_array($c['tipo'], $regra, true) && $v !== 0) {
                        $itens[] = ['id' => $id, 'codigo' => $c['codigo'], 'nome' => $c['nome'], 'valor' => $v];
                        $soma += $v;
                    }
                }
                usort($itens, static fn (array $a, array $b): int => strnatcmp((string) $a['codigo'], (string) $b['codigo']));
                $totais[$chave] = $soma;
                $linhas[] = ['chave' => $chave, 'rotulo' => $rotulo, 'tipo' => 'grupo', 'valor' => $soma, 'contas' => $itens];
            } else {
                $soma = 0;
                foreach (explode(' ', $regra) as $termo) {
                    $sinal = $termo[0] === '-' ? -1 : 1;
                    $soma += $sinal * ($totais[substr($termo, 1)] ?? 0);
                }
                $totais[$chave] = $soma;
                $linhas[] = ['chave' => $chave, 'rotulo' => $rotulo, 'tipo' => 'subtotal', 'valor' => $soma, 'contas' => []];
            }
        }
        $rl = $totais['receita_liquida'];
        foreach ($linhas as &$l) {
            $l['av'] = $rl !== 0 ? Dec::mulDiv($l['valor'], 1_000_000, $rl) : null;
            foreach ($l['contas'] as &$c) {
                $c['av'] = $rl !== 0 ? Dec::mulDiv($c['valor'], 1_000_000, $rl) : null;
            }
            unset($c);
        }
        unset($l);
        return ['linhas' => $linhas, 'totais' => $totais, 'indicadores' => self::indicadores($totais)];
    }

    /**
     * @param array<string,int> $t
     * @return array<string,int|null> percentuais em escala 4 (100% = 1.000.000), valores em centavos
     */
    public static function indicadores(array $t): array
    {
        $rl = $t['receita_liquida'] ?? 0;
        $mc = $t['margem_contribuicao'] ?? 0;
        $pct = static fn (int $v): ?int => $rl !== 0 ? Dec::mulDiv($v, 1_000_000, $rl) : null;
        $mcPct = $pct($mc);
        $fixos = -(($t['despesas_fixas'] ?? 0) + ($t['depreciacao'] ?? 0));
        $fixosFin = -($t['despesas_fixas'] ?? 0);
        $pe = $mcPct !== null && $mcPct > 0 ? Dec::mulDiv(max(0, $fixos), 1_000_000, $mcPct) : null;
        $peFin = $mcPct !== null && $mcPct > 0 ? Dec::mulDiv(max(0, $fixosFin), 1_000_000, $mcPct) : null;
        return [
            'margem_contribuicao_pct' => $mcPct,
            'margem_ebitda' => $pct($t['ebitda'] ?? 0),
            'margem_operacional' => $pct($t['ebit'] ?? 0),
            'margem_liquida' => $pct($t['lucro_liquido'] ?? 0),
            'ponto_equilibrio' => $pe,
            'ponto_equilibrio_financeiro' => $peFin,
            'margem_seguranca' => $pe !== null && $rl > 0 ? Dec::mulDiv($rl - $pe, 1_000_000, $rl) : null,
            'cmv_pct' => $pct(-($t['custos_variaveis'] ?? 0)),
        ];
    }

    /** Período imediatamente anterior com a mesma duração (meses cheios viram mês anterior). @return array{0:string,1:string} */
    public static function periodoAnterior(string $de, string $ate): array
    {
        $mesCheio = substr($de, 8, 2) === '01' && $ate === date('Y-m-t', (int) strtotime($de));
        if ($mesCheio) {
            $ini = date('Y-m-01', (int) strtotime($de . ' -1 month'));
            return [$ini, date('Y-m-t', (int) strtotime($ini))];
        }
        $anoCheio = substr($de, 5, 5) === '01-01' && substr($ate, 5, 5) === '12-31' && substr($de, 0, 4) === substr($ate, 0, 4);
        if ($anoCheio) {
            $a = (int) substr($de, 0, 4) - 1;
            return ["$a-01-01", "$a-12-31"];
        }
        $dias = (int) round((strtotime($ate) - strtotime($de)) / 86400) + 1;
        $fim = date('Y-m-d', (int) strtotime($de . ' -1 day'));
        $ini = date('Y-m-d', (int) strtotime($fim . ' -' . ($dias - 1) . ' days'));
        return [$ini, $fim];
    }

    /** Papéis da conta de custo variável que formam o grupo "custos de produção" da ferramentaria. */
    public const PAPEIS_PRODUCAO = ['materia_prima', 'servicos_terceiros_producao', 'insumos_producao'];

    /** Papéis que não entram no custo de conversão de um centro (materiais diretos, CPV e estoque). */
    public const PAPEIS_FORA_CONVERSAO = ['materia_prima', 'insumos_producao', 'servicos_terceiros_producao', 'cmv', 'perdas_estoque', 'sobras_estoque', 'imobilizado'];

    public const REGIMES = ['competencia' => 'Competência', 'caixa' => 'Caixa'];

    /**
     * Relatório da DRE gerencial para a tela: colunas mensais lado a lado, total, análise vertical
     * (% da receita líquida), comparativo com o período anterior (ou o mesmo período do ano anterior)
     * e com o orçado da versão vigente. Linhas: estrutura da DRE → subgrupo (conta sintética ou,
     * nos custos variáveis, "custos de produção" × "CPV e estoque") → conta analítica.
     *
     * @param array{de:string,ate:string,regime?:string,comparar?:string,empresas?:list<int>|null,centros?:list<int>|null,unidade_id?:int|null} $f
     * @return array<string,mixed>
     */
    public static function relatorio(array $f): array
    {
        $regime = ($f['regime'] ?? 'competencia') === 'caixa' ? 'caixa' : 'competencia';
        $meses = Dfc::meses($f['de'], $f['ate']);
        $porMes = array_fill_keys($meses, []);
        $total = [];
        foreach (self::movimentos($f, $regime, true) as $r) {
            $porMes[$r['ym']][$r['id']] = ($porMes[$r['ym']][$r['id']] ?? 0) + $r['valor'];
            $total[$r['id']] = ($total[$r['id']] ?? 0) + $r['valor'];
        }
        [$antDe, $antAte] = ($f['comparar'] ?? 'anterior') === 'ano_anterior' ? self::anoAnterior($f['de'], $f['ate']) : self::periodoComparavel($f['de'], $f['ate']);
        $fa = $f;
        $fa['de'] = $antDe;
        $fa['ate'] = $antAte;
        $anterior = [];
        foreach (self::movimentos($fa, $regime, false) as $r) {
            $anterior[$r['id']] = ($anterior[$r['id']] ?? 0) + $r['valor'];
        }
        $mesesCheios = substr($f['de'], 8, 2) === '01' && $f['ate'] === date('Y-m-t', (int) strtotime($f['ate']));
        $orcado = $mesesCheios ? Orcamento::previstoPorConta($meses, self::centros($f['centros'] ?? null)) : null;

        $base = self::montar($total);
        $colunas = [];
        foreach ($meses as $ym) {
            $colunas[$ym] = self::montar($porMes[$ym]);
        }
        $ant = self::montar($anterior);
        $orc = $orcado !== null ? self::montar($orcado) : null;
        $info = self::infoContas();
        $rl = $base['totais']['receita_liquida'];
        $pct = static fn (int $v): ?int => $rl !== 0 ? Dec::mulDiv($v, 1_000_000, $rl) : null;
        $var = static fn (int $real, ?int $ref): ?int => $ref !== null && $ref !== 0 ? Dec::mulDiv($real - $ref, 1_000_000, abs($ref)) : null;

        $linhas = [];
        foreach ($base['linhas'] as $i => $l) {
            $item = [
                'chave' => $l['chave'], 'rotulo' => $l['rotulo'], 'tipo' => $l['tipo'], 'valor' => $l['valor'], 'av' => $l['av'],
                'meses' => [], 'anterior' => $ant['linhas'][$i]['valor'], 'orcado' => $orc !== null ? $orc['linhas'][$i]['valor'] : null,
                'subgrupos' => [],
            ];
            foreach ($meses as $ym) {
                $item['meses'][$ym] = $colunas[$ym]['linhas'][$i]['valor'];
            }
            $item['ah'] = $var($item['valor'], $item['anterior']);
            $item['var_orcado'] = $var($item['valor'], $item['orcado']);
            if ($l['tipo'] === 'grupo') {
                // Contas com movimento no período, no anterior ou com orçado.
                $ids = array_unique(array_merge(
                    array_column($l['contas'], 'id'),
                    array_column($ant['linhas'][$i]['contas'], 'id'),
                    $orc !== null ? array_column($orc['linhas'][$i]['contas'], 'id') : []
                ));
                $subs = [];
                foreach ($ids as $id) {
                    $c = $info[$id] ?? null;
                    if ($c === null) {
                        continue;
                    }
                    $conta = [
                        'id' => $id, 'codigo' => $c['codigo'], 'nome' => $c['nome'], 'valor' => $total[$id] ?? 0,
                        'meses' => [], 'anterior' => $anterior[$id] ?? 0, 'orcado' => $orcado !== null ? ($orcado[$id] ?? 0) : null,
                    ];
                    foreach ($meses as $ym) {
                        $conta['meses'][$ym] = $porMes[$ym][$id] ?? 0;
                    }
                    $conta['av'] = $pct($conta['valor']);
                    $conta['ah'] = $var($conta['valor'], $conta['anterior']);
                    $conta['var_orcado'] = $var($conta['valor'], $conta['orcado']);
                    [$sk, $srot, $sord] = self::subgrupo($c, $info);
                    $subs[$sk] ??= ['chave' => $sk, 'rotulo' => $srot, 'ordem' => $sord, 'valor' => 0, 'anterior' => 0, 'orcado' => $orcado !== null ? 0 : null,
                        'meses' => array_fill_keys($meses, 0), 'contas' => []];
                    $subs[$sk]['valor'] += $conta['valor'];
                    $subs[$sk]['anterior'] += $conta['anterior'];
                    if ($orcado !== null) {
                        $subs[$sk]['orcado'] += (int) $conta['orcado'];
                    }
                    foreach ($meses as $ym) {
                        $subs[$sk]['meses'][$ym] += $conta['meses'][$ym];
                    }
                    $subs[$sk]['contas'][] = $conta;
                }
                foreach ($subs as &$sg) {
                    usort($sg['contas'], static fn (array $a, array $b): int => strnatcmp((string) $a['codigo'], (string) $b['codigo']));
                    $sg['av'] = $pct($sg['valor']);
                    $sg['ah'] = $var($sg['valor'], $sg['anterior']);
                    $sg['var_orcado'] = $var($sg['valor'], $sg['orcado']);
                }
                unset($sg);
                uasort($subs, static fn (array $a, array $b): int => strnatcmp((string) $a['ordem'], (string) $b['ordem']));
                $item['subgrupos'] = array_values($subs);
            }
            $linhas[] = $item;
        }
        return [
            'de' => $f['de'], 'ate' => $f['ate'], 'regime' => $regime, 'meses' => $meses, 'linhas' => $linhas,
            'totais' => $base['totais'], 'indicadores' => $base['indicadores'],
            'anterior' => ['de' => $antDe, 'ate' => $antAte, 'totais' => $ant['totais']],
            'orcado' => $orc !== null ? ['totais' => $orc['totais']] : null,
            'meses_cheios' => $mesesCheios,
        ];
    }

    /**
     * Lançamentos que compõem o valor de uma conta na DRE (drill-down). A soma de "valor" das linhas
     * é exatamente o valor da conta na DRE com os mesmos filtros.
     *
     * @param array{de:string,ate:string,regime?:string,empresas?:list<int>|null,centros?:list<int>|null,unidade_id?:int|null} $f
     * @return array{conta:array<string,mixed>,linhas:list<array<string,mixed>>,total:int}
     */
    public static function lancamentos(array $f, int $contaId): array
    {
        $conta = DB::one('SELECT id, codigo, nome, tipo, papel, analitica FROM plano_contas WHERE id = ? AND empresa_id = ?', [$contaId, Empresa::raiz()]);
        if (!$conta) {
            throw new \Erp\Core\HttpException(404, 'Conta gerencial não encontrada.');
        }
        $regime = ($f['regime'] ?? 'competencia') === 'caixa' ? 'caixa' : 'competencia';
        $linhas = [];
        foreach (self::detalhes($f, $regime, $contaId) as $d) {
            $k = $d['chave'];
            if (!isset($linhas[$k])) {
                $linhas[$k] = $d;
                $linhas[$k]['centros'] = [];
                $linhas[$k]['valor'] = 0;
            }
            $linhas[$k]['valor'] += $d['valor'];
            $linhas[$k]['centros'][$d['centro']] = true;
        }
        $linhas = array_values(array_filter($linhas, static fn (array $l): bool => $l['valor'] !== 0));
        foreach ($linhas as &$l) {
            $l['centros'] = array_keys($l['centros']);
            sort($l['centros'], SORT_NATURAL);
        }
        unset($l);
        usort($linhas, static fn (array $a, array $b): int => [$a['data'], $a['id']] <=> [$b['data'], $b['id']]);
        return ['conta' => $conta, 'linhas' => $linhas, 'total' => array_sum(array_column($linhas, 'valor'))];
    }

    /**
     * Custo realizado de um centro de custo (e de seus descendentes) no intervalo, em centavos positivos,
     * pelo regime de competência, consolidado no grupo da empresa ativa e sem a restrição de centros do usuário
     * (leitura de domínio para outras frentes, p.ex. a produção sugerir o custo-hora das máquinas).
     *
     * Soma custos e despesas operacionais (custos variáveis, despesas variáveis, despesas fixas e depreciação):
     * débitos − créditos, com estornos. Com $somenteConversao = true (padrão) ficam de fora os materiais diretos
     * e o CPV (papéis em PAPEIS_FORA_CONVERSAO), que já entram no custo da ordem pela requisição — é o "custo de
     * conversão" do centro, base do custo por hora disponível.
     */
    public static function realizadoPorCentro(int $centroId, string $de, string $ate, bool $somenteConversao = true): int
    {
        $raiz = Empresa::raiz();
        $grupo = Empresa::grupo($raiz);
        $centros = CentrosCusto::descendentes($centroId);
        $tipos = ['CUSTO_VARIAVEL', 'DESPESA_VARIAVEL', 'DESPESA_FIXA', 'DEPRECIACAO'];
        $sql = "SELECT COALESCE(SUM(CASE WHEN l.natureza = 'D' THEN 1 ELSE -1 END * l.sinal * r.valor), 0)
                FROM lancamentos l JOIN lancamentos_rateio r ON r.lancamento_id = l.id JOIN plano_contas pc ON pc.id = l.plano_conta_id
                WHERE l.empresa_id IN (" . DB::in($grupo) . ") AND l.status <> 'CANCELADO' AND l.data_competencia BETWEEN ? AND ?
                  AND r.centro_custo_id IN (" . DB::in($centros) . ') AND pc.tipo IN (' . DB::in($tipos) . ')';
        $params = array_merge($grupo, [$de, $ate], $centros, $tipos);
        if ($somenteConversao) {
            $sql .= ' AND (pc.papel IS NULL OR pc.papel NOT IN (' . DB::in(self::PAPEIS_FORA_CONVERSAO) . '))';
            array_push($params, ...self::PAPEIS_FORA_CONVERSAO);
        }
        return Dec::cents((string) DB::val($sql, $params));
    }

    /**
     * Resultado por centro de custo analítico no intervalo (competência), respeitando os centros do usuário:
     * receitas, custos e despesas operacionais e o resultado de cada centro.
     * @param list<int>|null $empresas
     * @return list<array{id:int,codigo:string,nome:string,receitas:int,custos:int,resultado:int}>
     */
    public static function porCentro(string $de, string $ate, ?array $empresas = null): array
    {
        $empresas = $empresas ?: Empresa::grupo();
        $params = array_merge($empresas, [$de, $ate]);
        $sql = "SELECT r.centro_custo_id AS id,
                       SUM(CASE WHEN pc.tipo IN ('RECEITA','DEDUCAO') THEN (CASE WHEN l.natureza = 'C' THEN 1 ELSE -1 END) * l.sinal * r.valor ELSE 0 END) AS receitas,
                       SUM(CASE WHEN pc.tipo IN ('CUSTO_VARIAVEL','DESPESA_VARIAVEL','DESPESA_FIXA','DEPRECIACAO') THEN (CASE WHEN l.natureza = 'D' THEN 1 ELSE -1 END) * l.sinal * r.valor ELSE 0 END) AS custos
                FROM lancamentos l JOIN lancamentos_rateio r ON r.lancamento_id = l.id JOIN plano_contas pc ON pc.id = l.plano_conta_id
                WHERE l.empresa_id IN (" . DB::in($empresas) . ") AND l.status <> 'CANCELADO' AND l.data_competencia BETWEEN ? AND ?";
        $centros = self::centros(null);
        if ($centros !== null) {
            $sql .= ' AND r.centro_custo_id IN (' . DB::in($centros) . ')';
            array_push($params, ...$centros);
        }
        $sql .= ' GROUP BY r.centro_custo_id';
        $vals = [];
        foreach (DB::all($sql, $params) as $r) {
            $vals[(int) $r['id']] = [Dec::cents((string) $r['receitas']), Dec::cents((string) $r['custos'])];
        }
        $out = [];
        foreach (DB::all('SELECT id, codigo, nome FROM centros_custo WHERE empresa_id = ? AND analitico = 1 ORDER BY codigo', [Empresa::raiz()]) as $c) {
            $id = (int) $c['id'];
            if ($centros !== null && !in_array($id, $centros, true)) {
                continue;
            }
            [$rec, $cus] = $vals[$id] ?? [0, 0];
            $out[] = ['id' => $id, 'codigo' => (string) $c['codigo'], 'nome' => (string) $c['nome'], 'receitas' => $rec, 'custos' => $cus, 'resultado' => $rec - $cus];
        }
        return $out;
    }

    /** Mesmo intervalo um ano antes. @return array{0:string,1:string} */
    public static function anoAnterior(string $de, string $ate): array
    {
        $ini = date('Y-m-d', (int) strtotime($de . ' -1 year'));
        $fim = substr($ate, 5) === date('m-t', (int) strtotime($ate)) ? date('Y-m-t', (int) strtotime(substr($ate, 0, 7) . '-01 -1 year')) : date('Y-m-d', (int) strtotime($ate . ' -1 year'));
        return [$ini, $fim];
    }

    /** Período anterior comparável: N meses cheios → os N meses anteriores; senão o mesmo número de dias. @return array{0:string,1:string} */
    public static function periodoComparavel(string $de, string $ate): array
    {
        if (substr($de, 8, 2) === '01' && $ate === date('Y-m-t', (int) strtotime($ate))) {
            $n = count(Dfc::meses($de, $ate));
            $ini = date('Y-m-01', (int) strtotime($de . " -$n months"));
            $fim = date('Y-m-t', (int) strtotime($de . ' -1 month'));
            return [$ini, $fim];
        }
        return self::periodoAnterior($de, $ate);
    }

    /** @return array<int,array<string,mixed>> */
    private static function infoContas(): array
    {
        $out = [];
        foreach (DB::all('SELECT id, codigo, nome, tipo, papel, parent_id FROM plano_contas WHERE empresa_id = ?', [Empresa::raiz()]) as $c) {
            $out[(int) $c['id']] = $c;
        }
        return $out;
    }

    /**
     * Subgrupo de exibição da conta: custos variáveis separados em produção × CPV/estoque; demais pela conta sintética.
     * @param array<string,mixed> $c @param array<int,array<string,mixed>> $info
     * @return array{0:string,1:?string,2:string} chave, rótulo (null = sem subgrupo), ordem
     */
    private static function subgrupo(array $c, array $info): array
    {
        if ($c['tipo'] === 'CUSTO_VARIAVEL') {
            return in_array($c['papel'], self::PAPEIS_PRODUCAO, true)
                ? ['producao', 'Custos de produção (matéria-prima, terceiros e ferramentas)', '1']
                : ['cpv', 'CPV/CMV, perdas e sobras de estoque', '2'];
        }
        $pai = $c['parent_id'] !== null ? ($info[(int) $c['parent_id']] ?? null) : null;
        if ($pai !== null && $pai['parent_id'] !== null) {
            return ['pc' . $pai['id'], $pai['codigo'] . ' ' . $pai['nome'], (string) $pai['codigo']];
        }
        return ['_', null, '0'];
    }

    /**
     * Valores por conta (e mês) no regime escolhido, com os filtros de empresa, centro e unidade.
     * @return list<array{id:int,ym:string,valor:int}>
     */
    private static function movimentos(array $f, string $regime, bool $porMes): array
    {
        $out = [];
        foreach (self::detalhes($f, $regime, null) as $d) {
            $k = $d['conta'] . '|' . ($porMes ? substr($d['data'], 0, 7) : '');
            $out[$k] ??= ['id' => $d['conta'], 'ym' => $porMes ? substr($d['data'], 0, 7) : '', 'valor' => 0];
            $out[$k]['valor'] += $d['valor'];
        }
        return array_values($out);
    }

    /**
     * Linhas elementares (lançamento × centro de custo) com o efeito no resultado.
     * Competência: data de competência e valor do rateio. Caixa: data de cada baixa e o principal baixado,
     * dividido pelo rateio do título (maior resto, soma exata), mais juros/descontos/taxas lançados na baixa;
     * provisões sem caixa (CPV, depreciação, requisições de material) não entram no regime de caixa.
     * @return list<array<string,mixed>>
     */
    private static function detalhes(array $f, string $regime, ?int $contaId): array
    {
        $empresas = $f['empresas'] ?? null;
        $empresas = $empresas ?: Empresa::grupo();
        $centros = self::centros($f['centros'] ?? null);
        $unidade = !empty($f['unidade_id']) ? (int) $f['unidade_id'] : null;
        $sel = "l.id, l.tipo, l.natureza, l.sinal, l.estorno_de_id, l.descricao, l.documento, l.origem, l.origem_id, l.status, l.plano_conta_id,
                l.data_competencia, p.nome AS parceiro, cc.codigo AS cc_codigo, cc.nome AS cc_nome, r.centro_custo_id, r.unidade_id, r.valor AS rv";
        $from = 'FROM lancamentos l JOIN lancamentos_rateio r ON r.lancamento_id = l.id JOIN plano_contas pc ON pc.id = l.plano_conta_id
                 JOIN centros_custo cc ON cc.id = r.centro_custo_id LEFT JOIN parceiros p ON p.id = l.parceiro_id';
        $where = ' WHERE l.empresa_id IN (' . DB::in($empresas) . ") AND l.status <> 'CANCELADO' AND pc.tipo <> 'PATRIMONIAL'";
        $params = $empresas;
        if ($contaId !== null) {
            $where .= ' AND l.plano_conta_id = ?';
            $params[] = $contaId;
        }
        $filtrar = static function (array $r) use ($centros, $unidade): bool {
            return ($centros === null || in_array((int) $r['centro_custo_id'], $centros, true))
                && ($unidade === null || (int) $r['unidade_id'] === $unidade);
        };
        $linha = static function (array $r, string $data, int $valor, string $chave, ?int $liq = null): array {
            return [
                'chave' => $chave, 'id' => (int) $r['id'], 'liquidacao_id' => $liq, 'conta' => (int) $r['plano_conta_id'], 'data' => $data,
                'tipo' => (string) $r['tipo'], 'sinal' => (int) $r['sinal'], 'estorno_de_id' => $r['estorno_de_id'] !== null ? (int) $r['estorno_de_id'] : null,
                'descricao' => (string) $r['descricao'], 'documento' => $r['documento'], 'parceiro' => $r['parceiro'], 'origem' => (string) $r['origem'],
                'origem_id' => $r['origem_id'] !== null ? (int) $r['origem_id'] : null, 'status' => (string) $r['status'],
                'centro' => $r['cc_codigo'] . ' ' . $r['cc_nome'], 'valor' => $valor,
            ];
        };
        $out = [];
        $sinalResultado = static fn (array $r): int => ($r['natureza'] === 'C' ? 1 : -1) * (int) $r['sinal'];
        if ($regime === 'competencia') {
            $rows = DB::all("SELECT $sel $from $where AND l.data_competencia BETWEEN ? AND ? ORDER BY l.id, r.id", array_merge($params, [$f['de'], $f['ate']]));
            foreach ($rows as $r) {
                if ($filtrar($r)) {
                    $out[] = $linha($r, (string) $r['data_competencia'], $sinalResultado($r) * Dec::cents((string) $r['rv']), 'l' . $r['id']);
                }
            }
            return $out;
        }
        // Caixa: provisões da própria baixa (juros, multas, descontos, taxas) já nascem na data do pagamento.
        $rows = DB::all("SELECT $sel $from $where AND l.tipo = 'PROVISAO' AND l.origem = 'BAIXA' AND l.data_competencia BETWEEN ? AND ? ORDER BY l.id, r.id",
            array_merge($params, [$f['de'], $f['ate']]));
        foreach ($rows as $r) {
            if ($filtrar($r)) {
                $out[] = $linha($r, (string) $r['data_competencia'], $sinalResultado($r) * Dec::cents((string) $r['rv']), 'l' . $r['id']);
            }
        }
        foreach (self::baixasCaixa($empresas, $f['de'], $f['ate']) as $b) {
            if ($contaId !== null && $b['conta'] !== $contaId) {
                continue;
            }
            if ($filtrar($b)) {
                $out[] = $linha($b, (string) $b['data_pagamento'], $b['valor'], 'q' . $b['liq_id'] . '-' . $b['conta'], (int) $b['liq_id']);
            }
        }
        return $out;
    }

    /** Contas patrimoniais cujo pagamento/recebimento representa resultado no regime de caixa → papel da conta de resultado. */
    public const CAIXA_PATRIMONIAIS = [
        'estoque_compras' => ['materia_prima', 'cmv'],
        'impostos_recolher' => ['impostos_vendas'],
        'comissoes_pagar' => ['comissoes'],
    ];

    /**
     * Baixas do período convertidas em linhas de resultado (regime de caixa), já divididas por conta e centro:
     * - títulos em conta de resultado: o principal baixado pelo rateio do título;
     * - recebimentos de vendas (conta "clientes"): o principal pela composição da receita da venda (produtos × serviços);
     * - pagamentos de compras para estoque, impostos e comissões a recolher: na conta de resultado correspondente
     *   (CAIXA_PATRIMONIAIS); empréstimos, aportes e distribuição de lucros ficam fora (são financiamento, não resultado).
     * @param list<int> $empresas
     * @return list<array<string,mixed>>
     */
    private static function baixasCaixa(array $empresas, string $de, string $ate): array
    {
        $rows = DB::all(
            "SELECT q.id AS liq_id, q.data_pagamento, q.sinal AS liq_sinal, q.valor AS liq_valor, l.id, l.tipo, l.natureza, l.sinal, l.estorno_de_id,
                    l.descricao, l.documento, l.origem, l.origem_id, l.status, l.plano_conta_id, pc.tipo AS pc_tipo, pc.papel, p.nome AS parceiro
             FROM lancamentos_liquidacoes q JOIN lancamentos l ON l.id = q.lancamento_id JOIN plano_contas pc ON pc.id = l.plano_conta_id
             LEFT JOIN parceiros p ON p.id = l.parceiro_id
             WHERE q.empresa_id IN (" . DB::in($empresas) . ') AND q.data_pagamento BETWEEN ? AND ? ORDER BY q.data_pagamento, q.id',
            array_merge($empresas, [$de, $ate])
        );
        if (!$rows) {
            return [];
        }
        $ids = array_values(array_unique(array_map(static fn (array $r): int => (int) $r['id'], $rows)));
        $rateios = [];
        foreach (DB::all('SELECT r.lancamento_id, r.centro_custo_id, r.unidade_id, r.valor, cc.codigo AS cc_codigo, cc.nome AS cc_nome FROM lancamentos_rateio r
                          JOIN centros_custo cc ON cc.id = r.centro_custo_id WHERE r.lancamento_id IN (' . DB::in($ids) . ') ORDER BY r.id', $ids) as $r) {
            $rateios[(int) $r['lancamento_id']][] = $r;
        }
        $vendas = array_values(array_unique(array_map(static fn (array $r): int => (int) $r['origem_id'],
            array_filter($rows, static fn (array $r): bool => $r['papel'] === 'clientes' && $r['origem'] === 'VENDA' && $r['origem_id'] !== null))));
        $receitas = [];
        if ($vendas) {
            foreach (DB::all("SELECT l.origem_id, l.plano_conta_id, r.centro_custo_id, r.unidade_id, r.valor, cc.codigo AS cc_codigo, cc.nome AS cc_nome
                              FROM lancamentos l JOIN plano_contas pc ON pc.id = l.plano_conta_id JOIN lancamentos_rateio r ON r.lancamento_id = l.id
                              JOIN centros_custo cc ON cc.id = r.centro_custo_id
                              WHERE l.origem = 'VENDA' AND l.origem_id IN (" . DB::in($vendas) . ") AND l.tipo = 'PROVISAO' AND l.natureza = 'C'
                                AND l.sinal = 1 AND l.status <> 'CANCELADO' AND pc.tipo = 'RECEITA' ORDER BY l.id, r.id", $vendas) as $r) {
                $receitas[(int) $r['origem_id']][] = $r;
            }
        }
        $mapa = [];
        foreach (self::CAIXA_PATRIMONIAIS as $papel => $destinos) {
            foreach ($destinos as $d) {
                if (($id = PlanoContas::papelOuNull($d)) !== null) {
                    $mapa[$papel] = $id;
                    break;
                }
            }
        }
        $semCentro = ['centro_custo_id' => 0, 'unidade_id' => null, 'cc_codigo' => '—', 'cc_nome' => 'sem rateio'];
        $out = [];
        foreach ($rows as $q) {
            $partes = [];
            if ($q['pc_tipo'] !== 'PATRIMONIAL') {
                foreach ($rateios[(int) $q['id']] ?? [] as $r) {
                    $partes[] = $r + ['conta' => (int) $q['plano_conta_id']];
                }
            } elseif ($q['papel'] === 'clientes' && $q['origem'] === 'VENDA' && isset($receitas[(int) $q['origem_id']])) {
                foreach ($receitas[(int) $q['origem_id']] as $r) {
                    $partes[] = $r + ['conta' => (int) $r['plano_conta_id']];
                }
            } elseif (isset($mapa[(string) $q['papel']])) {
                foreach ($rateios[(int) $q['id']] ?? [$semCentro + ['valor' => '1']] as $r) {
                    $partes[] = $r + ['conta' => $mapa[(string) $q['papel']]];
                }
            }
            if (!$partes) {
                continue;
            }
            $principal = ($q['natureza'] === 'C' ? 1 : -1) * (int) $q['liq_sinal'] * Dec::cents((string) $q['liq_valor']);
            $pesos = array_map(static fn (array $r): int => max(0, Dec::cents((string) $r['valor'])), $partes);
            if (array_sum($pesos) <= 0) {
                continue;
            }
            $vals = Dec::allocate($principal, $pesos);
            foreach ($partes as $i => $r) {
                if ($vals[$i] === 0) {
                    continue;
                }
                $out[] = array_merge($q, [
                    'plano_conta_id' => $r['conta'], 'conta' => $r['conta'], 'centro_custo_id' => (int) $r['centro_custo_id'], 'unidade_id' => $r['unidade_id'],
                    'cc_codigo' => $r['cc_codigo'], 'cc_nome' => $r['cc_nome'], 'valor' => $vals[$i],
                ]);
            }
        }
        return $out;
    }
}

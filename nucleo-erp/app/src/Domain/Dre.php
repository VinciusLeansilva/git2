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
        'custos_variaveis' => ['(−) Custos variáveis (CMV)', ['CUSTO_VARIAVEL']],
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
}

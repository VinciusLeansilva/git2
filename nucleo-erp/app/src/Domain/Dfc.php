<?php

declare(strict_types=1);

namespace Erp\Domain;

use Erp\Core\DB;
use Erp\Platform\Empresa;
use Erp\Support\Dec;

/**
 * Demonstração dos fluxos de caixa pelo método direto: realizado (baixas) e projetado
 * (títulos em aberto e recorrências futuras).
 */
final class Dfc
{
    public const GRUPOS = [
        'OPERACIONAL' => 'Atividades operacionais',
        'INVESTIMENTO' => 'Atividades de investimento',
        'FINANCIAMENTO' => 'Atividades de financiamento',
    ];

    /**
     * Fluxo realizado por mês.
     * @param list<int>|null $empresas
     * @return array<string,mixed>
     */
    public static function realizado(string $de, string $ate, ?array $empresas = null): array
    {
        $empresas = $empresas ?: Empresa::grupo();
        $meses = self::meses($de, $ate);
        $rows = DB::all(
            "SELECT DATE_FORMAT(l.data_pagamento, '%Y-%m') AS ym, pc.id, pc.codigo, pc.nome, pc.dfc_grupo,
                    SUM(CASE WHEN t.tipo = 'RECEBER' THEN 1 ELSE -1 END * l.sinal * l.valor_movimentado) AS v
             FROM lancamentos_liquidacoes l
             JOIN lancamentos t ON t.id = l.lancamento_id
             JOIN plano_contas pc ON pc.id = t.plano_conta_id
             WHERE l.empresa_id IN (" . DB::in($empresas) . ') AND l.data_pagamento BETWEEN ? AND ?
             GROUP BY ym, pc.id, pc.codigo, pc.nome, pc.dfc_grupo',
            array_merge($empresas, [$de, $ate])
        );
        $grupos = [];
        foreach (self::GRUPOS as $g => $rot) {
            $grupos[$g] = ['rotulo' => $rot, 'contas' => [], 'meses' => array_fill_keys($meses, 0), 'entradas' => 0, 'saidas' => 0, 'total' => 0];
        }
        foreach ($rows as $r) {
            $g = (string) $r['dfc_grupo'];
            $id = (int) $r['id'];
            $v = Dec::cents((string) $r['v']);
            if (!isset($grupos[$g]['contas'][$id])) {
                $grupos[$g]['contas'][$id] = ['id' => $id, 'codigo' => $r['codigo'], 'nome' => $r['nome'], 'meses' => array_fill_keys($meses, 0), 'total' => 0];
            }
            $grupos[$g]['contas'][$id]['meses'][$r['ym']] += $v;
            $grupos[$g]['contas'][$id]['total'] += $v;
            $grupos[$g]['meses'][$r['ym']] += $v;
            $grupos[$g]['total'] += $v;
            if ($v >= 0) {
                $grupos[$g]['entradas'] += $v;
            } else {
                $grupos[$g]['saidas'] -= $v;
            }
        }
        foreach ($grupos as &$g) {
            $g['contas'] = array_values($g['contas']);
            usort($g['contas'], static fn (array $a, array $b): int => strnatcmp((string) $a['codigo'], (string) $b['codigo']));
        }
        unset($g);

        $contas = array_map('intval', DB::col('SELECT id FROM contas_financeiras WHERE empresa_id IN (' . DB::in($empresas) . ')', $empresas));
        $saldoEm = static function (string $data) use ($contas): int {
            $s = 0;
            foreach ($contas as $c) {
                $s += Titulos::saldoConta($c, $data);
            }
            return $s;
        };
        $geracao = [];
        $saldoInicial = [];
        $saldoFinal = [];
        $ajustes = [];
        $anterior = $saldoEm(date('Y-m-d', (int) strtotime($de . ' -1 day')));
        foreach ($meses as $ym) {
            $fimMes = min($ate, date('Y-m-t', (int) strtotime($ym . '-01')));
            $ger = 0;
            foreach ($grupos as $g) {
                $ger += $g['meses'][$ym];
            }
            $final = $saldoEm($fimMes);
            $geracao[$ym] = $ger;
            $saldoInicial[$ym] = $anterior;
            $saldoFinal[$ym] = $final;
            $ajustes[$ym] = $final - $anterior - $ger; // saldos iniciais de contas abertas no período
            $anterior = $final;
        }
        return [
            'de' => $de, 'ate' => $ate, 'meses' => $meses, 'grupos' => $grupos,
            'geracao' => $geracao, 'saldo_inicial' => $saldoInicial, 'saldo_final' => $saldoFinal, 'ajustes' => $ajustes,
            'total' => array_sum($geracao),
        ];
    }

    /**
     * Projeção diária de caixa: saldo atual + títulos em aberto por vencimento + recorrências.
     * @param list<int>|null $empresas
     * @return array<string,mixed>
     */
    public static function projetado(int $dias = 90, ?array $empresas = null, bool $incluirVencidos = true): array
    {
        $empresas = $empresas ?: Empresa::grupo();
        $hoje = date('Y-m-d');
        $fim = date('Y-m-d', (int) strtotime("+$dias days"));
        $saldo = 0;
        foreach (Titulos::contasComSaldo($empresas) as $c) {
            $saldo += (int) $c['saldo'];
        }
        $dia = [];
        for ($t = strtotime($hoje); $t <= strtotime($fim); $t += 86400) {
            $dia[date('Y-m-d', $t)] = ['entradas' => 0, 'saidas' => 0];
        }
        $vencidos = ['receber' => 0, 'pagar' => 0];
        $rows = DB::all(
            "SELECT tipo, data_vencimento, SUM(valor_total - valor_liquidado) AS v FROM lancamentos
             WHERE empresa_id IN (" . DB::in($empresas) . ") AND tipo IN ('RECEBER','PAGAR') AND status IN ('ABERTO','PARCIAL')
               AND sinal = 1 AND estornado = 0 AND data_vencimento <= ?
             GROUP BY tipo, data_vencimento",
            array_merge($empresas, [$fim])
        );
        foreach ($rows as $r) {
            $v = Dec::cents((string) $r['v']);
            $d = (string) $r['data_vencimento'];
            if ($d < $hoje) {
                $vencidos[$r['tipo'] === 'RECEBER' ? 'receber' : 'pagar'] += $v;
                if (!$incluirVencidos) {
                    continue;
                }
                $d = $hoje;
            }
            $dia[$d][$r['tipo'] === 'RECEBER' ? 'entradas' : 'saidas'] += $v;
        }
        // Recorrências ainda não geradas dentro do horizonte.
        foreach (DB::all('SELECT * FROM recorrencias WHERE ativo = 1 AND empresa_id IN (' . DB::in($empresas) . ')', $empresas) as $rec) {
            foreach (Recorrencias::ocorrencias($rec, $fim) as $oc) {
                if ($oc['vencimento'] < $hoje || $oc['vencimento'] > $fim) {
                    continue;
                }
                $dia[$oc['vencimento']][$rec['tipo'] === 'RECEBER' ? 'entradas' : 'saidas'] += Dec::cents((string) $rec['valor']);
            }
        }
        $serie = [];
        $menor = ['saldo' => $saldo, 'data' => $hoje];
        $totE = 0;
        $totS = 0;
        foreach ($dia as $d => $v) {
            $saldo += $v['entradas'] - $v['saidas'];
            $totE += $v['entradas'];
            $totS += $v['saidas'];
            $serie[] = ['data' => $d, 'entradas' => $v['entradas'], 'saidas' => $v['saidas'], 'saldo' => $saldo];
            if ($saldo < $menor['saldo']) {
                $menor = ['saldo' => $saldo, 'data' => $d];
            }
        }
        $semanas = [];
        foreach ($serie as $s) {
            $k = date('o-\SW', (int) strtotime($s['data']));
            if (!isset($semanas[$k])) {
                $semanas[$k] = ['inicio' => $s['data'], 'entradas' => 0, 'saidas' => 0, 'saldo' => 0];
            }
            $semanas[$k]['entradas'] += $s['entradas'];
            $semanas[$k]['saidas'] += $s['saidas'];
            $semanas[$k]['saldo'] = $s['saldo'];
        }
        return [
            'saldo_atual' => $serie ? $serie[0]['saldo'] - $serie[0]['entradas'] + $serie[0]['saidas'] : $saldo,
            'serie' => $serie, 'semanas' => array_values($semanas), 'vencidos' => $vencidos,
            'entradas' => $totE, 'saidas' => $totS, 'saldo_final' => $saldo, 'menor' => $menor, 'dias' => $dias,
        ];
    }

    /** @return list<string> meses 'Y-m' do intervalo */
    public static function meses(string $de, string $ate): array
    {
        $out = [];
        $t = strtotime(substr($de, 0, 7) . '-01');
        $end = strtotime(substr($ate, 0, 7) . '-01');
        $guard = 0;
        while ($t <= $end && $guard++ < 240) {
            $out[] = date('Y-m', $t);
            $t = strtotime('+1 month', $t);
        }
        return $out;
    }
}

<?php

declare(strict_types=1);

namespace Erp\Domain\Relatorios;

use Erp\Core\DB;
use Erp\Platform\Empresa;
use Erp\Support\Dec;

/**
 * Relatórios de gestão: aging de contas a receber/pagar, NF-e emitidas por período e CFOP, e produção
 * (horas apontadas por máquina e custo real × orçado por ordem de produção). Valores em centavos.
 */
final class Gestao
{
    public const FAIXAS = ['a_vencer' => 'A vencer', '0-30' => 'Vencido 1–30 dias', '31-60' => '31–60 dias', '61-90' => '61–90 dias', '90+' => 'Mais de 90 dias'];

    /**
     * Aging dos títulos em aberto (mesmo critério da lista de títulos: ABERTO/PARCIAL, não estornados, pelo saldo).
     * @return array{faixas:array<string,int>,total:int,qtd:int,parceiros:list<array<string,mixed>>}
     */
    public static function aging(string $tipo, ?string $data = null): array
    {
        $tipo = $tipo === 'PAGAR' ? 'PAGAR' : 'RECEBER';
        $data ??= date('Y-m-d');
        $rows = DB::all("SELECT l.parceiro_id, COALESCE(p.nome, 'Sem parceiro') AS nome, l.data_vencimento, l.valor_total, l.valor_liquidado
                           FROM lancamentos l LEFT JOIN parceiros p ON p.id = l.parceiro_id
                          WHERE l.empresa_id = ? AND l.tipo = ? AND l.status IN ('ABERTO','PARCIAL') AND l.sinal = 1 AND l.estornado = 0",
            [Empresa::id(), $tipo]);
        $vazio = array_fill_keys(array_keys(self::FAIXAS), 0);
        $faixas = $vazio;
        $porParceiro = [];
        $base = strtotime($data);
        foreach ($rows as $r) {
            $saldo = Dec::cents((string) $r['valor_total']) - Dec::cents((string) $r['valor_liquidado']);
            if ($saldo === 0) {
                continue;
            }
            $atraso = (int) floor(($base - strtotime((string) $r['data_vencimento'])) / 86400);
            $f = $atraso <= 0 ? 'a_vencer' : ($atraso <= 30 ? '0-30' : ($atraso <= 60 ? '31-60' : ($atraso <= 90 ? '61-90' : '90+')));
            $faixas[$f] += $saldo;
            $k = (int) $r['parceiro_id'];
            $porParceiro[$k] ??= ['id' => $k, 'nome' => (string) $r['nome'], 'faixas' => $vazio, 'total' => 0, 'qtd' => 0];
            $porParceiro[$k]['faixas'][$f] += $saldo;
            $porParceiro[$k]['total'] += $saldo;
            $porParceiro[$k]['qtd']++;
        }
        $lista = array_values($porParceiro);
        usort($lista, static fn (array $a, array $b): int => [$b['total'] - $b['faixas']['a_vencer'], $b['total']] <=> [$a['total'] - $a['faixas']['a_vencer'], $a['total']]);
        return ['faixas' => $faixas, 'total' => array_sum($faixas), 'qtd' => array_sum(array_column($lista, 'qtd')), 'parceiros' => $lista];
    }

    /**
     * NF-e autorizadas no período, por CFOP (valor dos itens) e por mês.
     * @return array{qtd:int,total:int,canceladas:int,cfops:list<array{cfop:string,qtd:int,total:int,participacao:int}>,meses:list<array{mes:string,qtd:int,total:int}>}
     */
    public static function nfe(string $de, string $ate): array
    {
        $par = [Empresa::id(), $de . ' 00:00:00', $ate . ' 23:59:59'];
        $tot = DB::one("SELECT COUNT(*) AS qtd, COALESCE(SUM(valor_total), 0) AS total FROM nfes n
                         WHERE n.empresa_id = ? AND n.status = 'AUTORIZADA' AND n.data_emissao BETWEEN ? AND ?", $par) ?? [];
        $canc = (int) DB::val("SELECT COUNT(*) FROM nfes n WHERE n.empresa_id = ? AND n.status = 'CANCELADA' AND n.data_emissao BETWEEN ? AND ?", $par);
        $cfops = DB::all("SELECT i.cfop, COUNT(DISTINCT n.id) AS qtd, SUM(i.valor_total - COALESCE(i.valor_desconto, 0)) AS total
                            FROM nfes n JOIN nfes_itens i ON i.nfe_id = n.id
                           WHERE n.empresa_id = ? AND n.status = 'AUTORIZADA' AND n.data_emissao BETWEEN ? AND ?
                           GROUP BY i.cfop ORDER BY total DESC", $par);
        $meses = DB::all("SELECT DATE_FORMAT(n.data_emissao, '%Y-%m') AS mes, COUNT(*) AS qtd, SUM(n.valor_total) AS total FROM nfes n
                           WHERE n.empresa_id = ? AND n.status = 'AUTORIZADA' AND n.data_emissao BETWEEN ? AND ? GROUP BY mes ORDER BY mes", $par);
        return [
            'qtd' => (int) ($tot['qtd'] ?? 0), 'total' => Dec::cents((string) ($tot['total'] ?? '0')), 'canceladas' => $canc,
            'cfops' => Comercial::participacao(array_map(static fn (array $r): array => ['cfop' => (string) $r['cfop'], 'qtd' => (int) $r['qtd'],
                'total' => Dec::cents((string) $r['total']), 'participacao' => 0], $cfops)),
            'meses' => array_map(static fn (array $r): array => ['mes' => (string) $r['mes'], 'qtd' => (int) $r['qtd'], 'total' => Dec::cents((string) $r['total'])], $meses),
        ];
    }

    /** A frente de produção já publicou as tabelas? (o relatório some quando não). */
    public static function temProducao(): bool
    {
        return class_exists(\Erp\Domain\Producao\Indicadores::class) && (bool) DB::val("SELECT 1 FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = 'producao_apontamentos'");
    }

    /**
     * Horas apontadas por máquina/recurso no período (apontamentos encerrados e não estornados) e o custo.
     * @return list<array{id:int,codigo:string,nome:string,minutos:int,custo:int,ordens:int}>
     */
    public static function horasPorRecurso(string $de, string $ate): array
    {
        $rows = DB::all("SELECT r.id, r.codigo, r.nome, COALESCE(SUM(a.minutos), 0) AS minutos, COALESCE(SUM(a.custo), 0) AS custo, COUNT(DISTINCT a.ordem_id) AS ordens
                           FROM producao_apontamentos a JOIN producao_recursos r ON r.id = a.recurso_id
                          WHERE a.empresa_id = ? AND a.estornado = 0 AND a.fim IS NOT NULL AND DATE(a.inicio) BETWEEN ? AND ?
                          GROUP BY r.id, r.codigo, r.nome ORDER BY minutos DESC", [Empresa::id(), $de, $ate]);
        return array_map(static fn (array $r): array => ['id' => (int) $r['id'], 'codigo' => (string) $r['codigo'], 'nome' => (string) $r['nome'],
            'minutos' => (int) $r['minutos'], 'custo' => Dec::cents((string) $r['custo']), 'ordens' => (int) $r['ordens']], $rows);
    }

    /**
     * Custo real × orçado por ordem de produção aberta no período (horas + material + terceiros).
     * @return list<array<string,mixed>>
     */
    public static function custoOrdens(string $de, string $ate): array
    {
        $rows = DB::all("SELECT o.id, o.numero, o.descricao, o.status, o.valor_venda, o.orcado_minutos, o.orcado_horas_valor, o.orcado_material, o.orcado_terceiros,
                                COALESCE(p.nome, '') AS cliente,
                                (SELECT COALESCE(SUM(a.minutos), 0) FROM producao_apontamentos a WHERE a.ordem_id = o.id AND a.estornado = 0 AND a.fim IS NOT NULL) AS real_minutos
                           FROM producao_ordens o LEFT JOIN parceiros p ON p.id = o.cliente_id
                          WHERE o.empresa_id = ? AND o.data_abertura BETWEEN ? AND ? AND o.status <> 'CANCELADA'
                          ORDER BY o.data_abertura DESC, o.id DESC LIMIT 500", [Empresa::id(), $de, $ate]);
        $out = [];
        foreach ($rows as $r) {
            // Custo oficial da OP é da frente de produção (horas + material requisitado + terceiros).
            $c = \Erp\Domain\Producao\Custos::resumo((int) $r['id']);
            $out[] = $r + ['orcado' => (int) $c['orcado']['total'], 'real' => (int) $c['realizado']['total'], 'desvio' => (int) $c['desvio'],
                'desvio_pct' => $c['desvio_pct'], 'semaforo' => $c['semaforo'], 'linhas' => $c['linhas'], 'venda' => $c['valor_venda'], 'margem' => $c['margem'], 'margem_pct' => $c['margem_pct']];
        }
        return $out;
    }
}

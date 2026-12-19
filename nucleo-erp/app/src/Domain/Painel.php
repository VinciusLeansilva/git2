<?php

declare(strict_types=1);

namespace Erp\Domain;

use Erp\Core\DB;
use Erp\Platform\Auth;
use Erp\Platform\Empresa;
use Erp\Support\Dec;

/** Números do painel inicial da empresa ativa (cada bloco respeita a permissão do usuário). */
final class Painel
{
    /** @return array<string,mixed> */
    public static function dados(): array
    {
        $empresaId = Empresa::id();
        $hoje = date('Y-m-d');
        $iniMes = date('Y-m-01');
        $fimMes = date('Y-m-t');
        $diaMes = (int) date('j');
        $diasMes = (int) date('t');
        $d = ['empresa_id' => $empresaId, 'hoje' => $hoje];

        if (Auth::can('vendas.ver')) {
            $fat = "status IN ('FATURADO','ENTREGUE') AND empresa_id = ?";
            $soma = static function (string $de, string $ate) use ($fat, $empresaId): array {
                $r = DB::one("SELECT COUNT(*) n, COALESCE(SUM(total), 0) t, COALESCE(SUM(total - impostos - custo_total - comissao_valor), 0) m
                              FROM vendas WHERE $fat AND data_faturamento BETWEEN ? AND ?", [$empresaId, $de . ' 00:00:00', $ate . ' 23:59:59']);
                return ['qtd' => (int) $r['n'], 'total' => Dec::cents((string) $r['t']), 'margem' => Dec::cents((string) $r['m'])];
            };
            $d['vendas_hoje'] = $soma($hoje, $hoje);
            $d['vendas_ontem'] = $soma(date('Y-m-d', strtotime('-1 day')), date('Y-m-d', strtotime('-1 day')));
            $d['vendas_mes'] = $soma($iniMes, $hoje);
            $antIni = date('Y-m-01', strtotime($iniMes . ' -1 month'));
            $antMesmoDia = date('Y-m-d', min(strtotime($antIni . ' +' . ($diaMes - 1) . ' days'), strtotime(date('Y-m-t', strtotime($antIni)))));
            $d['vendas_mes_anterior_parcial'] = $soma($antIni, $antMesmoDia);
            $d['vendas_mes_anterior'] = $soma($antIni, date('Y-m-t', strtotime($antIni)));
            $d['ticket_medio'] = $d['vendas_mes']['qtd'] > 0 ? intdiv($d['vendas_mes']['total'], $d['vendas_mes']['qtd']) : 0;
            $d['margem_pct'] = $d['vendas_mes']['total'] > 0 ? Dec::mulDiv($d['vendas_mes']['margem'], 1_000_000, $d['vendas_mes']['total']) : null;
            $d['projecao_mes'] = $diaMes > 0 ? Dec::mulDiv($d['vendas_mes']['total'], $diasMes, $diaMes) : 0;
            $meta = DB::val('SELECT valor_meta FROM metas_vendas WHERE empresa_id = ? AND vendedor_id IS NULL AND ano = ? AND mes = ?', [$empresaId, (int) date('Y'), (int) date('n')]);
            $d['meta_mes'] = $meta !== null ? Dec::cents((string) $meta) : null;
            $d['meta_pct'] = $d['meta_mes'] ? Dec::mulDiv($d['vendas_mes']['total'], 1_000_000, $d['meta_mes']) : null;

            $serie = [];
            foreach (DB::all("SELECT DATE(data_faturamento) d, SUM(total) t, COUNT(*) n FROM vendas WHERE $fat AND data_faturamento >= ? GROUP BY DATE(data_faturamento)", [$empresaId, date('Y-m-d', strtotime('-29 days')) . ' 00:00:00']) as $r) {
                $serie[(string) $r['d']] = ['total' => Dec::cents((string) $r['t']), 'qtd' => (int) $r['n']];
            }
            $d['serie_30d'] = [];
            for ($i = 29; $i >= 0; $i--) {
                $dia = date('Y-m-d', strtotime("-$i days"));
                $d['serie_30d'][] = ['data' => $dia, 'total' => $serie[$dia]['total'] ?? 0, 'qtd' => $serie[$dia]['qtd'] ?? 0];
            }

            $d['top_produtos'] = array_map(static fn (array $r): array => [
                'id' => (int) $r['id'], 'nome' => $r['nome'], 'quantidade' => Dec::milli((string) $r['q']), 'total' => Dec::cents((string) $r['t']),
                'margem' => Dec::cents((string) $r['t']) - Dec::toScaled((string) $r['c'], 2),
            ], DB::all(
                "SELECT p.id, p.nome, SUM(vi.quantidade) q, SUM(vi.total) t, SUM(ROUND(vi.quantidade * COALESCE(vi.custo_unitario, 0), 2)) c
                 FROM vendas_itens vi JOIN vendas v ON v.id = vi.venda_id JOIN produtos p ON p.id = vi.produto_id
                 WHERE v.$fat AND v.data_faturamento BETWEEN ? AND ? GROUP BY p.id, p.nome ORDER BY t DESC LIMIT 6",
                [$empresaId, $iniMes . ' 00:00:00', $hoje . ' 23:59:59']
            ));

            $vendedorFiltro = Auth::can('vendas.todas') ? '' : ' AND vendedor_id = ' . (int) Auth::id();
            $orc = DB::one("SELECT COUNT(*) n, COALESCE(SUM(total), 0) t FROM vendas WHERE empresa_id = ? AND status = 'ORCAMENTO' AND (validade IS NULL OR validade >= CURDATE())$vendedorFiltro", [$empresaId]);
            $d['orcamentos_abertos'] = ['qtd' => (int) $orc['n'], 'total' => Dec::cents((string) $orc['t'])];
            $conv = DB::one(
                "SELECT SUM(CASE WHEN status IN ('APROVADO','FATURADO','ENTREGUE') THEN 1 ELSE 0 END) g, COUNT(*) n FROM vendas
                 WHERE empresa_id = ? AND tipo = 'ORCAMENTO' AND data_emissao >= ?$vendedorFiltro",
                [$empresaId, date('Y-m-d', strtotime('-90 days'))]
            );
            $d['conversao_pct'] = (int) $conv['n'] > 0 ? Dec::mulDiv((int) $conv['g'], 1_000_000, (int) $conv['n']) : null;

            if (Auth::can('vendas.todas')) {
                $d['ranking'] = array_map(static fn (array $r): array => ['nome' => $r['nome'], 'total' => Dec::cents((string) $r['t']), 'qtd' => (int) $r['n'],
                    'meta' => $r['meta'] !== null ? Dec::cents((string) $r['meta']) : null], DB::all(
                    "SELECT u.nome, SUM(v.total) t, COUNT(*) n,
                            (SELECT m.valor_meta FROM metas_vendas m WHERE m.empresa_id = v.empresa_id AND m.vendedor_id = u.id AND m.ano = ? AND m.mes = ?) meta
                     FROM vendas v JOIN usuarios u ON u.id = v.vendedor_id
                     WHERE v.$fat AND v.data_faturamento BETWEEN ? AND ? GROUP BY u.id, u.nome, v.empresa_id ORDER BY t DESC LIMIT 8",
                    [(int) date('Y'), (int) date('n'), $empresaId, $iniMes . ' 00:00:00', $hoje . ' 23:59:59']
                ));
            }
        }

        if (Auth::can('financeiro.ver')) {
            $abertos = "empresa_id = ? AND status IN ('ABERTO','PARCIAL') AND sinal = 1 AND estornado = 0";
            foreach (['RECEBER' => 'receber', 'PAGAR' => 'pagar'] as $tipo => $k) {
                $r = DB::one(
                    "SELECT SUM(CASE WHEN data_vencimento < ? THEN valor_total - valor_liquidado ELSE 0 END) venc,
                            SUM(CASE WHEN data_vencimento < ? THEN 1 ELSE 0 END) qv,
                            SUM(CASE WHEN data_vencimento = ? THEN valor_total - valor_liquidado ELSE 0 END) hoje,
                            SUM(CASE WHEN data_vencimento BETWEEN ? AND ? THEN valor_total - valor_liquidado ELSE 0 END) prox,
                            SUM(valor_total - valor_liquidado) total
                     FROM lancamentos WHERE $abertos AND tipo = ?",
                    [$hoje, $hoje, $hoje, $hoje, date('Y-m-d', strtotime('+7 days')), $empresaId, $tipo]
                );
                $d[$k] = [
                    'vencido' => Dec::cents((string) ($r['venc'] ?? '0')), 'qtd_vencido' => (int) ($r['qv'] ?? 0),
                    'hoje' => Dec::cents((string) ($r['hoje'] ?? '0')), 'proximos_7d' => Dec::cents((string) ($r['prox'] ?? '0')),
                    'total' => Dec::cents((string) ($r['total'] ?? '0')),
                ];
            }
            $contas = Titulos::contasComSaldo([$empresaId]);
            $d['contas'] = array_map(static fn (array $c): array => ['id' => (int) $c['id'], 'nome' => $c['nome'], 'tipo' => $c['tipo'], 'saldo' => (int) $c['saldo']], $contas);
            $d['saldo_total'] = array_sum(array_map(static fn (array $c): int => (int) $c['saldo'], $contas));
            $proj = Dfc::projetado(30, [$empresaId]);
            $d['projecao_caixa'] = ['saldo_final' => $proj['saldo_final'], 'menor' => $proj['menor'], 'entradas' => $proj['entradas'], 'saidas' => $proj['saidas']];
        }

        if (Auth::can('estoque.ver')) {
            $deps = array_map('intval', DB::col('SELECT id FROM depositos WHERE empresa_id = ?', [$empresaId]));
            if ($deps) {
                $in = DB::in($deps);
                $d['estoque_valor'] = Dec::toScaled((string) DB::val("SELECT COALESCE(SUM(quantidade * custo_medio), 0) FROM estoque_saldos WHERE deposito_id IN ($in) AND quantidade > 0", $deps), 2);
                $d['estoque_minimo'] = (int) DB::val(
                    "SELECT COUNT(*) FROM produtos p LEFT JOIN (SELECT produto_id, SUM(quantidade - reservado) disp FROM estoque_saldos WHERE deposito_id IN ($in) GROUP BY produto_id) s ON s.produto_id = p.id
                     WHERE p.ativo = 1 AND p.controla_estoque = 1 AND p.estoque_minimo > 0 AND COALESCE(s.disp, 0) <= p.estoque_minimo",
                    $deps
                );
                $d['estoque_sem_giro'] = (int) DB::val(
                    "SELECT COUNT(*) FROM estoque_saldos s WHERE s.deposito_id IN ($in) AND s.quantidade > 0 AND (s.ultima_saida_em IS NULL OR s.ultima_saida_em < NOW() - INTERVAL 90 DAY)",
                    $deps
                );
            }
        }

        if (Auth::can('controladoria.ver')) {
            $dre = Dre::gerar(['de' => $iniMes, 'ate' => $fimMes, 'empresas' => [$empresaId]]);
            $d['dre_mes'] = ['totais' => $dre['totais'], 'indicadores' => $dre['indicadores']];
            $d['aprovacoes_pendentes'] = Auth::can('controladoria.aprovar') ? (int) DB::val("SELECT COUNT(*) FROM solicitacoes_despesa WHERE empresa_id = ? AND status = 'PENDENTE'", [$empresaId]) : 0;
            $orc = Orcamento::orcadoRealizado((int) date('Y'));
            $mes = (int) date('n');
            $d['orcamento_mes'] = ['previsto' => $orc['totais']['previsto_mes'][$mes] ?? 0, 'realizado' => $orc['totais']['realizado_mes'][$mes] ?? 0,
                'estouros' => count(array_filter($orc['linhas'], static fn (array $l): bool => !$l['receita'] && $l['meses'][$mes]['previsto'] > 0 && $l['meses'][$mes]['realizado'] > $l['meses'][$mes]['previsto']))];
        }

        if (Auth::can('compras.aprovar')) {
            $d['compras_aprovar'] = (int) DB::val("SELECT COUNT(*) FROM compras WHERE empresa_id = ? AND status = 'AGUARDANDO_APROVACAO'", [$empresaId]);
        }
        $d['demo'] = (bool) DB::val('SELECT 1 FROM produtos WHERE demo = 1 LIMIT 1');
        return $d;
    }
}

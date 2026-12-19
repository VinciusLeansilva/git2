<?php

declare(strict_types=1);

namespace Erp\Domain\Cadastros;

use Erp\Core\DB;
use Erp\Domain\Precos;
use Erp\Platform\Empresa;
use Erp\Support\Dec;

/**
 * Dados da ficha do produto (somente leitura): estoque por depósito da empresa ativa, preço vigente,
 * margem, giro e cobertura, vendas dos últimos 12 meses, últimas vendas/compras e tabelas de preço.
 * Custos só saem com $custos = true (permissão produtos.ver_custos).
 */
final class ProdutosFicha
{
    /** Vendas que movimentaram o item (pedidos faturados ou entregues). */
    private const VENDIDAS = "v.tipo = 'PEDIDO' AND v.status IN ('FATURADO','ENTREGUE')";

    /** @return array<string,mixed> */
    public static function dados(int $id, bool $custos): array
    {
        $empresa = Empresa::id();
        $p = DB::one('SELECT * FROM produtos WHERE id = ?', [$id]) ?? [];
        $depositos = DB::all(
            'SELECT d.id, d.nome, d.padrao, COALESCE(s.quantidade, 0) AS quantidade, COALESCE(s.reservado, 0) AS reservado, s.custo_medio, s.ultima_entrada_em, s.ultima_saida_em
             FROM depositos d LEFT JOIN estoque_saldos s ON s.deposito_id = d.id AND s.produto_id = ?
             WHERE d.empresa_id = ? AND (d.ativo = 1 OR s.quantidade <> 0) ORDER BY d.padrao DESC, d.nome',
            [$id, $empresa]
        );
        $qtd = 0;
        $reservado = 0;
        $valor = 0; // custo × quantidade, escala 4 × milésimos → centavos no fim
        foreach ($depositos as &$d) {
            $q = Dec::milli((string) $d['quantidade']);
            $qtd += $q;
            $reservado += Dec::milli((string) $d['reservado']);
            $cm = $d['custo_medio'] !== null ? Dec::e4((string) $d['custo_medio']) : Dec::e4((string) ($p['custo_referencia'] ?? '0'));
            $valor += Dec::mulDiv($q, $cm, 100_000); // milésimos × e4 / 1e5 = centavos
            if (!$custos) {
                $d['custo_medio'] = null;
            }
        }
        unset($d);
        $custoMedio = $qtd > 0 ? Dec::mulDiv($valor, 100_000, $qtd) : Dec::e4((string) ($p['custo_referencia'] ?? '0'));

        $precoAtual = $p ? Precos::preco($p, null) : 0;
        $hoje = date('Y-m-d');
        $inicio = date('Y-m-01', strtotime('-11 months'));

        $meses = [];
        for ($i = 11; $i >= 0; $i--) {
            $meses[date('Y-m', strtotime("first day of -$i month"))] = 0;
        }
        $qtdMeses = $meses;
        foreach (DB::all(
            'SELECT DATE_FORMAT(v.data_emissao, "%Y-%m") AS mes, SUM(i.total) AS total, SUM(i.quantidade) AS qtd
             FROM vendas_itens i JOIN vendas v ON v.id = i.venda_id
             WHERE i.produto_id = ? AND v.empresa_id = ? AND ' . self::VENDIDAS . ' AND v.data_emissao >= ? GROUP BY mes',
            [$id, $empresa, $inicio]
        ) as $r) {
            if (isset($meses[$r['mes']])) {
                $meses[$r['mes']] = Dec::cents((string) $r['total']);
                $qtdMeses[$r['mes']] = Dec::milli((string) $r['qtd']);
            }
        }
        $grafico = [];
        foreach ($meses as $mes => $total) {
            [$a, $m] = array_map('intval', explode('-', $mes));
            $grafico[] = ['label' => mes_nome($m, true), 'value' => $total,
                'tip' => sprintf('%s/%d: %s · %s %s', mes_nome($m, true), $a, money($total), qty($qtdMeses[$mes]), (string) ($p['unidade'] ?? ''))];
        }

        // Giro: saída média diária dos últimos 90 dias; cobertura = saldo disponível / saída diária.
        $saida90 = Dec::milli((string) DB::val(
            "SELECT COALESCE(SUM(ABS(m.quantidade)), 0) FROM estoque_movimentos m JOIN depositos d ON d.id = m.deposito_id
             WHERE m.produto_id = ? AND d.empresa_id = ? AND m.quantidade < 0 AND m.estorno_de_id IS NULL AND m.data >= ?",
            [$id, $empresa, date('Y-m-d', strtotime('-90 days'))]
        ));
        $diaria = intdiv($saida90, 90);
        $cobertura = $diaria > 0 ? intdiv(max(0, $qtd - $reservado), $diaria) : null;

        $vendas = DB::all(
            'SELECT v.id, v.numero, v.data_emissao, v.status, COALESCE(c.nome, v.cliente_nome) AS cliente, i.quantidade, i.preco_unitario, i.total, i.custo_unitario
             FROM vendas_itens i JOIN vendas v ON v.id = i.venda_id LEFT JOIN parceiros c ON c.id = v.cliente_id
             WHERE i.produto_id = ? AND v.empresa_id = ? AND v.tipo = \'PEDIDO\' AND v.status <> \'CANCELADO\' ORDER BY v.data_emissao DESC, v.id DESC LIMIT 8',
            [$id, $empresa]
        );
        $compras = DB::all(
            'SELECT c.id, c.numero, COALESCE(c.recebido_em, c.data_emissao) AS data, c.status, f.nome AS fornecedor, i.quantidade, i.custo_entrada_unitario, i.custo_unitario
             FROM compras_itens i JOIN compras c ON c.id = i.compra_id LEFT JOIN parceiros f ON f.id = c.fornecedor_id
             WHERE i.produto_id = ? AND c.empresa_id = ? AND c.status <> \'CANCELADA\' ORDER BY data DESC, c.id DESC LIMIT 8',
            [$id, $empresa]
        );
        if (!$custos) {
            foreach ($vendas as &$v) {
                $v['custo_unitario'] = null;
            }
            unset($v);
            $compras = [];
        }

        $tabelas = [];
        foreach (DB::all('SELECT t.id, t.nome, t.ajuste_percentual, ti.preco FROM tabelas_preco t LEFT JOIN tabelas_preco_itens ti ON ti.tabela_id = t.id AND ti.produto_id = ? WHERE t.ativo = 1 ORDER BY t.nome', [$id]) as $t) {
            $tabelas[] = ['nome' => $t['nome'], 'fixo' => $t['preco'] !== null, 'ajuste' => $t['preco'] === null ? Dec::e4((string) $t['ajuste_percentual']) : null,
                'preco' => $p ? Precos::preco($p, (int) $t['id']) : 0];
        }

        return [
            'depositos' => $depositos, 'estoque' => $qtd, 'reservado' => $reservado, 'disponivel' => $qtd - $reservado,
            'custo_medio' => $custos ? $custoMedio : null, 'valor_estoque' => $custos ? $valor : null,
            'preco_atual' => $precoAtual, 'em_promocao' => $p ? Precos::emPromocao($p, $hoje) : false,
            'margem' => $custos && $precoAtual > 0 && $custoMedio > 0 ? Precos::margem($precoAtual, $custoMedio) : null,
            'grafico' => $grafico, 'vendido_12m' => array_sum($meses), 'qtd_12m' => array_sum($qtdMeses),
            'saida_diaria' => $diaria, 'cobertura_dias' => $cobertura,
            'vendas' => $vendas, 'compras' => $compras, 'tabelas' => $tabelas,
        ];
    }
}

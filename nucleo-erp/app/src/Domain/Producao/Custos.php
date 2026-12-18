<?php

declare(strict_types=1);

namespace Erp\Domain\Producao;

use Erp\Core\DB;
use Erp\Platform\Audit;
use Erp\Platform\Repo;
use Erp\Support\Dec;

/**
 * Custo gerencial da ordem: orçado (no planejamento) × realizado (apontamentos + requisições + terceiros).
 * Não gera lançamento contábil: matéria-prima e terceiros já foram para a DRE nas provisões/títulos.
 */
final class Custos
{
    /** Desvios até este limite (e4: 5%) são "dentro do orçado"; até o segundo, "atenção". */
    public const TOLERANCIA_OK = 50_000;
    public const TOLERANCIA_ATENCAO = 150_000;

    /** @return array{minutos:int,horas:int,material:int,terceiros:int,total:int} */
    public static function orcado(int $ordemId): array
    {
        $o = Repo::findOrFail('producao_ordens', $ordemId);
        $horas = Dec::cents((string) $o['orcado_horas_valor']);
        $mat = Dec::cents((string) $o['orcado_material']);
        $terc = Dec::cents((string) $o['orcado_terceiros']);
        return ['minutos' => (int) $o['orcado_minutos'], 'horas' => $horas, 'material' => $mat, 'terceiros' => $terc, 'total' => $horas + $mat + $terc];
    }

    /** @return array{minutos:int,horas:int,material:int,terceiros:int,total:int} */
    public static function realizado(int $ordemId): array
    {
        $a = DB::one('SELECT COALESCE(SUM(minutos), 0) AS m, COALESCE(SUM(custo), 0) AS c FROM producao_apontamentos WHERE ordem_id = ? AND estornado = 0 AND fim IS NOT NULL', [$ordemId]) ?? [];
        $horas = Dec::cents((string) ($a['c'] ?? '0'));
        $mat = Dec::cents((string) DB::val('SELECT COALESCE(SUM(custo), 0) FROM producao_requisicoes WHERE ordem_id = ? AND estornado = 0', [$ordemId]));
        $terc = Dec::cents((string) DB::val(
            "SELECT COALESCE(SUM(valor_total), 0) FROM lancamentos WHERE origem = 'PRODUCAO' AND origem_id = ? AND tipo = 'PAGAR' AND sinal = 1 AND estornado = 0 AND status <> 'CANCELADO'",
            [$ordemId]
        ));
        return ['minutos' => (int) ($a['m'] ?? 0), 'horas' => $horas, 'material' => $mat, 'terceiros' => $terc, 'total' => $horas + $mat + $terc];
    }

    /**
     * Quadro orçado × realizado com margem e semáforo.
     * @return array<string,mixed>
     */
    public static function resumo(int $ordemId): array
    {
        $o = Repo::findOrFail('producao_ordens', $ordemId);
        $orc = self::orcado($ordemId);
        $real = self::realizado($ordemId);
        $linhas = [];
        foreach (['horas' => 'Horas (mão de obra e máquina)', 'material' => 'Material e ferramentas', 'terceiros' => 'Terceiros'] as $k => $rot) {
            $linhas[$k] = ['rotulo' => $rot, 'orcado' => $orc[$k], 'realizado' => $real[$k], 'desvio' => $real[$k] - $orc[$k], 'desvio_pct' => self::desvioPct($orc[$k], $real[$k])];
        }
        $venda = $o['valor_venda'] !== null ? Dec::cents((string) $o['valor_venda']) : null;
        $desvio = self::desvioPct($orc['total'], $real['total']);
        return [
            'linhas' => $linhas, 'orcado' => $orc, 'realizado' => $real, 'desvio' => $real['total'] - $orc['total'], 'desvio_pct' => $desvio,
            'semaforo' => self::semaforo($orc['total'], $real['total']),
            'valor_venda' => $venda,
            'margem' => $venda !== null ? $venda - $real['total'] : null,
            'margem_pct' => $venda !== null && $venda > 0 ? Dec::mulDiv($venda - $real['total'], 1_000_000, $venda) : null,
            'margem_orcada' => $venda !== null ? $venda - $orc['total'] : null,
        ];
    }

    /** Desvio percentual (escala 4) do realizado sobre o orçado; null quando não há base. */
    public static function desvioPct(int $orcado, int $realizado): ?int
    {
        return $orcado > 0 ? Dec::mulDiv($realizado - $orcado, 1_000_000, $orcado) : null;
    }

    /** @return array{0:string,1:string,2:string} [chave, rótulo, cor] */
    public static function semaforo(int $orcado, int $realizado): array
    {
        if ($orcado <= 0) {
            return $realizado > 0 ? ['atencao', 'Sem orçado para comparar', 'yellow'] : ['ok', 'Sem custos ainda', 'gray'];
        }
        $d = self::desvioPct($orcado, $realizado) ?? 0;
        if ($d <= self::TOLERANCIA_OK) {
            return ['ok', $d <= 0 ? 'Dentro do orçado' : 'Dentro da tolerância (até 5%)', 'green'];
        }
        return $d <= self::TOLERANCIA_ATENCAO ? ['atencao', 'Atenção: estouro de até 15%', 'yellow'] : ['estouro', 'Estouro acima de 15%', 'red'];
    }

    /**
     * Grava o custo unitário (escala 4) no item do pedido: soma do custo das OPs concluídas do item ÷ quantidade do item.
     * O custo gerencial da OP alimenta a margem por pedido; nenhum lançamento contábil é criado.
     */
    public static function gravarNoItem(int $itemId): ?int
    {
        $item = DB::one('SELECT id, venda_id, quantidade, custo_unitario FROM vendas_itens WHERE id = ? FOR UPDATE', [$itemId]);
        if (!$item) {
            return null;
        }
        $total = 0;
        foreach (DB::col("SELECT id FROM producao_ordens WHERE venda_item_id = ? AND status = 'CONCLUIDA'", [$itemId]) as $oid) {
            $total += self::realizado((int) $oid)['total'];
        }
        $qtd = Dec::milli((string) $item['quantidade']);
        if ($qtd <= 0) {
            return null;
        }
        $unit = Dec::mulDiv($total, 100_000, $qtd); // centavos → escala 4: ×100; ÷ (milésimos/1000)
        $antes = $item['custo_unitario'];
        DB::update('vendas_itens', ['custo_unitario' => Dec::fromE4($unit)], 'id = ?', [$itemId]);
        Audit::record('vendas_itens', $itemId, 'CUSTO_OP', ['custo_unitario' => $antes], ['custo_unitario' => Dec::fromE4($unit), 'custo_total_ops' => Dec::money($total)], 'Custo real da ordem de produção concluída');
        return $unit;
    }
}

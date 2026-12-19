<?php

declare(strict_types=1);

namespace Erp\Domain\Producao;

use Erp\Core\DB;
use Erp\Platform\Empresa;

/** Números da produção para o painel inicial. */
final class Indicadores
{
    /** @return array{em_producao:int,atrasadas:int,em_risco:int,carga_semana_pct:int,horas_hoje_min:int} */
    public static function resumo(): array
    {
        $emProd = (int) DB::val("SELECT COUNT(*) FROM producao_ordens WHERE empresa_id = ? AND status IN ('EM_PRODUCAO','EM_TRY_OUT')", [Empresa::id()]);
        $r = Programacao::risco();
        $carga = Programacao::carga(Calendario::segunda(date('Y-m-d')));
        $prog = array_sum(array_column($carga, 'programado'));
        $cap = array_sum(array_column($carga, 'capacidade'));
        $horas = (int) DB::val('SELECT COALESCE(SUM(minutos), 0) FROM producao_apontamentos WHERE empresa_id = ? AND estornado = 0 AND fim IS NOT NULL AND DATE(inicio) = CURDATE()', [Empresa::id()]);
        return [
            'em_producao' => $emProd, 'atrasadas' => count($r['atrasadas']), 'em_risco' => count($r['risco']),
            'carga_semana_pct' => $cap > 0 ? (int) round($prog * 100 / $cap) : 0, 'horas_hoje_min' => $horas,
        ];
    }
}

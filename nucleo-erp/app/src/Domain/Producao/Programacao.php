<?php

declare(strict_types=1);

namespace Erp\Domain\Producao;

use Erp\Core\DB;
use Erp\Core\HttpException;
use Erp\Core\ValidationException;
use Erp\Platform\Audit;
use Erp\Platform\Empresa;
use Erp\Support\Dec;

/** Programação das etapas nas máquinas, carga por recurso e ordens em risco. */
final class Programacao
{
    /** Etapas ainda por fazer (ordens ativas) com programação que toca o intervalo. @return list<array<string,mixed>> */
    public static function etapasNoPeriodo(string $de, string $ate, ?int $recursoId = null): array
    {
        return DB::all(
            "SELECT e.*, o.numero, o.descricao AS ordem_descricao, o.prazo_entrega, o.status AS ordem_status, o.prioridade, o.cliente_id, p.nome AS cliente_nome,
                    COALESCE((SELECT SUM(a.minutos) FROM producao_apontamentos a WHERE a.etapa_id = e.id AND a.estornado = 0 AND a.fim IS NOT NULL), 0) AS minutos_apontados
             FROM producao_ordens_etapas e JOIN producao_ordens o ON o.id = e.ordem_id LEFT JOIN parceiros p ON p.id = o.cliente_id
             WHERE o.empresa_id = ? AND o.status IN ('LIBERADA','EM_PRODUCAO','PAUSADA','EM_TRY_OUT','PLANEJADA') AND e.status <> 'CONCLUIDA'
               AND e.inicio_prog IS NOT NULL AND e.fim_prog >= ? AND e.inicio_prog <= ?" . ($recursoId ? ' AND e.recurso_id = ?' : '') . '
             ORDER BY e.inicio_prog, o.numero, e.sequencia',
            $recursoId ? [Empresa::id(), $de, $ate, $recursoId] : [Empresa::id(), $de, $ate]
        );
    }

    /**
     * Minutos por dia de uma etapa: o que falta fazer (previsto − apontado) espalhado nos dias de trabalho do recurso.
     * @param array<string,mixed> $e @return array<string,int> data => minutos
     */
    public static function minutosPorDia(array $e, string $diasTrabalho): array
    {
        $falta = max(0, (int) $e['minutos_previstos'] - (int) ($e['minutos_apontados'] ?? 0));
        $dias = Calendario::diasUteis((string) $e['inicio_prog'], (string) $e['fim_prog'], $diasTrabalho) ?: [(string) $e['inicio_prog']];
        $partes = Dec::allocate($falta, array_fill(0, count($dias), 1));
        return array_combine($dias, $partes);
    }

    /**
     * Carga da semana por recurso.
     * @return array<int,array{programado:int,capacidade:int,pct:int,sobrecarga:bool,dias:array<string,int>}>
     */
    public static function carga(string $segunda): array
    {
        $domingo = Calendario::somar($segunda, 6);
        $recursos = DB::all("SELECT id, capacidade_min_dia, dias_trabalho FROM producao_recursos WHERE empresa_id = ? AND ativo = 1 AND tipo <> 'TERCEIRO'", [Empresa::id()]);
        $out = [];
        foreach ($recursos as $r) {
            $dias = [];
            foreach (Calendario::diasUteis($segunda, $domingo, (string) $r['dias_trabalho']) as $d) {
                $dias[$d] = 0;
            }
            $out[(int) $r['id']] = ['programado' => 0, 'capacidade' => count($dias) * (int) $r['capacidade_min_dia'], 'pct' => 0, 'sobrecarga' => false, 'dias' => $dias, '_dt' => (string) $r['dias_trabalho']];
        }
        foreach (self::etapasNoPeriodo($segunda, $domingo) as $e) {
            $rid = (int) ($e['recurso_id'] ?? 0);
            if (!isset($out[$rid])) {
                continue;
            }
            foreach (self::minutosPorDia($e, $out[$rid]['_dt']) as $dia => $min) {
                if ($dia >= $segunda && $dia <= $domingo) {
                    $out[$rid]['dias'][$dia] = ($out[$rid]['dias'][$dia] ?? 0) + $min;
                    $out[$rid]['programado'] += $min;
                }
            }
        }
        foreach ($out as &$o) {
            unset($o['_dt']);
            $o['pct'] = $o['capacidade'] > 0 ? (int) round($o['programado'] * 100 / $o['capacidade']) : ($o['programado'] > 0 ? 999 : 0);
            $o['sobrecarga'] = $o['programado'] > $o['capacidade'];
        }
        return $out;
    }

    /**
     * Programa em sequência as etapas sem datas (cada uma começa quando a anterior termina), respeitando
     * a capacidade diária e os dias de trabalho do recurso. Não considera a carga de outras ordens.
     */
    public static function sequenciar(int $ordemId, ?string $inicio = null): void
    {
        $cursor = $inicio ?? date('Y-m-d');
        $etapas = DB::all(
            'SELECT e.*, r.capacidade_min_dia, r.dias_trabalho FROM producao_ordens_etapas e LEFT JOIN producao_recursos r ON r.id = e.recurso_id WHERE e.ordem_id = ? ORDER BY e.sequencia',
            [$ordemId]
        );
        foreach ($etapas as $e) {
            if ($e['status'] === 'CONCLUIDA') {
                continue;
            }
            if ($e['inicio_prog'] !== null) {
                $cursor = max($cursor, Calendario::somar((string) $e['fim_prog'], 1));
                continue;
            }
            $dias = (string) ($e['dias_trabalho'] ?? '12345');
            $cap = max(1, (int) ($e['capacidade_min_dia'] ?? 480));
            $dur = max(1, (int) ceil((int) $e['minutos_previstos'] / $cap));
            $ini = Calendario::proximoUtil($cursor, $dias);
            $fim = $ini;
            for ($n = 1; $n < $dur; $n++) {
                $fim = Calendario::proximoUtil(Calendario::somar($fim, 1), $dias);
            }
            DB::update('producao_ordens_etapas', ['inicio_prog' => $ini, 'fim_prog' => $fim], 'id = ?', [$e['id']]);
            $cursor = Calendario::somar($fim, 1);
        }
    }
}

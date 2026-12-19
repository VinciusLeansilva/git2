<?php

declare(strict_types=1);

namespace Erp\Domain;

use Erp\Core\DB;
use Erp\Platform\Audit;
use Erp\Platform\Periodo;
use Erp\Support\Dec;
use Throwable;

/**
 * Despesas e receitas recorrentes (aluguel, assinaturas, mensalidades). Os títulos de cada
 * mês são gerados com antecedência de 30 dias pela tarefa agendada.
 */
final class Recorrencias
{
    /**
     * Ocorrências futuras (competência e vencimento) a partir da próxima competência até a data.
     * @param array<string,mixed> $rec
     * @return list<array{competencia:string,vencimento:string}>
     */
    public static function ocorrencias(array $rec, string $ate): array
    {
        $out = [];
        $comp = substr((string) $rec['proxima_competencia'], 0, 7) . '-01';
        $fimRec = $rec['fim'] ? (string) $rec['fim'] : '2100-12-31';
        $guard = 0;
        while ($guard++ < 120) {
            $venc = self::vencimento($comp, (int) $rec['dia_vencimento']);
            if ($venc > $ate || $comp > $fimRec) {
                break;
            }
            $out[] = ['competencia' => $comp, 'vencimento' => $venc];
            $comp = date('Y-m-01', (int) strtotime($comp . ' +1 month'));
        }
        return $out;
    }

    public static function vencimento(string $competencia, int $dia): string
    {
        $ultimo = (int) date('t', (int) strtotime($competencia));
        return substr($competencia, 0, 8) . str_pad((string) min(max(1, $dia), $ultimo), 2, '0', STR_PAD_LEFT);
    }

    /** Gera os títulos com vencimento até daqui a $antecedencia dias. @return int títulos gerados */
    public static function gerar(int $antecedencia = 30): int
    {
        $ate = date('Y-m-d', (int) strtotime("+$antecedencia days"));
        $n = 0;
        foreach (DB::col('SELECT id FROM recorrencias WHERE ativo = 1 AND proxima_competencia <= ?', [$ate]) as $id) {
            try {
                $n += DB::tx(static function () use ($id, $ate): int {
                    $rec = DB::one('SELECT * FROM recorrencias WHERE id = ? AND ativo = 1 FOR UPDATE', [$id]);
                    if (!$rec) {
                        return 0;
                    }
                    $geradas = 0;
                    foreach (self::ocorrencias($rec, $ate) as $oc) {
                        $competencia = $oc['competencia'];
                        if (!Periodo::aberto($competencia, (int) $rec['empresa_id'])) {
                            $competencia = Periodo::dataEstorno((int) $rec['empresa_id']);
                        }
                        $rateio = $rec['rateio'] ? json_decode((string) $rec['rateio'], true) : [];
                        Titulos::criar([
                            'empresa_id' => (int) $rec['empresa_id'],
                            'tipo' => $rec['tipo'],
                            'descricao' => $rec['descricao'] . ' — ' . date('m/Y', (int) strtotime($oc['competencia'])),
                            'parceiro_id' => $rec['parceiro_id'],
                            'plano_conta_id' => (int) $rec['plano_conta_id'],
                            'conta_financeira_id' => $rec['conta_financeira_id'],
                            'valor_total' => Dec::cents((string) $rec['valor']),
                            'data_competencia' => $competencia,
                            'data_vencimento' => $oc['vencimento'],
                            'origem' => 'RECORRENCIA',
                            'origem_id' => (int) $rec['id'],
                            'rateio' => is_array($rateio) ? $rateio : [],
                        ], false);
                        $proxima = date('Y-m-01', (int) strtotime($oc['competencia'] . ' +1 month'));
                        DB::exec('UPDATE recorrencias SET proxima_competencia = ? WHERE id = ?', [$proxima, $id]);
                        $geradas++;
                    }
                    if ($geradas) {
                        Audit::record('recorrencias', (int) $id, 'GERAR', null, ['titulos' => $geradas], null, (int) $rec['empresa_id']);
                    }
                    return $geradas;
                });
            } catch (Throwable $e) {
                \Erp\Core\App::logException($e, ['recorrencia' => $id]);
            }
        }
        return $n;
    }
}

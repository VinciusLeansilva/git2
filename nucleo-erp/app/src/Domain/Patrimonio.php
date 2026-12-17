<?php

declare(strict_types=1);

namespace Erp\Domain;

use Erp\Core\App;
use Erp\Core\DB;
use Erp\Platform\Audit;
use Erp\Platform\Empresa;
use Erp\Platform\Periodo;
use Erp\Support\Dec;
use Throwable;

/**
 * Patrimônio: depreciação linear mensal dos bens (provisão na conta de depreciação, rateada
 * ao centro de custo do bem). O último mês absorve o arredondamento.
 */
final class Patrimonio
{
    /** Quota mensal (centavos) que ainda cabe ao bem. */
    public static function quota(array $bem): int
    {
        $vida = (int) $bem['vida_util_meses'];
        if ($vida <= 0) {
            return 0;
        }
        $base = Dec::cents((string) $bem['valor_aquisicao']) - Dec::cents((string) $bem['valor_residual']);
        $acum = Dec::cents((string) $bem['depreciacao_acumulada']);
        $restante = $base - $acum;
        if ($restante <= 0) {
            return 0;
        }
        return min($restante, max(1, Dec::mulDiv($base, 1, $vida)));
    }

    /** Lança a depreciação do mês para os bens da matriz. @return int bens depreciados */
    public static function depreciar(int $ano, int $mes, ?int $raiz = null): int
    {
        $raiz = Empresa::raiz($raiz);
        $grupo = Empresa::grupo($raiz);
        $ini = sprintf('%04d-%02d-01', $ano, $mes);
        $fim = date('Y-m-t', (int) strtotime($ini));
        if (!Periodo::aberto($fim, $raiz)) {
            return 0;
        }
        $conta = PlanoContas::papelOuNull('depreciacao', $raiz);
        if ($conta === null) {
            return 0;
        }
        $ids = DB::col(
            "SELECT b.id FROM bens b WHERE b.empresa_id IN (" . DB::in($grupo) . ") AND b.status <> 'BAIXADO' AND b.vida_util_meses > 0
               AND b.data_aquisicao IS NOT NULL AND b.data_aquisicao <= ? AND b.depreciacao_acumulada < b.valor_aquisicao - b.valor_residual
               AND NOT EXISTS (SELECT 1 FROM depreciacoes d WHERE d.bem_id = b.id AND d.ano = ? AND d.mes = ?)",
            array_merge($grupo, [$fim, $ano, $mes])
        );
        $n = 0;
        foreach ($ids as $id) {
            try {
                DB::tx(static function () use ($id, $ano, $mes, $fim, $conta, &$n): void {
                    $bem = DB::one('SELECT * FROM bens WHERE id = ? FOR UPDATE', [$id]);
                    if (!$bem || DB::val('SELECT 1 FROM depreciacoes WHERE bem_id = ? AND ano = ? AND mes = ?', [$id, $ano, $mes])) {
                        return;
                    }
                    $valor = self::quota($bem);
                    if ($valor <= 0) {
                        return;
                    }
                    $rateio = $bem['centro_custo_id'] ? [['centro_custo_id' => (int) $bem['centro_custo_id'], 'percentual' => 1_000_000]] : [];
                    $lanc = Titulos::criar([
                        'empresa_id' => (int) $bem['empresa_id'],
                        'tipo' => 'PROVISAO',
                        'natureza' => 'D',
                        'descricao' => sprintf('Depreciação %02d/%d — %s %s', $mes, $ano, $bem['codigo'], $bem['nome']),
                        'plano_conta_id' => $conta,
                        'valor_total' => $valor,
                        'data_competencia' => $fim,
                        'origem' => 'DEPRECIACAO',
                        'origem_id' => (int) $id,
                        'rateio' => $rateio,
                    ], false);
                    DB::insert('depreciacoes', ['bem_id' => $id, 'ano' => $ano, 'mes' => $mes, 'valor' => Dec::money($valor), 'lancamento_id' => $lanc]);
                    $acum = Dec::cents((string) $bem['depreciacao_acumulada']) + $valor;
                    DB::exec('UPDATE bens SET depreciacao_acumulada = ? WHERE id = ?', [Dec::money($acum), $id]);
                    Audit::record('bens', (int) $id, 'DEPRECIAR', ['depreciacao_acumulada' => $bem['depreciacao_acumulada']], ['depreciacao_acumulada' => Dec::money($acum), 'mes' => sprintf('%02d/%d', $mes, $ano)], null, (int) $bem['empresa_id']);
                    $n++;
                });
            } catch (Throwable $e) {
                App::logException($e, ['bem' => $id]);
            }
        }
        return $n;
    }

    /** Tarefa agendada: deprecia os meses já encerrados ainda pendentes (até 12 meses para trás). */
    public static function depreciarPendentes(): int
    {
        $n = 0;
        foreach (DB::col("SELECT id FROM empresas_unidades WHERE tipo = 'EMPRESA' AND ativo = 1") as $raiz) {
            for ($i = 12; $i >= 1; $i--) {
                $t = strtotime(date('Y-m-01') . " -$i months");
                $n += self::depreciar((int) date('Y', $t), (int) date('n', $t), (int) $raiz);
            }
        }
        return $n;
    }

    /** Valor contábil (aquisição − depreciação acumulada). */
    public static function valorContabil(array $bem): int
    {
        return Dec::cents((string) $bem['valor_aquisicao']) - Dec::cents((string) $bem['depreciacao_acumulada']);
    }
}

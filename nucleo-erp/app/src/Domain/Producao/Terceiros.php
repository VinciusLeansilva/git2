<?php

declare(strict_types=1);

namespace Erp\Domain\Producao;

use Erp\Core\DB;
use Erp\Core\HttpException;
use Erp\Core\ValidationException;
use Erp\Domain\CentrosCusto;
use Erp\Domain\PlanoContas;
use Erp\Domain\Titulos;
use Erp\Platform\Audit;
use Erp\Platform\Empresa;
use Erp\Support\Dec;

/** Serviços de terceiros da OP (tratamento térmico, nitretação, calibração...): viram título a pagar com origem PRODUCAO. */
final class Terceiros
{
    /** @param array<string,mixed> $in fornecedor_id, valor, descricao, etapa_id?, data_competencia?, data_vencimento?, documento? */
    public static function lancar(int $ordemId, array $in): int
    {
        return DB::tx(static function () use ($ordemId, $in): int {
            $o = Ordens::travar($ordemId);
            if ($o['status'] === 'CANCELADA') {
                throw new HttpException(409, 'A OP está cancelada e não recebe custos.');
            }
            $erros = [];
            $forn = (int) ($in['fornecedor_id'] ?? 0);
            if ($forn <= 0 || !DB::val('SELECT 1 FROM parceiros WHERE id = ? AND fornecedor = 1 AND ativo = 1', [$forn])) {
                $erros['fornecedor_id'] = 'Escolha o fornecedor do serviço.';
            }
            $valor = Dec::parse((string) ($in['valor'] ?? ''), 2);
            if ($valor === null || $valor <= 0) {
                $erros['valor'] = 'Informe o valor do serviço.';
            }
            $desc = trim((string) ($in['descricao'] ?? ''));
            if (mb_strlen($desc) < 3) {
                $erros['descricao'] = 'Descreva o serviço (ex.: tratamento térmico do bloco).';
            }
            $comp = trim((string) ($in['data_competencia'] ?? '')) ?: date('Y-m-d');
            $venc = trim((string) ($in['data_vencimento'] ?? '')) ?: Calendario::somar($comp, 30);
            if ($venc < $comp) {
                $erros['data_vencimento'] = 'O vencimento não pode ser antes da competência.';
            }
            $etapa = (int) ($in['etapa_id'] ?? 0) ?: null;
            $cc = null;
            if ($etapa !== null) {
                $e = DB::one('SELECT e.id, r.centro_custo_id FROM producao_ordens_etapas e LEFT JOIN producao_recursos r ON r.id = e.recurso_id WHERE e.id = ? AND e.ordem_id = ?', [$etapa, $ordemId]);
                if (!$e) {
                    $erros['etapa_id'] = 'Etapa inválida.';
                } else {
                    $cc = $e['centro_custo_id'] !== null ? (int) $e['centro_custo_id'] : null;
                }
            }
            if ($erros) {
                throw new ValidationException($erros, 'Verifique os campos destacados.');
            }
            $cc ??= Requisicoes::centroDaOrdem($ordemId);
            $id = Titulos::criar([
                'tipo' => 'PAGAR', 'descricao' => mb_substr('OP ' . $o['numero'] . ' · ' . $desc, 0, 255), 'plano_conta_id' => PlanoContas::papel('servicos_terceiros_producao'),
                'valor_total' => (int) $valor, 'data_competencia' => $comp, 'data_vencimento' => $venc, 'parceiro_id' => $forn,
                'documento' => trim((string) ($in['documento'] ?? '')) ?: 'OP ' . $o['numero'], 'origem' => 'PRODUCAO', 'origem_id' => $ordemId,
                'rateio' => [['centro_custo_id' => $cc, 'percentual' => '100']], 'demo' => (int) (bool) ($in['demo'] ?? 0),
            ], false);
            Audit::record('producao_ordens', $ordemId, 'CUSTO_TERCEIRO', null, ['titulo_id' => $id, 'valor' => Dec::money((int) $valor), 'servico' => $desc]);
            return $id;
        });
    }

    /** Cancela o título de terceiro (aberto e sem baixas). */
    public static function cancelar(int $ordemId, int $tituloId, string $motivo): void
    {
        DB::tx(static function () use ($ordemId, $tituloId, $motivo): void {
            Ordens::travar($ordemId);
            $t = DB::one("SELECT id FROM lancamentos WHERE id = ? AND origem = 'PRODUCAO' AND origem_id = ? AND tipo = 'PAGAR' AND empresa_id = ?", [$tituloId, $ordemId, Empresa::id()]);
            if (!$t) {
                throw new HttpException(404, 'Título de terceiro não encontrado nesta OP.');
            }
            Titulos::cancelar($tituloId, $motivo, true);
            Audit::record('producao_ordens', $ordemId, 'CANCELAR_TERCEIRO', ['titulo_id' => $tituloId], null, $motivo);
        });
    }

    /** Títulos a pagar de terceiros da OP. @return list<array<string,mixed>> */
    public static function da(int $ordemId): array
    {
        return DB::all(
            "SELECT l.id, l.descricao, l.valor_total, l.data_competencia, l.data_vencimento, l.status, l.estornado, l.valor_liquidado, p.nome AS fornecedor
             FROM lancamentos l LEFT JOIN parceiros p ON p.id = l.parceiro_id
             WHERE l.origem = 'PRODUCAO' AND l.origem_id = ? AND l.tipo = 'PAGAR' AND l.sinal = 1 AND l.empresa_id = ? ORDER BY l.id",
            [$ordemId, Empresa::id()]
        );
    }
}

<?php

declare(strict_types=1);

namespace Erp\Domain;

use Erp\Core\DB;
use Erp\Core\HttpException;
use Erp\Core\ValidationException;
use Erp\Platform\Audit;
use Erp\Platform\Auth;
use Erp\Platform\Empresa;
use Erp\Platform\Periodo;
use Erp\Platform\Repo;
use Erp\Support\Dec;

/**
 * Contas a receber, contas a pagar e provisões (lançamentos gerenciais sem caixa).
 *
 * Regras:
 * - Valores monetários em centavos (int). Nada de ponto flutuante.
 * - Competência e datas de baixa nunca caem em período fechado.
 * - Título só é editado ou cancelado enquanto aberto e sem baixas; depois disso, só estorno.
 * - Estorno cria um lançamento espelho com sinal −1 (o original fica marcado como estornado).
 * - Juros, multa, desconto e taxa informados na baixa viram provisões nas contas de resultado
 *   correspondentes, rateadas na mesma proporção do título.
 */
final class Titulos
{
    public const TIPOS = ['RECEBER' => 'A receber', 'PAGAR' => 'A pagar', 'PROVISAO' => 'Provisão'];
    public const STATUS = ['ABERTO' => 'Em aberto', 'PARCIAL' => 'Parcial', 'LIQUIDADO' => 'Liquidado', 'CANCELADO' => 'Cancelado'];

    /** Alertas de orçamento da última gravação (a interface mostra ao usuário). */
    public static array $alertas = [];

    /**
     * Cria um título ou provisão.
     *
     * @param array<string,mixed> $d tipo, descricao, plano_conta_id, valor_total (centavos), data_competencia,
     *   e opcionais: empresa_id, natureza (provisões), parceiro_id, conta_financeira_id, forma_pagamento_id,
     *   data_emissao, data_vencimento, documento, parcela, parcelas, origem, origem_id, observacoes, demo,
     *   rateio (linhas de Rateio::normalizar), liquidar (dados de baixa imediata, ver baixar()).
     */
    public static function criar(array $d, bool $verificarOrcamento = true): int
    {
        return DB::tx(static function () use ($d, $verificarOrcamento): int {
            $p = self::preparar($d);
            if ($verificarOrcamento) {
                self::checarOrcamento($p);
            }
            return self::inserir($p, $d['liquidar'] ?? null);
        });
    }

    /**
     * Cria um título parcelado (mesma competência, vencimentos diferentes).
     * @param array<string,mixed> $d dados comuns (valor_total = soma das parcelas)
     * @param list<array{vencimento:string,valor:int}> $parcelas
     * @return list<int> ids dos títulos
     */
    public static function parcelar(array $d, array $parcelas, bool $verificarOrcamento = true): array
    {
        if (!$parcelas) {
            throw ValidationException::one('parcelas', 'Informe ao menos uma parcela.');
        }
        $soma = 0;
        foreach ($parcelas as $i => $p) {
            $v = (int) ($p['valor'] ?? 0);
            if ($v <= 0) {
                throw ValidationException::one('parcelas', sprintf('Parcela %d com valor inválido.', $i + 1));
            }
            $soma += $v;
        }
        $d['valor_total'] = $soma;
        return DB::tx(static function () use ($d, $parcelas, $verificarOrcamento): array {
            $base = self::preparar($d);
            if ($verificarOrcamento) {
                self::checarOrcamento($base);
            }
            $n = count($parcelas);
            $ids = [];
            foreach (array_values($parcelas) as $i => $parc) {
                $p = $base;
                $p['valor_total'] = (int) $parc['valor'];
                $p['parcela'] = $i + 1;
                $p['parcelas'] = $n;
                $p['data_vencimento'] = self::data((string) $parc['vencimento'], 'parcelas', 'Vencimento da parcela ' . ($i + 1));
                if ($base['rateio']) {
                    $p['rateio'] = self::rateioParcial($base['rateio'], $p['valor_total']);
                }
                $ids[] = self::inserir($p, $parc['liquidar'] ?? null);
            }
            return $ids;
        });
    }

    /**
     * Edita um título aberto e sem baixas. Títulos gerados por vendas/compras só têm vencimento,
     * conta prevista, forma de pagamento, documento e observações editáveis.
     * @param array<string,mixed> $d
     */
    public static function editar(int $id, array $d, ?int $versao = null): void
    {
        DB::tx(static function () use ($id, $d, $versao): void {
            $t = self::travar($id);
            if ($versao !== null && (int) $t['versao'] !== $versao) {
                throw new HttpException(409, 'Este registro foi alterado por outra pessoa. Recarregue a página e refaça a alteração.');
            }
            if ($t['tipo'] === 'PROVISAO' || (int) $t['sinal'] !== 1 || (int) $t['estornado'] === 1 || $t['status'] !== 'ABERTO' || Dec::cents((string) $t['valor_liquidado']) !== 0) {
                throw ValidationException::one('status', 'Somente títulos em aberto e sem baixas podem ser editados. Use o estorno para corrigir.');
            }
            $empresaId = (int) $t['empresa_id'];
            Periodo::assertAberto((string) $t['data_competencia'], $empresaId, 'data_competencia', 'Competência atual do título');
            $manual = $t['origem'] === 'MANUAL';
            $antesRateio = Rateio::paraAuditoria(array_map(static fn (array $r): array => [
                'centro_custo_id' => (int) $r['centro_custo_id'], 'unidade_id' => $r['unidade_id'] !== null ? (int) $r['unidade_id'] : null,
                'percentual' => Dec::e4((string) $r['percentual']), 'valor' => Dec::cents((string) $r['valor']),
            ], DB::all('SELECT * FROM lancamentos_rateio WHERE lancamento_id = ? ORDER BY id', [$id])));

            $novo = [
                'tipo' => $t['tipo'],
                'empresa_id' => $empresaId,
                'descricao' => $manual ? ($d['descricao'] ?? $t['descricao']) : $t['descricao'],
                'plano_conta_id' => $manual ? ($d['plano_conta_id'] ?? $t['plano_conta_id']) : $t['plano_conta_id'],
                'valor_total' => $manual && isset($d['valor_total']) ? (int) $d['valor_total'] : Dec::cents((string) $t['valor_total']),
                'data_competencia' => $manual ? ($d['data_competencia'] ?? $t['data_competencia']) : $t['data_competencia'],
                'data_emissao' => $manual ? ($d['data_emissao'] ?? $t['data_emissao']) : $t['data_emissao'],
                'data_vencimento' => $d['data_vencimento'] ?? $t['data_vencimento'],
                'parceiro_id' => $manual ? (array_key_exists('parceiro_id', $d) ? $d['parceiro_id'] : $t['parceiro_id']) : $t['parceiro_id'],
                'conta_financeira_id' => array_key_exists('conta_financeira_id', $d) ? $d['conta_financeira_id'] : $t['conta_financeira_id'],
                'forma_pagamento_id' => array_key_exists('forma_pagamento_id', $d) ? $d['forma_pagamento_id'] : $t['forma_pagamento_id'],
                'documento' => array_key_exists('documento', $d) ? $d['documento'] : $t['documento'],
                'observacoes' => array_key_exists('observacoes', $d) ? $d['observacoes'] : $t['observacoes'],
                'parcela' => (int) $t['parcela'],
                'parcelas' => (int) $t['parcelas'],
                'origem' => $t['origem'],
                'origem_id' => $t['origem_id'],
                'rateio' => $manual && isset($d['rateio']) ? $d['rateio'] : array_map(static fn (array $r): array => [
                    'centro_custo_id' => (int) $r['centro_custo_id'], 'unidade_id' => $r['unidade_id'],
                    'percentual' => Dec::e4((string) $r['percentual']),
                ], DB::all('SELECT * FROM lancamentos_rateio WHERE lancamento_id = ? ORDER BY id', [$id])),
            ];
            $p = self::preparar($novo);
            $mudouValor = $p['valor_total'] !== Dec::cents((string) $t['valor_total']) || $p['plano_conta_id'] !== (int) $t['plano_conta_id']
                || $p['data_competencia'] !== (string) $t['data_competencia'] || Rateio::paraAuditoria($p['rateio']) !== $antesRateio;
            if ($mudouValor) {
                self::checarOrcamento($p, $id);
            }
            $campos = [
                'descricao' => $p['descricao'], 'plano_conta_id' => $p['plano_conta_id'], 'valor_total' => Dec::money($p['valor_total']),
                'data_competencia' => $p['data_competencia'], 'data_emissao' => $p['data_emissao'], 'data_vencimento' => $p['data_vencimento'],
                'parceiro_id' => $p['parceiro_id'], 'conta_financeira_id' => $p['conta_financeira_id'], 'forma_pagamento_id' => $p['forma_pagamento_id'],
                'documento' => $p['documento'], 'observacoes' => $p['observacoes'],
            ];
            $antes = [];
            $depois = [];
            foreach ($campos as $k => $v) {
                $old = $t[$k];
                if ((string) ($old ?? '') !== (string) ($v ?? '')) {
                    $antes[$k] = $old;
                    $depois[$k] = $v;
                }
            }
            $novoRateio = Rateio::paraAuditoria($p['rateio']);
            if ($novoRateio !== $antesRateio) {
                $antes['rateio'] = $antesRateio;
                $depois['rateio'] = $novoRateio;
                DB::exec('DELETE FROM lancamentos_rateio WHERE lancamento_id = ?', [$id]);
                Rateio::gravar($id, $p['rateio']);
            }
            if (!$depois) {
                return;
            }
            $campos['atualizado_em'] = DB::now();
            $campos['atualizado_por'] = Auth::id();
            $campos['versao'] = (int) $t['versao'] + 1;
            DB::update('lancamentos', $campos, 'id = ?', [$id]);
            Audit::record('lancamentos', $id, 'EDITAR', $antes, $depois, null, $empresaId);
        });
    }

    /**
     * Cancela um título lançado por engano (aberto, sem baixas, competência em período aberto).
     * $interno = true quando o cancelamento parte do documento de origem (venda, compra...).
     */
    public static function cancelar(int $id, string $motivo, bool $interno = false): void
    {
        $motivo = Repo::motivo($motivo);
        DB::tx(static function () use ($id, $motivo, $interno): void {
            $t = self::travar($id);
            if (!$interno && $t['origem'] !== 'MANUAL') {
                throw ValidationException::one('origem', 'Este lançamento foi gerado automaticamente (' . self::origemRotulo((string) $t['origem']) . '). Cancele ou estorne pelo documento de origem.');
            }
            if ($t['status'] === 'CANCELADO') {
                throw ValidationException::one('status', 'Este lançamento já está cancelado.');
            }
            if ((int) $t['sinal'] !== 1 || (int) $t['estornado'] === 1) {
                throw ValidationException::one('status', 'Lançamentos estornados ou de estorno não podem ser cancelados.');
            }
            if ($t['tipo'] !== 'PROVISAO' && (Dec::cents((string) $t['valor_liquidado']) !== 0 || self::temBaixasAtivas($id))) {
                throw ValidationException::one('status', 'Este título possui baixas. Estorne as baixas antes de cancelar.');
            }
            if (!Periodo::aberto((string) $t['data_competencia'], (int) $t['empresa_id'])) {
                throw ValidationException::one('data_competencia', 'A competência deste lançamento está em período fechado. Use o estorno, que registra a correção em período aberto.');
            }
            DB::update('lancamentos', [
                'status' => 'CANCELADO', 'cancelado_em' => DB::now(), 'cancelado_por' => Auth::id(), 'motivo_cancelamento' => $motivo,
                'atualizado_em' => DB::now(), 'atualizado_por' => Auth::id(), 'versao' => (int) $t['versao'] + 1,
            ], 'id = ?', [$id]);
            Audit::record('lancamentos', $id, 'CANCELAR', ['status' => $t['status']], ['status' => 'CANCELADO'], $motivo, (int) $t['empresa_id']);
        });
    }

    /**
     * Estorna um título sem baixas ou uma provisão: cria o espelho com sinal −1 em período aberto.
     * @return int id do lançamento de estorno
     */
    public static function estornar(int $id, string $motivo, ?string $data = null, bool $interno = false): int
    {
        $motivo = Repo::motivo($motivo);
        return DB::tx(static function () use ($id, $motivo, $data, $interno): int {
            $t = self::travar($id);
            if (!$interno && $t['origem'] !== 'MANUAL' && $t['origem'] !== 'RECORRENCIA') {
                throw ValidationException::one('origem', 'Este lançamento foi gerado automaticamente (' . self::origemRotulo((string) $t['origem']) . '). Estorne pelo documento de origem.');
            }
            if ($t['status'] === 'CANCELADO') {
                throw ValidationException::one('status', 'Lançamento cancelado não pode ser estornado.');
            }
            if ((int) $t['sinal'] !== 1) {
                throw ValidationException::one('status', 'Não é possível estornar um estorno.');
            }
            if ((int) $t['estornado'] === 1) {
                throw ValidationException::one('status', 'Este lançamento já foi estornado.');
            }
            if ($t['tipo'] !== 'PROVISAO' && (Dec::cents((string) $t['valor_liquidado']) !== 0 || self::temBaixasAtivas($id))) {
                throw ValidationException::one('status', 'Este título possui baixas. Estorne as baixas antes de estornar o título.');
            }
            $empresaId = (int) $t['empresa_id'];
            if ($data === null) {
                $data = Periodo::aberto((string) $t['data_competencia'], $empresaId) ? (string) $t['data_competencia'] : Periodo::dataEstorno($empresaId);
            }
            $data = self::data($data, 'data', 'Data do estorno');
            Periodo::assertAberto($data, $empresaId, 'data', 'Data do estorno');
            $valor = Dec::cents((string) $t['valor_total']);
            $estornoId = DB::insert('lancamentos', [
                'empresa_id' => $empresaId,
                'tipo' => $t['tipo'],
                'natureza' => $t['natureza'],
                'sinal' => -1,
                'estorno_de_id' => $id,
                'documento' => $t['documento'],
                'parcela' => (int) $t['parcela'],
                'parcelas' => (int) $t['parcelas'],
                'descricao' => mb_substr('Estorno: ' . $t['descricao'], 0, 255),
                'parceiro_id' => $t['parceiro_id'],
                'plano_conta_id' => (int) $t['plano_conta_id'],
                'conta_financeira_id' => $t['conta_financeira_id'],
                'forma_pagamento_id' => $t['forma_pagamento_id'],
                'valor_total' => Dec::money($valor),
                'valor_liquidado' => Dec::money($valor),
                'data_emissao' => $data,
                'data_competencia' => $data,
                'data_vencimento' => $data,
                'status' => 'LIQUIDADO',
                'origem' => $t['origem'],
                'origem_id' => $t['origem_id'],
                'observacoes' => $motivo,
                'demo' => (int) $t['demo'],
                'criado_por' => Auth::id(),
            ]);
            DB::exec(
                'INSERT INTO lancamentos_rateio (lancamento_id, centro_custo_id, unidade_id, percentual, valor)
                 SELECT ?, centro_custo_id, unidade_id, percentual, valor FROM lancamentos_rateio WHERE lancamento_id = ? ORDER BY id',
                [$estornoId, $id]
            );
            DB::update('lancamentos', [
                'estornado' => 1, 'status' => 'LIQUIDADO', 'valor_liquidado' => Dec::money($valor),
                'atualizado_em' => DB::now(), 'atualizado_por' => Auth::id(), 'versao' => (int) $t['versao'] + 1,
            ], 'id = ?', [$id]);
            Audit::record('lancamentos', $id, 'ESTORNAR', ['status' => $t['status'], 'estornado' => 0], ['estornado' => 1, 'estorno_id' => $estornoId, 'data_estorno' => $data], $motivo, $empresaId);
            Audit::record('lancamentos', $estornoId, 'CRIAR', null, ['estorno_de_id' => $id, 'sinal' => -1, 'valor_total' => Dec::money($valor), 'data_competencia' => $data], $motivo, $empresaId);
            return $estornoId;
        });
    }

    /**
     * Baixa (total ou parcial) de um título a receber/a pagar.
     *
     * @param array<string,mixed> $d data_pagamento, conta_financeira_id, valor (principal, centavos; padrão = saldo),
     *   juros, multa, desconto, taxa (centavos), forma_pagamento_id, observacao, lote
     * @return int id da liquidação
     */
    public static function baixar(int $id, array $d): int
    {
        return DB::tx(static function () use ($id, $d): int {
            $t = self::travar($id);
            if ($t['tipo'] === 'PROVISAO') {
                throw ValidationException::one('tipo', 'Provisões não têm baixa financeira.');
            }
            if (!in_array($t['status'], ['ABERTO', 'PARCIAL'], true) || (int) $t['sinal'] !== 1 || (int) $t['estornado'] === 1) {
                throw ValidationException::one('status', 'Este título não está em aberto.');
            }
            $empresaId = (int) $t['empresa_id'];
            $saldo = Dec::cents((string) $t['valor_total']) - Dec::cents((string) $t['valor_liquidado']);
            $valor = isset($d['valor']) && $d['valor'] !== null && $d['valor'] !== '' ? (int) $d['valor'] : $saldo;
            if ($valor <= 0) {
                throw ValidationException::one('valor', 'Informe o valor da baixa.');
            }
            if ($valor > $saldo) {
                throw ValidationException::one('valor', sprintf('O valor da baixa (R$ %s) é maior que o saldo do título (R$ %s).', Dec::format($valor, 2), Dec::format($saldo, 2)));
            }
            $juros = max(0, (int) ($d['juros'] ?? 0));
            $multa = max(0, (int) ($d['multa'] ?? 0));
            $desconto = max(0, (int) ($d['desconto'] ?? 0));
            $taxa = max(0, (int) ($d['taxa'] ?? 0));
            $data = self::data((string) ($d['data_pagamento'] ?? date('Y-m-d')), 'data_pagamento', 'Data do pagamento');
            if ($data > date('Y-m-d')) {
                throw ValidationException::one('data_pagamento', 'A data do pagamento não pode estar no futuro.');
            }
            Periodo::assertAberto($data, $empresaId, 'data_pagamento', 'Data do pagamento');
            $contaId = (int) ($d['conta_financeira_id'] ?? $t['conta_financeira_id'] ?? 0);
            self::contaValida($contaId, $empresaId);
            $formaId = isset($d['forma_pagamento_id']) && (int) $d['forma_pagamento_id'] > 0 ? (int) $d['forma_pagamento_id'] : ($t['forma_pagamento_id'] !== null ? (int) $t['forma_pagamento_id'] : null);

            $receber = $t['tipo'] === 'RECEBER';
            $mov = $receber ? $valor + $juros + $multa - $desconto - $taxa : $valor + $juros + $multa + $taxa - $desconto;
            if ($mov < 0) {
                throw ValidationException::one('desconto', 'Descontos e taxas não podem superar o valor recebido/pago.');
            }

            $liqId = DB::insert('lancamentos_liquidacoes', [
                'lancamento_id' => $id,
                'empresa_id' => $empresaId,
                'conta_financeira_id' => $contaId,
                'forma_pagamento_id' => $formaId,
                'data_pagamento' => $data,
                'valor' => Dec::money($valor),
                'juros' => Dec::money($juros),
                'multa' => Dec::money($multa),
                'desconto' => Dec::money($desconto),
                'taxa' => Dec::money($taxa),
                'valor_movimentado' => Dec::money($mov),
                'lote' => isset($d['lote']) ? mb_substr((string) $d['lote'], 0, 36) : null,
                'observacao' => isset($d['observacao']) && trim((string) $d['observacao']) !== '' ? mb_substr(trim((string) $d['observacao']), 0, 255) : null,
                'criado_por' => Auth::id(),
            ]);

            $liquidado = Dec::cents((string) $t['valor_liquidado']) + $valor;
            $status = $liquidado >= Dec::cents((string) $t['valor_total']) ? 'LIQUIDADO' : 'PARCIAL';
            DB::update('lancamentos', [
                'valor_liquidado' => Dec::money($liquidado),
                'status' => $status,
                'data_pagamento' => $status === 'LIQUIDADO' ? $data : null,
                'atualizado_em' => DB::now(), 'atualizado_por' => Auth::id(), 'versao' => (int) $t['versao'] + 1,
            ], 'id = ?', [$id]);

            // Efeitos de resultado da baixa (rateados como o título).
            $ajustes = [];
            if ($juros + $multa > 0) {
                $ajustes[] = [$receber ? 'juros_recebidos' : 'juros_pagos', $receber ? 'C' : 'D', $juros + $multa, 'Juros/multa'];
            }
            if ($desconto > 0) {
                $ajustes[] = [$receber ? 'descontos_concedidos' : 'descontos_obtidos', $receber ? 'D' : 'C', $desconto, 'Desconto'];
            }
            if ($taxa > 0) {
                $ajustes[] = [$receber ? 'taxas_cartao' : 'tarifas_bancarias', 'D', $taxa, $receber ? 'Taxa' : 'Tarifa'];
            }
            foreach ($ajustes as [$papel, $natureza, $v, $rotulo]) {
                self::criar([
                    'empresa_id' => $empresaId,
                    'tipo' => 'PROVISAO',
                    'natureza' => $natureza,
                    'descricao' => mb_substr($rotulo . ' — ' . $t['descricao'], 0, 255),
                    'plano_conta_id' => PlanoContas::papel($papel, $empresaId),
                    'valor_total' => $v,
                    'data_competencia' => $data,
                    'parceiro_id' => $t['parceiro_id'],
                    'documento' => $t['documento'],
                    'origem' => 'BAIXA',
                    'origem_id' => $liqId,
                    'rateio' => Rateio::proporcional($id, $v),
                    'demo' => (int) $t['demo'],
                ], false);
            }

            Audit::record('lancamentos', $id, 'BAIXAR', ['valor_liquidado' => $t['valor_liquidado'], 'status' => $t['status']], [
                'valor_liquidado' => Dec::money($liquidado), 'status' => $status, 'liquidacao_id' => $liqId, 'data_pagamento' => $data,
                'conta_financeira_id' => $contaId, 'valor' => Dec::money($valor), 'juros' => Dec::money($juros), 'multa' => Dec::money($multa),
                'desconto' => Dec::money($desconto), 'taxa' => Dec::money($taxa), 'valor_movimentado' => Dec::money($mov),
            ], null, $empresaId);
            return $liqId;
        });
    }

    /**
     * Baixa vários títulos pelo saldo, na mesma data e conta (baixa em lote).
     * @param list<int> $ids
     * @return array{lote:string,quantidade:int,total:int,liquidacoes:list<int>}
     */
    public static function baixarLote(array $ids, array $d): array
    {
        $ids = array_values(array_unique(array_map('intval', $ids)));
        if (!$ids) {
            throw ValidationException::one('ids', 'Selecione ao menos um título.');
        }
        $lote = self::uuid();
        return DB::tx(static function () use ($ids, $d, $lote): array {
            $tipos = DB::col('SELECT DISTINCT tipo FROM lancamentos WHERE id IN (' . DB::in($ids) . ')', $ids);
            if (count($tipos) !== 1) {
                throw ValidationException::one('ids', 'Selecione apenas títulos a receber ou apenas títulos a pagar.');
            }
            $liqs = [];
            $total = 0;
            foreach ($ids as $id) {
                $t = DB::one('SELECT valor_total, valor_liquidado, empresa_id FROM lancamentos WHERE id = ?', [$id]);
                if (!$t) {
                    throw new HttpException(404, 'Título não encontrado.');
                }
                self::assertEmpresaAcessivel((int) $t['empresa_id']);
                $liqs[] = self::baixar($id, [
                    'data_pagamento' => $d['data_pagamento'] ?? date('Y-m-d'),
                    'conta_financeira_id' => $d['conta_financeira_id'] ?? null,
                    'forma_pagamento_id' => $d['forma_pagamento_id'] ?? null,
                    'observacao' => $d['observacao'] ?? 'Baixa em lote',
                    'lote' => $lote,
                ]);
                $total += Dec::cents((string) $t['valor_total']) - Dec::cents((string) $t['valor_liquidado']);
            }
            return ['lote' => $lote, 'quantidade' => count($liqs), 'total' => $total, 'liquidacoes' => $liqs];
        });
    }

    /**
     * Estorna uma baixa: devolve o saldo ao título e reverte juros/descontos/taxas lançados nela.
     * @return int id da liquidação de estorno
     */
    public static function estornarBaixa(int $liqId, string $motivo, ?string $data = null): int
    {
        $motivo = Repo::motivo($motivo);
        return DB::tx(static function () use ($liqId, $motivo, $data): int {
            $l = DB::one('SELECT * FROM lancamentos_liquidacoes WHERE id = ? FOR UPDATE', [$liqId]);
            if (!$l) {
                throw new HttpException(404, 'Baixa não encontrada.');
            }
            if ((int) $l['sinal'] !== 1) {
                throw ValidationException::one('baixa', 'Não é possível estornar um estorno de baixa.');
            }
            if ((int) $l['estornada'] === 1) {
                throw ValidationException::one('baixa', 'Esta baixa já foi estornada.');
            }
            if ((int) $l['conciliado'] === 1) {
                throw ValidationException::one('baixa', 'Esta baixa está conciliada com o extrato bancário. Desfaça a conciliação antes de estornar.');
            }
            $t = self::travar((int) $l['lancamento_id']);
            $empresaId = (int) $t['empresa_id'];
            if ($data === null) {
                $data = Periodo::aberto((string) $l['data_pagamento'], $empresaId) ? (string) $l['data_pagamento'] : Periodo::dataEstorno($empresaId);
            }
            $data = self::data($data, 'data', 'Data do estorno');
            Periodo::assertAberto($data, $empresaId, 'data', 'Data do estorno da baixa');

            $estId = DB::insert('lancamentos_liquidacoes', [
                'lancamento_id' => (int) $l['lancamento_id'],
                'empresa_id' => $empresaId,
                'conta_financeira_id' => (int) $l['conta_financeira_id'],
                'forma_pagamento_id' => $l['forma_pagamento_id'],
                'data_pagamento' => $data,
                'valor' => $l['valor'],
                'juros' => $l['juros'],
                'multa' => $l['multa'],
                'desconto' => $l['desconto'],
                'taxa' => $l['taxa'],
                'valor_movimentado' => $l['valor_movimentado'],
                'sinal' => -1,
                'estorno_de_id' => $liqId,
                'observacao' => mb_substr('Estorno: ' . $motivo, 0, 255),
                'criado_por' => Auth::id(),
            ]);
            DB::exec('UPDATE lancamentos_liquidacoes SET estornada = 1 WHERE id = ?', [$liqId]);

            $liquidado = Dec::cents((string) $t['valor_liquidado']) - Dec::cents((string) $l['valor']);
            if ($liquidado < 0) {
                throw new \LogicException('Saldo liquidado negativo ao estornar baixa #' . $liqId);
            }
            DB::update('lancamentos', [
                'valor_liquidado' => Dec::money($liquidado),
                'status' => $liquidado === 0 ? 'ABERTO' : 'PARCIAL',
                'data_pagamento' => null,
                'atualizado_em' => DB::now(), 'atualizado_por' => Auth::id(), 'versao' => (int) $t['versao'] + 1,
            ], 'id = ?', [(int) $t['id']]);

            foreach (DB::col("SELECT id FROM lancamentos WHERE origem = 'BAIXA' AND origem_id = ? AND sinal = 1 AND estornado = 0 AND status <> 'CANCELADO'", [$liqId]) as $ajusteId) {
                self::estornar((int) $ajusteId, $motivo, $data, true);
            }
            Audit::record('lancamentos_liquidacoes', $liqId, 'ESTORNAR', ['estornada' => 0], ['estornada' => 1, 'estorno_id' => $estId, 'data' => $data], $motivo, $empresaId);
            Audit::record('lancamentos', (int) $t['id'], 'ESTORNAR_BAIXA', ['valor_liquidado' => $t['valor_liquidado'], 'status' => $t['status']], ['valor_liquidado' => Dec::money($liquidado), 'status' => $liquidado === 0 ? 'ABERTO' : 'PARCIAL'], $motivo, $empresaId);
            return $estId;
        });
    }

    /**
     * Transferência entre contas financeiras do mesmo grupo.
     * @param array<string,mixed> $d conta_origem_id, conta_destino_id, valor (centavos), data, descricao
     */
    public static function transferir(array $d): int
    {
        return DB::tx(static function () use ($d): int {
            $origem = (int) ($d['conta_origem_id'] ?? 0);
            $destino = (int) ($d['conta_destino_id'] ?? 0);
            $valor = (int) ($d['valor'] ?? 0);
            if ($origem === $destino) {
                throw ValidationException::one('conta_destino_id', 'Escolha contas de origem e destino diferentes.');
            }
            if ($valor <= 0) {
                throw ValidationException::one('valor', 'Informe o valor da transferência.');
            }
            $empresaId = (int) DB::val('SELECT empresa_id FROM contas_financeiras WHERE id = ?', [$origem]);
            if ($empresaId <= 0) {
                throw ValidationException::one('conta_origem_id', 'Conta de origem inválida.');
            }
            self::contaValida($origem, $empresaId, 'conta_origem_id');
            self::contaValida($destino, $empresaId, 'conta_destino_id');
            $data = self::data((string) ($d['data'] ?? date('Y-m-d')), 'data', 'Data');
            if ($data > date('Y-m-d')) {
                throw ValidationException::one('data', 'A data da transferência não pode estar no futuro.');
            }
            Periodo::assertAberto($data, $empresaId, 'data', 'Data da transferência');
            $descricao = trim((string) ($d['descricao'] ?? '')) ?: 'Transferência entre contas';
            $id = DB::insert('transferencias', [
                'empresa_id' => $empresaId, 'conta_origem_id' => $origem, 'conta_destino_id' => $destino, 'data' => $data,
                'valor' => Dec::money($valor), 'descricao' => mb_substr($descricao, 0, 255), 'demo' => empty($d['demo']) ? 0 : 1, 'criado_por' => Auth::id(),
            ]);
            Audit::record('transferencias', $id, 'CRIAR', null, ['conta_origem_id' => $origem, 'conta_destino_id' => $destino, 'valor' => Dec::money($valor), 'data' => $data], null, $empresaId);
            return $id;
        });
    }

    public static function estornarTransferencia(int $id, string $motivo, ?string $data = null): int
    {
        $motivo = Repo::motivo($motivo);
        return DB::tx(static function () use ($id, $motivo, $data): int {
            $t = DB::one('SELECT * FROM transferencias WHERE id = ? FOR UPDATE', [$id]);
            if (!$t) {
                throw new HttpException(404, 'Transferência não encontrada.');
            }
            self::assertEmpresaAcessivel((int) $t['empresa_id']);
            if ((int) $t['sinal'] !== 1 || (int) $t['estornada'] === 1) {
                throw ValidationException::one('transferencia', 'Esta transferência não pode ser estornada.');
            }
            if ((int) $t['conciliado_origem'] === 1 || (int) $t['conciliado_destino'] === 1) {
                throw ValidationException::one('transferencia', 'Esta transferência está conciliada. Desfaça a conciliação antes de estornar.');
            }
            $empresaId = (int) $t['empresa_id'];
            $data ??= Periodo::aberto((string) $t['data'], $empresaId) ? (string) $t['data'] : Periodo::dataEstorno($empresaId);
            Periodo::assertAberto($data, $empresaId, 'data', 'Data do estorno');
            $estId = DB::insert('transferencias', [
                'empresa_id' => $empresaId, 'conta_origem_id' => $t['conta_origem_id'], 'conta_destino_id' => $t['conta_destino_id'],
                'data' => $data, 'valor' => $t['valor'], 'descricao' => mb_substr('Estorno: ' . $t['descricao'], 0, 255),
                'sinal' => -1, 'estorno_de_id' => $id, 'demo' => (int) ($t['demo'] ?? 0), 'criado_por' => Auth::id(),
            ]);
            DB::exec('UPDATE transferencias SET estornada = 1 WHERE id = ?', [$id]);
            Audit::record('transferencias', $id, 'ESTORNAR', ['estornada' => 0], ['estornada' => 1, 'estorno_id' => $estId], $motivo, $empresaId);
            return $estId;
        });
    }

    /** Saldo de uma conta financeira até a data (inclusive), em centavos. */
    public static function saldoConta(int $contaId, ?string $ate = null): int
    {
        $c = DB::one('SELECT saldo_inicial, data_saldo_inicial FROM contas_financeiras WHERE id = ?', [$contaId]);
        if (!$c) {
            return 0;
        }
        $ate ??= '9999-12-31';
        $desde = (string) $c['data_saldo_inicial'];
        $mov = DB::val(
            "SELECT COALESCE(SUM(CASE WHEN t.tipo = 'RECEBER' THEN 1 ELSE -1 END * l.sinal * l.valor_movimentado), 0)
             FROM lancamentos_liquidacoes l JOIN lancamentos t ON t.id = l.lancamento_id
             WHERE l.conta_financeira_id = ? AND l.data_pagamento >= ? AND l.data_pagamento <= ?",
            [$contaId, $desde, $ate]
        );
        $trf = DB::val(
            'SELECT COALESCE(SUM(CASE WHEN conta_destino_id = ? THEN 1 ELSE -1 END * sinal * valor), 0)
             FROM transferencias WHERE (conta_origem_id = ? OR conta_destino_id = ?) AND data >= ? AND data <= ?',
            [$contaId, $contaId, $contaId, $desde, $ate]
        );
        return Dec::cents((string) $c['saldo_inicial']) + Dec::cents((string) $mov) + Dec::cents((string) $trf);
    }

    /**
     * Contas financeiras com saldo atual.
     * @param list<int>|null $empresaIds null = grupo da empresa ativa
     * @return list<array<string,mixed>>
     */
    public static function contasComSaldo(?array $empresaIds = null, bool $somenteAtivas = true): array
    {
        $empresaIds ??= Empresa::grupo();
        if (!$empresaIds) {
            return [];
        }
        $rows = DB::all(
            'SELECT c.*, e.nome AS empresa_nome FROM contas_financeiras c JOIN empresas_unidades e ON e.id = c.empresa_id
             WHERE c.empresa_id IN (' . DB::in($empresaIds) . ')' . ($somenteAtivas ? ' AND c.ativo = 1' : '') . ' ORDER BY c.tipo, c.nome',
            $empresaIds
        );
        foreach ($rows as &$r) {
            $r['saldo'] = self::saldoConta((int) $r['id']);
        }
        return $rows;
    }

    /**
     * Extrato da conta: movimentos no período com saldo corrente.
     * @return array{saldo_anterior:int,linhas:list<array<string,mixed>>,saldo_final:int,entradas:int,saidas:int}
     */
    public static function extrato(int $contaId, string $de, string $ate): array
    {
        $anterior = self::saldoConta($contaId, date('Y-m-d', (int) strtotime($de . ' -1 day')));
        $desde = (string) DB::val('SELECT data_saldo_inicial FROM contas_financeiras WHERE id = ?', [$contaId]);
        $de = max($de, $desde);
        $linhas = DB::all(
            "SELECT * FROM (
               SELECT l.data_pagamento AS data, 'BAIXA' AS origem, l.id, t.id AS lancamento_id, t.descricao, t.documento, p.nome AS parceiro,
                      CASE WHEN t.tipo = 'RECEBER' THEN 1 ELSE -1 END * l.sinal * l.valor_movimentado AS valor, l.conciliado, l.sinal, l.criado_em
               FROM lancamentos_liquidacoes l JOIN lancamentos t ON t.id = l.lancamento_id LEFT JOIN parceiros p ON p.id = t.parceiro_id
               WHERE l.conta_financeira_id = ? AND l.data_pagamento BETWEEN ? AND ?
               UNION ALL
               SELECT tr.data, 'TRANSFERENCIA', tr.id, NULL, tr.descricao, NULL, NULL,
                      CASE WHEN tr.conta_destino_id = ? THEN 1 ELSE -1 END * tr.sinal * tr.valor,
                      CASE WHEN tr.conta_destino_id = ? THEN tr.conciliado_destino ELSE tr.conciliado_origem END, tr.sinal, tr.criado_em
               FROM transferencias tr WHERE (tr.conta_origem_id = ? OR tr.conta_destino_id = ?) AND tr.data BETWEEN ? AND ?
             ) x ORDER BY data, criado_em, id",
            [$contaId, $de, $ate, $contaId, $contaId, $contaId, $contaId, $de, $ate]
        );
        $saldo = $anterior;
        $entradas = 0;
        $saidas = 0;
        foreach ($linhas as &$l) {
            $v = Dec::cents((string) $l['valor']);
            $l['valor'] = $v;
            $saldo += $v;
            $l['saldo'] = $saldo;
            if ($v >= 0) {
                $entradas += $v;
            } else {
                $saidas -= $v;
            }
        }
        return ['saldo_anterior' => $anterior, 'linhas' => $linhas, 'saldo_final' => $saldo, 'entradas' => $entradas, 'saidas' => $saidas];
    }

    /** Valor sugerido de taxa para recebimento com a forma de pagamento (MDR + taxa fixa). */
    public static function taxaSugerida(?int $formaId, int $valor): int
    {
        if (!$formaId) {
            return 0;
        }
        $f = DB::one('SELECT taxa_percentual, taxa_fixa FROM formas_pagamento WHERE id = ?', [$formaId]);
        if (!$f) {
            return 0;
        }
        return Dec::percentOf($valor, Dec::e4((string) $f['taxa_percentual'])) + Dec::cents((string) $f['taxa_fixa']);
    }

    /** @return array<string,mixed> */
    public static function travar(int $id): array
    {
        $t = DB::one('SELECT * FROM lancamentos WHERE id = ? FOR UPDATE', [$id]);
        if (!$t) {
            throw new HttpException(404, 'Lançamento não encontrado.');
        }
        self::assertEmpresaAcessivel((int) $t['empresa_id']);
        return $t;
    }

    public static function origemRotulo(string $origem): string
    {
        return [
            'MANUAL' => 'lançamento manual', 'VENDA' => 'venda', 'COMPRA' => 'compra', 'BAIXA' => 'baixa de título', 'ESTOQUE' => 'ajuste de estoque',
            'CAIXA' => 'fechamento de caixa', 'RECORRENCIA' => 'recorrência', 'PATRIMONIO' => 'patrimônio', 'DEPRECIACAO' => 'depreciação',
            'COMISSAO' => 'comissões',
        ][$origem] ?? mb_strtolower($origem);
    }

    // ------------------------------------------------------------------ internos

    /**
     * Valida e normaliza os dados de um lançamento.
     * @param array<string,mixed> $d
     * @return array<string,mixed>
     */
    private static function preparar(array $d): array
    {
        $empresaId = (int) ($d['empresa_id'] ?? Empresa::id());
        self::assertEmpresaAcessivel($empresaId);
        $tipo = (string) ($d['tipo'] ?? '');
        if (!isset(self::TIPOS[$tipo])) {
            throw ValidationException::one('tipo', 'Tipo de lançamento inválido.');
        }
        $natureza = match ($tipo) {
            'RECEBER' => 'C',
            'PAGAR' => 'D',
            default => in_array($d['natureza'] ?? null, ['C', 'D'], true) ? (string) $d['natureza'] : throw ValidationException::one('natureza', 'Informe se a provisão é crédito ou débito.'),
        };
        $descricao = trim((string) ($d['descricao'] ?? ''));
        if (mb_strlen($descricao) < 3) {
            throw ValidationException::one('descricao', 'Descreva o lançamento (mínimo 3 caracteres).');
        }
        $valor = (int) ($d['valor_total'] ?? 0);
        if ($valor <= 0) {
            throw ValidationException::one('valor_total', 'Informe um valor maior que zero.');
        }
        $plano = PlanoContas::lancavel((int) ($d['plano_conta_id'] ?? 0), $empresaId);
        $competencia = self::data((string) ($d['data_competencia'] ?? ''), 'data_competencia', 'Competência');
        Periodo::assertAberto($competencia, $empresaId, 'data_competencia', 'Competência');
        $emissao = isset($d['data_emissao']) && $d['data_emissao'] !== '' && $d['data_emissao'] !== null
            ? self::data((string) $d['data_emissao'], 'data_emissao', 'Emissão') : min($competencia, date('Y-m-d'));
        $vencimento = isset($d['data_vencimento']) && $d['data_vencimento'] !== '' && $d['data_vencimento'] !== null
            ? self::data((string) $d['data_vencimento'], 'data_vencimento', 'Vencimento') : ($tipo === 'PROVISAO' ? $competencia : null);
        if ($vencimento === null) {
            throw ValidationException::one('data_vencimento', 'Informe o vencimento.');
        }
        $parceiro = isset($d['parceiro_id']) && (int) $d['parceiro_id'] > 0 ? (int) $d['parceiro_id'] : null;
        if ($parceiro !== null && !DB::val('SELECT 1 FROM parceiros WHERE id = ?', [$parceiro])) {
            throw ValidationException::one('parceiro_id', 'Cliente/fornecedor inválido.');
        }
        $conta = isset($d['conta_financeira_id']) && (int) $d['conta_financeira_id'] > 0 ? (int) $d['conta_financeira_id'] : null;
        if ($conta !== null) {
            self::contaValida($conta, $empresaId);
        }
        $forma = isset($d['forma_pagamento_id']) && (int) $d['forma_pagamento_id'] > 0 ? (int) $d['forma_pagamento_id'] : null;
        if ($forma !== null && !DB::val('SELECT 1 FROM formas_pagamento WHERE id = ?', [$forma])) {
            throw ValidationException::one('forma_pagamento_id', 'Forma de pagamento inválida.');
        }
        $linhas = $d['rateio'] ?? [];
        $rateio = Rateio::normalizar(is_array($linhas) ? $linhas : [], $valor, $empresaId, $plano['tipo'] !== 'PATRIMONIAL');
        return [
            'empresa_id' => $empresaId,
            'tipo' => $tipo,
            'natureza' => $natureza,
            'descricao' => mb_substr($descricao, 0, 255),
            'plano_conta_id' => (int) $plano['id'],
            'plano_tipo' => (string) $plano['tipo'],
            'valor_total' => $valor,
            'data_emissao' => $emissao,
            'data_competencia' => $competencia,
            'data_vencimento' => $vencimento,
            'parceiro_id' => $parceiro,
            'conta_financeira_id' => $conta,
            'forma_pagamento_id' => $forma,
            'documento' => isset($d['documento']) && trim((string) $d['documento']) !== '' ? mb_substr(trim((string) $d['documento']), 0, 60) : null,
            'parcela' => max(1, (int) ($d['parcela'] ?? 1)),
            'parcelas' => max(1, (int) ($d['parcelas'] ?? 1)),
            'origem' => mb_substr((string) ($d['origem'] ?? 'MANUAL'), 0, 20),
            'origem_id' => isset($d['origem_id']) ? (int) $d['origem_id'] : null,
            'observacoes' => isset($d['observacoes']) && trim((string) $d['observacoes']) !== '' ? trim((string) $d['observacoes']) : null,
            'demo' => (int) (bool) ($d['demo'] ?? 0),
            'rateio' => $rateio,
        ];
    }

    /** @param array<string,mixed> $p */
    private static function checarOrcamento(array $p, ?int $ignorar = null): void
    {
        self::$alertas = [];
        if ($p['natureza'] !== 'D' || !in_array($p['plano_tipo'], PlanoContas::TIPOS_DESPESA, true) || !$p['rateio']) {
            return;
        }
        $alertas = Orcamento::verificar($p['empresa_id'], $p['plano_conta_id'], $p['rateio'], $p['data_competencia'], $ignorar);
        if (!$alertas) {
            return;
        }
        if (Orcamento::bloqueia($alertas)) {
            throw new OrcamentoExcedido($alertas);
        }
        self::$alertas = $alertas;
        $empresaId = $p['empresa_id'];
        $plano = $p['plano_conta_id'];
        DB::beforeCommit(static function () use ($empresaId, $plano, $alertas): void {
            Orcamento::notificar($empresaId, $plano, $alertas);
        });
    }

    /** @param array<string,mixed> $p */
    private static function inserir(array $p, ?array $liquidar): int
    {
        $provisao = $p['tipo'] === 'PROVISAO';
        $id = DB::insert('lancamentos', [
            'empresa_id' => $p['empresa_id'],
            'tipo' => $p['tipo'],
            'natureza' => $p['natureza'],
            'documento' => $p['documento'],
            'parcela' => $p['parcela'],
            'parcelas' => $p['parcelas'],
            'descricao' => $p['descricao'],
            'parceiro_id' => $p['parceiro_id'],
            'plano_conta_id' => $p['plano_conta_id'],
            'conta_financeira_id' => $p['conta_financeira_id'],
            'forma_pagamento_id' => $p['forma_pagamento_id'],
            'valor_total' => Dec::money($p['valor_total']),
            'valor_liquidado' => $provisao ? Dec::money($p['valor_total']) : '0.00',
            'data_emissao' => $p['data_emissao'],
            'data_competencia' => $p['data_competencia'],
            'data_vencimento' => $p['data_vencimento'],
            'status' => $provisao ? 'LIQUIDADO' : 'ABERTO',
            'origem' => $p['origem'],
            'origem_id' => $p['origem_id'],
            'observacoes' => $p['observacoes'],
            'demo' => $p['demo'],
            'criado_por' => Auth::id(),
        ]);
        Rateio::gravar($id, $p['rateio']);
        $audit = $p;
        unset($audit['plano_tipo']);
        $audit['valor_total'] = Dec::money($p['valor_total']);
        $audit['rateio'] = Rateio::paraAuditoria($p['rateio']);
        Audit::record('lancamentos', $id, 'CRIAR', null, $audit, null, $p['empresa_id']);
        if (!$provisao && is_array($liquidar)) {
            self::baixar($id, $liquidar + ['valor' => $p['valor_total']]);
        }
        return $id;
    }

    /**
     * @param list<array{centro_custo_id:int,unidade_id:int|null,percentual:int,valor:int}> $base
     * @return list<array{centro_custo_id:int,unidade_id:int|null,percentual:int,valor:int}>
     */
    private static function rateioParcial(array $base, int $valor): array
    {
        $vals = Dec::allocate($valor, array_map(static fn (array $l): int => $l['valor'], $base));
        $out = [];
        foreach ($base as $i => $l) {
            if ($vals[$i] > 0) {
                $out[] = ['centro_custo_id' => $l['centro_custo_id'], 'unidade_id' => $l['unidade_id'], 'percentual' => $l['percentual'], 'valor' => $vals[$i]];
            }
        }
        $pcts = Dec::allocate(1_000_000, array_map(static fn (array $l): int => $l['valor'], $out));
        foreach ($out as $i => &$l) {
            $l['percentual'] = $pcts[$i];
        }
        return $out;
    }

    private static function temBaixasAtivas(int $id): bool
    {
        return (bool) DB::val('SELECT 1 FROM lancamentos_liquidacoes WHERE lancamento_id = ? AND sinal = 1 AND estornada = 0 LIMIT 1', [$id]);
    }

    private static function contaValida(int $contaId, int $empresaId, string $campo = 'conta_financeira_id'): void
    {
        $c = DB::one('SELECT empresa_id, ativo, nome FROM contas_financeiras WHERE id = ?', [$contaId]);
        if (!$c) {
            throw ValidationException::one($campo, 'Escolha a conta financeira.');
        }
        if (!in_array((int) $c['empresa_id'], Empresa::grupo(Empresa::raiz($empresaId)), true)) {
            throw ValidationException::one($campo, 'A conta "' . $c['nome'] . '" não pertence a esta empresa.');
        }
        if (!(int) $c['ativo']) {
            throw ValidationException::one($campo, 'A conta "' . $c['nome'] . '" está inativa.');
        }
    }

    /** Usuários só operam empresas às quais têm acesso (o sistema opera todas). */
    private static function assertEmpresaAcessivel(int $empresaId): void
    {
        if (Auth::sistema() || Auth::isAdmin()) {
            return;
        }
        foreach (Empresa::acessiveis() as $e) {
            if ((int) $e['id'] === $empresaId) {
                return;
            }
        }
        throw new HttpException(403, 'Você não tem acesso a esta empresa.');
    }

    private static function data(string $v, string $campo, string $rotulo): string
    {
        $v = trim($v);
        if (preg_match('#^(\d{2})/(\d{2})/(\d{4})$#', $v, $m)) {
            $v = "$m[3]-$m[2]-$m[1]";
        }
        $v = substr($v, 0, 10);
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $v) || !checkdate((int) substr($v, 5, 2), (int) substr($v, 8, 2), (int) substr($v, 0, 4))) {
            throw ValidationException::one($campo, $rotulo . ': data inválida.');
        }
        if ($v < '2000-01-01' || $v > '2100-12-31') {
            throw ValidationException::one($campo, $rotulo . ': data fora do intervalo permitido.');
        }
        return $v;
    }

    private static function uuid(): string
    {
        $b = random_bytes(16);
        $b[6] = chr((ord($b[6]) & 0x0f) | 0x40);
        $b[8] = chr((ord($b[8]) & 0x3f) | 0x80);
        return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($b), 4));
    }
}

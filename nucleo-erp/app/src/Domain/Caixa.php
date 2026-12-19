<?php

declare(strict_types=1);

namespace Erp\Domain;

use Erp\Core\DB;
use Erp\Core\HttpException;
use Erp\Core\ValidationException;
use Erp\Platform\Audit;
use Erp\Platform\Auth;
use Erp\Platform\Empresa;
use Erp\Support\Dec;

/**
 * Frente de caixa (PDV): abertura, venda rápida, suprimento, sangria e fechamento com
 * conferência do dinheiro. Diferenças viram lançamentos de quebra/sobra de caixa.
 */
final class Caixa
{
    /** Caixa aberto do operador na empresa ativa. @return array<string,mixed>|null */
    public static function aberto(?int $operadorId = null, ?int $empresaId = null): ?array
    {
        $operadorId ??= Auth::id();
        $empresaId ??= Empresa::id();
        return DB::one(
            "SELECT c.*, cf.nome AS conta_nome FROM caixas c JOIN contas_financeiras cf ON cf.id = c.conta_financeira_id
             WHERE c.operador_id = ? AND c.empresa_id = ? AND c.status = 'ABERTO' ORDER BY c.id DESC LIMIT 1",
            [$operadorId, $empresaId]
        );
    }

    public static function abrir(int $contaId, int $valorAbertura, ?string $observacao = null): int
    {
        $empresaId = Empresa::id();
        return DB::tx(static function () use ($contaId, $valorAbertura, $observacao, $empresaId): int {
            if (self::aberto(Auth::id(), $empresaId)) {
                throw ValidationException::one('caixa', 'Você já tem um caixa aberto. Feche-o antes de abrir outro.');
            }
            $conta = DB::one('SELECT * FROM contas_financeiras WHERE id = ? AND ativo = 1', [$contaId]);
            if (!$conta || $conta['tipo'] !== 'CAIXA' || !in_array((int) $conta['empresa_id'], Empresa::grupo(Empresa::raiz($empresaId)), true)) {
                throw ValidationException::one('conta_financeira_id', 'Escolha uma conta do tipo Caixa desta empresa.');
            }
            $emUso = DB::val("SELECT u.nome FROM caixas c JOIN usuarios u ON u.id = c.operador_id WHERE c.conta_financeira_id = ? AND c.status = 'ABERTO'", [$contaId]);
            if ($emUso) {
                throw ValidationException::one('conta_financeira_id', 'Esta gaveta está aberta por ' . $emUso . '.');
            }
            if ($valorAbertura < 0) {
                throw ValidationException::one('valor_abertura', 'Valor de abertura inválido.');
            }
            $id = DB::insert('caixas', [
                'empresa_id' => $empresaId, 'conta_financeira_id' => $contaId, 'operador_id' => Auth::id(), 'aberto_em' => DB::now(),
                'valor_abertura' => Dec::money($valorAbertura), 'observacao' => $observacao !== null ? (mb_substr(trim($observacao), 0, 500) ?: null) : null,
            ]);
            Audit::record('caixas', $id, 'ABRIR', null, ['conta_financeira_id' => $contaId, 'valor_abertura' => Dec::money($valorAbertura)], null, $empresaId);
            return $id;
        });
    }

    /**
     * Venda de balcão: cria, fatura e recebe em uma única operação.
     * @param array<string,mixed> $d itens[], cliente_id?, cliente_documento?, desconto?, pagamentos [{forma_pagamento_id, valor, parcelas?}]
     * @return array<string,mixed> venda_id, numero, total, troco
     */
    public static function vender(int $caixaId, array $d): array
    {
        return DB::tx(static function () use ($caixaId, $d): array {
            $cx = self::travar($caixaId);
            if ($cx['status'] !== 'ABERTO') {
                throw ValidationException::one('caixa', 'O caixa está fechado.');
            }
            if ((int) $cx['operador_id'] !== Auth::id() && !Auth::can('pdv.gerenciar')) {
                throw new HttpException(403, 'Este caixa pertence a outro operador.');
            }
            $d['tipo'] = 'PDV';
            $d['caixa_id'] = $caixaId;
            $d['data_emissao'] = date('Y-m-d');
            $vendaId = Vendas::salvar(null, $d);
            $venda = DB::one('SELECT * FROM vendas WHERE id = ?', [$vendaId]);
            $total = Dec::cents((string) $venda['total']);

            $pagamentos = array_values(array_filter((array) ($d['pagamentos'] ?? []), static fn ($p): bool => is_array($p) && (int) ($p['forma_pagamento_id'] ?? 0) > 0));
            if (!$pagamentos) {
                throw ValidationException::one('pagamentos', 'Informe como o cliente vai pagar.');
            }
            $parcelas = [];
            $pago = 0;
            $dinheiroIdx = null;
            foreach ($pagamentos as $i => $p) {
                $valor = is_int($p['valor'] ?? null) ? (int) $p['valor'] : (Dec::parse((string) ($p['valor'] ?? ''), 2) ?? 0);
                if ($valor <= 0) {
                    continue;
                }
                $tipo = (string) DB::val('SELECT tipo FROM formas_pagamento WHERE id = ?', [(int) $p['forma_pagamento_id']]);
                if ($tipo === 'DINHEIRO') {
                    $dinheiroIdx = count($parcelas);
                }
                $parcelas[] = ['forma_pagamento_id' => (int) $p['forma_pagamento_id'], 'valor' => $valor, 'parcelas' => (int) ($p['parcelas'] ?? 1)];
                $pago += $valor;
            }
            if ($pago < $total) {
                throw ValidationException::one('pagamentos', sprintf('Faltam R$ %s para completar o pagamento.', Dec::format($total - $pago, 2)));
            }
            $troco = $pago - $total;
            if ($troco > 0) {
                if ($dinheiroIdx === null || $parcelas[$dinheiroIdx]['valor'] <= $troco) {
                    throw ValidationException::one('pagamentos', 'Troco só pode ser dado sobre pagamento em dinheiro.');
                }
                $parcelas[$dinheiroIdx]['valor'] -= $troco;
            }
            $res = Vendas::faturar($vendaId, ['parcelas' => $parcelas, 'troco' => $troco]);
            return ['venda_id' => $vendaId, 'numero' => (int) $venda['numero'], 'total' => $total, 'troco' => $troco, 'titulos' => $res['titulos']];
        });
    }

    /** Entrada de dinheiro na gaveta (vindo de outra conta, se informada). */
    public static function suprimento(int $caixaId, int $valor, string $motivo, ?int $contaOrigemId = null): int
    {
        return self::movimento($caixaId, 'SUPRIMENTO', $valor, $motivo, $contaOrigemId);
    }

    /** Retirada de dinheiro da gaveta (para o cofre/banco, se informado). */
    public static function sangria(int $caixaId, int $valor, string $motivo, ?int $contaDestinoId = null): int
    {
        return self::movimento($caixaId, 'SANGRIA', $valor, $motivo, $contaDestinoId);
    }

    /**
     * Resumo do caixa: vendas por forma de pagamento, movimentos e dinheiro esperado.
     * @return array<string,mixed>
     */
    public static function resumo(int $caixaId): array
    {
        $cx = DB::one('SELECT * FROM caixas WHERE id = ?', [$caixaId]);
        if (!$cx) {
            throw new HttpException(404, 'Caixa não encontrado.');
        }
        $formas = DB::all(
            "SELECT f.id, f.nome, f.tipo, COUNT(DISTINCT v.id) AS vendas, COALESCE(SUM(vp.valor), 0) AS total
             FROM vendas v JOIN vendas_parcelas vp ON vp.venda_id = v.id JOIN formas_pagamento f ON f.id = vp.forma_pagamento_id
             WHERE v.caixa_id = ? AND v.status IN ('FATURADO','ENTREGUE') GROUP BY f.id, f.nome, f.tipo ORDER BY total DESC",
            [$caixaId]
        );
        $vendas = DB::one("SELECT COUNT(*) n, COALESCE(SUM(total), 0) total, COALESCE(SUM(troco), 0) troco FROM vendas WHERE caixa_id = ? AND status IN ('FATURADO','ENTREGUE')", [$caixaId]);
        $canceladas = (int) DB::val("SELECT COUNT(*) FROM vendas WHERE caixa_id = ? AND status = 'CANCELADO'", [$caixaId]);
        $mov = DB::all('SELECT m.*, u.nome AS usuario FROM caixas_movimentos m LEFT JOIN usuarios u ON u.id = m.criado_por WHERE m.caixa_id = ? ORDER BY m.id', [$caixaId]);
        $sup = 0;
        $san = 0;
        foreach ($mov as $m) {
            if ($m['tipo'] === 'SUPRIMENTO') {
                $sup += Dec::cents((string) $m['valor']);
            } else {
                $san += Dec::cents((string) $m['valor']);
            }
        }
        // Dinheiro efetivamente recebido nas vendas deste caixa (baixas líquidas, já sem troco), estornos incluídos.
        $dinheiro = Dec::cents((string) DB::val(
            "SELECT COALESCE(SUM(l.sinal * l.valor_movimentado), 0) FROM lancamentos_liquidacoes l
             JOIN lancamentos t ON t.id = l.lancamento_id JOIN vendas v ON v.id = t.origem_id AND t.origem = 'VENDA'
             JOIN formas_pagamento f ON f.id = l.forma_pagamento_id
             WHERE v.caixa_id = ? AND f.tipo = 'DINHEIRO' AND l.conta_financeira_id = ?",
            [$caixaId, (int) $cx['conta_financeira_id']]
        ));
        $esperado = Dec::cents((string) $cx['valor_abertura']) + $dinheiro + $sup - $san;
        return [
            'caixa' => $cx, 'formas' => $formas, 'vendas' => (int) $vendas['n'], 'total_vendas' => Dec::cents((string) $vendas['total']),
            'troco' => Dec::cents((string) $vendas['troco']), 'canceladas' => $canceladas, 'movimentos' => $mov,
            'suprimentos' => $sup, 'sangrias' => $san, 'dinheiro_vendas' => $dinheiro, 'dinheiro_esperado' => $esperado,
            'ticket_medio' => (int) $vendas['n'] > 0 ? intdiv(Dec::cents((string) $vendas['total']), (int) $vendas['n']) : 0,
        ];
    }

    /** Fecha o caixa com o valor contado; registra quebra ou sobra. */
    public static function fechar(int $caixaId, int $valorInformado, ?string $observacao = null): array
    {
        return DB::tx(static function () use ($caixaId, $valorInformado, $observacao): array {
            $cx = self::travar($caixaId);
            if ($cx['status'] !== 'ABERTO') {
                throw ValidationException::one('caixa', 'Este caixa já está fechado.');
            }
            if ((int) $cx['operador_id'] !== Auth::id() && !Auth::can('pdv.gerenciar')) {
                throw new HttpException(403, 'Este caixa pertence a outro operador.');
            }
            if ($valorInformado < 0) {
                throw ValidationException::one('valor_informado', 'Informe o dinheiro contado na gaveta.');
            }
            $r = self::resumo($caixaId);
            $dif = $valorInformado - $r['dinheiro_esperado'];
            $empresaId = (int) $cx['empresa_id'];
            if ($dif !== 0) {
                $obs = trim((string) $observacao);
                if (mb_strlen($obs) < 10) {
                    throw ValidationException::one('observacao', sprintf(
                        'Há diferença de R$ %s entre o contado e o esperado. Explique a diferença (mínimo 10 caracteres).', Dec::format($dif, 2)
                    ));
                }
                Titulos::criar([
                    'empresa_id' => $empresaId, 'tipo' => $dif > 0 ? 'RECEBER' : 'PAGAR',
                    'descricao' => ($dif > 0 ? 'Sobra' : 'Quebra') . ' de caixa — caixa #' . $caixaId,
                    'plano_conta_id' => PlanoContas::papel('quebra_caixa', $empresaId), 'valor_total' => abs($dif),
                    'data_competencia' => date('Y-m-d'), 'data_vencimento' => date('Y-m-d'), 'origem' => 'CAIXA', 'origem_id' => $caixaId,
                    'observacoes' => $obs,
                    'liquidar' => ['data_pagamento' => date('Y-m-d'), 'conta_financeira_id' => (int) $cx['conta_financeira_id'], 'observacao' => 'Diferença no fechamento do caixa'],
                ], false);
            }
            DB::update('caixas', [
                'status' => 'FECHADO', 'fechado_em' => DB::now(), 'fechado_por' => Auth::id(), 'valor_sistema' => Dec::money($r['dinheiro_esperado']),
                'valor_informado' => Dec::money($valorInformado), 'diferenca' => Dec::money($dif),
                'observacao' => $observacao !== null ? (mb_substr(trim($observacao), 0, 500) ?: $cx['observacao']) : $cx['observacao'],
            ], 'id = ?', [$caixaId]);
            Audit::record('caixas', $caixaId, 'FECHAR', ['status' => 'ABERTO'], [
                'status' => 'FECHADO', 'valor_sistema' => Dec::money($r['dinheiro_esperado']), 'valor_informado' => Dec::money($valorInformado), 'diferenca' => Dec::money($dif),
            ], $observacao, $empresaId);
            return ['diferenca' => $dif, 'esperado' => $r['dinheiro_esperado'], 'informado' => $valorInformado];
        });
    }

    private static function movimento(int $caixaId, string $tipo, int $valor, string $motivo, ?int $outraContaId): int
    {
        $motivo = trim($motivo);
        if ($valor <= 0) {
            throw ValidationException::one('valor', 'Informe o valor.');
        }
        if (mb_strlen($motivo) < 3) {
            throw ValidationException::one('motivo', 'Informe o motivo.');
        }
        return DB::tx(static function () use ($caixaId, $tipo, $valor, $motivo, $outraContaId): int {
            $cx = self::travar($caixaId);
            if ($cx['status'] !== 'ABERTO') {
                throw ValidationException::one('caixa', 'O caixa está fechado.');
            }
            if ((int) $cx['operador_id'] !== Auth::id() && !Auth::can('pdv.gerenciar')) {
                throw new HttpException(403, 'Este caixa pertence a outro operador.');
            }
            if ($tipo === 'SANGRIA') {
                $r = self::resumo($caixaId);
                if ($valor > $r['dinheiro_esperado']) {
                    throw ValidationException::one('valor', sprintf('Sangria maior que o dinheiro na gaveta (R$ %s).', Dec::format($r['dinheiro_esperado'], 2)));
                }
            }
            $transf = null;
            if ($outraContaId) {
                $transf = Titulos::transferir([
                    'conta_origem_id' => $tipo === 'SANGRIA' ? (int) $cx['conta_financeira_id'] : $outraContaId,
                    'conta_destino_id' => $tipo === 'SANGRIA' ? $outraContaId : (int) $cx['conta_financeira_id'],
                    'valor' => $valor, 'data' => date('Y-m-d'), 'descricao' => ucfirst(mb_strtolower($tipo)) . ' do caixa #' . $caixaId . ': ' . $motivo,
                ]);
            }
            $id = DB::insert('caixas_movimentos', [
                'caixa_id' => $caixaId, 'tipo' => $tipo, 'valor' => Dec::money($valor), 'motivo' => mb_substr($motivo, 0, 255),
                'transferencia_id' => $transf, 'criado_por' => Auth::id(),
            ]);
            Audit::record('caixas_movimentos', $id, $tipo, null, ['caixa_id' => $caixaId, 'valor' => Dec::money($valor), 'transferencia_id' => $transf], $motivo, (int) $cx['empresa_id']);
            return $id;
        });
    }

    /** @return array<string,mixed> */
    private static function travar(int $id): array
    {
        $cx = DB::one('SELECT * FROM caixas WHERE id = ? FOR UPDATE', [$id]);
        if (!$cx) {
            throw new HttpException(404, 'Caixa não encontrado.');
        }
        return $cx;
    }
}

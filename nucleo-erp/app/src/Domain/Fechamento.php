<?php

declare(strict_types=1);

namespace Erp\Domain;

use Erp\Core\App;
use Erp\Core\DB;
use Erp\Core\HttpException;
use Erp\Core\ValidationException;
use Erp\Platform\Audit;
use Erp\Platform\Auth;
use Erp\Platform\Empresa;
use Erp\Support\Dec;

/**
 * Fechamento mensal. Os meses são fechados em sequência; depois de fechado, nenhum lançamento,
 * baixa ou movimento de estoque pode ter data no período (correção somente por estorno em
 * período aberto). O fechamento guarda um retrato assinado (HMAC) da DRE, dos saldos e do
 * estoque, e o último elo da trilha de auditoria naquele instante.
 */
final class Fechamento
{
    /** Próximo mês a fechar, ou null se não houver movimento. @return array{ano:int,mes:int}|null */
    public static function proximoMes(?int $raiz = null): ?array
    {
        $raiz = Empresa::raiz($raiz);
        $fechado = DB::val('SELECT fechado_ate FROM empresas_unidades WHERE id = ?', [$raiz]);
        if ($fechado) {
            $t = strtotime((string) $fechado . ' +1 day');
            return ['ano' => (int) date('Y', $t), 'mes' => (int) date('n', $t)];
        }
        $grupo = Empresa::grupo($raiz);
        $in = DB::in($grupo);
        $min = DB::val(
            "SELECT MIN(d) FROM (
               SELECT MIN(data_competencia) d FROM lancamentos WHERE empresa_id IN ($in)
               UNION ALL SELECT MIN(data_pagamento) FROM lancamentos_liquidacoes WHERE empresa_id IN ($in)
               UNION ALL SELECT MIN(DATE(data)) FROM estoque_movimentos WHERE empresa_id IN ($in)
               UNION ALL SELECT MIN(data) FROM transferencias WHERE empresa_id IN ($in)
             ) x",
            array_merge($grupo, $grupo, $grupo, $grupo)
        );
        if (!$min) {
            return null;
        }
        return ['ano' => (int) substr((string) $min, 0, 4), 'mes' => (int) substr((string) $min, 5, 2)];
    }

    /**
     * Verificações antes de fechar (avisos; não impedem o fechamento).
     * @return list<array{nivel:string,texto:string,link:?string}>
     */
    public static function pendencias(int $ano, int $mes, ?int $raiz = null): array
    {
        $raiz = Empresa::raiz($raiz);
        $grupo = Empresa::grupo($raiz);
        $in = DB::in($grupo);
        $ini = sprintf('%04d-%02d-01', $ano, $mes);
        $fim = date('Y-m-t', (int) strtotime($ini));
        $out = [];
        $n = (int) DB::val("SELECT COUNT(*) FROM extratos_transacoes et JOIN contas_financeiras c ON c.id = et.conta_financeira_id
                            WHERE c.empresa_id IN ($in) AND et.status = 'PENDENTE' AND et.data BETWEEN ? AND ?", array_merge($grupo, [$ini, $fim]));
        if ($n) {
            $out[] = ['nivel' => 'aviso', 'texto' => "$n transação(ões) do extrato bancário sem conciliação no mês.", 'link' => '/financeiro/conciliacao'];
        }
        $n = (int) DB::val("SELECT COUNT(*) FROM caixas WHERE empresa_id IN ($in) AND status = 'ABERTO' AND aberto_em <= ?", array_merge($grupo, [$fim . ' 23:59:59']));
        if ($n) {
            $out[] = ['nivel' => 'aviso', 'texto' => "$n caixa(s) de PDV ainda aberto(s).", 'link' => '/pdv'];
        }
        $n = (int) DB::val("SELECT COUNT(*) FROM lancamentos WHERE empresa_id IN ($in) AND tipo IN ('RECEBER','PAGAR') AND status IN ('ABERTO','PARCIAL') AND sinal = 1 AND estornado = 0 AND data_vencimento <= ?", array_merge($grupo, [$fim]));
        if ($n) {
            $out[] = ['nivel' => 'info', 'texto' => "$n título(s) vencido(s) até o fim do mês ainda em aberto (confira se já foram pagos/recebidos).", 'link' => '/financeiro/pagar?situacao=vencidos'];
        }
        $n = (int) DB::val("SELECT COUNT(*) FROM vendas WHERE empresa_id IN ($in) AND status = 'APROVADO' AND data_emissao <= ?", array_merge($grupo, [$fim]));
        if ($n) {
            $out[] = ['nivel' => 'info', 'texto' => "$n pedido(s) aprovado(s) ainda não faturado(s).", 'link' => '/vendas?status=APROVADO'];
        }
        $n = (int) DB::val("SELECT COUNT(*) FROM compras WHERE empresa_id IN ($in) AND status = 'APROVADO' AND data_emissao <= ?", array_merge($grupo, [$fim]));
        if ($n) {
            $out[] = ['nivel' => 'info', 'texto' => "$n compra(s) aprovada(s) ainda não recebida(s).", 'link' => '/compras?status=APROVADO'];
        }
        $n = (int) DB::val("SELECT COUNT(*) FROM solicitacoes_despesa WHERE empresa_id IN ($in) AND status = 'PENDENTE'", $grupo);
        if ($n) {
            $out[] = ['nivel' => 'aviso', 'texto' => "$n despesa(s) aguardando aprovação de orçamento.", 'link' => '/controladoria/orcamento/solicitacoes'];
        }
        $bens = (int) DB::val("SELECT COUNT(*) FROM bens b WHERE b.empresa_id IN ($in) AND b.status <> 'BAIXADO' AND b.vida_util_meses > 0
                               AND b.data_aquisicao <= ? AND b.depreciacao_acumulada < b.valor_aquisicao - b.valor_residual
                               AND NOT EXISTS (SELECT 1 FROM depreciacoes d WHERE d.bem_id = b.id AND d.ano = ? AND d.mes = ?)", array_merge($grupo, [$fim, $ano, $mes]));
        if ($bens) {
            $out[] = ['nivel' => 'aviso', 'texto' => "Depreciação do mês ainda não calculada para $bens bem(ns). Ela será lançada automaticamente ao fechar.", 'link' => '/patrimonio'];
        }
        return $out;
    }

    /** Fecha o mês (precisa ser o próximo da sequência e já ter terminado). */
    public static function fechar(int $ano, int $mes, ?string $observacao = null): int
    {
        $raiz = Empresa::raiz();
        $prox = self::proximoMes($raiz);
        if ($prox === null) {
            throw ValidationException::one('mes', 'Não há movimento para fechar.');
        }
        if ($prox['ano'] !== $ano || $prox['mes'] !== $mes) {
            throw ValidationException::one('mes', sprintf('Os meses são fechados em sequência. O próximo mês a fechar é %02d/%d.', $prox['mes'], $prox['ano']));
        }
        $ini = sprintf('%04d-%02d-01', $ano, $mes);
        $fim = date('Y-m-t', (int) strtotime($ini));
        if ($fim >= date('Y-m-d')) {
            throw ValidationException::one('mes', 'O mês só pode ser fechado depois de terminar.');
        }
        // Depreciação do mês antes de fechar (fora da transação principal: cada bem é atômico).
        Patrimonio::depreciar($ano, $mes, $raiz);

        return DB::tx(static function () use ($raiz, $ano, $mes, $ini, $fim, $observacao): int {
            $emp = DB::one('SELECT id, fechado_ate FROM empresas_unidades WHERE id = ? FOR UPDATE', [$raiz]);
            if ($emp['fechado_ate'] !== null && (string) $emp['fechado_ate'] >= $fim) {
                throw ValidationException::one('mes', 'Este mês já foi fechado.');
            }
            $grupo = Empresa::grupo($raiz);
            $dre = Dre::gerar(['de' => $ini, 'ate' => $fim, 'empresas' => $grupo, 'centros' => null]);
            $contas = [];
            foreach (DB::all('SELECT id, nome FROM contas_financeiras WHERE empresa_id IN (' . DB::in($grupo) . ') ORDER BY id', $grupo) as $c) {
                $contas[] = ['id' => (int) $c['id'], 'nome' => $c['nome'], 'saldo' => Titulos::saldoConta((int) $c['id'], $fim)];
            }
            $snapshot = [
                'versao' => 1,
                'empresa_id' => $raiz,
                'periodo' => ['ano' => $ano, 'mes' => $mes, 'de' => $ini, 'ate' => $fim],
                'dre' => array_map(static fn (array $l): array => ['chave' => $l['chave'], 'valor' => $l['valor'], 'contas' => array_map(static fn (array $c): array => ['id' => $c['id'], 'valor' => $c['valor']], $l['contas'])], $dre['linhas']),
                'indicadores' => $dre['indicadores'],
                'contas_financeiras' => $contas,
                'estoque' => self::valorEstoque($grupo, $fim),
                'contas_receber' => self::saldoTitulos($grupo, 'RECEBER', $fim),
                'contas_pagar' => self::saldoTitulos($grupo, 'PAGAR', $fim),
                'fechado_por' => Auth::id(),
            ];
            $json = json_encode($snapshot, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
            $auditHash = (string) (DB::val('SELECT ultimo_hash FROM audit_estado WHERE id = 1') ?? str_repeat('0', 64));
            $id = DB::insert('fechamentos_mensais', [
                'empresa_id' => $raiz, 'ano' => $ano, 'mes' => $mes, 'fechado_em' => DB::now(), 'fechado_por' => Auth::id(),
                'snapshot' => $json, 'hash' => self::assinatura($json), 'audit_hash' => $auditHash,
                'observacao' => $observacao !== null && trim($observacao) !== '' ? mb_substr(trim($observacao), 0, 500) : null,
            ]);
            DB::exec('UPDATE empresas_unidades SET fechado_ate = ? WHERE id = ?', [$fim, $raiz]);
            Audit::record('empresas_unidades', $raiz, 'FECHAR_PERIODO', ['fechado_ate' => $emp['fechado_ate']], [
                'fechado_ate' => $fim, 'fechamento_id' => $id, 'lucro_liquido' => Dec::money($dre['totais']['lucro_liquido']),
            ], $observacao, $raiz);
            return $id;
        });
    }

    /** Confere se o retrato do fechamento continua íntegro. */
    public static function verificar(int $id): bool
    {
        $f = DB::one('SELECT snapshot, hash FROM fechamentos_mensais WHERE id = ?', [$id]);
        if (!$f) {
            throw new HttpException(404, 'Fechamento não encontrado.');
        }
        return hash_equals((string) $f['hash'], self::assinatura((string) $f['snapshot']));
    }

    /** @return list<array<string,mixed>> */
    public static function lista(?int $raiz = null): array
    {
        $raiz = Empresa::raiz($raiz);
        $rows = DB::all(
            'SELECT f.id, f.ano, f.mes, f.fechado_em, f.hash, f.audit_hash, f.observacao, u.nome AS fechado_por_nome, f.snapshot
             FROM fechamentos_mensais f JOIN usuarios u ON u.id = f.fechado_por WHERE f.empresa_id = ? ORDER BY f.ano DESC, f.mes DESC',
            [$raiz]
        );
        foreach ($rows as &$r) {
            $snap = json_decode((string) $r['snapshot'], true) ?: [];
            $r['lucro_liquido'] = null;
            $r['receita_liquida'] = null;
            foreach ($snap['dre'] ?? [] as $l) {
                if ($l['chave'] === 'lucro_liquido') {
                    $r['lucro_liquido'] = (int) $l['valor'];
                }
                if ($l['chave'] === 'receita_liquida') {
                    $r['receita_liquida'] = (int) $l['valor'];
                }
            }
            $r['integro'] = hash_equals((string) $r['hash'], self::assinatura((string) $r['snapshot']));
            unset($r['snapshot']);
        }
        return $rows;
    }

    private static function assinatura(string $json): string
    {
        return hash_hmac('sha256', $json, hash('sha256', 'nucleo-erp|fechamento|' . App::key(), true));
    }

    /** Valor do estoque na data pelo kardex (último saldo × custo médio de cada produto/depósito). */
    public static function valorEstoque(array $empresas, string $data): int
    {
        if (!$empresas) {
            return 0;
        }
        $v = DB::val(
            'SELECT COALESCE(SUM(m.saldo_quantidade * m.custo_medio), 0) FROM estoque_movimentos m
             JOIN (SELECT produto_id, deposito_id, MAX(id) AS id FROM estoque_movimentos
                   WHERE empresa_id IN (' . DB::in($empresas) . ') AND data <= ? GROUP BY produto_id, deposito_id) u ON u.id = m.id
             WHERE m.saldo_quantidade > 0',
            array_merge($empresas, [$data . ' 23:59:59'])
        );
        return Dec::toScaled(substr((string) $v, 0, 40), 2);
    }

    private static function saldoTitulos(array $empresas, string $tipo, string $data): int
    {
        // Saldo em aberto na data: valor dos títulos emitidos até a data menos o que foi baixado até a data.
        $in = DB::in($empresas);
        $total = DB::val(
            "SELECT COALESCE(SUM(valor_total), 0) FROM lancamentos WHERE empresa_id IN ($in) AND tipo = ? AND sinal = 1
             AND status <> 'CANCELADO' AND data_competencia <= ? AND NOT (estornado = 1 AND id IN (SELECT estorno_de_id FROM lancamentos x WHERE x.estorno_de_id IS NOT NULL AND x.data_competencia <= ?))",
            array_merge($empresas, [$tipo, $data, $data])
        );
        $pago = DB::val(
            "SELECT COALESCE(SUM(l.sinal * l.valor), 0) FROM lancamentos_liquidacoes l JOIN lancamentos t ON t.id = l.lancamento_id
             WHERE l.empresa_id IN ($in) AND t.tipo = ? AND l.data_pagamento <= ?",
            array_merge($empresas, [$tipo, $data])
        );
        return Dec::cents((string) $total) - Dec::cents((string) $pago);
    }
}

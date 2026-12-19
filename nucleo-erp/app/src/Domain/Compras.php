<?php

declare(strict_types=1);

namespace Erp\Domain;

use Erp\Core\DB;
use Erp\Core\HttpException;
use Erp\Core\ValidationException;
use Erp\Platform\Audit;
use Erp\Platform\Auth;
use Erp\Platform\Empresa;
use Erp\Platform\Notificacoes;
use Erp\Platform\Numeracao;
use Erp\Platform\Periodo;
use Erp\Platform\Repo;
use Erp\Support\Dec;

/**
 * Compras: pedido → aprovação → recebimento.
 *
 * Compra para estoque (conta patrimonial "Compras para estoque", padrão): o recebimento dá
 * entrada no estoque pelo custo de entrada (valor do item + IPI + ST + frete/seguro/outras
 * despesas rateados − descontos) e gera os títulos a pagar. O custo vai ao resultado como CMV
 * quando a mercadoria é vendida (ou como custo de produção quando é consumida).
 * Compra para consumo ou de serviço (conta de despesa escolhida — ex.: tratamento térmico,
 * calibração): não movimenta estoque e a despesa entra no resultado na competência do recebimento.
 */
final class Compras
{
    public const STATUS = [
        'RASCUNHO' => 'Rascunho', 'AGUARDANDO_APROVACAO' => 'Aguardando aprovação', 'APROVADO' => 'Aprovado',
        'RECEBIDO' => 'Recebido', 'CANCELADO' => 'Cancelado',
    ];
    /** Situações em que o pedido ainda pode ser alterado. */
    public const EDITAVEIS = ['RASCUNHO', 'AGUARDANDO_APROVACAO'];

    /**
     * Calcula itens, rateios e totais (sem gravar). Valida todas as linhas de uma vez:
     * erros por campo em "itens.N.campo" (N = posição da linha enviada) e nos campos do rodapé.
     * @param array<string,mixed> $d
     * @return array<string,mixed>
     */
    public static function calcular(array $d): array
    {
        $e = [];
        $linhas = array_values(array_filter((array) ($d['itens'] ?? []), 'is_array'));
        $produtos = self::produtos($linhas);
        $itens = [];
        foreach ($linhas as $i => $it) {
            $n = $i + 1;
            $pid = (int) ($it['produto_id'] ?? 0);
            if ($pid <= 0) {
                if (self::preenchido($it['quantidade'] ?? null) || self::preenchido($it['custo_unitario'] ?? null)) {
                    $e["itens.$i.produto_id"] = sprintf('Item %d: escolha o produto.', $n);
                }
                continue;
            }
            $p = $produtos[$pid] ?? null;
            if ($p === null) {
                $e["itens.$i.produto_id"] = sprintf('Item %d: produto não encontrado.', $n);
                continue;
            }
            $rot = sprintf('Item %d (%s)', $n, $p['codigo']);
            $qtd = self::valor($it['quantidade'] ?? null, 3);
            $custo = self::valor($it['custo_unitario'] ?? null, 4);
            $desc = self::valor($it['desconto'] ?? null, 2);
            $ipi = self::valor($it['ipi'] ?? null, 2);
            $st = self::valor($it['icms_st'] ?? null, 2);
            $antes = count($e);
            if ($qtd === null || $qtd <= 0) {
                $e["itens.$i.quantidade"] = $rot . ': informe a quantidade.';
            } elseif (!(int) $p['fracionavel'] && $qtd % 1000 !== 0) {
                $e["itens.$i.quantidade"] = sprintf('%s: a unidade %s não aceita frações.', $rot, $p['unidade']);
            }
            if ($custo === null || $custo <= 0) {
                $e["itens.$i.custo_unitario"] = $rot . ': informe o custo unitário.';
            }
            foreach (['desconto' => $desc, 'ipi' => $ipi, 'icms_st' => $st] as $k => $v) {
                if ($v === null || $v < 0) {
                    $e["itens.$i.$k"] = $rot . ': valor inválido.';
                }
            }
            if (count($e) > $antes) {
                continue;
            }
            $bruto = Dec::lineTotal((int) $qtd, (int) $custo, 4);
            if ($desc > $bruto) {
                $e["itens.$i.desconto"] = $rot . ': desconto maior que o valor do item.';
                continue;
            }
            $itens[] = [
                'linha' => $i, 'produto_id' => $pid, 'produto' => $p,
                'descricao' => mb_substr(trim((string) ($it['descricao'] ?? '')) ?: (string) $p['nome'], 0, 160),
                'codigo_fornecedor' => isset($it['codigo_fornecedor']) ? (mb_substr(trim((string) $it['codigo_fornecedor']), 0, 60) ?: null) : null,
                'unidade' => mb_substr((string) ($it['unidade'] ?? $p['unidade']), 0, 6),
                'quantidade' => (int) $qtd, 'custo_unitario' => (int) $custo, 'bruto' => $bruto, 'desconto' => (int) $desc,
                'ipi' => (int) $ipi, 'icms_st' => (int) $st, 'total' => $bruto - (int) $desc,
            ];
        }
        $acess = [];
        foreach (['frete' => 'Frete', 'seguro' => 'Seguro', 'outras_despesas' => 'Outras despesas', 'desconto_extra' => 'Desconto no total'] as $k => $rot) {
            $v = self::valor($d[$k] ?? null, 2);
            if ($v === null || $v < 0) {
                $e[$k] = $rot . ': valor inválido.';
                $v = 0;
            }
            $acess[$k] = $v;
        }
        $somaItens = array_sum(array_map(static fn (array $i): int => $i['total'], $itens));
        if ($itens && $acess['desconto_extra'] > $somaItens) {
            $e['desconto_extra'] = 'O desconto no total é maior que a soma dos itens.';
        }
        if ($e) {
            throw new ValidationException($e, 'Verifique os campos destacados.');
        }
        $subtotal = array_sum(array_map(static fn (array $i): int => $i['bruto'], $itens));
        $descItens = array_sum(array_map(static fn (array $i): int => $i['desconto'], $itens));
        ['frete' => $frete, 'seguro' => $seguro, 'outras_despesas' => $outras, 'desconto_extra' => $descExtra] = $acess;
        if ($itens) {
            $pesos = array_map(static fn (array $i): int => max(0, $i['total']), $itens);
            if (array_sum($pesos) <= 0) {
                $pesos = array_fill(0, count($itens), 1);
            }
            $extra = $descExtra > 0 ? Dec::allocate($descExtra, $pesos) : array_fill(0, count($itens), 0);
            $rateio = ($frete + $seguro + $outras) > 0 ? Dec::allocate($frete + $seguro + $outras, $pesos) : array_fill(0, count($itens), 0);
            foreach ($itens as $k => &$it) {
                $it['desconto'] += $extra[$k];
                $it['total'] -= $extra[$k];
                $it['frete_rateado'] = $rateio[$k];
                $entrada = $it['total'] + $it['ipi'] + $it['icms_st'] + $it['frete_rateado'];
                $it['custo_entrada'] = Dec::mulDiv($entrada, 100_000, $it['quantidade']);
            }
            unset($it);
        }
        $desconto = array_sum(array_map(static fn (array $i): int => $i['desconto'], $itens));
        $ipi = array_sum(array_map(static fn (array $i): int => $i['ipi'], $itens));
        $st = array_sum(array_map(static fn (array $i): int => $i['icms_st'], $itens));
        $peso = array_sum(array_map(static fn (array $i): int => strtoupper($i['unidade']) === 'KG' ? $i['quantidade'] : 0, $itens));
        return [
            'itens' => $itens, 'subtotal' => $subtotal, 'desconto' => $desconto, 'desconto_itens' => $descItens,
            'frete' => $frete, 'seguro' => $seguro, 'outras_despesas' => $outras, 'ipi' => $ipi, 'icms_st' => $st,
            'total' => $subtotal - $desconto + $frete + $seguro + $outras + $ipi + $st, 'peso_kg' => $peso,
        ];
    }

    /**
     * Cria ou altera uma compra (rascunho ou aguardando aprovação).
     * @param array<string,mixed> $d fornecedor_id, deposito_id, plano_conta_id?, centro_custo_id?, data_emissao, previsao_entrega,
     *   frete, seguro, outras_despesas, desconto_extra, condicao_pagamento, observacoes, nfe_chave, nfe_numero, nfe_serie,
     *   itens [{produto_id, quantidade, custo_unitario, desconto, ipi, icms_st, codigo_fornecedor, descricao}],
     *   parcelas [{vencimento, valor, forma_pagamento_id?}]
     */
    public static function salvar(?int $id, array $d, ?int $versao = null): int
    {
        return DB::tx(static function () use ($id, $d, $versao): int {
            $atual = null;
            if ($id !== null) {
                $atual = self::travar($id);
                if ($versao !== null && (int) $atual['versao'] !== $versao) {
                    throw new HttpException(409, 'Esta compra foi alterada por outra pessoa. Recarregue a página e refaça a alteração.');
                }
                if (!in_array($atual['status'], self::EDITAVEIS, true)) {
                    throw ValidationException::one('status', 'Somente compras em rascunho ou aguardando aprovação podem ser alteradas.');
                }
            }
            $empresaId = $atual ? (int) $atual['empresa_id'] : Empresa::id();
            [$cab, $calc, $parcelas] = self::normalizar($d, $atual, $empresaId, $id);
            $fornecedor = (int) $cab['fornecedor_id'];
            if ($atual === null) {
                $cab['numero'] = Numeracao::proximo('COMPRA', $empresaId);
                $cab['status'] = 'RASCUNHO';
                $cab['criado_por'] = Auth::id();
                $id = DB::insert('compras', $cab);
                $acao = 'CRIAR';
            } else {
                $cab['atualizado_em'] = DB::now();
                $cab['atualizado_por'] = Auth::id();
                $cab['versao'] = (int) $atual['versao'] + 1;
                DB::update('compras', $cab, 'id = ?', [$id]);
                DB::exec('DELETE FROM compras_itens WHERE compra_id = ?', [$id]);
                $acao = 'EDITAR';
            }
            foreach ($calc['itens'] as $ordem => $it) {
                DB::insert('compras_itens', [
                    'compra_id' => $id, 'ordem' => $ordem, 'produto_id' => $it['produto_id'], 'descricao' => $it['descricao'],
                    'codigo_fornecedor' => $it['codigo_fornecedor'], 'unidade' => $it['unidade'], 'quantidade' => Dec::qty($it['quantidade']),
                    'custo_unitario' => Dec::fromE4($it['custo_unitario']), 'desconto' => Dec::money($it['desconto']), 'ipi' => Dec::money($it['ipi']),
                    'icms_st' => Dec::money($it['icms_st']), 'frete_rateado' => Dec::money($it['frete_rateado']), 'total' => Dec::money($it['total']),
                    'custo_entrada_unitario' => Dec::fromE4($it['custo_entrada']),
                ]);
                if ($it['codigo_fornecedor']) {
                    DB::exec(
                        'INSERT INTO produtos_fornecedores (produto_id, parceiro_id, codigo_fornecedor, ultimo_custo, ultima_compra_em) VALUES (?, ?, ?, ?, CURDATE())
                         ON DUPLICATE KEY UPDATE produto_id = VALUES(produto_id), ultimo_custo = VALUES(ultimo_custo), ultima_compra_em = CURDATE()',
                        [$it['produto_id'], $fornecedor, $it['codigo_fornecedor'], Dec::fromE4($it['custo_unitario'])]
                    );
                }
            }
            self::gravarParcelas($id, $parcelas, $calc['total'], $cab['data_emissao']);
            Audit::record('compras', $id, $acao, $atual ? array_intersect_key($atual, array_flip(['fornecedor_id', 'total', 'status', 'previsao_entrega', 'deposito_id', 'plano_conta_id'])) : null, [
                'numero' => $atual['numero'] ?? $cab['numero'], 'fornecedor_id' => $fornecedor, 'total' => $cab['total'], 'itens' => count($calc['itens']),
                'previsao_entrega' => $cab['previsao_entrega'], 'deposito_id' => $cab['deposito_id'], 'plano_conta_id' => $cab['plano_conta_id'],
            ], null, $empresaId);
            return $id;
        });
    }

    public static function enviarAprovacao(int $id): void
    {
        DB::tx(static function () use ($id): void {
            $c = self::travar($id);
            if ($c['status'] !== 'RASCUNHO') {
                throw ValidationException::one('status', 'Somente rascunhos podem ser enviados para aprovação.');
            }
            DB::update('compras', ['status' => 'AGUARDANDO_APROVACAO', 'versao' => (int) $c['versao'] + 1], 'id = ?', [$id]);
            Audit::record('compras', $id, 'ENVIAR_APROVACAO', ['status' => 'RASCUNHO'], ['status' => 'AGUARDANDO_APROVACAO'], null, (int) $c['empresa_id']);
            $forn = (string) DB::val('SELECT nome FROM parceiros WHERE id = ?', [(int) $c['fornecedor_id']]);
            Notificacoes::paraPermissao('compras.aprovar', 'compra', 'Compra #' . $c['numero'] . ' aguardando aprovação',
                sprintf('%s — R$ %s (%s)', $forn, Dec::format(Dec::cents((string) $c['total']), 2), Auth::nome()), '/compras/' . $id, 'compra-aprov-' . $id, (int) $c['empresa_id']);
        });
    }

    /** O aprovador devolve o pedido ao comprador para ajuste (volta a rascunho), com a justificativa. */
    public static function devolver(int $id, string $motivo): void
    {
        $motivo = Repo::motivo($motivo);
        DB::tx(static function () use ($id, $motivo): void {
            $c = self::travar($id);
            if ($c['status'] !== 'AGUARDANDO_APROVACAO') {
                throw ValidationException::one('status', 'Só é possível devolver pedidos que aguardam aprovação.');
            }
            DB::update('compras', ['status' => 'RASCUNHO', 'versao' => (int) $c['versao'] + 1], 'id = ?', [$id]);
            Audit::record('compras', $id, 'DEVOLVER', ['status' => 'AGUARDANDO_APROVACAO'], ['status' => 'RASCUNHO'], $motivo, (int) $c['empresa_id']);
            if ($c['criado_por'] && (int) $c['criado_por'] !== Auth::id()) {
                Notificacoes::enviar((int) $c['criado_por'], 'compra', 'Compra #' . $c['numero'] . ' devolvida para ajuste', $motivo, '/compras/' . $id, 'compra-dev-' . $id . '-' . $c['versao'], (int) $c['empresa_id']);
            }
        });
    }

    public static function aprovar(int $id): void
    {
        DB::tx(static function () use ($id): void {
            $c = self::travar($id);
            if (!in_array($c['status'], ['RASCUNHO', 'AGUARDANDO_APROVACAO'], true)) {
                throw ValidationException::one('status', 'Esta compra não está pendente de aprovação.');
            }
            $empresaId = (int) $c['empresa_id'];
            if ($c['plano_conta_id']) {
                $pc = DB::one('SELECT tipo FROM plano_contas WHERE id = ?', [(int) $c['plano_conta_id']]);
                if ($pc && in_array($pc['tipo'], PlanoContas::TIPOS_DESPESA, true)) {
                    $rateio = Rateio::normalizar($c['centro_custo_id'] ? [['centro_custo_id' => (int) $c['centro_custo_id'], 'percentual' => 1_000_000]] : [], Dec::cents((string) $c['total']), $empresaId);
                    $alertas = Orcamento::verificar($empresaId, (int) $c['plano_conta_id'], $rateio, date('Y-m-d'));
                    if (Orcamento::bloqueia($alertas)) {
                        throw new OrcamentoExcedido($alertas);
                    }
                    Titulos::$alertas = $alertas;
                }
            }
            DB::update('compras', ['status' => 'APROVADO', 'aprovado_por' => Auth::id(), 'aprovado_em' => DB::now(), 'versao' => (int) $c['versao'] + 1], 'id = ?', [$id]);
            Audit::record('compras', $id, 'APROVAR', ['status' => $c['status']], ['status' => 'APROVADO'], null, $empresaId);
            if ($c['criado_por'] && (int) $c['criado_por'] !== Auth::id()) {
                Notificacoes::enviar((int) $c['criado_por'], 'compra', 'Compra #' . $c['numero'] . ' aprovada', null, '/compras/' . $id, 'compra-ok-' . $id, $empresaId);
            }
        });
    }

    /**
     * Recebe a mercadoria: entrada no estoque (compras para estoque) e títulos a pagar.
     * @param array<string,mixed>|null $nota dados da NF do fornecedor: numero, serie, chave (opcionais)
     * @return array<string,mixed>
     */
    public static function receber(int $id, ?string $data = null, ?array $nota = null): array
    {
        return DB::tx(static function () use ($id, $data, $nota): array {
            $c = self::travar($id);
            if ($c['status'] !== 'APROVADO') {
                throw ValidationException::one('status', $c['status'] === 'RECEBIDO' ? 'Esta compra já foi recebida.' : 'Aprove a compra antes de recebê-la.');
            }
            $empresaId = (int) $c['empresa_id'];
            $data = self::data($data ?? date('Y-m-d'), 'data');
            if ($data > date('Y-m-d')) {
                throw ValidationException::one('data', 'A data de recebimento não pode estar no futuro.');
            }
            if ($data < (string) $c['data_emissao']) {
                throw ValidationException::one('data', sprintf('A data de recebimento não pode ser anterior à data do pedido (%s).', date('d/m/Y', (int) strtotime((string) $c['data_emissao']))));
            }
            Periodo::assertAberto($data, $empresaId, 'data', 'Data de recebimento');
            if ($nota !== null) {
                $c = array_merge($c, self::registrarNota($c, $nota));
            }
            $plano = $c['plano_conta_id'] ? (int) $c['plano_conta_id'] : PlanoContas::papel('estoque_compras', $empresaId);
            $pc = DB::one('SELECT tipo FROM plano_contas WHERE id = ?', [$plano]);
            $consumo = $pc['tipo'] !== 'PATRIMONIAL';
            $doc = $c['nfe_numero'] ? 'NF ' . $c['nfe_numero'] : 'Compra #' . $c['numero'];
            $entradas = 0;
            if (!$consumo) {
                foreach (DB::all('SELECT * FROM compras_itens WHERE compra_id = ? ORDER BY ordem, id', [$id]) as $it) {
                    $custo = Dec::e4((string) $it['custo_entrada_unitario']);
                    $mov = Estoque::movimentar((int) $it['produto_id'], (int) $c['deposito_id'], Dec::milli((string) $it['quantidade']), 'ENTRADA', $custo, 'COMPRA', $id, $doc, null, $data . ' ' . date('H:i:s'));
                    if ($mov !== null) {
                        $entradas++;
                        DB::exec('UPDATE produtos SET custo_referencia = ? WHERE id = ?', [Dec::fromE4($custo), (int) $it['produto_id']]);
                    }
                }
            }
            $forn = DB::one('SELECT nome FROM parceiros WHERE id = ?', [(int) $c['fornecedor_id']]);
            $parcelas = DB::all('SELECT * FROM compras_parcelas WHERE compra_id = ? ORDER BY numero', [$id]);
            if (!$parcelas) {
                self::gravarParcelas($id, [], Dec::cents((string) $c['total']), $data);
                $parcelas = DB::all('SELECT * FROM compras_parcelas WHERE compra_id = ? ORDER BY numero', [$id]);
            }
            $rateio = $c['centro_custo_id'] ? [['centro_custo_id' => (int) $c['centro_custo_id'], 'percentual' => 1_000_000]] : [];
            $n = count($parcelas);
            $titulos = [];
            foreach ($parcelas as $i => $p) {
                $tid = Titulos::criar([
                    'empresa_id' => $empresaId, 'tipo' => 'PAGAR',
                    'descricao' => sprintf('%s — %s%s', $doc, $forn['nome'] ?? 'Fornecedor', $n > 1 ? sprintf(' (%d/%d)', $i + 1, $n) : ''),
                    'plano_conta_id' => $plano, 'valor_total' => Dec::cents((string) $p['valor']), 'data_competencia' => $data,
                    'data_emissao' => (string) $c['data_emissao'] <= $data ? (string) $c['data_emissao'] : $data,
                    'data_vencimento' => (string) $p['vencimento'], 'parceiro_id' => (int) $c['fornecedor_id'],
                    'forma_pagamento_id' => $p['forma_pagamento_id'], 'documento' => $doc, 'parcela' => $i + 1, 'parcelas' => $n,
                    'origem' => 'COMPRA', 'origem_id' => $id, 'rateio' => $rateio, 'demo' => (int) $c['demo'],
                ], false);
                DB::exec('UPDATE compras_parcelas SET lancamento_id = ? WHERE id = ?', [$tid, (int) $p['id']]);
                $titulos[] = $tid;
            }
            DB::update('compras', ['status' => 'RECEBIDO', 'recebido_em' => $data . ' ' . date('H:i:s'), 'versao' => (int) $c['versao'] + 1], 'id = ?', [$id]);
            if ($c['nfe_chave']) {
                DB::exec("UPDATE nfe_importacoes SET status = 'IMPORTADA', compra_id = ? WHERE empresa_id = ? AND chave = ?", [$id, $empresaId, $c['nfe_chave']]);
            }
            Audit::record('compras', $id, 'RECEBER', ['status' => 'APROVADO'], [
                'status' => 'RECEBIDO', 'recebido_em' => $data, 'entradas_estoque' => $entradas, 'titulos' => $titulos,
                'nfe_numero' => $c['nfe_numero'], 'nfe_serie' => $c['nfe_serie'], 'nfe_chave' => $c['nfe_chave'],
            ], null, $empresaId);
            return ['entradas' => $entradas, 'titulos' => $titulos, 'consumo' => $consumo];
        });
    }

    /** Cancela a compra; se recebida, estorna o estoque e os títulos (sem pagamentos). */
    public static function cancelar(int $id, string $motivo): void
    {
        $motivo = Repo::motivo($motivo);
        DB::tx(static function () use ($id, $motivo): void {
            $c = self::travar($id);
            if ($c['status'] === 'CANCELADO') {
                throw ValidationException::one('status', 'Esta compra já está cancelada.');
            }
            $empresaId = (int) $c['empresa_id'];
            if ($c['status'] === 'RECEBIDO') {
                $pagos = (int) DB::val("SELECT COUNT(*) FROM lancamentos l WHERE l.origem = 'COMPRA' AND l.origem_id = ? AND l.sinal = 1
                                         AND EXISTS (SELECT 1 FROM lancamentos_liquidacoes q WHERE q.lancamento_id = l.id AND q.sinal = 1 AND q.estornada = 0)", [$id]);
                if ($pagos) {
                    throw ValidationException::one('status', 'Há parcelas desta compra já pagas. Estorne os pagamentos antes de cancelar (ou registre uma devolução ao fornecedor).');
                }
                foreach (DB::all("SELECT id, data_competencia FROM lancamentos WHERE origem = 'COMPRA' AND origem_id = ? AND sinal = 1 AND estornado = 0 AND status <> 'CANCELADO'", [$id]) as $t) {
                    if (Periodo::aberto((string) $t['data_competencia'], $empresaId)) {
                        Titulos::cancelar((int) $t['id'], 'Cancelamento da compra: ' . $motivo, true);
                    } else {
                        Titulos::estornar((int) $t['id'], 'Cancelamento da compra: ' . $motivo, null, true);
                    }
                }
                foreach (DB::col("SELECT id FROM estoque_movimentos WHERE origem = 'COMPRA' AND origem_id = ? AND tipo = 'ENTRADA'", [$id]) as $mov) {
                    if (!DB::val('SELECT 1 FROM estoque_movimentos WHERE estorno_de_id = ?', [$mov])) {
                        Estoque::estornar((int) $mov, 'Cancelamento da compra #' . $c['numero'] . ': ' . $motivo);
                    }
                }
                if ($c['nfe_chave']) {
                    DB::exec("UPDATE nfe_importacoes SET status = 'PENDENTE', compra_id = NULL WHERE empresa_id = ? AND chave = ?", [$empresaId, $c['nfe_chave']]);
                }
            }
            DB::update('compras', [
                'status' => 'CANCELADO', 'motivo_cancelamento' => $motivo, 'cancelado_em' => DB::now(), 'cancelado_por' => Auth::id(),
                'nfe_chave' => null, 'versao' => (int) $c['versao'] + 1,
            ], 'id = ?', [$id]);
            Audit::record('compras', $id, 'CANCELAR', ['status' => $c['status'], 'nfe_chave' => $c['nfe_chave']], ['status' => 'CANCELADO'], $motivo, $empresaId);
        });
    }

    /**
     * Sugestão de compra: produtos abaixo do mínimo, com consumo médio dos últimos 90 dias
     * (vendas, requisições da produção e consumo — saídas líquidas de estornos).
     * @return list<array<string,mixed>>
     */
    public static function sugestao(?int $empresaId = null): array
    {
        return array_values(array_filter(self::reposicao($empresaId ?? Empresa::id(), null), static fn (array $r): bool => $r['sugerido'] > 0));
    }

    /**
     * Linhas iniciais de um pedido a partir de produtos escolhidos (ex.: /compras/nova?produtos=1,2,3):
     * quantidade sugerida para repor até o máximo (ou 2× o mínimo / mínimo + 1 mês de consumo)
     * e o último custo pago ao fornecedor (ou a qualquer fornecedor, ou o custo de referência).
     * @param list<int|string> $produtoIds
     * @return list<array{produto_id:int,quantidade:?int,custo_unitario:?int,codigo_fornecedor:?string,descricao:?string}>
     */
    public static function itensSugeridos(array $produtoIds, ?int $fornecedorId = null, ?int $empresaId = null): array
    {
        $empresaId ??= Empresa::id();
        $ids = array_slice(array_values(array_unique(array_filter(array_map('intval', $produtoIds), static fn (int $v): bool => $v > 0))), 0, 100);
        if (!$ids) {
            return [];
        }
        $rep = [];
        foreach (self::reposicao($empresaId, $ids) as $r) {
            $rep[(int) $r['id']] = $r;
        }
        $custos = self::ultimosCustos($ids, $fornecedorId, $empresaId);
        $prod = [];
        foreach (DB::all('SELECT id, custo_referencia, ativo FROM produtos WHERE id IN (' . DB::in($ids) . ')', $ids) as $p) {
            $prod[(int) $p['id']] = $p;
        }
        $out = [];
        foreach ($ids as $pid) {
            if (!isset($prod[$pid]) || !(int) $prod[$pid]['ativo']) {
                continue;
            }
            $c = $custos[$pid] ?? [];
            $custo = $c['fornecedor'] ?? $c['geral'] ?? Dec::e4((string) $prod[$pid]['custo_referencia']);
            $out[] = [
                'produto_id' => $pid, 'quantidade' => ($rep[$pid]['sugerido'] ?? 0) > 0 ? (int) $rep[$pid]['sugerido'] : null,
                'custo_unitario' => $custo > 0 ? $custo : null, 'codigo_fornecedor' => $c['codigo_fornecedor'] ?? null, 'descricao' => null,
            ];
        }
        return $out;
    }

    /**
     * Último custo unitário pago por produto (compras recebidas da empresa): geral e, se informado, deste fornecedor,
     * com o código do produto no fornecedor (aprendido em compras anteriores).
     * @param list<int> $produtoIds
     * @return array<int,array{geral:?int,geral_em:?string,geral_fornecedor:?string,fornecedor:?int,fornecedor_em:?string,codigo_fornecedor:?string}>
     */
    public static function ultimosCustos(array $produtoIds, ?int $fornecedorId = null, ?int $empresaId = null): array
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', $produtoIds), static fn (int $v): bool => $v > 0)));
        if (!$ids) {
            return [];
        }
        $empresaId ??= Empresa::id();
        $sql = "SELECT x.produto_id, x.custo_unitario, x.codigo_fornecedor, x.fornecedor_nome, x.quando FROM (
                  SELECT ci.produto_id, ci.custo_unitario, ci.codigo_fornecedor, fo.nome AS fornecedor_nome, DATE(c.recebido_em) AS quando,
                         ROW_NUMBER() OVER (PARTITION BY ci.produto_id ORDER BY c.recebido_em DESC, ci.id DESC) AS rn
                  FROM compras_itens ci JOIN compras c ON c.id = ci.compra_id JOIN parceiros fo ON fo.id = c.fornecedor_id
                  WHERE c.empresa_id = ? AND c.status = 'RECEBIDO' AND ci.produto_id IN (" . DB::in($ids) . ')%s
                ) x WHERE x.rn = 1';
        $vazio = ['geral' => null, 'geral_em' => null, 'geral_fornecedor' => null, 'fornecedor' => null, 'fornecedor_em' => null, 'codigo_fornecedor' => null];
        $out = [];
        foreach (DB::all(sprintf($sql, ''), array_merge([$empresaId], $ids)) as $r) {
            $out[(int) $r['produto_id']] = ['geral' => Dec::e4((string) $r['custo_unitario']), 'geral_em' => $r['quando'], 'geral_fornecedor' => $r['fornecedor_nome']] + $vazio;
        }
        if ($fornecedorId) {
            foreach (DB::all(sprintf($sql, ' AND c.fornecedor_id = ?'), array_merge([$empresaId], $ids, [$fornecedorId])) as $r) {
                $pid = (int) $r['produto_id'];
                $out[$pid] = array_merge($out[$pid] ?? $vazio, ['fornecedor' => Dec::e4((string) $r['custo_unitario']), 'fornecedor_em' => $r['quando'], 'codigo_fornecedor' => $r['codigo_fornecedor']]);
            }
            $pf = DB::all('SELECT produto_id, codigo_fornecedor FROM produtos_fornecedores WHERE parceiro_id = ? AND produto_id IN (' . DB::in($ids) . ') ORDER BY ultima_compra_em DESC, id DESC', array_merge([$fornecedorId], $ids));
            foreach ($pf as $r) {
                $pid = (int) $r['produto_id'];
                $out[$pid] ??= $vazio;
                $out[$pid]['codigo_fornecedor'] ??= (string) $r['codigo_fornecedor'];
            }
        }
        return $out;
    }

    /** Chave de acesso da NF-e: 44 dígitos com dígito verificador (módulo 11) correto. */
    public static function chaveValida(string $chave): bool
    {
        $c = preg_replace('/\D/', '', $chave) ?? '';
        if (strlen($c) !== 44) {
            return false;
        }
        $soma = 0;
        $peso = 2;
        for ($i = 42; $i >= 0; $i--) {
            $soma += (int) $c[$i] * $peso;
            $peso = $peso === 9 ? 2 : $peso + 1;
        }
        $resto = $soma % 11;
        return ($resto < 2 ? 0 : 11 - $resto) === (int) $c[43];
    }

    /** @return array<string,mixed> */
    public static function travar(int $id): array
    {
        $c = DB::one('SELECT * FROM compras WHERE id = ? FOR UPDATE', [$id]);
        if (!$c) {
            throw new HttpException(404, 'Compra não encontrada.');
        }
        if (!Auth::sistema() && !Auth::isAdmin()) {
            $ok = false;
            foreach (Empresa::acessiveis() as $e) {
                $ok = $ok || (int) $e['id'] === (int) $c['empresa_id'];
            }
            if (!$ok) {
                throw new HttpException(403, 'Você não tem acesso a esta compra.');
            }
        }
        return $c;
    }

    /**
     * Valida o pedido inteiro e junta todos os erros por campo.
     * @param array<string,mixed> $d
     * @param array<string,mixed>|null $atual
     * @return array{0:array<string,mixed>,1:array<string,mixed>,2:list<array{vencimento:string,valor:int,forma_pagamento_id:?int}>}
     */
    private static function normalizar(array $d, ?array $atual, int $empresaId, ?int $id): array
    {
        $e = [];
        $calc = null;
        try {
            $calc = self::calcular($d);
        } catch (ValidationException $ex) {
            $e = $ex->errors;
        }
        $temItem = false;
        foreach ((array) ($d['itens'] ?? []) as $l) {
            $temItem = $temItem || (is_array($l) && (int) ($l['produto_id'] ?? 0) > 0);
        }
        if (!$temItem) {
            $e['itens'] = 'Adicione ao menos um item ao pedido.';
        }

        $fornecedor = (int) ($d['fornecedor_id'] ?? 0);
        $f = $fornecedor > 0 ? DB::one('SELECT id, nome, ativo, fornecedor FROM parceiros WHERE id = ?', [$fornecedor]) : null;
        if (!$f) {
            $e['fornecedor_id'] = 'Escolha o fornecedor.';
        } elseif (!(int) $f['fornecedor']) {
            $e['fornecedor_id'] = sprintf('"%s" não está marcado como fornecedor. Marque o papel "Fornecedor" no cadastro.', $f['nome']);
        } elseif (!(int) $f['ativo'] && (int) ($atual['fornecedor_id'] ?? 0) !== $fornecedor) {
            $e['fornecedor_id'] = sprintf('"%s" está inativo. Reative o cadastro para comprar dele.', $f['nome']);
        }

        $deposito = (int) ($d['deposito_id'] ?? 0) > 0 ? (int) $d['deposito_id'] : Estoque::depositoPadrao($empresaId);
        $dep = DB::one('SELECT empresa_id, ativo FROM depositos WHERE id = ?', [$deposito]);
        if (!$dep || (int) $dep['empresa_id'] !== $empresaId || (!(int) $dep['ativo'] && (int) ($atual['deposito_id'] ?? 0) !== $deposito)) {
            $e['deposito_id'] = 'Depósito inválido para esta empresa.';
        }

        $plano = (int) ($d['plano_conta_id'] ?? 0) > 0 ? (int) $d['plano_conta_id'] : null;
        $consumo = false;
        if ($plano !== null) {
            try {
                $pc = PlanoContas::lancavel($plano, $empresaId);
                if ($pc['tipo'] !== 'PATRIMONIAL' && !in_array($pc['tipo'], PlanoContas::TIPOS_DESPESA, true)) {
                    $e['plano_conta_id'] = 'Escolha uma conta de custo, despesa ou investimento.';
                }
                $consumo = $pc['tipo'] !== 'PATRIMONIAL';
            } catch (ValidationException $ex) {
                $e += $ex->errors;
            }
        }
        if (!$consumo && $calc !== null) {
            foreach ($calc['itens'] as $it) {
                if ($it['produto']['tipo'] === 'SERVICO' || !(int) $it['produto']['controla_estoque']) {
                    $e['plano_conta_id'] = sprintf(
                        '"%s" não controla estoque. Para comprar serviços (tratamento térmico, calibração...) ou material de consumo, marque "Serviço ou consumo" e escolha a conta da despesa.',
                        $it['produto']['nome']
                    );
                    break;
                }
            }
        }
        $cc = (int) ($d['centro_custo_id'] ?? 0) > 0 ? (int) $d['centro_custo_id'] : null;
        if ($cc !== null) {
            try {
                CentrosCusto::lancavel($cc, $empresaId);
            } catch (ValidationException $ex) {
                $e += $ex->errors;
            }
        }

        $txt = trim((string) ($d['data_emissao'] ?? ''));
        $emissao = $txt === '' ? date('Y-m-d') : self::dataOuNull($txt);
        if ($emissao === null) {
            $e['data_emissao'] = 'Data inválida.';
            $emissao = date('Y-m-d');
        } elseif ($emissao > date('Y-m-d')) {
            $e['data_emissao'] = 'A data do pedido não pode estar no futuro.';
        }
        $previsao = null;
        if (trim((string) ($d['previsao_entrega'] ?? '')) !== '') {
            $previsao = self::dataOuNull((string) $d['previsao_entrega']);
            if ($previsao === null) {
                $e['previsao_entrega'] = 'Data inválida.';
            } elseif ($previsao < $emissao) {
                $e['previsao_entrega'] = 'A previsão de entrega não pode ser anterior à data do pedido.';
            }
        }

        $chave = preg_replace('/\D/', '', (string) ($d['nfe_chave'] ?? '')) ?? '';
        if ($chave !== '') {
            if (!self::chaveValida($chave)) {
                $e['nfe_chave'] = 'Chave de acesso inválida: são 44 dígitos e o último confere os demais.';
            } elseif (DB::val("SELECT id FROM compras WHERE empresa_id = ? AND nfe_chave = ? AND id <> ? AND status <> 'CANCELADO'", [$empresaId, $chave, $id ?? 0])) {
                $e['nfe_chave'] = 'Esta NF-e já foi lançada em outra compra.';
            }
        }
        $nfNumero = trim((string) ($d['nfe_numero'] ?? ''));
        if ($nfNumero !== '' && (!ctype_digit($nfNumero) || (int) $nfNumero < 1 || (int) $nfNumero > 999_999_999)) {
            $e['nfe_numero'] = 'Número da NF inválido.';
        }
        $nfSerie = trim((string) ($d['nfe_serie'] ?? ''));
        if ($nfSerie !== '' && (!ctype_digit($nfSerie) || (int) $nfSerie > 999)) {
            $e['nfe_serie'] = 'Série inválida (0 a 999).';
        }

        $parcelas = [];
        $erroParcela = false;
        foreach (array_values(array_filter((array) ($d['parcelas'] ?? []), 'is_array')) as $i => $p) {
            $vencTxt = trim((string) ($p['vencimento'] ?? ''));
            if (!self::preenchido($p['valor'] ?? null) && $vencTxt === '') {
                continue;
            }
            $n = count($parcelas) + 1;
            $valor = self::valor($p['valor'] ?? null, 2);
            $venc = $vencTxt !== '' ? self::dataOuNull($vencTxt) : null;
            if ($valor === null || $valor <= 0) {
                $e["parcelas.$i.valor"] = sprintf('Parcela %d: informe o valor.', $n);
                $erroParcela = true;
            }
            if ($venc === null) {
                $e["parcelas.$i.vencimento"] = sprintf('Parcela %d: informe o vencimento.', $n);
                $erroParcela = true;
            } elseif ($venc < $emissao) {
                $e["parcelas.$i.vencimento"] = sprintf('Parcela %d: o vencimento é anterior à data do pedido.', $n);
                $erroParcela = true;
            }
            $forma = (int) ($p['forma_pagamento_id'] ?? 0) > 0 ? (int) $p['forma_pagamento_id'] : null;
            if ($forma !== null && !DB::val('SELECT 1 FROM formas_pagamento WHERE id = ?', [$forma])) {
                $e["parcelas.$i.forma_pagamento_id"] = sprintf('Parcela %d: forma de pagamento inválida.', $n);
            }
            $parcelas[] = ['vencimento' => (string) $venc, 'valor' => (int) $valor, 'forma_pagamento_id' => $forma];
        }
        if ($calc !== null && $parcelas && !$erroParcela) {
            $soma = array_sum(array_map(static fn (array $p): int => $p['valor'], $parcelas));
            if ($soma !== $calc['total']) {
                $e['parcelas'] = sprintf('A soma das parcelas (R$ %s) difere do total do pedido (R$ %s). Ajuste os valores ou gere as parcelas de novo.',
                    Dec::format($soma, 2), Dec::format($calc['total'], 2));
            }
        }
        if ($e || $calc === null) {
            throw new ValidationException($e ?: ['itens' => 'Verifique os itens.'], 'Verifique os campos destacados.');
        }
        $limpa = static fn (string $k, int $max): ?string => ($v = mb_substr(trim((string) ($d[$k] ?? '')), 0, $max)) !== '' ? $v : null;
        $cab = [
            'empresa_id' => $empresaId, 'fornecedor_id' => $fornecedor,
            'comprador_id' => $atual['comprador_id'] ?? Auth::id(), 'deposito_id' => $deposito,
            'plano_conta_id' => $plano, 'centro_custo_id' => $cc,
            'data_emissao' => $emissao, 'previsao_entrega' => $previsao,
            'subtotal' => Dec::money($calc['subtotal']), 'desconto' => Dec::money($calc['desconto']), 'frete' => Dec::money($calc['frete']),
            'seguro' => Dec::money($calc['seguro']), 'outras_despesas' => Dec::money($calc['outras_despesas']),
            'ipi' => Dec::money($calc['ipi']), 'icms_st' => Dec::money($calc['icms_st']), 'total' => Dec::money($calc['total']),
            'condicao_pagamento' => $limpa('condicao_pagamento', 120),
            'nfe_chave' => $chave !== '' ? $chave : null,
            'nfe_numero' => $nfNumero !== '' ? (int) $nfNumero : null,
            'nfe_serie' => $nfSerie !== '' ? (int) $nfSerie : null,
            'observacoes' => $limpa('observacoes', 5000),
            'demo' => (int) (bool) ($d['demo'] ?? ($atual['demo'] ?? 0)),
        ];
        return [$cab, $calc, $parcelas];
    }

    /**
     * Grava número/série/chave da NF do fornecedor no recebimento (a chave confere série, número e CNPJ do emitente).
     * @param array<string,mixed> $c compra travada
     * @param array<string,mixed> $nota
     * @return array<string,mixed> colunas alteradas
     */
    private static function registrarNota(array $c, array $nota): array
    {
        $e = [];
        $numero = trim((string) ($nota['numero'] ?? ''));
        $serie = trim((string) ($nota['serie'] ?? ''));
        $chave = preg_replace('/\D/', '', (string) ($nota['chave'] ?? '')) ?? '';
        if ($numero === '' && $serie === '' && $chave === '') {
            return [];
        }
        if ($numero !== '' && (!ctype_digit($numero) || (int) $numero < 1 || (int) $numero > 999_999_999)) {
            $e['nfe_numero'] = 'Número da NF inválido.';
        }
        if ($serie !== '' && (!ctype_digit($serie) || (int) $serie > 999)) {
            $e['nfe_serie'] = 'Série inválida (0 a 999).';
        }
        if ($chave !== '') {
            $doc = preg_replace('/\D/', '', (string) DB::val('SELECT documento FROM parceiros WHERE id = ?', [(int) $c['fornecedor_id']])) ?? '';
            if (!self::chaveValida($chave)) {
                $e['nfe_chave'] = 'Chave de acesso inválida: são 44 dígitos e o último confere os demais.';
            } elseif (substr($chave, 20, 2) !== '55') {
                $e['nfe_chave'] = 'A chave informada não é de uma NF-e (modelo 55).';
            } elseif (strlen($doc) === 14 && substr($chave, 6, 14) !== $doc) {
                $e['nfe_chave'] = sprintf('A chave é de outro emitente (CNPJ %s), não do fornecedor do pedido.', doc_fmt(substr($chave, 6, 14)));
            } elseif ($numero !== '' && (int) substr($chave, 25, 9) !== (int) $numero) {
                $e['nfe_numero'] = sprintf('O número não confere com a chave (NF %d).', (int) substr($chave, 25, 9));
            } elseif ($serie !== '' && (int) substr($chave, 22, 3) !== (int) $serie) {
                $e['nfe_serie'] = sprintf('A série não confere com a chave (série %d).', (int) substr($chave, 22, 3));
            } elseif (DB::val("SELECT id FROM compras WHERE empresa_id = ? AND nfe_chave = ? AND id <> ? AND status <> 'CANCELADO'", [(int) $c['empresa_id'], $chave, (int) $c['id']])) {
                $e['nfe_chave'] = 'Esta NF-e já foi lançada em outra compra.';
            }
            if (!$e) {
                $numero = $numero !== '' ? $numero : (string) (int) substr($chave, 25, 9);
                $serie = $serie !== '' ? $serie : (string) (int) substr($chave, 22, 3);
            }
        }
        if ($e) {
            throw new ValidationException($e, 'Confira os dados da nota fiscal.');
        }
        $dados = [
            'nfe_numero' => $numero !== '' ? (int) $numero : $c['nfe_numero'],
            'nfe_serie' => $serie !== '' ? (int) $serie : $c['nfe_serie'],
            'nfe_chave' => $chave !== '' ? $chave : $c['nfe_chave'],
        ];
        DB::update('compras', $dados, 'id = ?', [(int) $c['id']]);
        return $dados;
    }

    /**
     * Produtos, saldos e consumo para reposição. Sem $ids: só os que estão no mínimo ou abaixo.
     * @param list<int>|null $ids
     * @return list<array<string,mixed>>
     */
    private static function reposicao(int $empresaId, ?array $ids): array
    {
        $deps = array_map('intval', DB::col('SELECT id FROM depositos WHERE empresa_id = ? AND ativo = 1', [$empresaId]));
        if (!$deps) {
            return [];
        }
        $in = DB::in($deps);
        [$consumoSql, $consumoParams] = Estoque::sqlConsumo($deps);
        $sql = "SELECT p.id, p.codigo, p.nome, p.unidade, p.estoque_minimo, p.estoque_maximo, p.custo_referencia, COALESCE(u.fracionavel, 1) AS fracionavel,
                       COALESCE(s.qtd, 0) AS saldo, COALESCE(s.reservado, 0) AS reservado, COALESCE(c.consumo, 0) AS consumo_90d,
                       COALESCE((SELECT pf.parceiro_id FROM produtos_fornecedores pf WHERE pf.produto_id = p.id ORDER BY pf.ultima_compra_em DESC, pf.id DESC LIMIT 1),
                                (SELECT c2.fornecedor_id FROM compras_itens i2 JOIN compras c2 ON c2.id = i2.compra_id
                                 WHERE i2.produto_id = p.id AND c2.empresa_id = ? AND c2.status = 'RECEBIDO' ORDER BY c2.recebido_em DESC LIMIT 1)) AS fornecedor_id
                FROM produtos p
                LEFT JOIN unidades_medida u ON u.sigla = p.unidade
                LEFT JOIN (SELECT produto_id, SUM(quantidade) qtd, SUM(reservado) reservado FROM estoque_saldos WHERE deposito_id IN ($in) GROUP BY produto_id) s ON s.produto_id = p.id
                LEFT JOIN ($consumoSql) c ON c.produto_id = p.id
                WHERE p.ativo = 1 AND p.controla_estoque = 1 AND p.tipo = 'PRODUTO'";
        $params = array_merge([$empresaId], $deps, $consumoParams);
        if ($ids !== null) {
            $sql .= ' AND p.id IN (' . DB::in($ids) . ')';
            array_push($params, ...$ids);
        } else {
            $sql .= ' AND (COALESCE(s.qtd, 0) - COALESCE(s.reservado, 0) <= p.estoque_minimo AND (p.estoque_minimo > 0 OR COALESCE(c.consumo, 0) > 0))
                      ORDER BY (COALESCE(s.qtd, 0) - p.estoque_minimo) ASC LIMIT 300';
        }
        $rows = DB::all($sql, $params);
        foreach ($rows as &$r) {
            $saldo = Dec::milli((string) $r['saldo']) - Dec::milli((string) $r['reservado']);
            $min = Dec::milli((string) $r['estoque_minimo']);
            $max = $r['estoque_maximo'] !== null ? Dec::milli((string) $r['estoque_maximo']) : null;
            $consumoMes = intdiv(Dec::milli((string) $r['consumo_90d']), 3);
            $alvo = $max ?? max($min * 2, $min + $consumoMes);
            $sugerido = max(0, $alvo - $saldo);
            if (!(int) $r['fracionavel'] && $sugerido % 1000 !== 0) {
                $sugerido += 1000 - $sugerido % 1000;
            }
            $r['disponivel'] = $saldo;
            $r['consumo_mensal'] = $consumoMes;
            $r['sugerido'] = $sugerido;
            $r['cobertura_dias'] = $consumoMes > 0 ? intdiv(max(0, $saldo) * 30, $consumoMes) : null;
        }
        unset($r);
        return $rows;
    }

    /**
     * @param list<array<string,mixed>> $linhas
     * @return array<int,array<string,mixed>>
     */
    private static function produtos(array $linhas): array
    {
        $ids = array_values(array_unique(array_filter(array_map(static fn (array $l): int => (int) ($l['produto_id'] ?? 0), $linhas), static fn (int $v): bool => $v > 0)));
        if (!$ids) {
            return [];
        }
        $out = [];
        $rows = DB::all(
            'SELECT p.id, p.codigo, p.nome, p.unidade, p.tipo, p.controla_estoque, p.ativo, COALESCE(u.fracionavel, 1) AS fracionavel
             FROM produtos p LEFT JOIN unidades_medida u ON u.sigla = p.unidade WHERE p.id IN (' . DB::in($ids) . ')',
            $ids
        );
        foreach ($rows as $p) {
            $out[(int) $p['id']] = $p;
        }
        return $out;
    }

    /** @param list<array{vencimento:string,valor:int,forma_pagamento_id:?int}> $linhas */
    private static function gravarParcelas(int $id, array $linhas, int $total, string $base): void
    {
        DB::exec('DELETE FROM compras_parcelas WHERE compra_id = ? AND lancamento_id IS NULL', [$id]);
        if (!$linhas) {
            if ($total <= 0) {
                return;
            }
            $linhas = [['vencimento' => date('Y-m-d', (int) strtotime($base . ' +30 days')), 'valor' => $total, 'forma_pagamento_id' => null]];
        }
        $soma = array_sum(array_map(static fn (array $l): int => $l['valor'], $linhas));
        if ($soma !== $total) {
            throw ValidationException::one('parcelas', sprintf('A soma das parcelas (R$ %s) difere do total da compra (R$ %s).', Dec::format($soma, 2), Dec::format($total, 2)));
        }
        foreach (array_values($linhas) as $i => $l) {
            DB::insert('compras_parcelas', [
                'compra_id' => $id, 'numero' => $i + 1, 'vencimento' => $l['vencimento'], 'valor' => Dec::money($l['valor']), 'forma_pagamento_id' => $l['forma_pagamento_id'],
            ]);
        }
    }

    /** Valor digitado (pt-BR) ou inteiro já escalado; vazio = 0; texto inválido = null. */
    private static function valor(mixed $v, int $scale): ?int
    {
        if (is_int($v)) {
            return $v;
        }
        if ($v === null || (is_string($v) && trim($v) === '')) {
            return 0;
        }
        return is_scalar($v) ? Dec::parse((string) $v, $scale) : null;
    }

    private static function preenchido(mixed $v): bool
    {
        return is_int($v) ? $v !== 0 : (is_scalar($v) && trim((string) $v) !== '');
    }

    private static function dataOuNull(string $v): ?string
    {
        $v = trim($v);
        if (preg_match('#^(\d{2})/(\d{2})/(\d{4})$#', $v, $m)) {
            $v = "$m[3]-$m[2]-$m[1]";
        }
        $v = substr($v, 0, 10);
        return preg_match('/^\d{4}-\d{2}-\d{2}$/', $v) && checkdate((int) substr($v, 5, 2), (int) substr($v, 8, 2), (int) substr($v, 0, 4)) ? $v : null;
    }

    private static function data(string $v, string $campo): string
    {
        return self::dataOuNull($v) ?? throw ValidationException::one($campo, 'Data inválida.');
    }
}

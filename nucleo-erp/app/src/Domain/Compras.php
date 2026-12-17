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
 * quando a mercadoria é vendida.
 * Compra para consumo (conta de despesa escolhida): não movimenta estoque e a despesa entra
 * no resultado na competência do recebimento.
 */
final class Compras
{
    public const STATUS = [
        'RASCUNHO' => 'Rascunho', 'AGUARDANDO_APROVACAO' => 'Aguardando aprovação', 'APROVADO' => 'Aprovado',
        'RECEBIDO' => 'Recebido', 'CANCELADO' => 'Cancelado',
    ];

    /**
     * Calcula itens, rateios e totais (sem gravar).
     * @param array<string,mixed> $d
     * @return array<string,mixed>
     */
    public static function calcular(array $d): array
    {
        $itens = [];
        foreach (array_values((array) ($d['itens'] ?? [])) as $i => $it) {
            $pid = (int) ($it['produto_id'] ?? 0);
            if ($pid <= 0) {
                continue;
            }
            $p = DB::one('SELECT id, nome, unidade, tipo, controla_estoque, ativo FROM produtos WHERE id = ?', [$pid]);
            if (!$p) {
                throw ValidationException::one('itens', sprintf('Item %d: produto não encontrado.', $i + 1));
            }
            $qtd = self::num($it['quantidade'] ?? null, 3);
            $custo = self::num($it['custo_unitario'] ?? null, 4);
            if ($qtd <= 0) {
                throw ValidationException::one('itens', sprintf('Item %d (%s): informe a quantidade.', $i + 1, $p['nome']));
            }
            if ($custo < 0) {
                throw ValidationException::one('itens', sprintf('Item %d: custo inválido.', $i + 1));
            }
            $bruto = Dec::lineTotal($qtd, $custo, 4);
            $desc = min(self::num($it['desconto'] ?? null, 2), $bruto);
            $itens[] = [
                'produto_id' => $pid, 'produto' => $p,
                'descricao' => mb_substr(trim((string) ($it['descricao'] ?? '')) ?: (string) $p['nome'], 0, 160),
                'codigo_fornecedor' => isset($it['codigo_fornecedor']) ? (mb_substr(trim((string) $it['codigo_fornecedor']), 0, 60) ?: null) : null,
                'unidade' => mb_substr((string) ($it['unidade'] ?? $p['unidade']), 0, 6),
                'quantidade' => $qtd, 'custo_unitario' => $custo, 'bruto' => $bruto, 'desconto' => $desc,
                'ipi' => self::num($it['ipi'] ?? null, 2), 'icms_st' => self::num($it['icms_st'] ?? null, 2),
                'total' => $bruto - $desc,
            ];
        }
        $subtotal = array_sum(array_map(static fn (array $i): int => $i['bruto'], $itens));
        $descItens = array_sum(array_map(static fn (array $i): int => $i['desconto'], $itens));
        $descExtra = self::num($d['desconto_extra'] ?? null, 2);
        $frete = self::num($d['frete'] ?? null, 2);
        $seguro = self::num($d['seguro'] ?? null, 2);
        $outras = self::num($d['outras_despesas'] ?? null, 2);
        if ($itens) {
            $pesos = array_map(static fn (array $i): int => max(0, $i['total']), $itens);
            if (array_sum($pesos) <= 0) {
                $pesos = array_fill(0, count($itens), 1);
            }
            $extra = $descExtra > 0 ? Dec::allocate(min($descExtra, array_sum(array_map(static fn (array $i): int => $i['total'], $itens))), $pesos) : array_fill(0, count($itens), 0);
            $acess = ($frete + $seguro + $outras) > 0 ? Dec::allocate($frete + $seguro + $outras, $pesos) : array_fill(0, count($itens), 0);
            foreach ($itens as $k => &$it) {
                $it['desconto'] += $extra[$k];
                $it['total'] -= $extra[$k];
                $it['frete_rateado'] = $acess[$k];
                $entrada = $it['total'] + $it['ipi'] + $it['icms_st'] + $it['frete_rateado'];
                $it['custo_entrada'] = Dec::mulDiv($entrada, 100_000, $it['quantidade']);
            }
            unset($it);
        }
        $desconto = array_sum(array_map(static fn (array $i): int => $i['desconto'], $itens));
        $ipi = array_sum(array_map(static fn (array $i): int => $i['ipi'], $itens));
        $st = array_sum(array_map(static fn (array $i): int => $i['icms_st'], $itens));
        $total = $subtotal - $desconto + $frete + $seguro + $outras + $ipi + $st;
        return [
            'itens' => $itens, 'subtotal' => $subtotal, 'desconto' => $desconto, 'desconto_itens' => $descItens,
            'frete' => $frete, 'seguro' => $seguro, 'outras_despesas' => $outras, 'ipi' => $ipi, 'icms_st' => $st, 'total' => $total,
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
                if (!in_array($atual['status'], ['RASCUNHO', 'AGUARDANDO_APROVACAO'], true)) {
                    throw ValidationException::one('status', 'Somente compras em rascunho ou aguardando aprovação podem ser alteradas.');
                }
            }
            $empresaId = $atual ? (int) $atual['empresa_id'] : Empresa::id();
            $calc = self::calcular($d);
            if (!$calc['itens']) {
                throw ValidationException::one('itens', 'Adicione ao menos um item.');
            }
            $fornecedor = (int) ($d['fornecedor_id'] ?? 0);
            $f = DB::one('SELECT id, nome, ativo FROM parceiros WHERE id = ?', [$fornecedor]);
            if (!$f) {
                throw ValidationException::one('fornecedor_id', 'Escolha o fornecedor.');
            }
            $deposito = isset($d['deposito_id']) && (int) $d['deposito_id'] > 0 ? (int) $d['deposito_id'] : Estoque::depositoPadrao($empresaId);
            if ((int) DB::val('SELECT empresa_id FROM depositos WHERE id = ?', [$deposito]) !== $empresaId) {
                throw ValidationException::one('deposito_id', 'Depósito inválido para esta empresa.');
            }
            $plano = isset($d['plano_conta_id']) && (int) $d['plano_conta_id'] > 0 ? (int) $d['plano_conta_id'] : null;
            $consumo = false;
            if ($plano !== null) {
                $pc = PlanoContas::lancavel($plano, $empresaId);
                $consumo = $pc['tipo'] !== 'PATRIMONIAL';
            }
            if (!$consumo) {
                foreach ($calc['itens'] as $it) {
                    if ($it['produto']['tipo'] === 'SERVICO' || !(int) $it['produto']['controla_estoque']) {
                        throw ValidationException::one('plano_conta_id', sprintf(
                            '"%s" não controla estoque. Para comprar serviços ou materiais de consumo, escolha a conta de despesa da compra (compra para consumo).',
                            $it['produto']['nome']
                        ));
                    }
                }
            }
            $cc = isset($d['centro_custo_id']) && (int) $d['centro_custo_id'] > 0 ? (int) $d['centro_custo_id'] : null;
            if ($cc !== null) {
                CentrosCusto::lancavel($cc, $empresaId);
            }
            $chave = isset($d['nfe_chave']) ? preg_replace('/\D/', '', (string) $d['nfe_chave']) : null;
            if ($chave !== null && $chave !== '' && strlen((string) $chave) !== 44) {
                throw ValidationException::one('nfe_chave', 'A chave de acesso da NF-e tem 44 dígitos.');
            }
            $cab = [
                'empresa_id' => $empresaId, 'fornecedor_id' => $fornecedor,
                'comprador_id' => $atual['comprador_id'] ?? Auth::id(), 'deposito_id' => $deposito,
                'plano_conta_id' => $plano, 'centro_custo_id' => $cc,
                'data_emissao' => self::data((string) ($d['data_emissao'] ?? date('Y-m-d')), 'data_emissao'),
                'previsao_entrega' => !empty($d['previsao_entrega']) ? self::data((string) $d['previsao_entrega'], 'previsao_entrega') : null,
                'subtotal' => Dec::money($calc['subtotal']), 'desconto' => Dec::money($calc['desconto']), 'frete' => Dec::money($calc['frete']),
                'seguro' => Dec::money($calc['seguro']), 'outras_despesas' => Dec::money($calc['outras_despesas']),
                'ipi' => Dec::money($calc['ipi']), 'icms_st' => Dec::money($calc['icms_st']), 'total' => Dec::money($calc['total']),
                'condicao_pagamento' => isset($d['condicao_pagamento']) ? (mb_substr(trim((string) $d['condicao_pagamento']), 0, 120) ?: null) : null,
                'nfe_chave' => $chave ?: null,
                'nfe_numero' => isset($d['nfe_numero']) && (int) $d['nfe_numero'] > 0 ? (int) $d['nfe_numero'] : null,
                'nfe_serie' => isset($d['nfe_serie']) && $d['nfe_serie'] !== '' ? (int) $d['nfe_serie'] : null,
                'observacoes' => isset($d['observacoes']) ? (trim((string) $d['observacoes']) ?: null) : null,
                'demo' => (int) (bool) ($d['demo'] ?? ($atual['demo'] ?? 0)),
            ];
            if ($cab['nfe_chave'] && DB::val('SELECT id FROM compras WHERE empresa_id = ? AND nfe_chave = ? AND id <> ? AND status <> \'CANCELADO\'', [$empresaId, $cab['nfe_chave'], $id ?? 0])) {
                throw ValidationException::one('nfe_chave', 'Esta NF-e já foi lançada em outra compra.');
            }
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
                DB::exec('DELETE FROM compras_parcelas WHERE compra_id = ? AND lancamento_id IS NULL', [$id]);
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
            self::gravarParcelas($id, (array) ($d['parcelas'] ?? []), $calc['total'], $cab['data_emissao']);
            Audit::record('compras', $id, $acao, $atual ? array_intersect_key($atual, array_flip(['fornecedor_id', 'total', 'status'])) : null, [
                'numero' => $atual['numero'] ?? $cab['numero'], 'fornecedor_id' => $fornecedor, 'total' => $cab['total'], 'itens' => count($calc['itens']),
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
     * @return array<string,mixed>
     */
    public static function receber(int $id, ?string $data = null): array
    {
        return DB::tx(static function () use ($id, $data): array {
            $c = self::travar($id);
            if ($c['status'] !== 'APROVADO') {
                throw ValidationException::one('status', $c['status'] === 'RECEBIDO' ? 'Esta compra já foi recebida.' : 'Aprove a compra antes de recebê-la.');
            }
            $empresaId = (int) $c['empresa_id'];
            $data = self::data($data ?? date('Y-m-d'), 'data');
            if ($data > date('Y-m-d')) {
                throw ValidationException::one('data', 'A data de recebimento não pode estar no futuro.');
            }
            Periodo::assertAberto($data, $empresaId, 'data', 'Data de recebimento');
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
            Audit::record('compras', $id, 'RECEBER', ['status' => 'APROVADO'], ['status' => 'RECEBIDO', 'entradas_estoque' => $entradas, 'titulos' => $titulos], null, $empresaId);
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
     * Sugestão de compra: produtos abaixo do mínimo, com consumo médio dos últimos 90 dias.
     * @return list<array<string,mixed>>
     */
    public static function sugestao(?int $empresaId = null): array
    {
        $empresaId ??= Empresa::id();
        $deps = array_map('intval', DB::col('SELECT id FROM depositos WHERE empresa_id = ? AND ativo = 1', [$empresaId]));
        if (!$deps) {
            return [];
        }
        $in = DB::in($deps);
        $rows = DB::all(
            "SELECT p.id, p.codigo, p.nome, p.unidade, p.estoque_minimo, p.estoque_maximo, p.custo_referencia,
                    COALESCE(s.qtd, 0) AS saldo, COALESCE(s.reservado, 0) AS reservado, COALESCE(c.consumo, 0) AS consumo_90d,
                    (SELECT pf.parceiro_id FROM produtos_fornecedores pf WHERE pf.produto_id = p.id ORDER BY pf.ultima_compra_em DESC, pf.id DESC LIMIT 1) AS fornecedor_id
             FROM produtos p
             LEFT JOIN (SELECT produto_id, SUM(quantidade) qtd, SUM(reservado) reservado FROM estoque_saldos WHERE deposito_id IN ($in) GROUP BY produto_id) s ON s.produto_id = p.id
             LEFT JOIN (SELECT produto_id, -SUM(quantidade) consumo FROM estoque_movimentos WHERE deposito_id IN ($in) AND tipo = 'SAIDA' AND data >= NOW() - INTERVAL 90 DAY GROUP BY produto_id) c ON c.produto_id = p.id
             WHERE p.ativo = 1 AND p.controla_estoque = 1 AND p.tipo = 'PRODUTO'
               AND (COALESCE(s.qtd, 0) - COALESCE(s.reservado, 0) <= p.estoque_minimo AND (p.estoque_minimo > 0 OR COALESCE(c.consumo, 0) > 0))
             ORDER BY (COALESCE(s.qtd, 0) - p.estoque_minimo) ASC LIMIT 300",
            array_merge($deps, $deps)
        );
        foreach ($rows as &$r) {
            $saldo = Dec::milli((string) $r['saldo']) - Dec::milli((string) $r['reservado']);
            $min = Dec::milli((string) $r['estoque_minimo']);
            $max = $r['estoque_maximo'] !== null ? Dec::milli((string) $r['estoque_maximo']) : null;
            $consumoMes = intdiv(Dec::milli((string) $r['consumo_90d']), 3);
            $alvo = $max ?? max($min * 2, $min + $consumoMes);
            $r['disponivel'] = $saldo;
            $r['consumo_mensal'] = $consumoMes;
            $r['sugerido'] = max(0, $alvo - $saldo);
            $r['cobertura_dias'] = $consumoMes > 0 ? intdiv(max(0, $saldo) * 30, $consumoMes) : null;
        }
        return array_values(array_filter($rows, static fn (array $r): bool => $r['sugerido'] > 0));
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

    private static function gravarParcelas(int $id, array $parcelas, int $total, string $base): void
    {
        DB::exec('DELETE FROM compras_parcelas WHERE compra_id = ? AND lancamento_id IS NULL', [$id]);
        $linhas = [];
        $soma = 0;
        foreach (array_values($parcelas) as $i => $p) {
            $valor = self::num($p['valor'] ?? null, 2);
            if ($valor <= 0 || empty($p['vencimento'])) {
                continue;
            }
            $linhas[] = [
                'compra_id' => $id, 'numero' => count($linhas) + 1, 'vencimento' => self::data((string) $p['vencimento'], 'parcelas'),
                'valor' => Dec::money($valor), 'forma_pagamento_id' => isset($p['forma_pagamento_id']) && (int) $p['forma_pagamento_id'] > 0 ? (int) $p['forma_pagamento_id'] : null,
            ];
            $soma += $valor;
        }
        if (!$linhas) {
            if ($total <= 0) {
                return;
            }
            $linhas[] = ['compra_id' => $id, 'numero' => 1, 'vencimento' => date('Y-m-d', (int) strtotime($base . ' +30 days')), 'valor' => Dec::money($total), 'forma_pagamento_id' => null];
            $soma = $total;
        }
        if ($soma !== $total) {
            throw ValidationException::one('parcelas', sprintf('A soma das parcelas (R$ %s) difere do total da compra (R$ %s).', Dec::format($soma, 2), Dec::format($total, 2)));
        }
        foreach ($linhas as $l) {
            DB::insert('compras_parcelas', $l);
        }
    }

    private static function num(mixed $v, int $scale): int
    {
        if (is_int($v)) {
            return $v;
        }
        if ($v === null || $v === '') {
            return 0;
        }
        return Dec::parse((string) $v, $scale) ?? 0;
    }

    private static function data(string $v, string $campo): string
    {
        $v = trim($v);
        if (preg_match('#^(\d{2})/(\d{2})/(\d{4})$#', $v, $m)) {
            $v = "$m[3]-$m[2]-$m[1]";
        }
        $v = substr($v, 0, 10);
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $v) || !checkdate((int) substr($v, 5, 2), (int) substr($v, 8, 2), (int) substr($v, 0, 4))) {
            throw ValidationException::one($campo, 'Data inválida.');
        }
        return $v;
    }
}

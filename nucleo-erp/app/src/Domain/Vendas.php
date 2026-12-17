<?php

declare(strict_types=1);

namespace Erp\Domain;

use Erp\Core\DB;
use Erp\Core\HttpException;
use Erp\Core\Settings;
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
 * Ciclo de vendas: orçamento → aprovado → faturado → entregue (ou cancelado/perdido).
 *
 * Faturar uma venda:
 * - baixa o estoque pelo custo médio (CMV);
 * - reconhece a receita (provisões de receita de mercadorias/serviços) e os impostos sobre a venda;
 * - provisiona CMV e comissões;
 * - gera os títulos a receber por parcela (na conta patrimonial "Clientes"), já liquidados
 *   quando a forma de pagamento é à vista (dinheiro, PIX).
 */
final class Vendas
{
    public const STATUS = [
        'ORCAMENTO' => 'Orçamento', 'APROVADO' => 'Aprovado', 'FATURADO' => 'Faturado',
        'ENTREGUE' => 'Entregue', 'CANCELADO' => 'Cancelado', 'PERDIDO' => 'Perdido',
    ];
    public const EDITAVEIS = ['ORCAMENTO', 'APROVADO'];

    /**
     * Calcula itens e totais (sem gravar). Usado pela tela (prévia) e por salvar().
     * @param array<string,mixed> $d
     * @return array<string,mixed>
     */
    public static function calcular(array $d): array
    {
        $tabela = isset($d['tabela_preco_id']) && (int) $d['tabela_preco_id'] > 0 ? (int) $d['tabela_preco_id'] : null;
        $data = (string) ($d['data_emissao'] ?? date('Y-m-d'));
        $itens = [];
        $subtotal = 0;
        $descItens = 0;
        foreach (array_values((array) ($d['itens'] ?? [])) as $i => $it) {
            $pid = (int) ($it['produto_id'] ?? 0);
            if ($pid <= 0) {
                continue;
            }
            $p = DB::one('SELECT * FROM produtos WHERE id = ?', [$pid]);
            if (!$p) {
                throw ValidationException::one('itens', sprintf('Item %d: produto não encontrado.', $i + 1));
            }
            if (!(int) $p['ativo']) {
                throw ValidationException::one('itens', sprintf('Item %d: o produto "%s" está inativo.', $i + 1, $p['nome']));
            }
            $qtd = is_int($it['quantidade'] ?? null) ? (int) $it['quantidade'] : (Dec::parse((string) ($it['quantidade'] ?? ''), 3) ?? 0);
            if ($qtd <= 0) {
                throw ValidationException::one('itens', sprintf('Item %d (%s): informe a quantidade.', $i + 1, $p['nome']));
            }
            $precoIn = $it['preco_unitario'] ?? null;
            $preco = is_int($precoIn) ? $precoIn : (($precoIn !== null && $precoIn !== '') ? Dec::parse((string) $precoIn, 2) : null);
            $preco ??= Precos::preco($p, $tabela, $data);
            if ($preco < 0) {
                throw ValidationException::one('itens', sprintf('Item %d: preço inválido.', $i + 1));
            }
            $bruto = Dec::lineTotal($qtd, $preco);
            $dv = $it['desconto_valor'] ?? null;
            $dp = $it['desconto_percentual'] ?? null;
            $dv = is_int($dv) ? $dv : (($dv !== null && $dv !== '') ? (Dec::parse((string) $dv, 2) ?? 0) : 0);
            $dp = is_int($dp) ? $dp : (($dp !== null && $dp !== '') ? (Dec::parse((string) $dp, 4) ?? 0) : 0);
            if ($dp < 0 || $dp > 1_000_000 || $dv < 0) {
                throw ValidationException::one('itens', sprintf('Item %d: desconto inválido.', $i + 1));
            }
            if ($dv > 0) {
                $desc = min($dv, $bruto);
                $dp = $bruto > 0 ? Dec::mulDiv($desc, 1_000_000, $bruto) : 0;
            } else {
                $desc = Dec::percentOf($bruto, $dp);
            }
            $total = $bruto - $desc;
            $itens[] = [
                'produto_id' => $pid,
                'produto' => $p,
                'descricao' => mb_substr(trim((string) ($it['descricao'] ?? '')) ?: (string) $p['nome'], 0, 160),
                'unidade' => (string) $p['unidade'],
                'quantidade' => $qtd,
                'preco_unitario' => $preco,
                'desconto_percentual' => $dp,
                'desconto_valor' => $desc,
                'bruto' => $bruto,
                'total' => $total,
            ];
            $subtotal += $bruto;
            $descItens += $desc;
        }
        $liquidoItens = $subtotal - $descItens;
        $descIn = $d['desconto'] ?? null;
        $descPctIn = $d['desconto_percentual'] ?? null;
        $desconto = is_int($descIn) ? $descIn : (($descIn !== null && $descIn !== '') ? (Dec::parse((string) $descIn, 2) ?? 0) : 0);
        $descPct = is_int($descPctIn) ? $descPctIn : (($descPctIn !== null && $descPctIn !== '') ? (Dec::parse((string) $descPctIn, 4) ?? 0) : 0);
        if ($desconto <= 0 && $descPct > 0) {
            $desconto = Dec::percentOf($liquidoItens, min($descPct, 1_000_000));
        }
        $desconto = max(0, min($desconto, $liquidoItens));
        $frete = self::cents($d['frete'] ?? 0);
        $outras = self::cents($d['outras_despesas'] ?? 0);
        if ($frete < 0 || $outras < 0) {
            throw ValidationException::one('frete', 'Frete e outras despesas não podem ser negativos.');
        }
        $total = $liquidoItens - $desconto + $frete + $outras;
        $descTotal = $descItens + $desconto;
        return [
            'itens' => $itens,
            'subtotal' => $subtotal,
            'desconto_itens' => $descItens,
            'desconto' => $desconto,
            'frete' => $frete,
            'outras_despesas' => $outras,
            'total' => $total,
            'desconto_total_pct' => $subtotal > 0 ? Dec::mulDiv($descTotal, 1_000_000, $subtotal) : 0,
        ];
    }

    /**
     * Cria ou altera um orçamento/pedido.
     * @param array<string,mixed> $d tipo (ORCAMENTO|PEDIDO), cliente_id, cliente_nome, cliente_documento, vendedor_id,
     *   deposito_id, tabela_preco_id, data_emissao, validade, previsao_entrega, desconto, desconto_percentual, frete,
     *   outras_despesas, condicao_pagamento, observacoes, observacoes_internas, oportunidade_id, itens[], parcelas[]
     */
    public static function salvar(?int $id, array $d, ?int $versao = null): int
    {
        return DB::tx(static function () use ($id, $d, $versao): int {
            $atual = null;
            if ($id !== null) {
                $atual = self::travar($id);
                if ($versao !== null && (int) $atual['versao'] !== $versao) {
                    throw new HttpException(409, 'Esta venda foi alterada por outra pessoa. Recarregue a página e refaça a alteração.');
                }
                if (!in_array($atual['status'], self::EDITAVEIS, true)) {
                    throw ValidationException::one('status', 'Vendas faturadas, canceladas ou perdidas não podem ser alteradas.');
                }
            }
            $empresaId = $atual ? (int) $atual['empresa_id'] : Empresa::id();
            $calc = self::calcular($d);
            if (!$calc['itens']) {
                throw ValidationException::one('itens', 'Adicione ao menos um item.');
            }
            self::checarDesconto($calc);

            $cliente = isset($d['cliente_id']) && (int) $d['cliente_id'] > 0 ? (int) $d['cliente_id'] : null;
            if ($cliente !== null) {
                $c = DB::one('SELECT id, ativo, nome FROM parceiros WHERE id = ?', [$cliente]);
                if (!$c) {
                    throw ValidationException::one('cliente_id', 'Cliente não encontrado.');
                }
                if (!(int) $c['ativo']) {
                    throw ValidationException::one('cliente_id', 'O cliente "' . $c['nome'] . '" está inativo.');
                }
            }
            $tipo = in_array($d['tipo'] ?? null, ['ORCAMENTO', 'PEDIDO', 'PDV'], true) ? (string) $d['tipo'] : 'ORCAMENTO';
            $deposito = isset($d['deposito_id']) && (int) $d['deposito_id'] > 0 ? (int) $d['deposito_id'] : Estoque::depositoPadrao($empresaId);
            if ((int) DB::val('SELECT empresa_id FROM depositos WHERE id = ?', [$deposito]) !== $empresaId) {
                throw ValidationException::one('deposito_id', 'Depósito inválido para esta empresa.');
            }
            $vendedor = isset($d['vendedor_id']) && (int) $d['vendedor_id'] > 0 ? (int) $d['vendedor_id'] : ($atual['vendedor_id'] ?? Auth::id());
            if (!Auth::can('vendas.todas') && !Auth::sistema() && $vendedor !== Auth::id() && ($atual === null || (int) $atual['vendedor_id'] !== $vendedor)) {
                $vendedor = Auth::id();
            }
            $emissao = self::data((string) ($d['data_emissao'] ?? ($atual['data_emissao'] ?? date('Y-m-d'))), 'data_emissao');
            $validade = !empty($d['validade']) ? self::data((string) $d['validade'], 'validade')
                : ($atual['validade'] ?? date('Y-m-d', (int) strtotime($emissao . ' +' . max(1, Settings::int('vendas_validade_orcamento_dias', 15)) . ' days')));
            $cab = [
                'empresa_id' => $empresaId,
                'tipo' => $atual['tipo'] ?? $tipo,
                'cliente_id' => $cliente,
                'cliente_nome' => $cliente === null ? (trim((string) ($d['cliente_nome'] ?? '')) ?: null) : null,
                'cliente_documento' => isset($d['cliente_documento']) && preg_replace('/\D/', '', (string) $d['cliente_documento']) !== '' ? substr((string) preg_replace('/\D/', '', (string) $d['cliente_documento']), 0, 14) : null,
                'vendedor_id' => $vendedor,
                'deposito_id' => $deposito,
                'tabela_preco_id' => isset($d['tabela_preco_id']) && (int) $d['tabela_preco_id'] > 0 ? (int) $d['tabela_preco_id'] : null,
                'oportunidade_id' => isset($d['oportunidade_id']) && (int) $d['oportunidade_id'] > 0 ? (int) $d['oportunidade_id'] : ($atual['oportunidade_id'] ?? null),
                'caixa_id' => isset($d['caixa_id']) && (int) $d['caixa_id'] > 0 ? (int) $d['caixa_id'] : ($atual['caixa_id'] ?? null),
                'data_emissao' => $emissao,
                'validade' => $validade,
                'previsao_entrega' => !empty($d['previsao_entrega']) ? self::data((string) $d['previsao_entrega'], 'previsao_entrega') : null,
                'subtotal' => Dec::money($calc['subtotal']),
                'desconto_itens' => Dec::money($calc['desconto_itens']),
                'desconto' => Dec::money($calc['desconto']),
                'frete' => Dec::money($calc['frete']),
                'outras_despesas' => Dec::money($calc['outras_despesas']),
                'total' => Dec::money($calc['total']),
                'condicao_pagamento' => isset($d['condicao_pagamento']) ? (mb_substr(trim((string) $d['condicao_pagamento']), 0, 120) ?: null) : ($atual['condicao_pagamento'] ?? null),
                'observacoes' => isset($d['observacoes']) ? (trim((string) $d['observacoes']) ?: null) : ($atual['observacoes'] ?? null),
                'observacoes_internas' => isset($d['observacoes_internas']) ? (trim((string) $d['observacoes_internas']) ?: null) : ($atual['observacoes_internas'] ?? null),
                'demo' => (int) (bool) ($d['demo'] ?? ($atual['demo'] ?? 0)),
            ];

            if ($atual === null) {
                $cab['numero'] = Numeracao::proximo('VENDA', $empresaId);
                $cab['status'] = $tipo === 'ORCAMENTO' ? 'ORCAMENTO' : 'APROVADO';
                $cab['token_publico'] = bin2hex(random_bytes(16));
                $cab['criado_por'] = Auth::id();
                $id = DB::insert('vendas', $cab);
                $acao = 'CRIAR';
            } else {
                self::liberarReservas($atual);
                $cab['atualizado_em'] = DB::now();
                $cab['atualizado_por'] = Auth::id();
                $cab['versao'] = (int) $atual['versao'] + 1;
                DB::update('vendas', $cab, 'id = ?', [$id]);
                DB::exec('DELETE FROM vendas_itens WHERE venda_id = ?', [$id]);
                DB::exec('DELETE FROM vendas_parcelas WHERE venda_id = ? AND lancamento_id IS NULL', [$id]);
                $acao = 'EDITAR';
            }
            foreach ($calc['itens'] as $ordem => $it) {
                DB::insert('vendas_itens', [
                    'venda_id' => $id, 'ordem' => $ordem, 'produto_id' => $it['produto_id'], 'descricao' => $it['descricao'],
                    'unidade' => $it['unidade'], 'quantidade' => Dec::qty($it['quantidade']), 'preco_unitario' => Dec::money($it['preco_unitario']),
                    'desconto_percentual' => Dec::fromE4($it['desconto_percentual']), 'desconto_valor' => Dec::money($it['desconto_valor']),
                    'total' => Dec::money($it['total']),
                ]);
            }
            if (!empty($d['parcelas']) && is_array($d['parcelas'])) {
                self::gravarPlano($id, $d['parcelas'], $calc['total']);
            }
            $venda = self::travar($id);
            if ($venda['status'] === 'APROVADO') {
                self::reservar($venda);
            }
            Audit::record('vendas', $id, $acao, $atual ? self::resumoAuditoria($atual) : null, self::resumoAuditoria($venda) + ['itens' => count($calc['itens'])], null, $empresaId);
            return $id;
        });
    }

    public static function aprovar(int $id): void
    {
        DB::tx(static function () use ($id): void {
            $v = self::travar($id);
            if ($v['status'] !== 'ORCAMENTO') {
                throw ValidationException::one('status', 'Somente orçamentos podem ser aprovados.');
            }
            DB::update('vendas', ['status' => 'APROVADO', 'atualizado_em' => DB::now(), 'atualizado_por' => Auth::id(), 'versao' => (int) $v['versao'] + 1], 'id = ?', [$id]);
            self::reservar(self::travar($id));
            Audit::record('vendas', $id, 'APROVAR', ['status' => 'ORCAMENTO'], ['status' => 'APROVADO'], null, (int) $v['empresa_id']);
            self::avancarOportunidade($v, 'GANHA');
        });
    }

    /** Aprovação pelo cliente no link público do orçamento. */
    public static function aprovarPublico(string $token, string $ip, string $nome): array
    {
        if (!preg_match('/^[a-f0-9]{32}$/', $token)) {
            throw new HttpException(404, 'Orçamento não encontrado.');
        }
        $nome = trim($nome);
        if (mb_strlen($nome) < 3) {
            throw ValidationException::one('nome', 'Informe seu nome para registrar a aprovação.');
        }
        return DB::tx(static function () use ($token, $ip, $nome): array {
            $v = DB::one('SELECT * FROM vendas WHERE token_publico = ? FOR UPDATE', [$token]);
            if (!$v) {
                throw new HttpException(404, 'Orçamento não encontrado.');
            }
            if ($v['status'] !== 'ORCAMENTO') {
                throw ValidationException::one('status', 'Este orçamento já foi respondido.');
            }
            if ($v['validade'] !== null && (string) $v['validade'] < date('Y-m-d')) {
                throw ValidationException::one('validade', 'Este orçamento expirou em ' . date('d/m/Y', (int) strtotime((string) $v['validade'])) . '. Peça ao vendedor uma nova proposta.');
            }
            DB::update('vendas', [
                'status' => 'APROVADO', 'aprovado_cliente_em' => DB::now(), 'aprovado_cliente_ip' => mb_substr($ip, 0, 45),
                'versao' => (int) $v['versao'] + 1,
            ], 'id = ?', [(int) $v['id']]);
            self::reservar(DB::one('SELECT * FROM vendas WHERE id = ?', [(int) $v['id']]));
            Audit::record('vendas', (int) $v['id'], 'APROVAR_CLIENTE', ['status' => 'ORCAMENTO'], ['status' => 'APROVADO', 'aprovado_por_nome' => mb_substr($nome, 0, 120)], 'Aprovado pelo cliente no link público', (int) $v['empresa_id']);
            if ($v['vendedor_id']) {
                Notificacoes::enviar(
                    (int) $v['vendedor_id'], 'venda', 'Orçamento #' . $v['numero'] . ' aprovado pelo cliente!',
                    $nome . ' aprovou a proposta de R$ ' . Dec::format(Dec::cents((string) $v['total']), 2) . '. Fature o pedido.',
                    '/vendas/' . $v['id'], 'venda-aprov-' . $v['id'], (int) $v['empresa_id']
                );
            }
            self::avancarOportunidade($v, 'GANHA');
            return $v;
        });
    }

    /**
     * Fatura a venda.
     * @param array<string,mixed> $pag parcelas [{forma_pagamento_id, valor (centavos), vencimento?, parcelas?}], data?, caixa_id?
     * @return array<string,mixed> resumo
     */
    public static function faturar(int $id, array $pag = []): array
    {
        return DB::tx(static function () use ($id, $pag): array {
            $v = self::travar($id);
            if (!in_array($v['status'], ['ORCAMENTO', 'APROVADO'], true)) {
                throw ValidationException::one('status', 'Esta venda não pode ser faturada (situação: ' . self::STATUS[$v['status']] . ').');
            }
            $empresaId = (int) $v['empresa_id'];
            $data = self::data((string) ($pag['data'] ?? date('Y-m-d')), 'data');
            if ($data > date('Y-m-d')) {
                throw ValidationException::one('data', 'A data de faturamento não pode estar no futuro.');
            }
            Periodo::assertAberto($data, $empresaId, 'data', 'Data de faturamento');
            $total = Dec::cents((string) $v['total']);
            if ($total <= 0) {
                throw ValidationException::one('total', 'Venda sem valor não pode ser faturada.');
            }
            $itens = DB::all('SELECT vi.*, p.tipo AS produto_tipo, p.controla_estoque, p.comissao_percentual AS produto_comissao, p.nome AS produto_nome
                              FROM vendas_itens vi JOIN produtos p ON p.id = vi.produto_id WHERE vi.venda_id = ? ORDER BY vi.ordem, vi.id', [$id]);
            if (!$itens) {
                throw ValidationException::one('itens', 'Venda sem itens.');
            }
            $cliente = $v['cliente_id'] ? DB::one('SELECT * FROM parceiros WHERE id = ?', [(int) $v['cliente_id']]) : null;

            // Plano de pagamento
            $parcelas = self::montarParcelas($v, $pag['parcelas'] ?? null, $data);
            // Crédito concedido pela própria loja (boleto, crediário, cheque) exige cliente e respeita o limite.
            // Cartões são recebíveis da credenciadora: não há risco de crédito do cliente.
            $aPrazo = 0;
            foreach ($parcelas as $p) {
                if (!(int) $p['forma']['liquidacao_imediata'] && !in_array($p['forma']['tipo'], ['CARTAO_CREDITO', 'CARTAO_DEBITO'], true)) {
                    $aPrazo += $p['valor'];
                }
            }
            if ($cliente === null && $aPrazo > 0) {
                throw ValidationException::one('cliente_id', 'Venda a prazo (boleto, crediário ou cheque) exige cliente identificado.');
            }
            if ($cliente && $cliente['limite_credito'] !== null && $aPrazo > 0) {
                $limite = Dec::cents((string) $cliente['limite_credito']);
                $emAberto = Dec::cents((string) DB::val(
                    "SELECT COALESCE(SUM(valor_total - valor_liquidado), 0) FROM lancamentos WHERE parceiro_id = ? AND tipo = 'RECEBER'
                     AND status IN ('ABERTO','PARCIAL') AND sinal = 1 AND estornado = 0",
                    [(int) $cliente['id']]
                ));
                if ($emAberto + $aPrazo > $limite && !Auth::can('financeiro.lancar')) {
                    throw ValidationException::one('cliente_id', sprintf(
                        'Limite de crédito do cliente excedido: limite R$ %s, em aberto R$ %s, esta venda a prazo R$ %s. Peça liberação ao financeiro.',
                        Dec::format($limite, 2), Dec::format($emAberto, 2), Dec::format($aPrazo, 2)
                    ));
                }
            }

            self::liberarReservas($v);

            // Estoque e CMV
            $cmv = 0;
            $doc = 'Venda #' . $v['numero'];
            $totalProdutos = 0;
            $totalServicos = 0;
            $comissao = 0;
            $pctVendedor = $v['vendedor_id'] ? DB::val('SELECT comissao_percentual FROM usuarios WHERE id = ?', [(int) $v['vendedor_id']]) : null;
            foreach ($itens as $it) {
                $itTotal = Dec::cents((string) $it['total']);
                if ($it['produto_tipo'] === 'SERVICO') {
                    $totalServicos += $itTotal;
                } else {
                    $totalProdutos += $itTotal;
                }
                $mov = Estoque::movimentar((int) $it['produto_id'], (int) $v['deposito_id'], -Dec::milli((string) $it['quantidade']), 'SAIDA', null, 'VENDA', $id, $doc, null, $data . ' ' . date('H:i:s'));
                if ($mov !== null) {
                    $cmv += $mov['custo_total'];
                    DB::exec('UPDATE vendas_itens SET custo_unitario = ? WHERE id = ?', [Dec::fromE4($mov['custo_unitario']), (int) $it['id']]);
                }
                $pct = $it['produto_comissao'] !== null ? Dec::e4((string) $it['produto_comissao']) : ($pctVendedor !== null ? Dec::e4((string) $pctVendedor) : 0);
                $comissao += Dec::percentOf($itTotal, $pct);
            }
            // Desconto geral, frete e outras despesas proporcionais entre mercadorias e serviços.
            if ($totalProdutos + $totalServicos > 0) {
                [$recProd, $recServ] = array_values(Dec::allocate($total, [$totalProdutos, $totalServicos]));
            } else {
                [$recProd, $recServ] = [$total, 0];
            }
            $impostos = Dec::percentOf($total, Dec::e4(Settings::get('vendas_aliquota_impostos', '0')));

            $cc = self::centroCusto($v);
            $rateio = $cc ? [['centro_custo_id' => $cc, 'percentual' => 1_000_000]] : [];
            $prov = static function (string $papel, string $natureza, int $valor, string $rotulo) use ($empresaId, $v, $id, $data, $rateio, $doc): void {
                if ($valor <= 0) {
                    return;
                }
                Titulos::criar([
                    'empresa_id' => $empresaId, 'tipo' => 'PROVISAO', 'natureza' => $natureza,
                    'descricao' => $rotulo . ' — ' . $doc, 'plano_conta_id' => PlanoContas::papel($papel, $empresaId),
                    'valor_total' => $valor, 'data_competencia' => $data, 'parceiro_id' => $v['cliente_id'],
                    'documento' => 'V' . $v['numero'], 'origem' => 'VENDA', 'origem_id' => $id, 'rateio' => $rateio, 'demo' => (int) $v['demo'],
                ], false);
            };
            $prov('receita_vendas', 'C', $recProd, 'Receita de mercadorias');
            $prov('receita_servicos', 'C', $recServ, 'Receita de serviços');
            $prov('impostos_vendas', 'D', $impostos, 'Impostos sobre a venda');
            $prov('cmv', 'D', $cmv, 'CMV');
            $prov('comissoes', 'D', $comissao, 'Comissão');

            // Títulos a receber
            DB::exec('DELETE FROM vendas_parcelas WHERE venda_id = ? AND lancamento_id IS NULL', [$id]);
            $contaClientes = PlanoContas::papel('clientes', $empresaId);
            $caixaConta = $v['caixa_id'] ? (int) DB::val('SELECT conta_financeira_id FROM caixas WHERE id = ?', [(int) $v['caixa_id']]) : null;
            $titulos = [];
            $n = count($parcelas);
            $nomeCliente = $cliente['nome'] ?? ($v['cliente_nome'] ?: 'Consumidor final');
            foreach ($parcelas as $i => $p) {
                $f = $p['forma'];
                $imediata = (int) $f['liquidacao_imediata'] === 1;
                $conta = ($f['tipo'] === 'DINHEIRO' && $caixaConta) ? $caixaConta : ($f['conta_financeira_id'] !== null ? (int) $f['conta_financeira_id'] : $caixaConta);
                $liquidar = null;
                if ($imediata) {
                    if (!$conta) {
                        throw ValidationException::one('parcelas', 'Defina a conta financeira da forma de pagamento "' . $f['nome'] . '" (Cadastros › Formas de pagamento).');
                    }
                    $liquidar = [
                        'data_pagamento' => $data, 'conta_financeira_id' => $conta, 'forma_pagamento_id' => (int) $f['id'],
                        'taxa' => Titulos::taxaSugerida((int) $f['id'], $p['valor']), 'observacao' => 'Recebido no ato da venda',
                    ];
                }
                $tid = Titulos::criar([
                    'empresa_id' => $empresaId, 'tipo' => 'RECEBER',
                    'descricao' => sprintf('%s — %s%s', $doc, $nomeCliente, $n > 1 ? sprintf(' (%d/%d)', $i + 1, $n) : ''),
                    'plano_conta_id' => $contaClientes, 'valor_total' => $p['valor'], 'data_competencia' => $data, 'data_emissao' => $data,
                    'data_vencimento' => $imediata ? $data : $p['vencimento'], 'parceiro_id' => $v['cliente_id'],
                    'conta_financeira_id' => $conta, 'forma_pagamento_id' => (int) $f['id'], 'documento' => 'V' . $v['numero'],
                    'parcela' => $i + 1, 'parcelas' => $n, 'origem' => 'VENDA', 'origem_id' => $id, 'rateio' => $rateio,
                    'liquidar' => $liquidar, 'demo' => (int) $v['demo'],
                ], false);
                DB::insert('vendas_parcelas', [
                    'venda_id' => $id, 'numero' => $i + 1, 'forma_pagamento_id' => (int) $f['id'],
                    'vencimento' => $imediata ? $data : $p['vencimento'], 'valor' => Dec::money($p['valor']), 'lancamento_id' => $tid,
                ]);
                $titulos[] = $tid;
            }

            DB::update('vendas', [
                'status' => 'FATURADO', 'data_faturamento' => $data . ' ' . date('H:i:s'), 'custo_total' => Dec::money($cmv),
                'impostos' => Dec::money($impostos), 'comissao_valor' => Dec::money($comissao),
                'troco' => Dec::money(max(0, (int) ($pag['troco'] ?? 0))),
                'atualizado_em' => DB::now(), 'atualizado_por' => Auth::id(), 'versao' => (int) $v['versao'] + 1,
            ], 'id = ?', [$id]);
            Audit::record('vendas', $id, 'FATURAR', ['status' => $v['status']], [
                'status' => 'FATURADO', 'total' => $v['total'], 'cmv' => Dec::money($cmv), 'impostos' => Dec::money($impostos),
                'comissao' => Dec::money($comissao), 'titulos' => $titulos,
            ], null, $empresaId);
            self::avancarOportunidade($v, 'GANHA');
            return ['venda_id' => $id, 'titulos' => $titulos, 'cmv' => $cmv, 'impostos' => $impostos, 'comissao' => $comissao, 'total' => $total,
                'lucro_bruto' => $total - $impostos - $cmv - $comissao];
        });
    }

    public static function entregar(int $id): void
    {
        DB::tx(static function () use ($id): void {
            $v = self::travar($id);
            if ($v['status'] !== 'FATURADO') {
                throw ValidationException::one('status', 'Somente vendas faturadas podem ser marcadas como entregues.');
            }
            DB::update('vendas', ['status' => 'ENTREGUE', 'entregue_em' => DB::now(), 'atualizado_em' => DB::now(), 'atualizado_por' => Auth::id(), 'versao' => (int) $v['versao'] + 1], 'id = ?', [$id]);
            Audit::record('vendas', $id, 'ENTREGAR', ['status' => 'FATURADO'], ['status' => 'ENTREGUE'], null, (int) $v['empresa_id']);
        });
    }

    /** Orçamento não convertido (registra o motivo para análise de perdas). */
    public static function perder(int $id, string $motivo): void
    {
        $motivo = trim($motivo);
        if (mb_strlen($motivo) < 3) {
            throw ValidationException::one('motivo', 'Informe o motivo da perda (ex.: preço, prazo, concorrente).');
        }
        DB::tx(static function () use ($id, $motivo): void {
            $v = self::travar($id);
            if (!in_array($v['status'], ['ORCAMENTO', 'APROVADO'], true)) {
                throw ValidationException::one('status', 'Somente orçamentos e pedidos não faturados podem ser marcados como perdidos.');
            }
            self::liberarReservas($v);
            DB::update('vendas', ['status' => 'PERDIDO', 'motivo_perda' => mb_substr($motivo, 0, 255), 'atualizado_em' => DB::now(), 'atualizado_por' => Auth::id(), 'versao' => (int) $v['versao'] + 1], 'id = ?', [$id]);
            Audit::record('vendas', $id, 'PERDER', ['status' => $v['status']], ['status' => 'PERDIDO'], $motivo, (int) $v['empresa_id']);
            self::avancarOportunidade($v, 'PERDIDA', $motivo);
        });
    }

    /**
     * Cancela a venda. Faturada: devolve o estoque, estorna receitas/CMV/impostos/comissões e
     * os recebimentos (o dinheiro sai da conta), desde que não haja NF-e autorizada.
     */
    public static function cancelar(int $id, string $motivo): void
    {
        $motivo = Repo::motivo($motivo);
        DB::tx(static function () use ($id, $motivo): void {
            $v = self::travar($id);
            if (in_array($v['status'], ['CANCELADO', 'PERDIDO'], true)) {
                throw ValidationException::one('status', 'Esta venda já está encerrada.');
            }
            $empresaId = (int) $v['empresa_id'];
            if (in_array($v['status'], ['FATURADO', 'ENTREGUE'], true)) {
                $nfe = DB::val("SELECT numero FROM nfes WHERE venda_id = ? AND status = 'AUTORIZADA' LIMIT 1", [$id]);
                if ($nfe) {
                    throw ValidationException::one('status', 'A NF-e nº ' . $nfe . ' desta venda está autorizada. Cancele a nota (ou emita a nota de devolução) antes de cancelar a venda.');
                }
                $data = Periodo::dataEstorno($empresaId);
                // Recebimentos e títulos
                foreach (DB::all("SELECT id FROM lancamentos WHERE origem = 'VENDA' AND origem_id = ? AND tipo = 'RECEBER' AND sinal = 1", [$id]) as $t) {
                    foreach (DB::col('SELECT id FROM lancamentos_liquidacoes WHERE lancamento_id = ? AND sinal = 1 AND estornada = 0', [(int) $t['id']]) as $liq) {
                        Titulos::estornarBaixa((int) $liq, 'Cancelamento da venda: ' . $motivo);
                    }
                }
                foreach (DB::all("SELECT id, data_competencia FROM lancamentos WHERE origem = 'VENDA' AND origem_id = ? AND sinal = 1 AND estornado = 0 AND status <> 'CANCELADO'", [$id]) as $t) {
                    if (Periodo::aberto((string) $t['data_competencia'], $empresaId)) {
                        Titulos::cancelar((int) $t['id'], 'Cancelamento da venda: ' . $motivo, true);
                    } else {
                        Titulos::estornar((int) $t['id'], 'Cancelamento da venda: ' . $motivo, $data, true);
                    }
                }
                // Estoque
                foreach (DB::col("SELECT id FROM estoque_movimentos WHERE origem = 'VENDA' AND origem_id = ? AND tipo = 'SAIDA' AND estorno_de_id IS NULL", [$id]) as $mov) {
                    if (!DB::val('SELECT 1 FROM estoque_movimentos WHERE estorno_de_id = ?', [$mov])) {
                        Estoque::estornar((int) $mov, 'Cancelamento da venda #' . $v['numero'] . ': ' . $motivo);
                    }
                }
            } else {
                self::liberarReservas($v);
            }
            DB::update('vendas', [
                'status' => 'CANCELADO', 'motivo_cancelamento' => $motivo, 'cancelado_em' => DB::now(), 'cancelado_por' => Auth::id(),
                'atualizado_em' => DB::now(), 'atualizado_por' => Auth::id(), 'versao' => (int) $v['versao'] + 1,
            ], 'id = ?', [$id]);
            Audit::record('vendas', $id, 'CANCELAR', ['status' => $v['status']], ['status' => 'CANCELADO'], $motivo, $empresaId);
        });
    }

    /** Copia a venda como novo orçamento, com preços atuais. */
    public static function duplicar(int $id): int
    {
        $v = DB::one('SELECT * FROM vendas WHERE id = ?', [$id]);
        if (!$v) {
            throw new HttpException(404, 'Venda não encontrada.');
        }
        $itens = DB::all('SELECT produto_id, descricao, quantidade, desconto_percentual FROM vendas_itens WHERE venda_id = ? ORDER BY ordem, id', [$id]);
        return self::salvar(null, [
            'tipo' => 'ORCAMENTO', 'cliente_id' => $v['cliente_id'], 'cliente_nome' => $v['cliente_nome'], 'tabela_preco_id' => $v['tabela_preco_id'],
            'deposito_id' => $v['deposito_id'], 'condicao_pagamento' => $v['condicao_pagamento'], 'observacoes' => $v['observacoes'],
            'itens' => array_map(static fn (array $i): array => [
                'produto_id' => (int) $i['produto_id'], 'descricao' => $i['descricao'],
                'quantidade' => Dec::milli((string) $i['quantidade']), 'desconto_percentual' => Dec::e4((string) $i['desconto_percentual']),
            ], $itens),
        ]);
    }

    /** @return array<string,mixed> */
    public static function travar(int $id): array
    {
        $v = DB::one('SELECT * FROM vendas WHERE id = ? FOR UPDATE', [$id]);
        if (!$v) {
            throw new HttpException(404, 'Venda não encontrada.');
        }
        if (!Auth::sistema() && !Auth::isAdmin()) {
            $ok = false;
            foreach (Empresa::acessiveis() as $e) {
                if ((int) $e['id'] === (int) $v['empresa_id']) {
                    $ok = true;
                }
            }
            if (!$ok || (!Auth::can('vendas.todas') && Auth::check() && (int) $v['vendedor_id'] !== Auth::id() && !Auth::can('pdv.gerenciar'))) {
                throw new HttpException(403, 'Você não tem acesso a esta venda.');
            }
        }
        return $v;
    }

    /**
     * Valida o plano de pagamento informado (ou o gravado) e completa vencimentos.
     * @return list<array{forma:array<string,mixed>,valor:int,vencimento:string}>
     */
    private static function montarParcelas(array $v, ?array $entrada, string $data): array
    {
        $total = Dec::cents((string) $v['total']);
        if ($entrada === null || !$entrada) {
            $entrada = array_map(static fn (array $p): array => [
                'forma_pagamento_id' => (int) $p['forma_pagamento_id'], 'valor' => Dec::cents((string) $p['valor']), 'vencimento' => (string) $p['vencimento'],
            ], DB::all('SELECT * FROM vendas_parcelas WHERE venda_id = ? ORDER BY numero', [(int) $v['id']]));
        }
        if (!$entrada) {
            throw ValidationException::one('parcelas', 'Informe a forma de pagamento.');
        }
        $out = [];
        foreach ($entrada as $i => $p) {
            $f = DB::one('SELECT * FROM formas_pagamento WHERE id = ? AND ativo = 1', [(int) ($p['forma_pagamento_id'] ?? 0)]);
            if (!$f) {
                throw ValidationException::one('parcelas', sprintf('Pagamento %d: escolha a forma de pagamento.', $i + 1));
            }
            $valor = is_int($p['valor'] ?? null) ? (int) $p['valor'] : (Dec::parse((string) ($p['valor'] ?? ''), 2) ?? 0);
            if ($valor <= 0) {
                throw ValidationException::one('parcelas', sprintf('Pagamento %d: informe o valor.', $i + 1));
            }
            $qtd = max(1, min((int) $f['parcelas_max'], (int) ($p['parcelas'] ?? 1)));
            if ($qtd > 1 && empty($p['vencimento'])) {
                // Divide em parcelas mensais (cartão parcelado, crediário).
                $partes = Dec::allocate($valor, array_fill(0, $qtd, 1));
                foreach ($partes as $k => $parte) {
                    $dias = (int) $f['prazo_recebimento_dias'] + $k * max(1, (int) $f['intervalo_dias']);
                    if ((int) $f['prazo_recebimento_dias'] === 0 && !(int) $f['liquidacao_imediata']) {
                        $dias = ($k + 1) * max(1, (int) $f['intervalo_dias']);
                    }
                    $out[] = ['forma' => $f, 'valor' => $parte, 'vencimento' => date('Y-m-d', (int) strtotime("$data +$dias days"))];
                }
                continue;
            }
            $venc = !empty($p['vencimento']) ? self::data((string) $p['vencimento'], 'parcelas') : date('Y-m-d', (int) strtotime($data . ' +' . (int) $f['prazo_recebimento_dias'] . ' days'));
            if (!(int) $f['liquidacao_imediata'] && $venc < $data) {
                throw ValidationException::one('parcelas', sprintf('Pagamento %d: vencimento anterior à venda.', $i + 1));
            }
            $out[] = ['forma' => $f, 'valor' => $valor, 'vencimento' => $venc];
        }
        $soma = array_sum(array_map(static fn (array $p): int => $p['valor'], $out));
        if ($soma !== $total) {
            throw ValidationException::one('parcelas', sprintf('A soma dos pagamentos (R$ %s) difere do total da venda (R$ %s).', Dec::format($soma, 2), Dec::format($total, 2)));
        }
        return $out;
    }

    /** @param list<array<string,mixed>> $parcelas */
    private static function gravarPlano(int $id, array $parcelas, int $total): void
    {
        $soma = 0;
        $linhas = [];
        foreach (array_values($parcelas) as $i => $p) {
            $forma = (int) ($p['forma_pagamento_id'] ?? 0);
            $valor = is_int($p['valor'] ?? null) ? (int) $p['valor'] : (Dec::parse((string) ($p['valor'] ?? ''), 2) ?? 0);
            if ($forma <= 0 || $valor <= 0) {
                continue;
            }
            $venc = !empty($p['vencimento']) ? self::data((string) $p['vencimento'], 'parcelas') : date('Y-m-d');
            $linhas[] = ['venda_id' => $id, 'numero' => $i + 1, 'forma_pagamento_id' => $forma, 'vencimento' => $venc, 'valor' => Dec::money($valor)];
            $soma += $valor;
        }
        if ($linhas && $soma !== $total) {
            throw ValidationException::one('parcelas', sprintf('A soma das parcelas (R$ %s) difere do total (R$ %s).', Dec::format($soma, 2), Dec::format($total, 2)));
        }
        foreach ($linhas as $l) {
            DB::insert('vendas_parcelas', $l);
        }
    }

    private static function checarDesconto(array $calc): void
    {
        $max = Auth::descontoMaximoE4();
        if ($max === null || Auth::sistema()) {
            return;
        }
        if ($calc['desconto_total_pct'] > $max) {
            throw ValidationException::one('desconto', sprintf(
                'Desconto de %s%% acima do seu limite (%s%%). Peça a um gerente para aplicar.',
                Dec::format($calc['desconto_total_pct'], 4, 0, 2), Dec::format($max, 4, 0, 2)
            ));
        }
    }

    private static function reservar(array $v): void
    {
        if (!Settings::bool('vendas_reserva_estoque')) {
            return;
        }
        foreach (DB::all('SELECT produto_id, SUM(quantidade) q FROM vendas_itens WHERE venda_id = ? GROUP BY produto_id', [(int) $v['id']]) as $it) {
            Estoque::reservar((int) $it['produto_id'], (int) $v['deposito_id'], Dec::milli((string) $it['q']));
        }
    }

    private static function liberarReservas(array $v): void
    {
        if ($v['status'] !== 'APROVADO' || !Settings::bool('vendas_reserva_estoque')) {
            return;
        }
        foreach (DB::all('SELECT produto_id, SUM(quantidade) q FROM vendas_itens WHERE venda_id = ? GROUP BY produto_id', [(int) $v['id']]) as $it) {
            Estoque::reservar((int) $it['produto_id'], (int) $v['deposito_id'], -Dec::milli((string) $it['q']));
        }
    }

    private static function centroCusto(array $v): ?int
    {
        if ($v['vendedor_id']) {
            $cc = DB::val('SELECT centro_custo_id FROM usuarios WHERE id = ?', [(int) $v['vendedor_id']]);
            if ($cc) {
                return (int) $cc;
            }
        }
        $cc = DB::val('SELECT centro_custo_padrao_id FROM empresas_unidades WHERE id = ?', [(int) $v['empresa_id']]);
        if ($cc) {
            return (int) $cc;
        }
        return CentrosCusto::padrao((int) $v['empresa_id']);
    }

    private static function avancarOportunidade(array $v, string $status, ?string $motivo = null): void
    {
        if (!$v['oportunidade_id']) {
            return;
        }
        $o = DB::one('SELECT id, status FROM oportunidades WHERE id = ?', [(int) $v['oportunidade_id']]);
        if (!$o || $o['status'] !== 'ABERTA') {
            return;
        }
        DB::update('oportunidades', [
            'status' => $status, 'venda_id' => (int) $v['id'], 'fechada_em' => DB::now(),
            'motivo_perda' => $status === 'PERDIDA' ? mb_substr((string) $motivo, 0, 255) : null,
        ], 'id = ?', [(int) $o['id']]);
        Audit::record('oportunidades', (int) $o['id'], $status === 'GANHA' ? 'GANHAR' : 'PERDER', ['status' => 'ABERTA'], ['status' => $status, 'venda_id' => (int) $v['id']], $motivo, (int) $v['empresa_id']);
    }

    private static function resumoAuditoria(array $v): array
    {
        return array_intersect_key($v, array_flip(['numero', 'status', 'cliente_id', 'vendedor_id', 'subtotal', 'desconto_itens', 'desconto', 'frete', 'total', 'validade']));
    }

    private static function cents(mixed $v): int
    {
        if (is_int($v)) {
            return $v;
        }
        return ($v === null || $v === '') ? 0 : (Dec::parse((string) $v, 2) ?? 0);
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

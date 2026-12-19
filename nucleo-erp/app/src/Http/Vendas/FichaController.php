<?php

declare(strict_types=1);

namespace Erp\Http\Vendas;

use Erp\Core\Controller;
use Erp\Core\DB;
use Erp\Core\HttpException;
use Erp\Core\Request;
use Erp\Core\Response;
use Erp\Core\ValidationException;
use Erp\Domain\Vendas;
use Erp\Platform\Auth;
use Erp\Platform\Empresa;
use Erp\Platform\Historico;
use Erp\Support\Dec;

/** Ficha da venda (proposta técnica, pedido, faturada): ações por estado e permissão, impressão e faturamento. */
final class FichaController extends Controller
{
    public const ROTULOS = [
        'status' => 'Situação', 'total' => 'Total', 'previsao_entrega' => 'Previsão de entrega', 'prazo_dias_uteis' => 'Prazo (dias úteis)',
        'referencia_cliente' => 'Referência do cliente', 'condicao_pagamento' => 'Condição de pagamento', 'tabela_preco_id' => 'Tabela de preço',
        'validade' => 'Validade', 'cliente_id' => 'Cliente', 'vendedor_id' => 'Vendedor', 'desconto' => 'Desconto', 'frete' => 'Frete',
        'itens' => 'Itens', 'cmv' => 'CMV', 'impostos' => 'Impostos', 'comissao' => 'Comissão', 'titulos' => 'Títulos',
    ];

    public function ver(Request $req): Response
    {
        $v = $this->venda((int) $req->param('id'));
        $id = (int) $v['id'];
        $itens = $this->itens($id);
        $cliente = $v['cliente_id'] ? DB::one('SELECT id, nome, fantasia, documento, telefone, celular, email, cidade, uf FROM parceiros WHERE id = ?', [(int) $v['cliente_id']]) : null;
        $titulos = DB::all(
            "SELECT l.id, l.descricao, l.parcela, l.parcelas, l.valor_total, l.valor_liquidado, l.data_vencimento, l.status, l.estornado, fp.nome AS forma
             FROM lancamentos l LEFT JOIN formas_pagamento fp ON fp.id = l.forma_pagamento_id
             WHERE l.origem = 'VENDA' AND l.origem_id = ? AND l.tipo = 'RECEBER' ORDER BY l.parcela, l.id",
            [$id]
        );
        $marcos = DB::all('SELECT vp.*, fp.nome AS forma FROM vendas_parcelas vp LEFT JOIN formas_pagamento fp ON fp.id = vp.forma_pagamento_id
                           WHERE vp.venda_id = ? AND vp.lancamento_id IS NULL ORDER BY vp.numero', [$id]);
        $nfes = DB::all('SELECT id, numero, serie, status FROM nfes WHERE venda_id = ? ORDER BY id DESC', [$id]);
        $faturada = in_array($v['status'], ['FATURADO', 'ENTREGUE'], true);
        return $this->view('vendas/show', [
            'title' => ($v['tipo'] === 'ORCAMENTO' && $v['status'] === 'ORCAMENTO' ? 'Proposta nº ' : 'Pedido nº ') . $v['numero'],
            'v' => $v, 'itens' => $itens, 'cliente' => $cliente, 'titulos' => $titulos, 'marcos' => $marcos, 'nfes' => $nfes, 'faturada' => $faturada,
            'vendedor' => $v['vendedor_id'] ? DB::val('SELECT nome FROM usuarios WHERE id = ?', [(int) $v['vendedor_id']]) : null,
            'tabela' => $v['tabela_preco_id'] ? DB::val('SELECT nome FROM tabelas_preco WHERE id = ?', [(int) $v['tabela_preco_id']]) : null,
            'resultado' => Auth::can('produtos.ver_custos') ? Vendas::resultado($v, $itens) : null,
            'ops' => Vendas::ordensDosItens(array_map(static fn (array $i): int => (int) $i['id'], $itens)),
            'historico' => Historico::de('vendas', $id),
            'formas' => DB::all('SELECT id, nome, tipo, parcelas_max, liquidacao_imediata, prazo_recebimento_dias FROM formas_pagamento WHERE ativo = 1 ORDER BY ordem, nome'),
            'planoFaturar' => $this->planoFaturar($v, $marcos),
            'publico' => $v['token_publico'] ? url('/orcamento/' . $v['token_publico']) : null,
        ]);
    }

    public function imprimir(Request $req): Response
    {
        $v = $this->venda((int) $req->param('id'));
        $id = (int) $v['id'];
        return $this->view('vendas/imprimir', [
            'title' => ($v['status'] === 'ORCAMENTO' ? 'Proposta técnica nº ' : 'Pedido nº ') . $v['numero'],
            'v' => $v, 'itens' => $this->itens($id),
            'cliente' => $v['cliente_id'] ? DB::one('SELECT * FROM parceiros WHERE id = ?', [(int) $v['cliente_id']]) : null,
            'empresa' => DB::one('SELECT * FROM empresas_unidades WHERE id = ?', [(int) $v['empresa_id']]),
            'marcos' => DB::all('SELECT vp.*, fp.nome AS forma FROM vendas_parcelas vp LEFT JOIN formas_pagamento fp ON fp.id = vp.forma_pagamento_id WHERE vp.venda_id = ? ORDER BY vp.numero', [$id]),
            'vendedor' => $v['vendedor_id'] ? DB::one('SELECT nome, email FROM usuarios WHERE id = ?', [(int) $v['vendedor_id']]) : null,
        ]);
    }

    public function aprovar(Request $req): Response
    {
        $v = $this->venda((int) $req->param('id'));
        Vendas::aprovar((int) $v['id']);
        $this->flash('success', 'Proposta nº ' . $v['numero'] . ' aprovada: agora é pedido. A previsão de entrega passa a contar da aprovação.');
        return $this->redirect('/vendas/' . (int) $v['id']);
    }

    public function entregar(Request $req): Response
    {
        $v = $this->venda((int) $req->param('id'));
        Vendas::entregar((int) $v['id']);
        $this->flash('success', 'Entrega do pedido nº ' . $v['numero'] . ' registrada.');
        return $this->redirect('/vendas/' . (int) $v['id']);
    }

    public function duplicar(Request $req): Response
    {
        $v = $this->venda((int) $req->param('id'));
        $novo = Vendas::duplicar((int) $v['id']);
        $this->flash('success', 'Cópia criada a partir do nº ' . $v['numero'] . '. Revise preços, prazos e validade antes de enviar.');
        return $this->redirect('/vendas/' . $novo . '/editar');
    }

    public function perder(Request $req): Response
    {
        $v = $this->venda((int) $req->param('id'));
        Vendas::perder((int) $v['id'], (string) $req->input('motivo', ''));
        $this->flash('success', 'Proposta nº ' . $v['numero'] . ' marcada como perdida. O motivo fica no histórico.');
        return $this->redirect('/vendas/' . (int) $v['id']);
    }

    public function cancelar(Request $req): Response
    {
        $v = $this->venda((int) $req->param('id'));
        if (in_array($v['status'], ['FATURADO', 'ENTREGUE'], true) && !Auth::can('vendas.cancelar')) {
            throw new HttpException(403, 'Cancelar venda faturada exige a permissão "Cancelar vendas faturadas".');
        }
        Vendas::cancelar((int) $v['id'], (string) $req->input('motivo', ''));
        $this->flash('success', in_array($v['status'], ['FATURADO', 'ENTREGUE'], true)
            ? 'Venda nº ' . $v['numero'] . ' cancelada: estoque devolvido e títulos e receitas estornados.'
            : 'Venda nº ' . $v['numero'] . ' cancelada.');
        return $this->redirect('/vendas/' . (int) $v['id']);
    }

    /** POST /vendas/{id}/faturar — pagamentos [{forma_pagamento_id, valor, parcelas, vencimento}], troco, data. */
    public function faturar(Request $req): Response
    {
        $v = $this->venda((int) $req->param('id'));
        $pagamentos = [];
        $erros = [];
        foreach (array_values(is_array($req->post['pagamentos'] ?? null) ? $req->post['pagamentos'] : []) as $i => $p) {
            if (!is_array($p) || (string) ($p['forma_pagamento_id'] ?? '') === '' && trim((string) ($p['valor'] ?? '')) === '') {
                continue;
            }
            $valor = Dec::parse((string) ($p['valor'] ?? ''), 2);
            if ($valor === null || $valor <= 0) {
                $erros["pagamentos.$i.valor"] = sprintf('Pagamento %d: informe o valor.', $i + 1);
                continue;
            }
            $pagamentos[] = ['forma_pagamento_id' => (int) ($p['forma_pagamento_id'] ?? 0), 'valor' => $valor,
                'parcelas' => max(1, (int) ($p['parcelas'] ?? 1)), 'vencimento' => trim((string) ($p['vencimento'] ?? '')) ?: null];
        }
        if (!$pagamentos && !$erros) {
            $erros['pagamentos'] = 'Informe ao menos uma forma de pagamento.';
        }
        if ($erros) {
            throw new ValidationException($erros);
        }
        $troco = Dec::parse((string) $req->input('troco', ''), 2) ?? 0;
        $r = Vendas::faturar((int) $v['id'], ['parcelas' => $pagamentos, 'troco' => max(0, $troco), 'data' => (string) ($req->input('data') ?: date('Y-m-d'))]);
        $this->flash('success', sprintf('Venda nº %s faturada: %s gerado(s) no contas a receber.%s', $v['numero'], count($r['titulos']) . ' título' . (count($r['titulos']) === 1 ? '' : 's'),
            Auth::can('fiscal.emitir') ? ' Emita a NF-e pelo botão no topo.' : ''));
        return $req->wantsJson() ? $this->json(['ok' => true, 'redirect' => url('/vendas/' . (int) $v['id'])]) : $this->redirect('/vendas/' . (int) $v['id']);
    }

    /**
     * Sugestão de pagamentos do diálogo de faturamento: os marcos do cronograma (vencimento nunca antes de hoje)
     * ou, sem cronograma, a forma habitual do cliente pelo total.
     * @param array<string,mixed> $v
     * @param list<array<string,mixed>> $marcos
     * @return list<array<string,mixed>>
     */
    private function planoFaturar(array $v, array $marcos): array
    {
        $hoje = date('Y-m-d');
        if ($marcos) {
            return array_map(static fn (array $m): array => [
                'forma_pagamento_id' => (int) $m['forma_pagamento_id'], 'valor' => money_input((string) $m['valor']),
                'vencimento' => max($hoje, (string) $m['vencimento']), 'parcelas' => 1, 'descricao' => (string) ($m['descricao'] ?? ''),
            ], $marcos);
        }
        $forma = $v['cliente_id'] ? DB::val('SELECT forma_pagamento_id FROM parceiros WHERE id = ?', [(int) $v['cliente_id']]) : null;
        return [['forma_pagamento_id' => $forma !== null ? (int) $forma : null, 'valor' => money_input((string) $v['total']), 'vencimento' => '', 'parcelas' => 1, 'descricao' => '']];
    }

    /** @return list<array<string,mixed>> */
    private function itens(int $id): array
    {
        return DB::all('SELECT vi.*, p.codigo, p.tipo AS produto_tipo, p.controla_estoque, p.comissao_percentual AS produto_comissao
                        FROM vendas_itens vi JOIN produtos p ON p.id = vi.produto_id WHERE vi.venda_id = ? ORDER BY vi.ordem, vi.id', [$id]);
    }

    /** @return array<string,mixed> */
    private function venda(int $id): array
    {
        $v = Vendas::buscar($id);
        if ((int) $v['empresa_id'] !== Empresa::id()) {
            throw new HttpException(409, 'Esta venda é de outra empresa do grupo. Troque a empresa ativa no topo da tela para abri-la.');
        }
        return $v;
    }
}

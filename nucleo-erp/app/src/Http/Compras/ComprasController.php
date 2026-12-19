<?php

declare(strict_types=1);

namespace Erp\Http\Compras;

use Erp\Core\Controller;
use Erp\Core\Csv;
use Erp\Core\DB;
use Erp\Core\HttpException;
use Erp\Core\Request;
use Erp\Core\Response;
use Erp\Domain\Compras;
use Erp\Domain\Estoque;
use Erp\Http\Lista;
use Erp\Platform\Auth;
use Erp\Platform\Empresa;
use Erp\Platform\Historico;
use Erp\Platform\Repo;

/** Pedidos de compra: lista, exportação, pedido (novo/edição), ficha e ações do ciclo. */
final class ComprasController extends Controller
{
    public function index(Request $req): Response
    {
        [$where, $params, $f] = $this->filtros($req);
        $from = 'FROM compras c JOIN parceiros fo ON fo.id = c.fornecedor_id LEFT JOIN usuarios u ON u.id = c.comprador_id WHERE ' . $where;
        $lista = Lista::paginar($req, $from, $params,
            'c.id, c.numero, c.status, c.data_emissao, c.previsao_entrega, c.recebido_em, c.total, c.nfe_numero, c.demo, c.plano_conta_id,
             fo.nome AS fornecedor_nome, fo.documento AS fornecedor_doc, u.nome AS comprador_nome,
             (SELECT COUNT(*) FROM compras_itens i WHERE i.compra_id = c.id) AS itens_qtd', [
                'numero' => 'c.numero', 'emissao' => 'c.data_emissao', 'fornecedor' => 'fo.nome',
                'entrega' => 'COALESCE(c.recebido_em, c.previsao_entrega)', 'total' => 'c.total', 'status' => 'c.status',
            ], '-numero');

        // Contagem por situação com os demais filtros aplicados (abas).
        [$whereSemStatus, $paramsSemStatus] = $this->filtros($req, false);
        $porStatus = [];
        foreach (DB::all('SELECT c.status, COUNT(*) AS n FROM compras c JOIN parceiros fo ON fo.id = c.fornecedor_id WHERE ' . $whereSemStatus . ' GROUP BY c.status', $paramsSemStatus) as $s) {
            $porStatus[(string) $s['status']] = (int) $s['n'];
        }
        $verCustos = Auth::can('produtos.ver_custos');
        $kpi = DB::one(
            "SELECT SUM(status = 'AGUARDANDO_APROVACAO') AS aguardando_qtd, COALESCE(SUM(CASE WHEN status = 'AGUARDANDO_APROVACAO' THEN total END), 0) AS aguardando_valor,
                    SUM(status = 'APROVADO') AS receber_qtd, COALESCE(SUM(CASE WHEN status = 'APROVADO' THEN total END), 0) AS receber_valor,
                    SUM(status = 'APROVADO' AND previsao_entrega < CURDATE()) AS atrasados,
                    SUM(status = 'RECEBIDO' AND recebido_em >= ?) AS mes_qtd, COALESCE(SUM(CASE WHEN status = 'RECEBIDO' AND recebido_em >= ? THEN total END), 0) AS mes_valor
             FROM compras WHERE empresa_id = ?",
            [date('Y-m-01'), date('Y-m-01'), Empresa::id()]
        ) ?? [];
        return $this->view('compras/index', [
            'title' => 'Compras', 'lista' => $lista, 'f' => $f, 'porStatus' => $porStatus, 'kpi' => $kpi, 'verCustos' => $verCustos,
            'totalFiltrado' => $verCustos ? (string) DB::val('SELECT COALESCE(SUM(c.total), 0) ' . $from, $params) : '0',
            'fornecedorNome' => $f['fornecedor_id'] > 0 ? (string) DB::val('SELECT nome FROM parceiros WHERE id = ?', [$f['fornecedor_id']]) : '',
            'podeCriar' => Auth::can('compras.criar'),
        ]);
    }

    public function exportar(Request $req): Response
    {
        [$where, $params] = $this->filtros($req);
        $rows = DB::all(
            'SELECT c.*, fo.nome AS fornecedor_nome, fo.documento AS fornecedor_doc, u.nome AS comprador_nome
             FROM compras c JOIN parceiros fo ON fo.id = c.fornecedor_id LEFT JOIN usuarios u ON u.id = c.comprador_id
             WHERE ' . $where . ' ORDER BY c.numero DESC LIMIT 20000',
            $params
        );
        $verCustos = Auth::can('produtos.ver_custos');
        $cab = ['Número', 'Emissão', 'Fornecedor', 'CNPJ/CPF', 'Situação', 'Previsão de entrega', 'Recebido em', 'NF-e', 'Série', 'Chave de acesso', 'Comprador', 'Condição de pagamento'];
        if ($verCustos) {
            array_push($cab, 'Subtotal', 'Desconto', 'Frete', 'Seguro', 'Outras despesas', 'IPI', 'ICMS-ST', 'Total');
        }
        $cab[] = 'Demonstração';
        return Csv::response('compras-' . date('Y-m-d') . '.csv', $cab, (static function () use ($rows, $verCustos): \Generator {
            foreach ($rows as $r) {
                $linha = [
                    $r['numero'], d($r['data_emissao']), $r['fornecedor_nome'], doc_fmt($r['fornecedor_doc']), Compras::STATUS[$r['status']] ?? $r['status'],
                    d($r['previsao_entrega']), dt($r['recebido_em']), $r['nfe_numero'], $r['nfe_serie'], $r['nfe_chave'], $r['comprador_nome'], $r['condicao_pagamento'],
                ];
                if ($verCustos) {
                    foreach (['subtotal', 'desconto', 'frete', 'seguro', 'outras_despesas', 'ipi', 'icms_st', 'total'] as $k) {
                        $linha[] = money($r[$k], false);
                    }
                }
                $linha[] = $r['demo'] ? 'Sim' : 'Não';
                yield $linha;
            }
        })());
    }

    /**
     * /compras/nova[?fornecedor_id=][&produtos=1,2,3] — os produtos vêm com a quantidade sugerida de reposição e o último custo.
     * /compras/nova?copiar={id} — repete um pedido (mesmo fornecedor, itens, quantidades e condições; datas e parcelas novas).
     */
    public function nova(Request $req): Response
    {
        $copiar = (int) $req->query('copiar');
        if ($copiar > 0) {
            $o = Repo::findOrFail('compras', $copiar);
            $c = array_intersect_key($o, array_flip(['fornecedor_id', 'deposito_id', 'plano_conta_id', 'centro_custo_id', 'condicao_pagamento', 'frete', 'seguro', 'outras_despesas', 'observacoes']));
            $c += ['id' => null, 'data_emissao' => date('Y-m-d'), 'versao' => null, 'status' => 'RASCUNHO', 'copia_de' => (int) $o['numero']];
            $itens = DB::all('SELECT produto_id, descricao, codigo_fornecedor, quantidade, custo_unitario, desconto, ipi, icms_st FROM compras_itens WHERE compra_id = ? ORDER BY ordem, id', [$copiar]);
            return $this->form($c, $itens, [], true);
        }
        $fornecedor = max(0, (int) $req->query('fornecedor_id'));
        if ($fornecedor > 0 && !DB::val('SELECT 1 FROM parceiros WHERE id = ? AND fornecedor = 1 AND ativo = 1', [$fornecedor])) {
            $fornecedor = 0;
        }
        $ids = array_map('intval', array_filter(explode(',', $req->query('produtos')), static fn (string $v): bool => ctype_digit(trim($v))));
        $itens = Compras::itensSugeridos($ids, $fornecedor ?: null);
        if (!Auth::can('produtos.ver_custos')) {
            $itens = array_map(static fn (array $i): array => ['custo_unitario' => null] + $i, $itens);
        }
        $c = ['id' => null, 'fornecedor_id' => $fornecedor ?: null, 'data_emissao' => date('Y-m-d'), 'deposito_id' => null, 'versao' => null, 'status' => 'RASCUNHO'];
        return $this->form($c, $itens, [], false);
    }

    public function criar(Request $req): Response
    {
        $id = Compras::salvar(null, $req->post);
        $enviar = $req->str('_acao') === 'enviar';
        if ($enviar) {
            Compras::enviarAprovacao($id);
        }
        $numero = (int) DB::val('SELECT numero FROM compras WHERE id = ?', [$id]);
        $this->flash('success', $enviar ? sprintf('Pedido #%d enviado para aprovação. Os aprovadores foram avisados.', $numero) : sprintf('Pedido #%d salvo como rascunho.', $numero));
        return $this->redirect('/compras/' . $id);
    }

    public function editar(Request $req): Response
    {
        $c = $this->compra($req);
        if (!in_array($c['status'], Compras::EDITAVEIS, true)) {
            $this->flash('warning', 'Este pedido já foi ' . mb_strtolower(Compras::STATUS[$c['status']] ?? '') . ' e não pode mais ser alterado.');
            return $this->redirect('/compras/' . (int) $c['id']);
        }
        $itens = DB::all('SELECT * FROM compras_itens WHERE compra_id = ? ORDER BY ordem, id', [(int) $c['id']]);
        $parcelas = DB::all('SELECT vencimento, valor, forma_pagamento_id FROM compras_parcelas WHERE compra_id = ? ORDER BY numero', [(int) $c['id']]);
        return $this->form($c, $itens, $parcelas, true);
    }

    public function atualizar(Request $req): Response
    {
        $c = $this->compra($req);
        Compras::salvar((int) $c['id'], $req->post, $req->int('versao'));
        if ($req->str('_acao') === 'enviar' && $c['status'] === 'RASCUNHO') {
            Compras::enviarAprovacao((int) $c['id']);
            $this->flash('success', 'Pedido atualizado e enviado para aprovação.');
        } else {
            $this->flash('success', 'Pedido atualizado.');
        }
        return $this->redirect('/compras/' . (int) $c['id']);
    }

    public function ver(Request $req): Response
    {
        $c = $this->compra($req);
        $id = (int) $c['id'];
        $c += DB::one(
            'SELECT fo.nome AS fornecedor_nome, fo.documento AS fornecedor_doc, fo.telefone AS fornecedor_telefone, fo.celular AS fornecedor_celular,
                    fo.email AS fornecedor_email, d.nome AS deposito_nome, pc.codigo AS conta_codigo, pc.nome AS conta_nome, cc.nome AS centro_nome,
                    uc.nome AS comprador_nome, ua.nome AS aprovado_por_nome, ux.nome AS cancelado_por_nome, ucr.nome AS criado_por_nome
             FROM compras c JOIN parceiros fo ON fo.id = c.fornecedor_id JOIN depositos d ON d.id = c.deposito_id
             LEFT JOIN plano_contas pc ON pc.id = c.plano_conta_id LEFT JOIN centros_custo cc ON cc.id = c.centro_custo_id
             LEFT JOIN usuarios uc ON uc.id = c.comprador_id LEFT JOIN usuarios ua ON ua.id = c.aprovado_por
             LEFT JOIN usuarios ux ON ux.id = c.cancelado_por LEFT JOIN usuarios ucr ON ucr.id = c.criado_por WHERE c.id = ?',
            [$id]
        ) ?? [];
        $itens = DB::all(
            'SELECT i.*, p.codigo, p.nome AS produto_nome, p.tipo AS produto_tipo, p.controla_estoque FROM compras_itens i JOIN produtos p ON p.id = i.produto_id
             WHERE i.compra_id = ? ORDER BY i.ordem, i.id',
            [$id]
        );
        $parcelas = DB::all(
            'SELECT cp.*, f.nome AS forma_nome, l.status AS titulo_status, l.valor_liquidado, l.data_vencimento, l.estornado
             FROM compras_parcelas cp LEFT JOIN formas_pagamento f ON f.id = cp.forma_pagamento_id LEFT JOIN lancamentos l ON l.id = cp.lancamento_id
             WHERE cp.compra_id = ? ORDER BY cp.numero',
            [$id]
        );
        $movimentos = DB::all(
            "SELECT m.id, m.produto_id, m.data, m.tipo, m.quantidade, m.custo_unitario, m.custo_total, m.estorno_de_id, p.codigo, p.nome AS produto_nome, p.unidade
             FROM estoque_movimentos m JOIN produtos p ON p.id = m.produto_id WHERE m.origem = 'COMPRA' AND m.origem_id = ? ORDER BY m.id",
            [$id]
        );
        return $this->view('compras/show', [
            'title' => 'Pedido de compra #' . $c['numero'], 'c' => $c, 'itens' => $itens, 'parcelas' => $parcelas, 'movimentos' => $movimentos,
            'historico' => Historico::de('compras', $id), 'verCustos' => Auth::can('produtos.ver_custos'),
            'pode' => [
                'editar' => Auth::can('compras.criar') && in_array($c['status'], Compras::EDITAVEIS, true),
                'enviar' => Auth::can('compras.criar') && $c['status'] === 'RASCUNHO',
                'aprovar' => Auth::can('compras.aprovar') && in_array($c['status'], Compras::EDITAVEIS, true),
                'devolver' => Auth::can('compras.aprovar') && $c['status'] === 'AGUARDANDO_APROVACAO',
                'receber' => Auth::can('compras.receber') && $c['status'] === 'APROVADO',
                'cancelar' => $c['status'] !== 'CANCELADO' && $this->podeCancelar((string) $c['status']),
                'duplicar' => Auth::can('compras.criar'),
            ],
        ]);
    }

    public function enviar(Request $req): Response
    {
        $c = $this->compra($req);
        Compras::enviarAprovacao((int) $c['id']);
        $this->flash('success', 'Pedido enviado para aprovação. Os aprovadores foram avisados.');
        return $this->redirect('/compras/' . (int) $c['id']);
    }

    public function devolver(Request $req): Response
    {
        $c = $this->compra($req);
        Compras::devolver((int) $c['id'], $req->str('motivo'));
        $this->flash('success', 'Pedido devolvido ao comprador para ajuste.');
        return $this->redirect('/compras/' . (int) $c['id']);
    }

    public function aprovar(Request $req): Response
    {
        $c = $this->compra($req);
        Compras::aprovar((int) $c['id']);
        $this->flash('success', 'Pedido aprovado. Quando a mercadoria chegar, use "Receber mercadoria".');
        return $this->redirect('/compras/' . (int) $c['id']);
    }

    public function receber(Request $req): Response
    {
        $c = $this->compra($req);
        $r = Compras::receber((int) $c['id'], $req->str('data') ?: null, [
            'numero' => $req->str('nfe_numero'), 'serie' => $req->str('nfe_serie'), 'chave' => $req->str('nfe_chave'),
        ]);
        $this->flash('success', $r['consumo']
            ? sprintf('Recebimento registrado: %s a pagar lançado(s) na conta da despesa.', plural(count($r['titulos']), 'título', 'títulos'))
            : sprintf('Recebimento registrado: %s no estoque e %s a pagar.', plural($r['entradas'], 'entrada', 'entradas'), plural(count($r['titulos']), 'título', 'títulos')));
        return $this->redirect('/compras/' . (int) $c['id']);
    }

    public function cancelar(Request $req): Response
    {
        $c = $this->compra($req);
        if (!$this->podeCancelar((string) $c['status'])) {
            throw new HttpException(403, 'Pedidos aprovados ou recebidos só podem ser cancelados por quem aprova compras.');
        }
        Compras::cancelar((int) $c['id'], $req->str('motivo'));
        $this->flash('success', $c['status'] === 'RECEBIDO' ? 'Compra cancelada: estoque e títulos a pagar estornados.' : 'Pedido cancelado.');
        return $this->redirect('/compras/' . (int) $c['id']);
    }

    /** Prévia do pedido (POST JSON): mesmos cálculos do salvar, sem gravar. */
    public function calcular(Request $req): Response
    {
        $calc = Compras::calcular($req->json());
        return $this->json(['ok' => true,
            'itens' => array_map(static fn (array $i): array => [
                'linha' => $i['linha'], 'total' => $i['total'], 'desconto' => $i['desconto'], 'frete_rateado' => $i['frete_rateado'], 'custo_entrada' => $i['custo_entrada'],
            ], $calc['itens']),
        ] + array_intersect_key($calc, array_flip(['subtotal', 'desconto', 'frete', 'seguro', 'outras_despesas', 'ipi', 'icms_st', 'total', 'peso_kg'])));
    }

    /** /api/compras/custos?produtos=1,2&fornecedor_id=&deposito_id= — último custo pago, custo médio e código no fornecedor. */
    public function custos(Request $req): Response
    {
        $ids = array_slice(array_map('intval', array_filter(explode(',', $req->query('produtos')), static fn (string $v): bool => ctype_digit(trim($v)))), 0, 200);
        $fornecedor = max(0, (int) $req->query('fornecedor_id')) ?: null;
        $deposito = (int) $req->query('deposito_id');
        if ($deposito <= 0 || (int) DB::val('SELECT empresa_id FROM depositos WHERE id = ?', [$deposito]) !== Empresa::id()) {
            $deposito = Estoque::depositoPadrao();
        }
        $verCustos = Auth::can('produtos.ver_custos');
        $out = [];
        $custos = Compras::ultimosCustos($ids, $fornecedor);
        foreach (PedidoForm::produtos($ids, $deposito) as $pid => $p) {
            $c = $custos[$pid] ?? ['geral' => null, 'geral_em' => null, 'geral_fornecedor' => null, 'fornecedor' => null, 'fornecedor_em' => null, 'codigo_fornecedor' => null];
            if (!$verCustos) {
                $c = ['codigo_fornecedor' => $c['codigo_fornecedor'] ?? null];
            }
            $out[(string) $pid] = ['estoque' => $p['estoque'], 'minimo' => $p['minimo'], 'custo_medio' => $verCustos ? $p['custo_medio'] : null, 'custos' => $c];
        }
        return $this->json(['ok' => true, 'items' => $out]);
    }

    /** @param array<string,mixed> $c @param list<array<string,mixed>> $itens @param list<array<string,mixed>> $parcelas */
    private function form(array $c, array $itens, array $parcelas, bool $doBanco): Response
    {
        $novo = empty($c['id']);
        return $this->view('compras/form', ['title' => $novo ? 'Novo pedido de compra' : 'Editar pedido #' . $c['numero'], 'c' => $c]
            + PedidoForm::dados($c, $itens, $parcelas, $doBanco));
    }

    /** @return array<string,mixed> */
    private function compra(Request $req): array
    {
        return Repo::findOrFail('compras', (int) $req->param('id'));
    }

    private function podeCancelar(string $status): bool
    {
        return in_array($status, Compras::EDITAVEIS, true) ? Auth::canAny(['compras.criar', 'compras.aprovar']) : Auth::can('compras.aprovar');
    }

    /**
     * Filtros da lista (também usados no CSV). $comStatus = false ignora a situação (contagem das abas).
     * @return array{0:string,1:list<mixed>,2:array<string,mixed>}
     */
    private function filtros(Request $req, bool $comStatus = true): array
    {
        $where = ['c.empresa_id = ?'];
        $params = [Empresa::id()];
        $status = strtoupper($req->query('status'));
        $filtro = $req->query('filtro');
        if ($comStatus) {
            if (isset(Compras::STATUS[$status])) {
                $where[] = 'c.status = ?';
                $params[] = $status;
            } elseif ($status === 'ABERTOS') {
                $where[] = "c.status IN ('RASCUNHO','AGUARDANDO_APROVACAO','APROVADO')";
            }
            if ($filtro === 'atrasados') {
                $where[] = "c.status = 'APROVADO' AND c.previsao_entrega < CURDATE()";
            }
        }
        $fornecedor = max(0, (int) $req->query('fornecedor_id'));
        if ($fornecedor > 0) {
            $where[] = 'c.fornecedor_id = ?';
            $params[] = $fornecedor;
        }
        $de = $this->dataFiltro($req->query('de'));
        $ate = $this->dataFiltro($req->query('ate'));
        if ($de !== '') {
            $where[] = 'c.data_emissao >= ?';
            $params[] = $de;
        }
        if ($ate !== '') {
            $where[] = 'c.data_emissao <= ?';
            $params[] = $ate;
        }
        $q = trim($req->query('q'));
        if ($q !== '') {
            $w = '(fo.nome LIKE ? OR fo.fantasia LIKE ? OR c.observacoes LIKE ?';
            array_push($params, Lista::like($q), Lista::like($q), Lista::like($q));
            $dig = preg_replace('/\D/', '', $q) ?? '';
            if (ctype_digit(ltrim($q, '#'))) {
                $w .= ' OR c.numero = ? OR c.nfe_numero = ?';
                array_push($params, (int) ltrim($q, '#'), (int) ltrim($q, '#'));
            }
            if (strlen($dig) === 44) {
                $w .= ' OR c.nfe_chave = ?';
                $params[] = $dig;
            } elseif (strlen($dig) >= 8) {
                $w .= ' OR fo.documento LIKE ?';
                $params[] = $dig . '%';
            }
            $where[] = $w . ')';
        }
        $f = ['status' => $status, 'filtro' => $filtro, 'fornecedor_id' => $fornecedor, 'de' => $de, 'ate' => $ate, 'q' => $q];
        return [implode(' AND ', $where), $params, $f];
    }

    private function dataFiltro(string $v): string
    {
        return preg_match('/^\d{4}-\d{2}-\d{2}$/', $v) && checkdate((int) substr($v, 5, 2), (int) substr($v, 8, 2), (int) substr($v, 0, 4)) ? $v : '';
    }
}

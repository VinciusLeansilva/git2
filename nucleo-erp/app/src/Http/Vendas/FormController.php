<?php

declare(strict_types=1);

namespace Erp\Http\Vendas;

use Erp\Core\Controller;
use Erp\Core\DB;
use Erp\Core\HttpException;
use Erp\Core\Request;
use Erp\Core\Response;
use Erp\Core\Settings;
use Erp\Domain\Estoque;
use Erp\Domain\Parceiros;
use Erp\Domain\Vendas;
use Erp\Platform\Auth;
use Erp\Platform\Empresa;
use Erp\Support\Dec;

/** Proposta técnica / pedido: formulário com prévia ao vivo (o cálculo é sempre do domínio). */
final class FormController extends Controller
{
    private const CAMPOS = ['tipo', 'cliente_id', 'cliente_nome', 'referencia_cliente', 'vendedor_id', 'deposito_id', 'tabela_preco_id', 'validade',
        'previsao_entrega', 'condicao_pagamento', 'observacoes', 'observacoes_internas', 'oportunidade_id', 'desconto', 'desconto_percentual', 'frete'];
    private const CAMPOS_ITEM = ['id', 'produto_id', 'descricao', 'especificacao', 'prazo_dias_uteis', 'quantidade', 'preco_unitario', 'desconto_valor', 'desconto_percentual'];
    private const CAMPOS_PARCELA = ['descricao', 'gatilho', 'percentual', 'valor', 'forma_pagamento_id', 'vencimento'];

    public function nova(Request $req): Response
    {
        $tipo = $req->query('tipo') === 'PEDIDO' ? 'PEDIDO' : 'ORCAMENTO';
        $v = [
            'id' => null, 'numero' => null, 'tipo' => $tipo, 'status' => null, 'versao' => null, 'cliente_id' => null, 'cliente_nome' => null,
            'referencia_cliente' => null, 'vendedor_id' => Auth::id(), 'deposito_id' => Estoque::depositoPadrao(), 'tabela_preco_id' => null,
            'data_emissao' => date('Y-m-d'), 'validade' => date('Y-m-d', (int) strtotime('+' . max(1, Settings::int('vendas_validade_orcamento_dias', 15)) . ' days')),
            'previsao_entrega' => null, 'condicao_pagamento' => null, 'observacoes' => null, 'observacoes_internas' => null, 'oportunidade_id' => null,
            'desconto' => '0', 'frete' => '0', 'aprovado_em' => null,
        ];
        $oportunidade = null;
        if (($oid = $req->int('oportunidade_id')) > 0) {
            $oportunidade = DB::one('SELECT id, titulo, parceiro_id, status, responsavel_id FROM oportunidades WHERE id = ? AND empresa_id = ?', [$oid, Empresa::id()]);
            if ($oportunidade && $oportunidade['status'] === 'ABERTA') {
                $v['oportunidade_id'] = $oid;
                $v['observacoes_internas'] = 'Oportunidade no CRM: ' . $oportunidade['titulo'];
            } else {
                $this->flash('warning', 'A oportunidade informada não está aberta nesta empresa; a proposta foi iniciada sem vínculo com o CRM.');
                $oportunidade = null;
            }
        }
        $cid = $req->int('cliente_id') ?: (int) ($oportunidade['parceiro_id'] ?? 0);
        if ($cid > 0) {
            $c = DB::one('SELECT id, tabela_preco_id, ativo, cliente FROM parceiros WHERE id = ?', [$cid]);
            if ($c && (int) $c['ativo'] && (int) $c['cliente']) {
                $v['cliente_id'] = $cid;
                $v['tabela_preco_id'] = $c['tabela_preco_id'];
            } else {
                $this->flash('warning', 'Cliente não encontrado ou inativo. Escolha outro cliente para a proposta.');
            }
        }
        return $this->form($v, [], [], $oportunidade);
    }

    public function criar(Request $req): Response
    {
        $id = Vendas::salvar(null, $this->dados($req));
        $v = DB::one('SELECT numero, tipo FROM vendas WHERE id = ?', [$id]) ?? [];
        $this->flash('success', ($v['tipo'] ?? '') === 'ORCAMENTO'
            ? 'Proposta nº ' . $v['numero'] . ' salva. Imprima ou envie ao cliente para aprovação.'
            : 'Pedido nº ' . ($v['numero'] ?? '') . ' registrado e aprovado.');
        return $this->depois($req, '/vendas/' . $id);
    }

    public function editar(Request $req): Response
    {
        $id = (int) $req->param('id');
        $v = $this->venda($id);
        if (!in_array($v['status'], Vendas::EDITAVEIS, true)) {
            $this->flash('warning', 'Vendas faturadas, canceladas ou perdidas não podem ser alteradas. Use "Duplicar" para montar uma nova proposta.');
            return $this->redirect('/vendas/' . $id);
        }
        $itens = DB::all('SELECT vi.*, p.codigo, p.controla_estoque, COALESCE(u.fracionavel, 1) AS fracionavel FROM vendas_itens vi
                          JOIN produtos p ON p.id = vi.produto_id LEFT JOIN unidades_medida u ON u.sigla = p.unidade
                          WHERE vi.venda_id = ? ORDER BY vi.ordem, vi.id', [$id]);
        $parcelas = DB::all('SELECT * FROM vendas_parcelas WHERE venda_id = ? AND lancamento_id IS NULL ORDER BY numero', [$id]);
        return $this->form($v, $itens, $parcelas, null);
    }

    public function atualizar(Request $req): Response
    {
        $id = (int) $req->param('id');
        $this->venda($id);
        Vendas::salvar($id, $this->dados($req), $req->int('versao') ?: null);
        $this->flash('success', 'Alterações salvas.');
        return $this->depois($req, '/vendas/' . $id);
    }

    /** POST /vendas/previa — totais, avisos, prazo e marcos para a tela (JSON). */
    public function previa(Request $req): Response
    {
        $id = $req->int('venda_id') ?: null;
        if ($id !== null) {
            $this->venda($id);
        }
        return $this->json(Vendas::previa($this->dados($req), $id));
    }

    /** GET /vendas/clientes/{id}/situacao — limite, títulos vencidos e condições do cliente (JSON). */
    public function situacaoCliente(Request $req): Response
    {
        $id = (int) $req->param('id');
        $c = DB::one(
            'SELECT p.id, p.nome, p.fantasia, p.documento, p.cidade, p.uf, p.ativo, p.cliente, p.tabela_preco_id, p.forma_pagamento_id, p.prazo_padrao_dias,
                    p.vendedor_id, tp.nome AS tabela_nome, fp.nome AS forma_nome, u.nome AS vendedor_nome
             FROM parceiros p LEFT JOIN tabelas_preco tp ON tp.id = p.tabela_preco_id LEFT JOIN formas_pagamento fp ON fp.id = p.forma_pagamento_id
             LEFT JOIN usuarios u ON u.id = p.vendedor_id WHERE p.id = ?',
            [$id]
        );
        if (!$c || !(int) $c['cliente']) {
            throw new HttpException(404, 'Cliente não encontrado.');
        }
        $r = Parceiros::resumo($id);
        $alertas = [];
        if (!(int) $c['ativo']) {
            $alertas[] = ['tipo' => 'error', 'texto' => 'Cliente inativo: reative o cadastro antes de vender.'];
        }
        if ($r['receber_vencido'] > 0) {
            $alertas[] = ['tipo' => 'error', 'texto' => money($r['receber_vencido']) . ' em títulos vencidos. Confira com o financeiro antes de fechar condições a prazo.'];
        }
        if ($r['limite'] !== null && $r['limite_disponivel'] !== null && $r['limite_disponivel'] <= 0) {
            $alertas[] = ['tipo' => 'warning', 'texto' => sprintf('Limite de crédito esgotado: %s em aberto para um limite de %s. Venda a prazo (boleto, crediário) depende de liberação do financeiro.',
                money($r['receber']), money($r['limite']))];
        }
        $ultima = DB::one("SELECT id, numero, data_emissao, total FROM vendas WHERE cliente_id = ? AND empresa_id = ? AND status IN ('FATURADO','ENTREGUE') ORDER BY data_emissao DESC, id DESC LIMIT 1", [$id, Empresa::id()]);
        $abertas = (int) DB::val("SELECT COUNT(*) FROM vendas WHERE cliente_id = ? AND empresa_id = ? AND status IN ('ORCAMENTO','APROVADO')", [$id, Empresa::id()]);
        return $this->json([
            'ok' => true, 'id' => (int) $c['id'], 'nome' => $c['nome'],
            'sub' => implode(' · ', array_filter([$c['fantasia'], doc_fmt($c['documento']), trim(($c['cidade'] ?? '') . ($c['uf'] ? '/' . $c['uf'] : ''), '/')])),
            'tabela_preco_id' => $c['tabela_preco_id'] !== null ? (int) $c['tabela_preco_id'] : null, 'tabela_nome' => $c['tabela_nome'],
            'forma_pagamento_id' => $c['forma_pagamento_id'] !== null ? (int) $c['forma_pagamento_id'] : null, 'forma_nome' => $c['forma_nome'],
            'prazo_padrao_dias' => $c['prazo_padrao_dias'] !== null ? (int) $c['prazo_padrao_dias'] : null, 'vendedor_nome' => $c['vendedor_nome'],
            'receber' => money($r['receber']), 'vencido' => $r['receber_vencido'] > 0 ? money($r['receber_vencido']) : null,
            'limite' => $r['limite'] !== null ? money($r['limite']) : null, 'disponivel' => $r['limite_disponivel'] !== null ? money($r['limite_disponivel']) : null,
            'compras_12m' => money($r['vendas_12m_total']), 'ultima' => $ultima ? ['id' => (int) $ultima['id'], 'numero' => (int) $ultima['numero'], 'data' => d($ultima['data_emissao']), 'total' => money($ultima['total'])] : null,
            'abertas' => $abertas, 'alertas' => $alertas, 'url' => url('/cadastros/parceiros/' . $id),
        ]);
    }

    /**
     * @param array<string,mixed> $v
     * @param list<array<string,mixed>> $itens
     * @param list<array<string,mixed>> $parcelas
     * @param array<string,mixed>|null $oportunidade
     */
    private function form(array $v, array $itens, array $parcelas, ?array $oportunidade): Response
    {
        $empresa = Empresa::id();
        $cliente = $v['cliente_id'] ? DB::val('SELECT nome FROM parceiros WHERE id = ?', [(int) $v['cliente_id']]) : null;
        $estadoItens = array_map(static function (array $i): array {
            $pct = Dec::e4((string) $i['desconto_percentual']);
            $porValor = $pct % 100 !== 0;
            return [
                'id' => (int) $i['id'], 'produto_id' => (int) $i['produto_id'], 'codigo' => $i['codigo'], 'descricao' => $i['descricao'],
                'especificacao' => (string) ($i['especificacao'] ?? ''), 'prazo' => $i['prazo_dias_uteis'] !== null ? (string) $i['prazo_dias_uteis'] : '',
                'unidade' => $i['unidade'], 'quantidade' => qty((string) $i['quantidade']), 'preco' => money_input((string) $i['preco_unitario']), 'manual' => true,
                'descModo' => $porValor ? 'R$' : '%', 'desconto' => $porValor ? money_input((string) $i['desconto_valor']) : ($pct > 0 ? Dec::format($pct, 4, 0, 2) : ''),
                'sob_encomenda' => !(int) $i['controla_estoque'], 'fracionavel' => (bool) (int) $i['fracionavel'],
            ];
        }, $itens);
        $estadoParcelas = array_map(static fn (array $p): array => [
            'descricao' => (string) ($p['descricao'] ?? ''), 'gatilho' => (string) ($p['gatilho'] ?? 'DATA'),
            'percentual' => $p['percentual'] !== null ? Dec::format(Dec::e4((string) $p['percentual']), 4, 0, 2) : '',
            'valor' => $p['percentual'] === null ? money_input((string) $p['valor']) : '', 'forma_pagamento_id' => (int) $p['forma_pagamento_id'],
            'vencimento' => (string) $p['vencimento'],
        ], $parcelas);
        return $this->view('vendas/form', [
            'title' => $v['id'] ? ($v['tipo'] === 'ORCAMENTO' ? 'Editar proposta nº ' : 'Editar pedido nº ') . $v['numero'] : ($v['tipo'] === 'PEDIDO' ? 'Novo pedido' : 'Nova proposta técnica'),
            'v' => $v, 'clienteNome' => $cliente ?? ($v['cliente_nome'] ?? ''), 'oportunidade' => $oportunidade,
            'todas' => Auth::can('vendas.todas'),
            'vendedores' => array_column(DB::all('SELECT id, nome FROM usuarios WHERE ativo = 1 OR id = ? ORDER BY nome', [(int) ($v['vendedor_id'] ?? 0)]), 'nome', 'id'),
            'depositos' => array_column(DB::all('SELECT id, nome FROM depositos WHERE empresa_id = ? AND (ativo = 1 OR id = ?) ORDER BY padrao DESC, nome', [$empresa, (int) $v['deposito_id']]), 'nome', 'id'),
            'tabelas' => array_column(DB::all('SELECT id, nome FROM tabelas_preco WHERE ativo = 1 OR id = ? ORDER BY nome', [(int) ($v['tabela_preco_id'] ?? 0)]), 'nome', 'id'),
            'estado' => [
                'itens' => $estadoItens, 'parcelas' => $estadoParcelas, 'vendaId' => $v['id'], 'clienteId' => $v['cliente_id'] ? (int) $v['cliente_id'] : null,
                'formas' => array_map(static fn (array $f): array => ['id' => (int) $f['id'], 'nome' => $f['nome'], 'tipo' => $f['tipo']],
                    DB::all('SELECT id, nome, tipo FROM formas_pagamento WHERE ativo = 1 ORDER BY ordem, nome')),
                'gatilhos' => Vendas::GATILHOS, 'verCustos' => Auth::can('produtos.ver_custos'),
                'previsaoManual' => $v['id'] && $v['previsao_entrega'] !== null && (empty($v['prazo_dias_uteis']) || $v['previsao_entrega']
                    !== Vendas::adicionarDiasUteis($v['aprovado_em'] ? substr((string) $v['aprovado_em'], 0, 10) : (string) $v['data_emissao'], (int) $v['prazo_dias_uteis'])),
                'limiteDesconto' => Auth::descontoMaximoE4(),
            ],
        ]);
    }

    /** @return array<string,mixed> dados do POST filtrados para o domínio */
    private function dados(Request $req): array
    {
        $p = $req->post;
        $d = [];
        foreach (self::CAMPOS as $k) {
            if (isset($p[$k]) && is_scalar($p[$k])) {
                $d[$k] = (string) $p[$k];
            }
        }
        if (!Auth::can('vendas.todas')) {
            unset($d['vendedor_id']);
        }
        $lista = static function (mixed $linhas, array $campos): array {
            $out = [];
            foreach (is_array($linhas) ? $linhas : [] as $l) {
                if (is_array($l)) {
                    $out[] = array_map(static fn ($x): string => is_scalar($x) ? (string) $x : '', array_intersect_key($l, array_flip($campos)));
                }
            }
            return $out;
        };
        $d['exigir_cliente'] = true; // pela tela, proposta e pedido sempre têm destinatário (cadastrado ou nome livre)
        $d['itens'] = $lista($p['itens'] ?? [], self::CAMPOS_ITEM);
        $d['parcelas'] = $lista($p['parcelas'] ?? [], self::CAMPOS_PARCELA);
        return $d;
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

    private function depois(Request $req, string $destino): Response
    {
        return $req->wantsJson() ? $this->json(['ok' => true, 'redirect' => url($destino)]) : $this->redirect($destino);
    }
}

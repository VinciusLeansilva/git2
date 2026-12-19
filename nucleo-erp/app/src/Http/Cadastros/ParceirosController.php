<?php

declare(strict_types=1);

namespace Erp\Http\Cadastros;

use Erp\Core\Controller;
use Erp\Core\Csv;
use Erp\Core\DB;
use Erp\Core\HttpException;
use Erp\Core\Request;
use Erp\Core\Response;
use Erp\Domain\Parceiros;
use Erp\Http\Lista;
use Erp\Platform\Auth;
use Erp\Platform\Historico;
use Erp\Platform\Repo;
use Erp\Support\Dec;

/** Clientes, fornecedores e transportadoras: um cadastro, três visões. */
final class ParceirosController extends Controller
{
    private const VISOES = [
        'clientes' => ['papel' => 'cliente', 'titulo' => 'Clientes', 'um' => 'cliente', 'perm' => 'clientes.editar', 'icone' => 'users'],
        'fornecedores' => ['papel' => 'fornecedor', 'titulo' => 'Fornecedores', 'um' => 'fornecedor', 'perm' => 'fornecedores.editar', 'icone' => 'building'],
        'transportadoras' => ['papel' => 'transportadora', 'titulo' => 'Transportadoras', 'um' => 'transportadora', 'perm' => 'fornecedores.editar', 'icone' => 'truck'],
    ];

    public function index(Request $req): Response
    {
        $visao = $req->param('visao');
        $v = self::VISOES[$visao] ?? $this->notFound();
        [$where, $params] = $this->filtros($req, $v['papel']);
        $select = "p.*, (SELECT COALESCE(SUM(l.valor_total - l.valor_liquidado), 0) FROM lancamentos l WHERE l.parceiro_id = p.id AND l.tipo = 'RECEBER'
                     AND l.status IN ('ABERTO','PARCIAL') AND l.sinal = 1 AND l.estornado = 0) AS em_aberto,
                   (SELECT COALESCE(SUM(l.valor_total - l.valor_liquidado), 0) FROM lancamentos l WHERE l.parceiro_id = p.id AND l.tipo = 'RECEBER'
                     AND l.status IN ('ABERTO','PARCIAL') AND l.sinal = 1 AND l.estornado = 0 AND l.data_vencimento < CURDATE()) AS vencido,
                   (SELECT MAX(v.data_emissao) FROM vendas v WHERE v.cliente_id = p.id AND v.status IN ('FATURADO','ENTREGUE')) AS ultima_venda,
                   (SELECT MAX(c.data_emissao) FROM compras c WHERE c.fornecedor_id = p.id AND c.status = 'RECEBIDO') AS ultima_compra";
        $lista = Lista::paginar($req, 'FROM parceiros p WHERE ' . $where, $params, $select, [
            'nome' => 'p.nome', 'cidade' => 'p.cidade', 'aberto' => 'em_aberto', 'ultima' => $v['papel'] === 'fornecedor' ? 'ultima_compra' : 'ultima_venda', 'criado' => 'p.criado_em',
        ], 'nome');
        $totais = DB::one('SELECT COUNT(*) AS total, SUM(ativo) AS ativos FROM parceiros WHERE ' . $v['papel'] . ' = 1') ?? [];
        return $this->view('cadastros/parceiros/index', [
            'title' => $v['titulo'], 'visao' => $visao, 'v' => $v, 'lista' => $lista, 'totais' => $totais,
            'f' => ['q' => $req->query('q'), 'situacao' => $req->query('situacao', 'ativos'), 'uf' => $req->query('uf'), 'filtro' => $req->query('filtro')],
            'ufs' => DB::col('SELECT DISTINCT uf FROM parceiros WHERE uf IS NOT NULL AND ' . $v['papel'] . ' = 1 ORDER BY uf'),
            'podeEditar' => Auth::can($v['perm']),
        ]);
    }

    public function exportar(Request $req): Response
    {
        $visao = $req->param('visao');
        $v = self::VISOES[$visao] ?? $this->notFound();
        [$where, $params] = $this->filtros($req, $v['papel']);
        $rows = DB::all('SELECT p.* FROM parceiros p WHERE ' . $where . ' ORDER BY p.nome LIMIT 20000', $params);
        return Csv::response(strtolower($v['titulo']) . '-' . date('Y-m-d') . '.csv',
            ['Código', 'Tipo', 'Nome / razão social', 'Fantasia', 'CPF/CNPJ', 'IE', 'E-mail', 'Telefone', 'Celular', 'CEP', 'Endereço', 'Número', 'Bairro', 'Cidade', 'UF', 'Limite de crédito', 'Origem', 'Situação', 'Demonstração'],
            (static function () use ($rows): \Generator {
                foreach ($rows as $r) {
                    yield [$r['id'], $r['tipo_pessoa'], $r['nome'], $r['fantasia'], doc_fmt($r['documento']), $r['ie'], $r['email'], phone_fmt($r['telefone']), phone_fmt($r['celular']),
                        cep_fmt($r['cep']), $r['logradouro'], $r['numero'], $r['bairro'], $r['cidade'], $r['uf'], $r['limite_credito'] !== null ? money($r['limite_credito'], false) : '',
                        $r['origem'], $r['ativo'] ? 'Ativo' : 'Inativo', $r['demo'] ? 'Sim' : 'Não'];
                }
            })());
    }

    public function novo(Request $req): Response
    {
        $visao = $req->param('visao');
        $v = self::VISOES[$visao] ?? $this->notFound();
        $this->exigir($v['perm']);
        return $this->form(['tipo_pessoa' => 'J', $v['papel'] => 1, 'ie_indicador' => 9, 'versao' => null], $visao);
    }

    public function criar(Request $req): Response
    {
        $visao = $req->param('visao');
        $v = self::VISOES[$visao] ?? $this->notFound();
        $this->exigir($v['perm']);
        $id = Parceiros::salvar(null, $req->post);
        $this->flash('success', ucfirst($v['um']) . ' cadastrado.');
        $this->avisarPfRebaixada($req);
        return $this->redirect($req->str('_depois') === 'novo' ? '/cadastros/' . $visao . '/novo' : '/cadastros/parceiros/' . $id);
    }

    /** Pessoa física marcada como contribuinte é gravada como não contribuinte (indIEDest 9): avisa no lugar do "salvo". */
    private function avisarPfRebaixada(Request $req): void
    {
        if (($req->post['tipo_pessoa'] ?? '') === 'F' && (string) ($req->post['ie_indicador'] ?? '') === '1') {
            $this->flash('warning', 'Cadastro salvo. Pessoa física ficou como "Não contribuinte" do ICMS na NF-e; para produtor rural com IE, cadastre como pessoa jurídica ou fale com a contabilidade.');
        }
    }

    public function editar(Request $req): Response
    {
        $p = Repo::findOrFail('parceiros', (int) $req->param('id'), false);
        $this->exigirAlgum($p);
        return $this->form($p, $this->visaoDe($p));
    }

    public function atualizar(Request $req): Response
    {
        $id = (int) $req->param('id');
        $p = Repo::findOrFail('parceiros', $id, false);
        $this->exigirAlgum($p);
        Parceiros::salvar($id, $req->post, $req->int('versao'));
        $this->flash('success', 'Cadastro atualizado.');
        $this->avisarPfRebaixada($req);
        return $this->redirect('/cadastros/parceiros/' . $id);
    }

    public function ver(Request $req): Response
    {
        $id = (int) $req->param('id');
        $p = DB::one(
            'SELECT p.*, u.nome AS vendedor_nome, tp.nome AS tabela_nome, fp.nome AS forma_nome, ui.nome AS inativado_por_nome
             FROM parceiros p LEFT JOIN usuarios u ON u.id = p.vendedor_id LEFT JOIN tabelas_preco tp ON tp.id = p.tabela_preco_id
             LEFT JOIN formas_pagamento fp ON fp.id = p.forma_pagamento_id LEFT JOIN usuarios ui ON ui.id = p.inativado_por WHERE p.id = ?',
            [$id]
        ) ?? $this->notFound();
        $aba = $req->query('aba', 'resumo');
        $dados = ['title' => $p['nome'], 'p' => $p, 'visao' => $this->visaoDe($p), 'aba' => $aba, 'r' => Parceiros::resumo($id)];
        $dados['titulos'] = DB::all(
            "SELECT l.id, l.tipo, l.descricao, l.documento, l.parcela, l.parcelas, l.data_vencimento, l.valor_total, l.valor_liquidado, l.status, f.nome AS forma
             FROM lancamentos l LEFT JOIN formas_pagamento f ON f.id = l.forma_pagamento_id
             WHERE l.parceiro_id = ? AND l.tipo IN ('RECEBER','PAGAR') AND l.status IN ('ABERTO','PARCIAL') AND l.sinal = 1 AND l.estornado = 0
             ORDER BY l.data_vencimento, l.id LIMIT 100",
            [$id]
        );
        $dados['vendas'] = (int) $p['cliente'] ? DB::all(
            "SELECT v.id, v.numero, v.tipo, v.status, v.data_emissao, v.total, u.nome AS vendedor FROM vendas v LEFT JOIN usuarios u ON u.id = v.vendedor_id
             WHERE v.cliente_id = ? ORDER BY v.data_emissao DESC, v.id DESC LIMIT 30",
            [$id]
        ) : [];
        $dados['compras'] = (int) $p['fornecedor'] ? DB::all(
            'SELECT c.id, c.numero, c.status, c.data_emissao, c.total, c.nfe_numero FROM compras c WHERE c.fornecedor_id = ? ORDER BY c.data_emissao DESC, c.id DESC LIMIT 30',
            [$id]
        ) : [];
        $dados['historico'] = Historico::de('parceiros', $id);
        $dados['podeEditar'] = Auth::canAny($this->permsDe($p));
        return $this->view('cadastros/parceiros/show', $dados);
    }

    public function inativar(Request $req): Response
    {
        $id = (int) $req->param('id');
        $p = Repo::findOrFail('parceiros', $id, false);
        $this->exigirAlgum($p);
        Repo::inativar('parceiros', $id, $req->str('motivo'));
        $this->flash('success', 'Cadastro inativado. Ele continua nos documentos já emitidos, mas não aparece para novas operações.');
        return $this->redirect('/cadastros/parceiros/' . $id);
    }

    public function reativar(Request $req): Response
    {
        $id = (int) $req->param('id');
        $p = Repo::findOrFail('parceiros', $id, false);
        $this->exigirAlgum($p);
        Repo::reativar('parceiros', $id, $req->str('motivo'));
        $this->flash('success', 'Cadastro reativado.');
        return $this->redirect('/cadastros/parceiros/' . $id);
    }

    /** Autocompletar: /api/parceiros?q=...&papel=cliente|fornecedor|transportadora */
    public function buscar(Request $req): Response
    {
        $q = trim($req->query('q'));
        $papel = in_array($req->query('papel'), array_keys(Parceiros::PAPEIS), true) ? $req->query('papel') : 'cliente';
        if (mb_strlen($q) < 1) {
            return $this->json(['items' => []]);
        }
        $dig = preg_replace('/\D/', '', $q) ?? '';
        $rows = DB::all(
            "SELECT id, nome, fantasia, documento, cidade, uf, limite_credito, telefone, celular FROM parceiros
             WHERE ativo = 1 AND $papel = 1 AND (nome LIKE ? OR fantasia LIKE ?" . ($dig !== '' && strlen($dig) >= 3 ? ' OR documento LIKE ? OR celular LIKE ? OR telefone LIKE ?' : '') . ')
             ORDER BY nome LIMIT 15',
            array_merge([Lista::like($q), Lista::like($q)], $dig !== '' && strlen($dig) >= 3 ? [$dig . '%', '%' . $dig . '%', '%' . $dig . '%'] : [])
        );
        return $this->json(['items' => array_map(static fn (array $r): array => [
            'id' => (int) $r['id'], 'label' => $r['nome'],
            'sub' => implode(' · ', array_filter([$r['fantasia'], doc_fmt($r['documento']), trim(($r['cidade'] ?? '') . ($r['uf'] ? '/' . $r['uf'] : ''), '/')])),
            'right' => $r['limite_credito'] !== null ? 'Limite ' . money($r['limite_credito']) : '',
        ], $rows)]);
    }

    /** @return array{0:string,1:list<mixed>} */
    private function filtros(Request $req, string $papel): array
    {
        $where = ["p.$papel = 1"];
        $params = [];
        $sit = $req->query('situacao', 'ativos');
        if ($sit === 'ativos') {
            $where[] = 'p.ativo = 1';
        } elseif ($sit === 'inativos') {
            $where[] = 'p.ativo = 0';
        }
        if (($q = trim($req->query('q'))) !== '') {
            $dig = preg_replace('/\D/', '', $q) ?? '';
            $w = '(p.nome LIKE ? OR p.fantasia LIKE ? OR p.email LIKE ? OR p.cidade LIKE ?';
            array_push($params, Lista::like($q), Lista::like($q), Lista::like($q), Lista::like($q));
            if (strlen($dig) >= 3) {
                $w .= ' OR p.documento LIKE ? OR p.telefone LIKE ? OR p.celular LIKE ?';
                array_push($params, $dig . '%', '%' . $dig . '%', '%' . $dig . '%');
            }
            if (ctype_digit($q)) {
                $w .= ' OR p.id = ?';
                $params[] = (int) $q;
            }
            $where[] = $w . ')';
        }
        if (($uf = strtoupper($req->query('uf'))) !== '' && preg_match('/^[A-Z]{2}$/', $uf)) {
            $where[] = 'p.uf = ?';
            $params[] = $uf;
        }
        $filtro = $req->query('filtro');
        if ($filtro === 'vencidos') {
            $where[] = "EXISTS (SELECT 1 FROM lancamentos l WHERE l.parceiro_id = p.id AND l.status IN ('ABERTO','PARCIAL') AND l.sinal = 1 AND l.estornado = 0 AND l.data_vencimento < CURDATE())";
        } elseif ($filtro === 'sem_compra_90') {
            $where[] = "NOT EXISTS (SELECT 1 FROM vendas v WHERE v.cliente_id = p.id AND v.status IN ('FATURADO','ENTREGUE') AND v.data_emissao >= ?)";
            $params[] = date('Y-m-d', (int) strtotime('-90 days'));
        } elseif ($filtro === 'demo') {
            $where[] = 'p.demo = 1';
        }
        return [implode(' AND ', $where), $params];
    }

    /** @param array<string,mixed> $p */
    private function form(array $p, string $visao): Response
    {
        $v = self::VISOES[$visao];
        return $this->view('cadastros/parceiros/form', [
            'title' => !empty($p['id']) ? 'Editar ' . $p['nome'] : 'Novo ' . $v['um'], 'p' => $p, 'visao' => $visao, 'v' => $v,
            'vendedores' => DB::all("SELECT u.id, u.nome FROM usuarios u WHERE u.ativo = 1 ORDER BY u.nome"),
            'tabelas' => DB::all('SELECT id, nome FROM tabelas_preco WHERE ativo = 1 ORDER BY nome'),
            'formas' => DB::all('SELECT id, nome FROM formas_pagamento WHERE ativo = 1 ORDER BY ordem, nome'),
        ]);
    }

    /** @param array<string,mixed> $p */
    private function visaoDe(array $p): string
    {
        return (int) $p['cliente'] ? 'clientes' : ((int) $p['fornecedor'] ? 'fornecedores' : 'transportadoras');
    }

    /** @param array<string,mixed> $p @return list<string> */
    private function permsDe(array $p): array
    {
        $perms = [];
        if ((int) $p['cliente']) {
            $perms[] = 'clientes.editar';
        }
        if ((int) $p['fornecedor'] || (int) $p['transportadora']) {
            $perms[] = 'fornecedores.editar';
        }
        return $perms ?: ['clientes.editar'];
    }

    /** @param array<string,mixed> $p */
    private function exigirAlgum(array $p): void
    {
        if (!Auth::canAny($this->permsDe($p))) {
            throw new HttpException(403, 'Seu perfil não pode editar este cadastro.');
        }
    }

    private function exigir(string $perm): void
    {
        if (!Auth::can($perm)) {
            throw new HttpException(403, 'Seu perfil não pode criar este cadastro.');
        }
    }
}

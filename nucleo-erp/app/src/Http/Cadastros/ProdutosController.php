<?php

declare(strict_types=1);

namespace Erp\Http\Cadastros;

use Erp\Core\Controller;
use Erp\Core\Csv;
use Erp\Core\DB;
use Erp\Core\HttpException;
use Erp\Core\Request;
use Erp\Core\Response;
use Erp\Core\Session;
use Erp\Core\ValidationException;
use Erp\Domain\Cadastros\Categorias;
use Erp\Domain\Cadastros\ProdutosCadastro;
use Erp\Domain\Cadastros\ProdutosFicha;
use Erp\Domain\Cadastros\ProdutosImportacao;
use Erp\Domain\Cadastros\ProdutosLista;
use Erp\Domain\Produtos;
use Erp\Http\Lista;
use Erp\Platform\Auth;
use Erp\Platform\Empresa;
use Erp\Platform\Historico;
use Erp\Platform\Repo;
use Erp\Support\Dec;

/** Produtos e serviços: catálogo, importação por planilha, cadastro, ficha e a busca usada pelas outras telas. */
final class ProdutosController extends Controller
{
    private const SESSAO_IMPORTACAO = 'importacao_produtos';

    public function index(Request $req): Response
    {
        $f = $this->filtros($req);
        $custos = Auth::can('produtos.ver_custos');
        [$from, $params] = ProdutosLista::fromWhere($f, Empresa::id());
        $lista = Lista::paginar($req, $from, $params, ProdutosLista::select(), ProdutosLista::ordens($custos), 'nome');
        $lista['rows'] = ProdutosLista::enriquecer($lista['rows'], $custos);
        return $this->view('cadastros/produtos/index', [
            'title' => 'Produtos e serviços', 'lista' => $lista, 'f' => $f, 'custos' => $custos, 'resumo' => ProdutosLista::resumo(Empresa::id()),
            'categorias' => Categorias::opcoes(true), 'podeEditar' => Auth::can('produtos.editar'),
        ]);
    }

    public function exportar(Request $req): Response
    {
        $custos = Auth::can('produtos.ver_custos');
        [$from, $params] = ProdutosLista::fromWhere($this->filtros($req), Empresa::id());
        $rows = ProdutosLista::enriquecer(DB::all('SELECT ' . ProdutosLista::select() . ' ' . $from . ' ORDER BY p.nome, p.id LIMIT 20000', $params), $custos);
        $grupos = array_column(DB::all('SELECT id, nome FROM grupos_tributarios'), 'nome', 'id');
        $cats = Categorias::opcoes(true);
        $sn = static fn (mixed $v): string => $v === null ? '' : ((int) $v === 1 ? 'Sim' : 'Não');
        $num = static fn (?string $v, int $esc): string => $v === null ? '' : Dec::format(Dec::toScaled($v, $esc), $esc, 0, $esc);
        $cab = array_merge(array_column(ProdutosImportacao::COLUNAS, 0), ['Estoque atual', 'Custo médio', 'Margem atual (%)', 'Situação', 'Demonstração']);
        return Csv::response('produtos-' . date('Y-m-d') . '.csv', $cab, (static function () use ($rows, $grupos, $cats, $sn, $num, $custos): \Generator {
            foreach ($rows as $r) {
                yield [
                    $r['tipo'] === 'SERVICO' ? 'Serviço' : 'Produto', $r['codigo'], $r['nome'], $r['gtin'], $r['unidade'], $sn($r['fracionavel'] ?? null),
                    $r['unidade_tributavel'] ?? '', isset($r['fator_tributavel']) ? $num($r['fator_tributavel'], 6) : '',
                    $cats[(int) $r['categoria_id']] ?? '', $r['marca'], $r['ncm'], $r['cest'], $r['origem'], $grupos[(int) $r['grupo_tributario_id']] ?? '',
                    money($r['preco_venda'], false), $custos ? $num($r['custo_referencia'], 4) : '', $custos ? $num($r['margem_alvo_percentual'], 4) : '',
                    $r['preco_promocional'] !== null ? money($r['preco_promocional'], false) : '', d($r['promocao_inicio']), d($r['promocao_fim']),
                    $sn($r['controla_estoque']), $num($r['estoque_minimo'], 3), $num($r['estoque_maximo'], 3), $r['localizacao'],
                    $num($r['peso_bruto_kg'], 3), $num($r['peso_liquido_kg'], 3), $r['descricao'], $r['observacoes'],
                    $r['controla'] ? $num((string) $r['estoque_qtd'], 3) : '', $custos ? $num((string) $r['custo_atual'], 4) : '',
                    $custos && $r['margem'] !== null ? Dec::format($r['margem'], 4, 0, 2) : '', (int) $r['ativo'] ? 'Ativo' : 'Inativo', $r['demo'] ? 'Sim' : 'Não',
                ];
            }
        })());
    }

    // ------------------------------------------------------------------ importação por planilha

    public function importar(Request $req): Response
    {
        return $this->view('cadastros/produtos/importar', ['title' => 'Importar produtos', 'etapa' => 'envio', 'colunas' => ProdutosImportacao::COLUNAS]);
    }

    public function modelo(Request $req): Response
    {
        return Response::text(ProdutosImportacao::modelo(), 200, 'text/csv; charset=UTF-8')
            ->header('Content-Disposition', 'attachment; filename="modelo-importacao-produtos.csv"')->noCache();
    }

    public function enviar(Request $req): Response
    {
        $arquivo = is_array($req->files['arquivo'] ?? null) ? $req->files['arquivo'] : [];
        $token = ProdutosImportacao::receber($arquivo);
        $anterior = Session::get(self::SESSAO_IMPORTACAO);
        if (is_array($anterior) && isset($anterior['token'])) {
            ProdutosImportacao::descartar((string) $anterior['token']);
        }
        Session::set(self::SESSAO_IMPORTACAO, ['token' => $token, 'nome' => mb_substr(basename((string) ($arquivo['name'] ?? 'planilha.csv')), 0, 120)]);
        return $this->redirect('/cadastros/produtos/importar/previa');
    }

    public function previa(Request $req): Response
    {
        $imp = Session::get(self::SESSAO_IMPORTACAO);
        if (!is_array($imp)) {
            return $this->redirect('/cadastros/produtos/importar');
        }
        try {
            $analise = ProdutosImportacao::analisar(ProdutosImportacao::arquivo((string) $imp['token']));
        } catch (ValidationException | HttpException $e) {
            Session::forget(self::SESSAO_IMPORTACAO);
            Session::flashErrors(['arquivo' => $e instanceof ValidationException ? (string) (reset($e->errors) ?: $e->getMessage()) : $e->getMessage()]);
            $this->flash('error', 'Não foi possível ler a planilha. Veja o motivo abaixo.');
            return $this->redirect('/cadastros/produtos/importar');
        }
        return $this->view('cadastros/produtos/importar', ['title' => 'Prévia da importação', 'etapa' => 'previa', 'analise' => $analise, 'imp' => $imp,
            'colunas' => ProdutosImportacao::COLUNAS, 'custos' => Auth::can('produtos.ver_custos')]);
    }

    public function confirmar(Request $req): Response
    {
        $imp = Session::get(self::SESSAO_IMPORTACAO);
        if (!is_array($imp) || !hash_equals((string) ($imp['token'] ?? ''), $req->str('token'))) {
            throw new HttpException(409, 'Esta prévia não é mais a atual. Envie a planilha de novo.');
        }
        $r = ProdutosImportacao::importar(ProdutosImportacao::arquivo((string) $imp['token']), (string) $imp['nome']);
        ProdutosImportacao::descartar((string) $imp['token']);
        Session::forget(self::SESSAO_IMPORTACAO);
        Session::set(self::SESSAO_IMPORTACAO . '_resultado', ['nome' => $imp['nome'], 'criados' => $r['criados'], 'erros' => ProdutosImportacao::relatorio($r['recusadas'])]);
        $n = count($r['criados']);
        $this->flash($n ? 'success' : 'warning', ($n ? plural($n, 'produto importado', 'produtos importados') : 'Nenhum produto importado') . '.'
            . ($r['recusadas'] ? ' ' . plural(count($r['recusadas']), 'linha com erro ficou de fora', 'linhas com erro ficaram de fora') . '.' : ''));
        return $this->redirect('/cadastros/produtos/importar/resultado');
    }

    public function resultado(Request $req): Response
    {
        $res = Session::get(self::SESSAO_IMPORTACAO . '_resultado');
        if (!is_array($res)) {
            return $this->redirect('/cadastros/produtos/importar');
        }
        $criados = $res['criados'] ? DB::all('SELECT id, codigo, nome, preco_venda FROM produtos WHERE id IN (' . DB::in($res['criados']) . ') ORDER BY id LIMIT 500', $res['criados']) : [];
        return $this->view('cadastros/produtos/importar', ['title' => 'Resultado da importação', 'etapa' => 'resultado', 'res' => $res, 'criados' => $criados,
            'colunas' => ProdutosImportacao::COLUNAS]);
    }

    public function cancelarImportacao(Request $req): Response
    {
        $imp = Session::get(self::SESSAO_IMPORTACAO);
        if (is_array($imp)) {
            ProdutosImportacao::descartar((string) ($imp['token'] ?? ''));
        }
        Session::forget(self::SESSAO_IMPORTACAO);
        $this->flash('info', 'Importação cancelada. Nenhum produto foi gravado.');
        return $this->redirect('/cadastros/produtos/importar');
    }

    /** Linhas recusadas (da prévia atual ou da última importação) para corrigir e reenviar. */
    public function relatorioErros(Request $req): Response
    {
        $res = Session::get(self::SESSAO_IMPORTACAO . '_resultado');
        $imp = Session::get(self::SESSAO_IMPORTACAO);
        $linhas = is_array($imp) ? ProdutosImportacao::relatorio(ProdutosImportacao::analisar(ProdutosImportacao::arquivo((string) $imp['token']))['linhas'])
            : (is_array($res) ? (array) $res['erros'] : []);
        return Csv::response('erros-importacao-produtos-' . date('Y-m-d') . '.csv', ['Linha da planilha', 'Código', 'Descrição', 'Erros'], $linhas);
    }

    // ------------------------------------------------------------------ cadastro

    public function novo(Request $req): Response
    {
        $p = ['tipo' => in_array($req->query('tipo'), ['PRODUTO', 'SERVICO'], true) ? $req->query('tipo') : 'PRODUTO', 'unidade' => 'UN', 'origem' => 0,
            'controla_estoque' => 1, 'versao' => null, 'categoria_id' => $req->int('categoria_id') ?: null];
        $fornecedores = [];
        $copiaDe = null;
        if (($origem = $req->int('copiar')) > 0) {
            $o = Repo::findOrFail('produtos', $origem, false);
            $p = array_merge($o, ['id' => null, 'codigo' => '', 'gtin' => null, 'nome' => mb_substr($o['nome'] . ' (cópia)', 0, 160), 'versao' => null]);
            $fornecedores = $this->fornecedoresDe($origem);
            $copiaDe = (string) $o['codigo'];
        }
        $sug = ProdutosCadastro::sugestoes($p['categoria_id'] ? (int) $p['categoria_id'] : null, (string) $p['tipo']);
        $p['codigo'] = $sug['codigo'];
        if ($copiaDe === null) {
            // Item novo herda o padrão fiscal da categoria (NCM, grupo/CFOP e unidade mais usados nela).
            $p['ncm'] = $sug['ncm'];
            $p['grupo_tributario_id'] = $sug['grupo_tributario_id'];
            $p['unidade'] = $sug['unidade'] ?? ($p['tipo'] === 'SERVICO' ? 'H' : 'UN');
        }
        return $this->form($p, $fornecedores, $copiaDe);
    }

    public function criar(Request $req): Response
    {
        $id = ProdutosCadastro::salvar(null, $req->post);
        $p = DB::one('SELECT codigo, tipo, categoria_id FROM produtos WHERE id = ?', [$id]) ?? [];
        if ($req->str('_depois') === 'novo') {
            $this->flash('success', sprintf('%s cadastrado. Pode cadastrar o próximo.', $p['codigo'] ?? 'Produto'));
            return $this->redirect(url('/cadastros/produtos/novo', ['tipo' => $p['tipo'] ?? null, 'categoria_id' => $p['categoria_id'] ?? null]));
        }
        $this->flash('success', 'Produto cadastrado.');
        return $this->redirect('/cadastros/produtos/' . $id);
    }

    public function editar(Request $req): Response
    {
        $id = (int) $req->param('id');
        return $this->form(Repo::findOrFail('produtos', $id, false), $this->fornecedoresDe($id));
    }

    public function atualizar(Request $req): Response
    {
        $id = (int) $req->param('id');
        ProdutosCadastro::salvar($id, $req->post, $req->int('versao'));
        $this->flash('success', 'Cadastro do produto atualizado.');
        return $this->redirect('/cadastros/produtos/' . $id);
    }

    public function ver(Request $req): Response
    {
        $id = (int) $req->param('id');
        $p = DB::one(
            'SELECT p.*, c.nome AS categoria_nome, g.nome AS grupo_nome, g.cfop_interno, g.cfop_interestadual, g.icms_cst, ui.nome AS inativado_por_nome, um.descricao AS unidade_nome, um.fracionavel AS unidade_fracionavel
             FROM produtos p LEFT JOIN categorias_produto c ON c.id = p.categoria_id LEFT JOIN grupos_tributarios g ON g.id = p.grupo_tributario_id
             LEFT JOIN usuarios ui ON ui.id = p.inativado_por LEFT JOIN unidades_medida um ON um.sigla = p.unidade WHERE p.id = ?',
            [$id]
        ) ?? $this->notFound();
        $custos = Auth::can('produtos.ver_custos');
        return $this->view('cadastros/produtos/show', [
            'title' => $p['nome'], 'p' => $p, 'custos' => $custos, 'f' => ProdutosFicha::dados($id, $custos), 'fornecedores' => $this->fornecedoresDe($id),
            'historico' => Historico::de('produtos', $id), 'podeEditar' => Auth::can('produtos.editar'), 'categorias' => Categorias::opcoes(true),
        ]);
    }

    public function inativar(Request $req): Response
    {
        $id = (int) $req->param('id');
        Repo::inativar('produtos', $id, $req->str('motivo'), isset($req->post['versao']) ? $req->int('versao') : null);
        $this->flash('success', 'Produto inativado. Ele continua nos documentos já emitidos, mas não aparece em novas vendas, compras e buscas.');
        return $this->redirect('/cadastros/produtos/' . $id);
    }

    public function reativar(Request $req): Response
    {
        $id = (int) $req->param('id');
        Repo::reativar('produtos', $id, $req->str('motivo'));
        $this->flash('success', 'Produto reativado: já aparece nas buscas de vendas e compras.');
        return $this->redirect('/cadastros/produtos/' . $id);
    }

    // ------------------------------------------------------------------ APIs (autocompletar, formulário)

    /** Autocompletar: /api/produtos?q=&deposito_id=&tabela_id=&tipo=PRODUTO|SERVICO&limit=&ids=&fornecedor_id=&data= */
    public function buscar(Request $req): Response
    {
        return $this->json(['items' => Produtos::buscar($req->query('q'), $this->opcoesBusca($req))]);
    }

    /** Leitor de código de barras: /api/produtos/codigo/{código interno ou EAN} */
    public function porCodigo(Request $req): Response
    {
        $codigo = trim($req->param('codigo'));
        $item = Produtos::porCodigo($codigo, $this->opcoesBusca($req));
        if ($item === null) {
            return $this->json(['ok' => false, 'error' => sprintf('Nenhum produto ativo com o código ou EAN "%s".', mb_substr($codigo, 0, 60))], 404);
        }
        return $this->json(['ok' => true, 'item' => $item]);
    }

    /** Sugestões do formulário: próximo código da série da categoria, NCM, grupo tributário e unidade. */
    public function sugestoes(Request $req): Response
    {
        return $this->json(['ok' => true] + ProdutosCadastro::sugestoes($req->int('categoria_id') ?: null, $req->query('tipo') === 'SERVICO' ? 'SERVICO' : 'PRODUTO'));
    }

    /** Calculadora de preço: ?custo=&margem=&preco= (texto pt-BR) → preço sugerido, margem real, markup e margem após impostos. */
    public function calcularPreco(Request $req): Response
    {
        $v = static fn (string $k, int $esc): ?int => ($t = $req->query($k)) !== '' ? Dec::parse($t, $esc) : null;
        return $this->json(['ok' => true] + ProdutosCadastro::calcularPreco($v('custo', 4), $v('margem', 4), $v('preco', 2)));
    }

    // ------------------------------------------------------------------ apoio

    /** @param array<string,mixed> $p @param list<array<string,mixed>> $fornecedores */
    private function form(array $p, array $fornecedores, ?string $copiaDe = null): Response
    {
        $unidades = DB::all('SELECT sigla, descricao, fracionavel, ativo FROM unidades_medida WHERE ativo = 1 OR sigla = ? ORDER BY sigla', [(string) ($p['unidade'] ?? '')]);
        return $this->view('cadastros/produtos/form', [
            'title' => !empty($p['id']) ? 'Editar ' . $p['nome'] : 'Novo produto', 'p' => $p, 'fornecedores' => $fornecedores, 'copiaDe' => $copiaDe,
            'unidades' => $unidades, 'categorias' => Categorias::opcoes(false, isset($p['categoria_id']) ? (int) $p['categoria_id'] : null),
            'grupos' => DB::all('SELECT id, nome, cfop_interno, ativo FROM grupos_tributarios WHERE ativo = 1 OR id = ? ORDER BY nome', [(int) ($p['grupo_tributario_id'] ?? 0)]),
            'custos' => Auth::can('produtos.ver_custos'), 'impostos' => Dec::e4(setting('vendas_aliquota_impostos', '0') ?: '0'),
        ]);
    }

    /** @return list<array<string,mixed>> */
    private function fornecedoresDe(int $produtoId): array
    {
        return DB::all(
            'SELECT pf.parceiro_id, p.nome AS parceiro_nome, pf.codigo_fornecedor, pf.ultimo_custo, pf.ultima_compra_em, pf.prazo_entrega_dias, pf.unidade_fornecedor, pf.fator_conversao
             FROM produtos_fornecedores pf JOIN parceiros p ON p.id = pf.parceiro_id WHERE pf.produto_id = ? ORDER BY pf.ultima_compra_em IS NULL, pf.ultima_compra_em DESC, p.nome',
            [$produtoId]
        );
    }

    /** @return array<string,string> */
    private function filtros(Request $req): array
    {
        $f = [];
        foreach (['q', 'tipo', 'categoria_id', 'estoque', 'filtro'] as $k) {
            $f[$k] = $req->query($k);
        }
        $f['situacao'] = in_array($req->query('situacao'), ['ativos', 'inativos', 'todos'], true) ? $req->query('situacao') : 'ativos';
        return $f;
    }

    /** @return array<string,string> */
    private function opcoesBusca(Request $req): array
    {
        $o = [];
        foreach (['deposito_id', 'tabela_id', 'tipo', 'limit', 'ids', 'fornecedor_id', 'data'] as $k) {
            $o[$k] = $req->query($k);
        }
        return $o;
    }
}

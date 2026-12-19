<?php

declare(strict_types=1);

namespace Erp\Http\Patrimonio;

use chillerlan\QRCode\QRCode;
use Erp\Core\Controller;
use Erp\Core\Csv;
use Erp\Core\DB;
use Erp\Core\Request;
use Erp\Core\Response;
use Erp\Domain\CentrosCusto;
use Erp\Domain\Patrimonio;
use Erp\Http\Lista;
use Erp\Platform\Auth;
use Erp\Platform\Empresa;
use Erp\Platform\Historico;
use Erp\Support\Dec;

/** Bens do patrimônio: lista, cadastro, ficha (depreciação, empréstimos, manutenções, remessas), baixa e etiqueta QR. */
final class BensController extends Controller
{
    private const SELECT = "b.*, cc.codigo AS cc_codigo, cc.nome AS cc_nome,
        (b.valor_aquisicao - b.depreciacao_acumulada) AS valor_contabil,
        (SELECT c.nome FROM emprestimos em JOIN colaboradores c ON c.id = em.colaborador_id WHERE em.bem_id = b.id AND em.devolvido_em IS NULL ORDER BY em.id DESC LIMIT 1) AS com_quem,
        (SELECT em.previsao_devolucao FROM emprestimos em WHERE em.bem_id = b.id AND em.devolvido_em IS NULL ORDER BY em.id DESC LIMIT 1) AS devolver_ate";

    public function index(Request $req): Response
    {
        [$where, $params, $f] = $this->filtros($req);
        $lista = Lista::paginar($req, 'FROM bens b LEFT JOIN centros_custo cc ON cc.id = b.centro_custo_id WHERE ' . $where, $params, self::SELECT, [
            'codigo' => 'b.codigo', 'nome' => 'b.nome', 'categoria' => 'b.categoria', 'local' => 'b.localizacao', 'status' => 'b.status',
            'contabil' => 'valor_contabil', 'aquisicao' => 'b.data_aquisicao',
        ], 'codigo');
        $r = DB::one(
            "SELECT COUNT(*) qtd, COALESCE(SUM(valor_aquisicao), 0) aquisicao, COALESCE(SUM(valor_aquisicao - depreciacao_acumulada), 0) contabil,
                    SUM(status = 'EMPRESTADO') emprestados, SUM(status = 'EM_MANUTENCAO') manutencao
             FROM bens WHERE empresa_id = ? AND status <> 'BAIXADO'",
            [Empresa::id()]
        ) ?? [];
        $atrasados = (int) DB::val(
            'SELECT COUNT(*) FROM emprestimos em JOIN bens b ON b.id = em.bem_id WHERE b.empresa_id = ? AND em.devolvido_em IS NULL AND em.previsao_devolucao < NOW()',
            [Empresa::id()]
        );
        return $this->view('patrimonio/bens/index', [
            'title' => 'Patrimônio', 'lista' => $lista, 'f' => $f, 'resumo' => $r + ['atrasados' => $atrasados],
            'centros' => CentrosCusto::opcoes(), 'locais' => DB::col('SELECT DISTINCT localizacao FROM bens WHERE empresa_id = ? AND localizacao IS NOT NULL ORDER BY localizacao', [Empresa::id()]),
            'podeEditar' => Auth::can('patrimonio.editar'),
        ]);
    }

    public function exportar(Request $req): Response
    {
        [$where, $params] = $this->filtros($req);
        $rows = DB::all('SELECT ' . self::SELECT . ' FROM bens b LEFT JOIN centros_custo cc ON cc.id = b.centro_custo_id WHERE ' . $where . ' ORDER BY b.codigo LIMIT 20000', $params);
        return Csv::response('patrimonio-' . date('Y-m-d') . '.csv',
            ['Código', 'Bem', 'Categoria', 'Marca', 'Modelo', 'Nº de série', 'Localização', 'Centro de custo', 'Situação', 'Com quem', 'Aquisição', 'Valor de aquisição',
                'Residual', 'Vida útil (meses)', 'Depreciação acumulada', 'Valor contábil'],
            (static function () use ($rows): \Generator {
                foreach ($rows as $b) {
                    yield [$b['codigo'], $b['nome'], Patrimonio::CATEGORIAS[$b['categoria']] ?? $b['categoria'], $b['marca'], $b['modelo'], $b['numero_serie'], $b['localizacao'],
                        trim(($b['cc_codigo'] ?? '') . ' ' . ($b['cc_nome'] ?? '')), Patrimonio::STATUS[$b['status']][0] ?? $b['status'], $b['com_quem'], d($b['data_aquisicao']),
                        money($b['valor_aquisicao'], false), money($b['valor_residual'], false), (int) $b['vida_util_meses'], money($b['depreciacao_acumulada'], false), money($b['valor_contabil'], false)];
                }
            })());
    }

    public function novo(Request $req): Response
    {
        return $this->form(['id' => null, 'categoria' => $req->query('categoria') !== '' && isset(Patrimonio::CATEGORIAS[$req->query('categoria')]) ? $req->query('categoria') : 'FERRAMENTA',
            'condicao' => 'NOVO', 'codigo' => '', 'data_aquisicao' => date('Y-m-d'), 'valor_residual' => '0.00']);
    }

    public function criar(Request $req): Response
    {
        $id = Patrimonio::salvarBem(null, $req->post);
        $this->flash('success', 'Bem cadastrado. Imprima a etiqueta com QR code para identificá-lo.');
        return $this->redirect($req->str('_depois') === 'novo' ? '/patrimonio/bens/novo' : '/patrimonio/bens/' . $id);
    }

    public function editar(Request $req): Response
    {
        $b = $this->carregar((int) $req->param('id'));
        if ($b['status'] === 'BAIXADO') {
            $this->flash('warning', 'Bem baixado não pode ser alterado.');
            return $this->redirect('/patrimonio/bens/' . (int) $b['id']);
        }
        return $this->form($b);
    }

    public function atualizar(Request $req): Response
    {
        $id = (int) $req->param('id');
        $this->carregar($id);
        Patrimonio::salvarBem($id, $req->post, $req->int('versao'));
        $this->flash('success', 'Cadastro do bem atualizado.');
        return $this->redirect('/patrimonio/bens/' . $id);
    }

    public function ver(Request $req): Response
    {
        $id = (int) $req->param('id');
        $b = $this->carregar($id);
        $emprestimos = DB::all(
            'SELECT em.*, c.nome AS colaborador, c.setor, u.nome AS entregue_por, r.nome AS recebido_por_nome FROM emprestimos em
             JOIN colaboradores c ON c.id = em.colaborador_id LEFT JOIN usuarios u ON u.id = em.criado_por LEFT JOIN usuarios r ON r.id = em.recebido_por
             WHERE em.bem_id = ? ORDER BY em.retirada_em DESC LIMIT 100',
            [$id]
        );
        $manutencoes = DB::all(
            'SELECT m.*, p.nome AS fornecedor FROM manutencoes m LEFT JOIN parceiros p ON p.id = m.fornecedor_id WHERE m.bem_id = ? ORDER BY m.data_inicio DESC, m.id DESC LIMIT 100',
            [$id]
        );
        $custoManut = array_sum(array_map(static fn (array $m): int => Dec::cents((string) $m['custo']), $manutencoes));
        $remessas = DB::all(
            "SELECT id, numero, serie, operacao, status, data_emissao, retorno_previsto, valor_total FROM nfes WHERE bem_id = ? AND empresa_id = ? ORDER BY id DESC LIMIT 50",
            [$id, Empresa::id()]
        );
        $recursos = DB::all('SELECT id, codigo, nome FROM producao_recursos WHERE bem_id = ? AND ativo = 1', [$id]);
        return $this->view('patrimonio/bens/show', [
            'title' => $b['codigo'] . ' — ' . $b['nome'], 'b' => $b, 'cron' => Patrimonio::cronograma($b),
            'emprestimos' => $emprestimos, 'manutencoes' => $manutencoes, 'custoManut' => $custoManut, 'remessas' => $remessas, 'recursos' => $recursos,
            'historico' => Historico::de('bens', $id), 'podeEditar' => Auth::can('patrimonio.editar'),
        ]);
    }

    public function baixar(Request $req): Response
    {
        $id = (int) $req->param('id');
        $this->carregar($id);
        Patrimonio::baixar($id, $req->str('motivo'), $req->str('data_baixa') ?: null, $req->int('versao') ?: null);
        $this->flash('success', 'Bem baixado do patrimônio. Ele sai da depreciação e não pode mais ser emprestado.');
        return $this->redirect('/patrimonio/bens/' . $id);
    }

    /** Etiquetas com QR code (uma: /patrimonio/bens/{id}/etiqueta; várias: /patrimonio/etiquetas?ids=1,2,3). */
    public function etiquetas(Request $req): Response
    {
        $ids = $req->param('id') !== '' ? [(int) $req->param('id')] : array_values(array_unique(array_filter(array_map('intval', explode(',', $req->query('ids'))))));
        $ids = array_slice($ids, 0, 200);
        if (!$ids) {
            $this->flash('warning', 'Selecione ao menos um bem para imprimir etiquetas.');
            return $this->redirect('/patrimonio');
        }
        $bens = DB::all('SELECT b.id, b.codigo, b.nome, b.localizacao, b.numero_serie, b.categoria FROM bens b WHERE b.empresa_id = ? AND b.id IN (' . DB::in($ids) . ') ORDER BY b.codigo',
            array_merge([Empresa::id()], $ids));
        if (!$bens) {
            return $this->notFound();
        }
        foreach ($bens as &$x) {
            $x['url'] = abs_url('/patrimonio/bens/' . (int) $x['id']);
            $x['qr'] = (new QRCode())->render($x['url']);
        }
        unset($x);
        return $this->view('patrimonio/bens/etiquetas', ['title' => count($bens) === 1 ? 'Etiqueta ' . $bens[0]['codigo'] : 'Etiquetas patrimoniais', 'bens' => $bens,
            'voltar' => count($bens) === 1 ? '/patrimonio/bens/' . (int) $bens[0]['id'] : '/patrimonio']);
    }

    /** @return array{0:string,1:list<mixed>,2:array<string,string>} */
    private function filtros(Request $req): array
    {
        $f = [
            'q' => trim($req->query('q')), 'categoria' => isset(Patrimonio::CATEGORIAS[$req->query('categoria')]) ? $req->query('categoria') : '',
            'status' => in_array($req->query('status', 'ativos'), ['ativos', 'todos', 'DISPONIVEL', 'EMPRESTADO', 'EM_MANUTENCAO', 'BAIXADO'], true) ? $req->query('status', 'ativos') : 'ativos',
            'centro' => ctype_digit($req->query('centro')) ? $req->query('centro') : '', 'local' => mb_substr(trim($req->query('local')), 0, 80),
            'filtro' => in_array($req->query('filtro'), ['atrasados', 'demo'], true) ? $req->query('filtro') : '',
        ];
        $w = ['b.empresa_id = ?'];
        $p = [Empresa::id()];
        if ($f['q'] !== '') {
            $w[] = '(b.codigo LIKE ? OR b.nome LIKE ? OR b.marca LIKE ? OR b.modelo LIKE ? OR b.numero_serie LIKE ? OR b.localizacao LIKE ?)';
            array_push($p, ...array_fill(0, 6, Lista::like($f['q'])));
        }
        if ($f['categoria'] !== '') {
            $w[] = 'b.categoria = ?';
            $p[] = $f['categoria'];
        }
        if ($f['status'] === 'ativos') {
            $w[] = "b.status <> 'BAIXADO'";
        } elseif ($f['status'] !== 'todos') {
            $w[] = 'b.status = ?';
            $p[] = $f['status'];
        }
        if ($f['centro'] !== '') {
            $w[] = 'b.centro_custo_id = ?';
            $p[] = (int) $f['centro'];
        }
        if ($f['local'] !== '') {
            $w[] = 'b.localizacao = ?';
            $p[] = $f['local'];
        }
        if ($f['filtro'] === 'atrasados') {
            $w[] = 'EXISTS (SELECT 1 FROM emprestimos em WHERE em.bem_id = b.id AND em.devolvido_em IS NULL AND em.previsao_devolucao < NOW())';
        } elseif ($f['filtro'] === 'demo') {
            $w[] = 'b.demo = 1';
        }
        return [implode(' AND ', $w), $p, $f];
    }

    /** @return array<string,mixed> */
    private function carregar(int $id): array
    {
        return DB::one(
            'SELECT b.*, cc.codigo AS cc_codigo, cc.nome AS cc_nome, f.nome AS fornecedor_nome FROM bens b
             LEFT JOIN centros_custo cc ON cc.id = b.centro_custo_id LEFT JOIN parceiros f ON f.id = b.fornecedor_id
             WHERE b.id = ? AND b.empresa_id = ?',
            [$id, Empresa::id()]
        ) ?? $this->notFound();
    }

    /** @param array<string,mixed> $b */
    private function form(array $b): Response
    {
        return $this->view('patrimonio/bens/form', [
            'title' => !empty($b['id']) ? 'Editar ' . $b['codigo'] : 'Novo bem', 'b' => $b, 'centros' => CentrosCusto::opcoes(),
            'sugestaoCodigo' => Patrimonio::proximoCodigo(),
            'locais' => DB::col('SELECT DISTINCT localizacao FROM bens WHERE empresa_id = ? AND localizacao IS NOT NULL ORDER BY localizacao', [Empresa::id()]),
            'depreciado' => !empty($b['id']) && Dec::cents((string) $b['depreciacao_acumulada']) > 0,
        ]);
    }
}

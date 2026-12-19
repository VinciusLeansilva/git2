<?php

declare(strict_types=1);

namespace Erp\Http\Producao;

use Erp\Core\Controller;
use Erp\Core\DB;
use Erp\Core\Request;
use Erp\Core\Response;
use Erp\Domain\CentrosCusto;
use Erp\Domain\Producao\Calendario;
use Erp\Domain\Producao\Programacao;
use Erp\Domain\Producao\Recursos;
use Erp\Http\Lista;
use Erp\Platform\Auth;
use Erp\Platform\Empresa;
use Erp\Platform\Historico;
use Erp\Platform\Repo;

/** Máquinas, postos e terceiros: cadastro, custo-hora (com memória de cálculo) e ocupação da semana. */
final class RecursosController extends Controller
{
    public function index(Request $req): Response
    {
        $where = ['r.empresa_id = ?'];
        $params = [Empresa::id()];
        $sit = $req->query('situacao', 'ativos');
        if ($sit === 'ativos') {
            $where[] = 'r.ativo = 1';
        } elseif ($sit === 'inativos') {
            $where[] = 'r.ativo = 0';
        }
        if (isset(Recursos::TIPOS[$req->query('tipo')])) {
            $where[] = 'r.tipo = ?';
            $params[] = $req->query('tipo');
        }
        if (($cc = (int) $req->query('centro')) > 0) {
            $where[] = 'r.centro_custo_id = ?';
            $params[] = $cc;
        }
        if (($q = trim($req->query('q'))) !== '') {
            $where[] = '(r.codigo LIKE ? OR r.nome LIKE ? OR b.codigo LIKE ?)';
            array_push($params, Lista::like($q), Lista::like($q), Lista::like($q));
        }
        $lista = Lista::paginar(
            $req,
            'FROM producao_recursos r LEFT JOIN centros_custo cc ON cc.id = r.centro_custo_id LEFT JOIN bens b ON b.id = r.bem_id WHERE ' . implode(' AND ', $where),
            $params,
            'r.*, cc.codigo AS cc_codigo, cc.nome AS cc_nome, b.codigo AS bem_codigo, b.status AS bem_status',
            ['codigo' => 'r.codigo', 'nome' => 'r.nome', 'tipo' => 'r.tipo', 'custo' => 'r.custo_hora', 'centro' => 'cc.codigo'],
            'codigo'
        );
        $segunda = Calendario::segunda(date('Y-m-d'));
        $carga = Programacao::carga($segunda);
        foreach ($lista['rows'] as &$r) {
            $r['indisponivel'] = Recursos::indisponivel($r);
            $r['carga'] = $carga[(int) $r['id']] ?? null;
        }
        unset($r);
        return $this->view('producao/recursos/index', [
            'title' => 'Máquinas e recursos', 'lista' => $lista, 'segunda' => $segunda,
            'f' => ['q' => $req->query('q'), 'situacao' => $sit, 'tipo' => $req->query('tipo'), 'centro' => $req->query('centro')],
            'centros' => array_column(CentrosCusto::opcoes(), 'nome', 'id'),
            'verCustos' => Auth::can('producao.custos'), 'podeEditar' => Auth::can('producao.editar'),
        ]);
    }

    public function novo(Request $req): Response
    {
        return $this->form(['tipo' => 'MAQUINA', 'capacidade_min_dia' => 480, 'dias_trabalho' => '12345', 'custo_hora' => '0.00', 'versao' => null]);
    }

    public function criar(Request $req): Response
    {
        $id = Recursos::salvar(null, $req->post);
        $this->flash('success', 'Recurso cadastrado.');
        return $this->redirect('/producao/recursos/' . $id);
    }

    public function editar(Request $req): Response
    {
        return $this->form(Repo::findOrFail('producao_recursos', (int) $req->param('id')));
    }

    public function atualizar(Request $req): Response
    {
        $id = (int) $req->param('id');
        Recursos::salvar($id, $req->post, $req->int('versao'));
        $this->flash('success', 'Recurso atualizado.');
        return $this->redirect('/producao/recursos/' . $id);
    }

    public function ver(Request $req): Response
    {
        $id = (int) $req->param('id');
        $r = DB::one(
            'SELECT r.*, cc.codigo AS cc_codigo, cc.nome AS cc_nome, b.codigo AS bem_codigo, b.nome AS bem_nome, b.status AS bem_status, f.nome AS fornecedor_nome
             FROM producao_recursos r LEFT JOIN centros_custo cc ON cc.id = r.centro_custo_id LEFT JOIN bens b ON b.id = r.bem_id LEFT JOIN parceiros f ON f.id = r.fornecedor_id
             WHERE r.id = ? AND r.empresa_id = ?',
            [$id, Empresa::id()]
        ) ?? $this->notFound();
        $r['indisponivel'] = Recursos::indisponivel($r);
        $verCustos = Auth::can('producao.custos');
        $segunda = Calendario::segunda($req->query('semana', date('Y-m-d')) ?: date('Y-m-d'));
        $carga = Programacao::carga($segunda)[$id] ?? null;
        return $this->view('producao/recursos/show', [
            'title' => $r['nome'], 'r' => $r, 'verCustos' => $verCustos, 'podeEditar' => Auth::can('producao.editar'),
            'sugestao' => $verCustos && $r['tipo'] !== 'TERCEIRO' ? Recursos::sugestaoCustoHora($id) : null,
            'carga' => $carga, 'segunda' => $segunda,
            'proximas' => Programacao::etapasNoPeriodo(date('Y-m-d'), Calendario::somar(date('Y-m-d'), 60), $id),
            'historico' => Historico::de('producao_recursos', $id),
        ]);
    }

    public function adotar(Request $req): Response
    {
        $id = (int) $req->param('id');
        Repo::findOrFail('producao_recursos', $id);
        $v = Recursos::adotarSugestao($id, $req->int('versao') ?: null);
        $this->flash('success', 'Custo-hora atualizado para ' . money($v) . ' pela sugestão calculada.');
        return $this->redirect('/producao/recursos/' . $id);
    }

    public function inativar(Request $req): Response
    {
        $id = (int) $req->param('id');
        Repo::findOrFail('producao_recursos', $id);
        Repo::inativar('producao_recursos', $id, $req->str('motivo'));
        $this->flash('success', 'Recurso inativado. Ele deixa de aparecer para novas programações.');
        return $this->redirect('/producao/recursos/' . $id);
    }

    public function reativar(Request $req): Response
    {
        $id = (int) $req->param('id');
        Repo::findOrFail('producao_recursos', $id);
        Repo::reativar('producao_recursos', $id, $req->str('motivo'));
        $this->flash('success', 'Recurso reativado.');
        return $this->redirect('/producao/recursos/' . $id);
    }

    /** @param array<string,mixed> $r */
    private function form(array $r): Response
    {
        $novo = empty($r['id']);
        return $this->view('producao/recursos/form', [
            'title' => $novo ? 'Novo recurso' : 'Editar ' . $r['nome'], 'r' => $r, 'novo' => $novo,
            'centros' => CentrosCusto::opcoes(),
            'bens' => DB::all("SELECT id, codigo, nome, status FROM bens WHERE empresa_id = ? AND status <> 'BAIXADO' ORDER BY codigo", [Empresa::id()]),
            'fornecedores' => DB::all('SELECT id, nome FROM parceiros WHERE fornecedor = 1 AND ativo = 1 ORDER BY nome LIMIT 500'),
            'verCustos' => Auth::can('producao.custos'),
        ]);
    }
}

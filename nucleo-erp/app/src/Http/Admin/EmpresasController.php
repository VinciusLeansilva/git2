<?php

declare(strict_types=1);

namespace Erp\Http\Admin;

use Erp\Core\Controller;
use Erp\Core\DB;
use Erp\Core\Request;
use Erp\Core\Response;
use Erp\Domain\Empresas;
use Erp\Platform\Historico;

/** Empresa (matriz), filiais e unidades de negócio: dados cadastrais e do emitente da NF-e. */
final class EmpresasController extends Controller
{
    public function index(Request $req): Response
    {
        $rows = DB::all(
            "SELECT e.*, p.nome AS matriz_nome,
                    (SELECT COUNT(*) FROM usuarios_empresas ue JOIN usuarios u ON u.id = ue.usuario_id AND u.ativo = 1 WHERE ue.empresa_id = e.id) AS usuarios
               FROM empresas_unidades e LEFT JOIN empresas_unidades p ON p.id = e.parent_id
              ORDER BY COALESCE(e.parent_id, e.id), e.tipo = 'UNIDADE_NEGOCIO', e.tipo <> 'EMPRESA', e.ativo DESC, e.nome"
        );
        foreach ($rows as &$r) {
            $r['pendencias'] = Empresas::pendenciasNfe($r);
        }
        unset($r);
        return $this->view('admin/empresas/index', [
            'title' => 'Empresas e filiais', 'rows' => $rows,
            'todasUsuarios' => (int) DB::val('SELECT COUNT(*) FROM usuarios WHERE ativo = 1 AND todas_empresas = 1'),
        ]);
    }

    public function novo(Request $req): Response
    {
        $tipo = in_array($req->query('tipo'), ['FILIAL', 'UNIDADE_NEGOCIO'], true) ? $req->query('tipo') : 'FILIAL';
        return $this->form(['tipo' => $tipo, 'parent_id' => $req->int('parent_id') ?: null, 'versao' => null]);
    }

    public function criar(Request $req): Response
    {
        $id = Empresas::salvar(null, $req->post);
        $this->flash('success', 'Cadastrada. Libere o acesso das pessoas que vão trabalhar nela em Administração › Usuários.');
        return $this->redirect('/admin/empresas/' . $id);
    }

    public function editar(Request $req): Response
    {
        return $this->form(Empresas::find((int) $req->param('id')));
    }

    public function atualizar(Request $req): Response
    {
        $id = (int) $req->param('id');
        Empresas::salvar($id, $req->post, $req->int('versao'));
        $this->flash('success', 'Dados salvos. Eles já saem nos próximos documentos e notas.');
        return $this->redirect('/admin/empresas/' . $id);
    }

    public function inativar(Request $req): Response
    {
        $id = (int) $req->param('id');
        Empresas::inativar($id, $req->str('motivo'));
        $this->flash('success', 'Inativada. Ela some da troca de empresa e das novas operações; o histórico continua.');
        return $this->redirect('/admin/empresas/' . $id);
    }

    public function reativar(Request $req): Response
    {
        $id = (int) $req->param('id');
        Empresas::reativar($id, $req->str('motivo'));
        $this->flash('success', 'Reativada.');
        return $this->redirect('/admin/empresas/' . $id);
    }

    /** @param array<string,mixed> $emp */
    private function form(array $emp): Response
    {
        $id = (int) ($emp['id'] ?? 0);
        return $this->view('admin/empresas/form', [
            'title' => $id ? (string) $emp['nome'] : 'Nova ' . mb_strtolower(Empresas::TIPOS[$emp['tipo']]),
            'emp' => $emp,
            'matrizes' => DB::all("SELECT id, nome FROM empresas_unidades WHERE tipo = 'EMPRESA' AND ativo = 1 ORDER BY nome"),
            'pendencias' => $id ? Empresas::pendenciasNfe($emp) : [],
            'filhas' => $id ? DB::all('SELECT id, tipo, nome, ativo FROM empresas_unidades WHERE parent_id = ? ORDER BY tipo, nome', [$id]) : [],
            'usuarios' => $id ? DB::all('SELECT u.id, u.nome, p.nome AS perfil FROM usuarios_empresas ue JOIN usuarios u ON u.id = ue.usuario_id AND u.ativo = 1
                                          JOIN perfis p ON p.codigo = u.perfil WHERE ue.empresa_id = ? ORDER BY u.nome LIMIT 100', [$id]) : [],
            'historico' => $id ? Historico::de('empresas_unidades', $id) : [],
        ]);
    }
}

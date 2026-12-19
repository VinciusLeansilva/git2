<?php

declare(strict_types=1);

namespace Erp\Http\Admin;

use Erp\Core\Controller;
use Erp\Core\DB;
use Erp\Core\Request;
use Erp\Core\Response;
use Erp\Domain\Usuarios;
use Erp\Platform\Historico;
use Erp\Platform\Perfis;
use Erp\Platform\Perms;

/** Perfis de acesso e a matriz de permissões. */
final class PerfisController extends Controller
{
    public function index(Request $req): Response
    {
        $ator = Usuarios::permsAtor();
        $total = count(Perms::todas());
        $perfis = [];
        foreach (Perfis::todos() as $p) {
            $exp = Usuarios::expandir($p['permissoes']);
            $p['qtd'] = in_array('*', $exp, true) ? $total : count($exp);
            $p['editavel'] = Usuarios::cobre($ator, $p['permissoes']);
            $p['inativos'] = (int) DB::val('SELECT COUNT(*) FROM usuarios WHERE perfil = ? AND ativo = 0', [$p['codigo']]);
            $perfis[] = $p;
        }
        return $this->view('admin/perfis/index', ['title' => 'Perfis de acesso', 'perfis' => $perfis, 'total' => $total]);
    }

    public function novo(Request $req): Response
    {
        $base = $req->query('base');
        $perms = [];
        if ($base !== '' && preg_match('/^[A-Z][A-Z0-9_]{1,39}$/', $base) && DB::val('SELECT 1 FROM perfis WHERE codigo = ?', [$base])) {
            $perms = Usuarios::expandir(Usuarios::perfil($base)['permissoes']);
        }
        return $this->form(['codigo' => null, 'nome' => '', 'descricao' => '', 'permissoes' => $perms, 'sistema' => 0, 'versao' => null]);
    }

    public function criar(Request $req): Response
    {
        $codigo = Usuarios::salvarPerfil(null, $req->post);
        $this->flash('success', 'Perfil criado. Agora é só escolhê-lo no cadastro dos usuários.');
        return $this->redirect('/admin/perfis/' . $codigo);
    }

    public function editar(Request $req): Response
    {
        return $this->form(Usuarios::perfil($req->param('codigo')));
    }

    public function atualizar(Request $req): Response
    {
        $codigo = $req->param('codigo');
        Usuarios::salvarPerfil($codigo, $req->post, $req->int('versao'));
        $this->flash('success', 'Perfil salvo. Quem usa este perfil já trabalha com as novas permissões no próximo clique.');
        return $this->redirect('/admin/perfis/' . $codigo);
    }

    public function duplicar(Request $req): Response
    {
        $codigo = Usuarios::duplicarPerfil($req->param('codigo'));
        $this->flash('success', 'Cópia criada. Ajuste o nome e as permissões.');
        return $this->redirect('/admin/perfis/' . $codigo);
    }

    public function excluir(Request $req): Response
    {
        Usuarios::excluirPerfil($req->param('codigo'), $req->str('motivo'));
        $this->flash('success', 'Perfil removido.');
        return $this->redirect('/admin/perfis');
    }

    /** @param array<string,mixed> $p */
    private function form(array $p): Response
    {
        $ator = Usuarios::permsAtor();
        $codigo = $p['codigo'] ?? null;
        return $this->view('admin/perfis/form', [
            'title' => $codigo ? 'Perfil ' . $p['nome'] : 'Novo perfil',
            'p' => $p,
            'marcadas' => Usuarios::expandir($p['permissoes']),
            'concedivel' => array_fill_keys(array_values(array_filter(Perms::todas(), static fn (string $k): bool => Usuarios::cobre($ator, [$k]))), true),
            'editavel' => !$codigo || Usuarios::cobre($ator, $p['permissoes']),
            'usuarios' => $codigo ? DB::all('SELECT id, nome, email, ativo FROM usuarios WHERE perfil = ? ORDER BY ativo DESC, nome LIMIT 200', [$codigo]) : [],
            'historico' => $codigo ? Historico::de('perfis', (string) $codigo) : [],
        ]);
    }
}

<?php

declare(strict_types=1);

namespace Erp\Http\Admin;

use Erp\Core\Controller;
use Erp\Core\Csv;
use Erp\Core\DB;
use Erp\Core\Request;
use Erp\Core\Response;
use Erp\Core\Session;
use Erp\Domain\Usuarios;
use Erp\Http\Lista;
use Erp\Platform\Auth;
use Erp\Platform\Empresa;
use Erp\Platform\Historico;
use Erp\Platform\Perfis;

/** Usuários: quem entra no sistema, com qual perfil e em quais empresas. */
final class UsuariosController extends Controller
{
    public const ACOES_ACESSO = ['LOGIN', 'LOGOUT', 'LOGIN_FALHOU', 'BLOQUEIO_LOGIN', '2FA_FALHOU', 'TROCAR_SENHA', 'ATIVAR_2FA', 'DESATIVAR_2FA', 'RESETAR_2FA', 'REDEFINIR_SENHA', 'DESBLOQUEAR'];

    public function index(Request $req): Response
    {
        [$where, $params] = $this->filtros($req);
        $select = "u.id, u.nome, u.email, u.perfil, u.ativo, u.todas_empresas, u.ultimo_login_em, u.ultimo_login_ip, u.bloqueado_ate, u.deve_trocar_senha,
                   u.falhas_login, (u.totp_secret IS NOT NULL) AS tem_2fa, p.nome AS perfil_nome,
                   (SELECT GROUP_CONCAT(e.nome ORDER BY e.nome SEPARATOR ', ') FROM usuarios_empresas ue JOIN empresas_unidades e ON e.id = ue.empresa_id WHERE ue.usuario_id = u.id) AS empresas";
        $lista = Lista::paginar($req, 'FROM usuarios u JOIN perfis p ON p.codigo = u.perfil WHERE ' . $where, $params, $select, [
            'nome' => 'u.nome', 'perfil' => 'p.nome', 'acesso' => 'u.ultimo_login_em', 'criado' => 'u.criado_em',
        ], 'nome');
        $totais = DB::one('SELECT COUNT(*) AS total, COALESCE(SUM(ativo), 0) AS ativos,
                                  COALESCE(SUM(ativo = 1 AND bloqueado_ate > NOW()), 0) AS bloqueados,
                                  COALESCE(SUM(ativo = 1 AND totp_secret IS NULL), 0) AS sem_2fa,
                                  COALESCE(SUM(ativo = 1 AND todas_empresas = 0 AND NOT EXISTS (SELECT 1 FROM usuarios_empresas ue WHERE ue.usuario_id = usuarios.id)), 0) AS sem_empresa
                             FROM usuarios') ?? [];
        return $this->view('admin/usuarios/index', [
            'title' => 'Usuários', 'lista' => $lista, 'totais' => $totais, 'perfis' => Perfis::opcoes(),
            'f' => ['q' => $req->query('q'), 'perfil' => $req->query('perfil'), 'situacao' => $req->query('situacao', 'ativos')],
        ]);
    }

    public function exportar(Request $req): Response
    {
        [$where, $params] = $this->filtros($req);
        $rows = DB::all(
            "SELECT u.*, (u.totp_secret IS NOT NULL) AS tem_2fa, p.nome AS perfil_nome,
                    (SELECT GROUP_CONCAT(e.nome ORDER BY e.nome SEPARATOR ', ') FROM usuarios_empresas ue JOIN empresas_unidades e ON e.id = ue.empresa_id WHERE ue.usuario_id = u.id) AS empresas
               FROM usuarios u JOIN perfis p ON p.codigo = u.perfil WHERE $where ORDER BY u.nome LIMIT 5000",
            $params
        );
        return Csv::response('usuarios-' . date('Y-m-d') . '.csv',
            ['Código', 'Nome', 'E-mail', 'Perfil', 'Empresas', 'Último acesso', 'IP do último acesso', '2 etapas', 'Situação', 'Comissão %', 'Desconto máx. %'],
            (static function () use ($rows): \Generator {
                foreach ($rows as $r) {
                    yield [$r['id'], $r['nome'], $r['email'], $r['perfil_nome'], (int) $r['todas_empresas'] ? 'Todas' : (string) $r['empresas'],
                        dt($r['ultimo_login_em']), $r['ultimo_login_ip'], (int) $r['tem_2fa'] ? 'Sim' : 'Não', (int) $r['ativo'] ? 'Ativo' : 'Inativo',
                        pct($r['comissao_percentual']), $r['desconto_max_percentual'] !== null ? pct($r['desconto_max_percentual']) : 'Padrão'];
                }
            })());
    }

    public function novo(Request $req): Response
    {
        $empresas = Empresa::acessiveis();
        return $this->form([
            'perfil' => $req->query('perfil') !== '' ? $req->query('perfil') : 'VENDEDOR', 'todas_empresas' => 0,
            'empresas' => count($empresas) === 1 ? [(int) $empresas[0]['id']] : [], 'comissao_percentual' => null, 'versao' => null,
        ]);
    }

    public function criar(Request $req): Response
    {
        $r = Usuarios::criar($req->post);
        Session::flash('senha_provisoria', ['id' => $r['id'], 'senha' => $r['senha'], 'novo' => true]);
        $this->flash('success', 'Usuário criado. O acesso foi enviado por e-mail; a senha provisória aparece abaixo só desta vez.');
        return $this->redirect('/admin/usuarios/' . $r['id']);
    }

    public function ver(Request $req): Response
    {
        $id = (int) $req->param('id');
        $u = DB::one(
            'SELECT u.*, (u.totp_secret IS NOT NULL) AS tem_2fa, p.nome AS perfil_nome, p.permissoes AS perfil_permissoes, cc.codigo AS cc_codigo, cc.nome AS cc_nome,
                    ui.nome AS inativado_por_nome, uc.nome AS criado_por_nome
               FROM usuarios u JOIN perfis p ON p.codigo = u.perfil LEFT JOIN centros_custo cc ON cc.id = u.centro_custo_id
               LEFT JOIN usuarios ui ON ui.id = u.inativado_por LEFT JOIN usuarios uc ON uc.id = u.criado_por WHERE u.id = ?',
            [$id]
        ) ?? $this->notFound();
        unset($u['senha_hash'], $u['totp_secret']);
        $acessos = DB::all(
            "SELECT id, acao, ip, user_agent, motivo, usuario_nome, criado_em FROM audit_logs WHERE tabela = 'usuarios' AND registro_id = ?
               AND acao IN (" . DB::in(self::ACOES_ACESSO) . ') ORDER BY id DESC LIMIT 40',
            array_merge([(string) $id], self::ACOES_ACESSO)
        );
        $acoesFeitas = DB::all(
            'SELECT id, tabela, registro_id, acao, motivo, ip, criado_em FROM audit_logs WHERE usuario_id = ? ORDER BY id DESC LIMIT 30',
            [$id]
        );
        $historico = array_values(array_filter(Historico::de('usuarios', $id, 80), static fn (array $h): bool => !in_array($h['acao'], ['LOGIN', 'LOGOUT'], true)));
        $perms = json_decode((string) $u['perfil_permissoes'], true) ?: [];
        return $this->view('admin/usuarios/show', [
            'title' => $u['nome'], 'u' => $u, 'acessos' => $acessos, 'acoesFeitas' => $acoesFeitas, 'historico' => $historico,
            'empresas' => DB::all('SELECT e.id, e.nome, e.tipo FROM usuarios_empresas ue JOIN empresas_unidades e ON e.id = ue.empresa_id WHERE ue.usuario_id = ? ORDER BY e.nome', [$id]),
            'perms' => Usuarios::expandir(array_map('strval', $perms)),
            'podeAlterar' => $id === Auth::id() || Usuarios::cobre(Usuarios::permsAtor(), array_map('strval', $perms)),
            'proprio' => $id === Auth::id(),
            'senhaProvisoria' => ($s = Session::getFlash('senha_provisoria')) && (int) ($s['id'] ?? 0) === $id ? $s : null,
            'emailFila' => DB::one("SELECT status, created_at, sent_at, last_error FROM email_queue WHERE to_email = ? AND kind = 'usuario_acesso' ORDER BY id DESC LIMIT 1", [(string) $u['email']]),
        ]);
    }

    public function editar(Request $req): Response
    {
        $u = Usuarios::alvo((int) $req->param('id'));
        $u['empresas'] = Usuarios::empresasDe((int) $u['id']);
        return $this->form($u);
    }

    public function atualizar(Request $req): Response
    {
        $id = (int) $req->param('id');
        Usuarios::atualizar($id, $req->post, $req->int('versao'));
        $this->flash('success', 'Usuário atualizado. As mudanças de perfil e de empresas valem a partir do próximo clique dele.');
        return $this->redirect('/admin/usuarios/' . $id);
    }

    public function inativar(Request $req): Response
    {
        $id = (int) $req->param('id');
        Usuarios::inativar($id, $req->str('motivo'));
        $this->flash('success', 'Usuário inativado. A sessão dele foi encerrada e ele não consegue mais entrar.');
        return $this->redirect('/admin/usuarios/' . $id);
    }

    public function reativar(Request $req): Response
    {
        $id = (int) $req->param('id');
        Usuarios::reativar($id, $req->str('motivo'));
        $this->flash('success', 'Usuário reativado.');
        return $this->redirect('/admin/usuarios/' . $id);
    }

    public function desbloquear(Request $req): Response
    {
        $id = (int) $req->param('id');
        Usuarios::desbloquear($id);
        $this->flash('success', 'Acesso desbloqueado. As tentativas erradas foram zeradas.');
        return $this->redirect('/admin/usuarios/' . $id);
    }

    public function resetar2fa(Request $req): Response
    {
        $id = (int) $req->param('id');
        Usuarios::resetar2fa($id, $req->str('motivo'));
        $this->flash('success', 'Verificação em duas etapas removida. O usuário foi avisado por e-mail e pode ativá-la de novo em Minha conta.');
        return $this->redirect('/admin/usuarios/' . $id);
    }

    public function redefinirSenha(Request $req): Response
    {
        $id = (int) $req->param('id');
        $r = Usuarios::redefinirSenha($id, $req->str('motivo'));
        Session::flash('senha_provisoria', ['id' => $id, 'senha' => $r['senha'], 'novo' => false]);
        $this->flash('success', 'Nova senha provisória gerada e enviada por e-mail. As sessões abertas do usuário foram encerradas.');
        return $this->redirect('/admin/usuarios/' . $id);
    }

    /** @return array{0:string,1:list<mixed>} */
    private function filtros(Request $req): array
    {
        $where = ['1 = 1'];
        $params = [];
        $sit = $req->query('situacao', 'ativos');
        $mapa = [
            'ativos' => 'u.ativo = 1', 'inativos' => 'u.ativo = 0', 'bloqueados' => 'u.ativo = 1 AND u.bloqueado_ate > NOW()',
            'sem_2fa' => 'u.ativo = 1 AND u.totp_secret IS NULL', 'troca_senha' => 'u.ativo = 1 AND u.deve_trocar_senha = 1',
            'sem_empresa' => 'u.ativo = 1 AND u.todas_empresas = 0 AND NOT EXISTS (SELECT 1 FROM usuarios_empresas ue WHERE ue.usuario_id = u.id)',
        ];
        if (isset($mapa[$sit])) {
            $where[] = $mapa[$sit];
        }
        if (($q = trim($req->query('q'))) !== '') {
            $where[] = '(u.nome LIKE ? OR u.email LIKE ?)';
            array_push($params, Lista::like($q), Lista::like($q));
        }
        if (($perfil = $req->query('perfil')) !== '' && preg_match('/^[A-Z][A-Z0-9_]{1,39}$/', $perfil)) {
            $where[] = 'u.perfil = ?';
            $params[] = $perfil;
        }
        return [implode(' AND ', $where), $params];
    }

    /** @param array<string,mixed> $u */
    private function form(array $u): Response
    {
        $raizes = array_values(array_unique(array_map(static fn (array $e): int => Empresa::raiz((int) $e['id']), Empresa::acessiveis())));
        $centros = $raizes ? DB::all('SELECT id, codigo, nome FROM centros_custo WHERE ativo = 1 AND empresa_id IN (' . DB::in($raizes) . ') ORDER BY codigo', $raizes) : [];
        $perfis = [];
        $ator = Usuarios::permsAtor();
        foreach (Perfis::todos() as $p) {
            $perfis[] = $p + ['permitido' => Usuarios::cobre($ator, $p['permissoes'])];
        }
        return $this->view('admin/usuarios/form', [
            'title' => !empty($u['id']) ? 'Editar ' . $u['nome'] : 'Novo usuário', 'u' => $u, 'perfis' => $perfis,
            'empresas' => Empresa::acessiveis(), 'centros' => $centros, 'proprio' => !empty($u['id']) && (int) $u['id'] === Auth::id(),
            'podeTodas' => Auth::isAdmin() || (int) (Auth::user()['todas_empresas'] ?? 0) === 1,
        ]);
    }
}

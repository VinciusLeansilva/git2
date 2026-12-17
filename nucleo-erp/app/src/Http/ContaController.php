<?php

declare(strict_types=1);

namespace Erp\Http;

use chillerlan\QRCode\QRCode;
use Erp\Core\Controller;
use Erp\Core\Crypto;
use Erp\Core\DB;
use Erp\Core\Request;
use Erp\Core\Response;
use Erp\Core\Session;
use Erp\Core\Settings;
use Erp\Core\Totp;
use Erp\Platform\Audit;
use Erp\Platform\Auth;
use Erp\Platform\Empresa;
use Erp\Platform\Notificacoes;

final class ContaController extends Controller
{
    public function show(Request $req): Response
    {
        $u = (array) Auth::user();
        $acessos = DB::all(
            "SELECT acao, ip, user_agent, criado_em FROM audit_logs WHERE tabela = 'usuarios' AND registro_id = ?
               AND acao IN ('LOGIN','LOGIN_FALHOU','BLOQUEIO_LOGIN','2FA_FALHOU','TROCAR_SENHA','ATIVAR_2FA','DESATIVAR_2FA')
             ORDER BY id DESC LIMIT 12",
            [(string) $u['id']]
        );
        $row = DB::one('SELECT telefone, senha_alterada_em FROM usuarios WHERE id = ?', [(int) $u['id']]);
        return $this->view('conta/index', ['title' => 'Minha conta', 'u' => $u, 'row' => $row, 'acessos' => $acessos]);
    }

    public function update(Request $req): Response
    {
        $u = (array) Auth::user();
        $nome = trim($req->str('nome'));
        $tel = preg_replace('/\D/', '', $req->str('telefone')) ?? '';
        $errors = [];
        if (mb_strlen($nome) < 3 || mb_strlen($nome) > 120) {
            $errors['nome'] = 'Informe seu nome (3 a 120 caracteres).';
        }
        if ($tel !== '' && (strlen($tel) < 10 || strlen($tel) > 11)) {
            $errors['telefone'] = 'Telefone inválido.';
        }
        if ($errors) {
            return $this->withErrors($req, $errors, '/conta');
        }
        \Erp\Platform\Repo::update('usuarios', (int) $u['id'], ['nome' => $nome, 'telefone' => $tel ?: null]);
        Auth::reset();
        $this->flash('success', 'Dados atualizados.');
        return $this->redirect('/conta');
    }

    public function passwordForm(Request $req): Response
    {
        $u = (array) Auth::user();
        return $this->view('conta/senha', ['title' => 'Alterar senha', 'forcada' => (int) $u['deve_trocar_senha'] === 1]);
    }

    public function password(Request $req): Response
    {
        $u = (array) Auth::user();
        $row = DB::one('SELECT senha_hash, email, nome FROM usuarios WHERE id = ?', [(int) $u['id']]);
        $atual = (string) ($req->post['senha_atual'] ?? '');
        $nova = (string) ($req->post['senha_nova'] ?? '');
        $conf = (string) ($req->post['senha_confirmacao'] ?? '');
        if (!\Erp\Core\RateLimiter::hit('pwchange:' . (int) $u['id'], 10, 900)) {
            return $this->withErrors($req, ['senha_atual' => 'Muitas tentativas. Aguarde alguns minutos.'], '/conta/senha');
        }
        if (!$row || !password_verify($atual, (string) $row['senha_hash'])) {
            return $this->withErrors($req, ['senha_atual' => 'Senha atual incorreta.'], '/conta/senha');
        }
        if (($p = Auth::passwordProblem($nova, (string) $row['email'], (string) $row['nome'])) !== null) {
            return $this->withErrors($req, ['senha_nova' => $p], '/conta/senha');
        }
        if ($nova !== $conf) {
            return $this->withErrors($req, ['senha_confirmacao' => 'A confirmação não confere com a nova senha.'], '/conta/senha');
        }
        if (password_verify($nova, (string) $row['senha_hash'])) {
            return $this->withErrors($req, ['senha_nova' => 'A nova senha precisa ser diferente da atual.'], '/conta/senha');
        }
        $hash = Crypto::hashPassword($nova);
        DB::exec('UPDATE usuarios SET senha_hash = ?, senha_alterada_em = NOW(), deve_trocar_senha = 0 WHERE id = ?', [$hash, (int) $u['id']]);
        Audit::record('usuarios', (int) $u['id'], 'TROCAR_SENHA', null, ['ip' => $req->ip()]);
        $fresh = DB::one('SELECT * FROM usuarios WHERE id = ?', [(int) $u['id']]);
        Auth::login((array) $fresh, $req->ip());
        $this->flash('success', 'Senha alterada. As outras sessões abertas foram encerradas.');
        return $this->redirect('/');
    }

    public function security(Request $req): Response
    {
        $u = (array) Auth::user();
        $pending = null;
        $qr = null;
        if (!(int) $u['tem_2fa']) {
            $pending = (string) Session::get('totp_setup', '');
            if ($pending === '') {
                $pending = Totp::generateSecret();
                Session::set('totp_setup', $pending);
            }
            $uri = Totp::uri($pending, (string) $u['email'], Settings::appName());
            $qr = (new QRCode())->render($uri);
        }
        return $this->view('conta/seguranca', [
            'title' => 'Segurança',
            'u' => $u,
            'secret' => $pending,
            'qr' => $qr,
            'obrigatorio' => Auth::isAdmin() && Settings::bool('seg_2fa_obrigatorio_admin'),
        ]);
    }

    public function enable2fa(Request $req): Response
    {
        $u = (array) Auth::user();
        $secret = (string) Session::get('totp_setup', '');
        $code = preg_replace('/\D/', '', $req->str('codigo')) ?? '';
        if ($secret === '' || !Totp::verify($secret, $code)) {
            return $this->withErrors($req, ['codigo' => 'Código inválido. Confira se o relógio do celular está correto e digite o código atual.'], '/conta/seguranca');
        }
        DB::exec('UPDATE usuarios SET totp_secret = ? WHERE id = ?', [Crypto::encrypt($secret), (int) $u['id']]);
        Session::forget('totp_setup');
        Audit::record('usuarios', (int) $u['id'], 'ATIVAR_2FA');
        Auth::reset();
        $this->flash('success', 'Verificação em duas etapas ativada. A partir do próximo acesso o código será pedido.');
        return $this->redirect('/conta/seguranca');
    }

    public function disable2fa(Request $req): Response
    {
        $u = (array) Auth::user();
        if (Auth::isAdmin() && Settings::bool('seg_2fa_obrigatorio_admin')) {
            $this->flash('error', 'A verificação em duas etapas é obrigatória para administradores.');
            return $this->redirect('/conta/seguranca');
        }
        $row = DB::one('SELECT senha_hash FROM usuarios WHERE id = ?', [(int) $u['id']]);
        if (!$row || !password_verify((string) ($req->post['senha'] ?? ''), (string) $row['senha_hash'])) {
            return $this->withErrors($req, ['senha' => 'Senha incorreta.'], '/conta/seguranca');
        }
        DB::exec('UPDATE usuarios SET totp_secret = NULL WHERE id = ?', [(int) $u['id']]);
        Audit::record('usuarios', (int) $u['id'], 'DESATIVAR_2FA');
        Auth::reset();
        $this->flash('warning', 'Verificação em duas etapas desativada.');
        return $this->redirect('/conta/seguranca');
    }

    public function switchCompany(Request $req): Response
    {
        if (!Empresa::trocar($req->int('empresa_id'))) {
            $this->flash('error', 'Você não tem acesso a essa empresa.');
        } else {
            $e = Empresa::atual();
            $this->flash('success', 'Agora você está operando em ' . ($e['nome'] ?? '') . '.');
        }
        return $this->back($req, '/');
    }

    public function openNotification(Request $req): Response
    {
        $uid = (int) Auth::id();
        $n = DB::one('SELECT * FROM notificacoes WHERE id = ? AND usuario_id = ?', [(int) $req->param('id'), $uid]);
        if (!$n) {
            $this->notFound();
        }
        Notificacoes::marcarLida($uid, (int) $n['id']);
        $link = (string) ($n['link'] ?? '');
        return $this->redirect($link !== '' && str_starts_with($link, '/') && !str_starts_with($link, '//') ? $link : '/');
    }

    public function readAll(Request $req): Response
    {
        Notificacoes::marcarTodas((int) Auth::id());
        return $this->back($req, '/');
    }
}

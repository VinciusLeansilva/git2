<?php

declare(strict_types=1);

namespace Loja\Http\Admin;

use Loja\Core\App;
use Loja\Core\Crypto;
use Loja\Core\DB;
use Loja\Core\RateLimiter;
use Loja\Core\Request;
use Loja\Core\Response;
use Loja\Core\Session;
use Loja\Core\Validator;
use Loja\Domain\Audit;
use Loja\Domain\Auth;

final class AuthController extends AdminController
{
    private function hasAdmins(): bool
    {
        return (int) DB::val('SELECT COUNT(*) FROM admins') > 0;
    }

    public function setupForm(Request $req): Response
    {
        if ($this->hasAdmins()) {
            return $this->redirect('/admin/login');
        }
        return $this->view('admin/auth/setup', [
            'title' => 'Criar conta do proprietário',
            'configured' => (string) App::config('setup_code_hash', '') !== '',
        ]);
    }

    public function setup(Request $req): Response
    {
        if (!RateLimiter::hit('setup:' . $req->ip(), 8, 900)) {
            $this->flash('error', 'Muitas tentativas. Aguarde alguns minutos.');
            return $this->redirect('/admin/setup');
        }
        $hash = (string) App::config('setup_code_hash', '');
        $errors = [];
        if ($hash === '' || !hash_equals($hash, hash('sha256', $req->str('setup_code')))) {
            $errors['setup_code'] = 'Código de configuração inválido.';
        }
        $name = mb_substr($req->str('name'), 0, 120);
        $email = mb_strtolower($req->str('email'));
        $password = (string) $req->input('password', '');
        if (mb_strlen($name) < 2) {
            $errors['name'] = 'Informe seu nome.';
        }
        if (!Validator::email($email)) {
            $errors['email'] = 'Informe um e-mail válido.';
        }
        if ($problem = Auth::passwordProblem($password)) {
            $errors['password'] = $problem;
        } elseif ($password !== (string) $req->input('password_confirm', '')) {
            $errors['password_confirm'] = 'As senhas não conferem.';
        }
        if ($errors) {
            return $this->withErrors($req, $errors, '/admin/setup');
        }
        if ((int) DB::val("SELECT GET_LOCK('loja_setup', 5)") !== 1) {
            $this->flash('error', 'Tente novamente.');
            return $this->redirect('/admin/setup');
        }
        try {
            if ($this->hasAdmins()) {
                return $this->redirect('/admin/login');
            }
            $id = DB::insert('admins', [
                'name' => $name,
                'email' => $email,
                'password_hash' => Crypto::hashPassword($password),
                'role' => 'owner',
            ]);
        } finally {
            DB::val("SELECT RELEASE_LOCK('loja_setup')");
        }
        Audit::log('setup_owner', 'admin', (string) $id, ['ip' => $req->ip()], $id);
        $admin = DB::one('SELECT * FROM admins WHERE id = ?', [$id]);
        Auth::login($admin, $req->ip());
        $this->flash('success', 'Conta criada! Siga a lista "Antes de abrir a loja" para deixar tudo pronto.');
        return $this->redirect('/admin');
    }

    public function loginForm(Request $req): Response
    {
        if (Auth::check()) {
            return $this->redirect('/admin');
        }
        if (!$this->hasAdmins()) {
            return $this->redirect('/admin/setup');
        }
        return $this->view('admin/auth/login', ['title' => 'Entrar no painel']);
    }

    public function login(Request $req): Response
    {
        $result = Auth::attempt($req->str('email'), (string) $req->input('password', ''), $req->ip());
        switch ($result['status']) {
            case 'ok':
                Auth::login($result['admin'], $req->ip());
                return $this->redirect($this->intended());
            case '2fa':
                return $this->redirect('/admin/login/2fa');
            case 'locked':
                $msg = 'Conta bloqueada temporariamente por excesso de tentativas. Tente em 15 minutos.';
                break;
            case 'throttled':
                $msg = 'Muitas tentativas a partir desta conexão. Aguarde alguns minutos.';
                break;
            default:
                $msg = 'E-mail ou senha incorretos.';
        }
        Session::flashInput(['email' => $req->str('email')]);
        $this->flash('error', $msg);
        return $this->redirect('/admin/login');
    }

    public function twoFactorForm(Request $req): Response
    {
        if (!is_array(Session::get('admin_2fa_pending'))) {
            return $this->redirect('/admin/login');
        }
        return $this->view('admin/auth/twofactor', ['title' => 'Verificação em duas etapas']);
    }

    public function twoFactor(Request $req): Response
    {
        if (!is_array(Session::get('admin_2fa_pending'))) {
            $this->flash('error', 'Sua verificação expirou. Entre novamente.');
            return $this->redirect('/admin/login');
        }
        $admin = Auth::verifyTwoFactor(preg_replace('/\D+/', '', $req->str('code')) ?? '', $req->ip());
        if (!$admin) {
            if (!is_array(Session::get('admin_2fa_pending'))) {
                $this->flash('error', 'Sua verificação expirou. Entre novamente.');
                return $this->redirect('/admin/login');
            }
            $this->flash('error', 'Código inválido. Confira o código atual no aplicativo autenticador.');
            return $this->redirect('/admin/login/2fa');
        }
        Auth::login($admin, $req->ip());
        return $this->redirect($this->intended());
    }

    public function logout(Request $req): Response
    {
        Auth::logout();
        Session::flash('message', ['type' => 'success', 'text' => 'Você saiu do painel.']);
        return $this->redirect('/admin/login');
    }

    private function intended(): string
    {
        $to = (string) Session::get('admin_intended', '/admin');
        Session::forget('admin_intended');
        return (str_starts_with($to, '/admin') && !str_contains($to, '//') && !str_contains($to, '\\') && !str_starts_with($to, '/admin/login')) ? $to : '/admin';
    }
}

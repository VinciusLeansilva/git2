<?php

declare(strict_types=1);

namespace Erp\Http;

use Erp\Core\App;
use Erp\Core\Controller;
use Erp\Core\DB;
use Erp\Core\HttpException;
use Erp\Core\RateLimiter;
use Erp\Core\Request;
use Erp\Core\Response;
use Erp\Core\Session;
use Erp\Platform\Auth;
use Erp\Platform\Instalacao;

final class AuthController extends Controller
{
    public function loginForm(Request $req): Response
    {
        if (Auth::check()) {
            return $this->redirect('/');
        }
        if (Instalacao::pendente()) {
            return $this->redirect('/instalar');
        }
        return $this->view('auth/login');
    }

    public function login(Request $req): Response
    {
        $email = mb_strtolower(trim($req->str('email')));
        $senha = (string) ($req->post['senha'] ?? '');
        if ($email === '' || $senha === '') {
            return $this->withErrors($req, ['email' => 'Informe e-mail e senha.'], '/login');
        }
        $r = Auth::attempt($email, $senha, $req->ip());
        switch ($r['status']) {
            case 'throttled':
                return $this->withErrors($req, ['email' => 'Muitas tentativas. Aguarde alguns minutos e tente novamente.'], '/login');
            case 'locked':
                return $this->withErrors($req, ['email' => 'Acesso bloqueado temporariamente por tentativas incorretas. Tente novamente em 15 minutos ou peça ao administrador.'], '/login');
            case 'invalid':
                return $this->withErrors($req, ['senha' => 'E-mail ou senha incorretos.'], '/login');
            case '2fa':
                return $this->redirect('/login/2fa');
        }
        Auth::login($r['user'], $req->ip());
        return $this->redirect($this->intended());
    }

    public function twoFactorForm(Request $req): Response
    {
        $u = Auth::pendingTwoFactorUser();
        if (!$u) {
            $this->flash('info', 'Entre novamente para continuar.');
            return $this->redirect('/login');
        }
        return $this->view('auth/2fa', ['nome' => strtok((string) $u['nome'], ' ')]);
    }

    public function twoFactor(Request $req): Response
    {
        $code = preg_replace('/\D/', '', $req->str('codigo')) ?? '';
        $u = Auth::verifyTwoFactor($code, $req->ip());
        if (!$u) {
            if (!Auth::pendingTwoFactorUser()) {
                $this->flash('error', 'O tempo para informar o código acabou. Entre novamente.');
                return $this->redirect('/login');
            }
            return $this->withErrors($req, ['codigo' => 'Código inválido ou já utilizado. Confira o relógio do celular e tente o próximo código.'], '/login/2fa');
        }
        Auth::login($u, $req->ip());
        return $this->redirect($this->intended());
    }

    public function logout(Request $req): Response
    {
        Auth::logout();
        Session::flash('message', ['type' => 'success', 'text' => 'Você saiu do sistema com segurança.']);
        return $this->redirect('/login');
    }

    public function installForm(Request $req): Response
    {
        if (!Instalacao::pendente()) {
            throw new HttpException(404);
        }
        return $this->view('auth/instalar');
    }

    public function install(Request $req): Response
    {
        if (!Instalacao::pendente()) {
            throw new HttpException(404);
        }
        if (!RateLimiter::hit('install:' . $req->ip(), 10, 3600)) {
            return $this->withErrors($req, ['codigo' => 'Muitas tentativas. Aguarde uma hora.'], '/instalar');
        }
        $hash = (string) App::config('setup_code_hash', '');
        $codigo = trim($req->str('codigo'));
        if ($hash === '' || !hash_equals($hash, hash('sha256', $codigo))) {
            return $this->withErrors($req, ['codigo' => 'Código de instalação incorreto.'], '/instalar');
        }
        $errors = Instalacao::validar($req->post);
        if ($errors) {
            return $this->withErrors($req, $errors, '/instalar');
        }
        // A carga opcional de demonstração (3 meses de operação) pode passar do limite padrão
        // de 30 s em hospedagem compartilhada.
        if ($req->bool('dados_exemplo')) {
            @set_time_limit(300);
        }
        $userId = Instalacao::executar([
            'empresa_nome' => $req->str('empresa_nome'),
            'empresa_cnpj' => $req->str('empresa_cnpj'),
            'nome' => $req->str('nome'),
            'email' => $req->str('email'),
            'senha' => (string) ($req->post['senha'] ?? ''),
            'dados_exemplo' => $req->bool('dados_exemplo'),
        ]);
        $u = DB::one('SELECT * FROM usuarios WHERE id = ?', [$userId]);
        Auth::login((array) $u, $req->ip());
        $this->flash('success', 'Tudo pronto! Recomendamos ativar a verificação em duas etapas em Minha conta › Segurança.');
        return $this->redirect('/');
    }

    private function intended(): string
    {
        $to = (string) Session::get('login_intended', '/');
        Session::forget('login_intended');
        if ($to === '' || !str_starts_with($to, '/') || str_starts_with($to, '//') || str_starts_with($to, '/login') || str_starts_with($to, '/api/')) {
            return '/';
        }
        return $to;
    }
}

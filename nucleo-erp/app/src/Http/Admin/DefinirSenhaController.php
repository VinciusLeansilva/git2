<?php

declare(strict_types=1);

namespace Erp\Http\Admin;

use Erp\Core\Controller;
use Erp\Core\Request;
use Erp\Core\Response;
use Erp\Domain\Admin\LinkSenha;

/** Tela pública do link de "definir senha" (uso único, enviado por e-mail). */
final class DefinirSenhaController extends Controller
{
    public function form(Request $req): Response
    {
        $token = $req->param('token');
        $u = LinkSenha::validar($token);
        return $this->view('admin/senha/definir', ['title' => 'Definir senha', 'u' => $u, 'token' => $token, 'horas' => LinkSenha::VALIDADE_HORAS], $u ? 200 : 410)
            ->header('Referrer-Policy', 'same-origin');
    }

    public function salvar(Request $req): Response
    {
        LinkSenha::definir($req->param('token'), (string) ($req->post['senha_nova'] ?? ''), (string) ($req->post['senha_confirmacao'] ?? ''), $req->ip());
        $this->flash('success', 'Senha definida. Entre com o seu e-mail e a nova senha.');
        return $this->redirect('/login');
    }
}

<?php

declare(strict_types=1);

use Erp\Core\Router;
use Erp\Http\Admin\AuditoriaController as A;
use Erp\Http\Admin\ConfiguracoesController as C;
use Erp\Http\Admin\DefinirSenhaController as D;
use Erp\Http\Admin\EmpresasController as E;
use Erp\Http\Admin\PerfisController as P;
use Erp\Http\Admin\UsuariosController as U;

/** Administração: usuários, perfis de acesso, auditoria e configurações. */
return static function (Router $r): void {
    $perm = ['perm' => 'admin.usuarios'];
    $r->get('/admin/usuarios', [U::class, 'index'], $perm);
    $r->get('/admin/usuarios/exportar.csv', [U::class, 'exportar'], $perm);
    $r->get('/admin/usuarios/novo', [U::class, 'novo'], $perm);
    $r->post('/admin/usuarios', [U::class, 'criar'], $perm);
    $r->get('/admin/usuarios/{id:\d+}', [U::class, 'ver'], $perm);
    $r->get('/admin/usuarios/{id:\d+}/editar', [U::class, 'editar'], $perm);
    $r->post('/admin/usuarios/{id:\d+}', [U::class, 'atualizar'], $perm);
    $r->post('/admin/usuarios/{id:\d+}/inativar', [U::class, 'inativar'], $perm);
    $r->post('/admin/usuarios/{id:\d+}/reativar', [U::class, 'reativar'], $perm);
    $r->post('/admin/usuarios/{id:\d+}/desbloquear', [U::class, 'desbloquear'], $perm);
    $r->post('/admin/usuarios/{id:\d+}/resetar-2fa', [U::class, 'resetar2fa'], $perm);
    $r->post('/admin/usuarios/{id:\d+}/redefinir-senha', [U::class, 'redefinirSenha'], $perm);

    $r->get('/admin/perfis', [P::class, 'index'], $perm);
    $r->get('/admin/perfis/novo', [P::class, 'novo'], $perm);
    $r->post('/admin/perfis', [P::class, 'criar'], $perm);
    $r->get('/admin/perfis/{codigo:[A-Z][A-Z0-9_]{1,39}}', [P::class, 'editar'], $perm);
    $r->post('/admin/perfis/{codigo:[A-Z][A-Z0-9_]{1,39}}', [P::class, 'atualizar'], $perm);
    $r->post('/admin/perfis/{codigo:[A-Z][A-Z0-9_]{1,39}}/duplicar', [P::class, 'duplicar'], $perm);
    $r->post('/admin/perfis/{codigo:[A-Z][A-Z0-9_]{1,39}}/excluir', [P::class, 'excluir'], $perm);

    $emp = ['perm' => 'admin.empresas'];
    $r->get('/admin/empresas', [E::class, 'index'], $emp);
    $r->get('/admin/empresas/novo', [E::class, 'novo'], $emp);
    $r->post('/admin/empresas', [E::class, 'criar'], $emp);
    $r->get('/admin/empresas/{id:\d+}', [E::class, 'editar'], $emp);
    $r->post('/admin/empresas/{id:\d+}', [E::class, 'atualizar'], $emp);
    $r->post('/admin/empresas/{id:\d+}/inativar', [E::class, 'inativar'], $emp);
    $r->post('/admin/empresas/{id:\d+}/reativar', [E::class, 'reativar'], $emp);

    $cfg = ['perm' => 'admin.configuracoes'];
    $r->get('/admin/configuracoes', [C::class, 'index'], $cfg);
    $r->post('/admin/configuracoes/email/testar', [C::class, 'testarEmail'], $cfg);
    $r->post('/admin/configuracoes/remover-demonstracao', [C::class, 'removerDemonstracao'], $cfg);
    $r->post('/admin/configuracoes/{secao:gerais|vendas|orcamento|seguranca|email}', [C::class, 'salvar'], $cfg);

    $aud = ['perm' => 'admin.auditoria'];
    $r->get('/admin/auditoria', [A::class, 'index'], $aud);
    $r->get('/admin/auditoria/exportar.csv', [A::class, 'exportar'], $aud);
    $r->get('/admin/auditoria/{id:\d+}', [A::class, 'ver'], $aud);
    $r->post('/admin/auditoria/verificar', [A::class, 'verificar'], $aud);

    // Link de uso único enviado por e-mail (público: a pessoa ainda não tem senha).
    $r->get('/definir-senha/{token:[a-f0-9]{64}}', [D::class, 'form'], ['public' => true]);
    $r->post('/definir-senha/{token:[a-f0-9]{64}}', [D::class, 'salvar'], ['public' => true]);
};

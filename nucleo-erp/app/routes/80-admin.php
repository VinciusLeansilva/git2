<?php

declare(strict_types=1);

use Erp\Core\Router;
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
};

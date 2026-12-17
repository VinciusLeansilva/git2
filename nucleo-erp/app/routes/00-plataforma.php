<?php

declare(strict_types=1);

use Erp\Core\Router;
use Erp\Http\AuthController;
use Erp\Http\ContaController;
use Erp\Http\PainelController;

return static function (Router $r): void {
    $r->get('/login', [AuthController::class, 'loginForm'], ['public' => true]);
    $r->post('/login', [AuthController::class, 'login'], ['public' => true]);
    $r->get('/login/2fa', [AuthController::class, 'twoFactorForm'], ['public' => true]);
    $r->post('/login/2fa', [AuthController::class, 'twoFactor'], ['public' => true]);
    $r->post('/sair', [AuthController::class, 'logout'], ['public' => true]);
    $r->get('/instalar', [AuthController::class, 'installForm'], ['public' => true]);
    $r->post('/instalar', [AuthController::class, 'install'], ['public' => true]);

    $r->get('/', [PainelController::class, 'index']);
    $r->get('/api/busca', [PainelController::class, 'search']);

    $r->get('/conta', [ContaController::class, 'show']);
    $r->post('/conta', [ContaController::class, 'update']);
    $r->get('/conta/senha', [ContaController::class, 'passwordForm']);
    $r->post('/conta/senha', [ContaController::class, 'password']);
    $r->get('/conta/seguranca', [ContaController::class, 'security']);
    $r->post('/conta/seguranca/2fa/ativar', [ContaController::class, 'enable2fa']);
    $r->post('/conta/seguranca/2fa/desativar', [ContaController::class, 'disable2fa']);
    $r->post('/empresa/trocar', [ContaController::class, 'switchCompany']);
    $r->get('/notificacoes/{id:\d+}', [ContaController::class, 'openNotification']);
    $r->post('/notificacoes/lidas', [ContaController::class, 'readAll']);
    $r->get('/saude', static fn () => \Erp\Core\Response::text('ok'), ['public' => true, 'stateless' => true]);
};

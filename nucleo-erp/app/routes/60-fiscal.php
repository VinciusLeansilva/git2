<?php

declare(strict_types=1);

use Erp\Core\Router;
use Erp\Http\Fiscal\ConfiguracoesController as C;
use Erp\Http\Fiscal\InutilizacoesController as I;
use Erp\Http\Fiscal\NfeController as N;
use Erp\Http\Fiscal\PublicoController as P;
use Erp\Http\Fiscal\RemessasController as R;

/** Fiscal: NF-e modelo 55 (emissão a partir da venda faturada), arquivos XML/DANFE e configurações. */
return static function (Router $r): void {
    $r->get('/fiscal/nfe', [N::class, 'index'], ['perm' => 'fiscal.ver']);
    $r->get('/fiscal/painel', [N::class, 'painel'], ['perm' => 'fiscal.ver']);
    $r->get('/fiscal/nfe/nova', [N::class, 'nova'], ['perm' => 'fiscal.emitir']);
    $r->post('/fiscal/nfe', [N::class, 'emitir'], ['perm' => 'fiscal.emitir']);
    $r->get('/fiscal/nfe/{id:\d+}', [N::class, 'ver'], ['perm' => 'fiscal.ver']);
    $r->get('/fiscal/nfe/{id:\d+}/xml', [N::class, 'xml'], ['perm' => 'fiscal.ver']);
    $r->get('/fiscal/nfe/{id:\d+}/danfe', [N::class, 'danfe'], ['perm' => 'fiscal.ver']);
    $r->post('/fiscal/nfe/{id:\d+}/reemitir', [N::class, 'reemitir'], ['perm' => 'fiscal.emitir']);
    $r->post('/fiscal/nfe/{id:\d+}/transmitir', [N::class, 'transmitir'], ['perm' => 'fiscal.emitir']);
    $r->post('/fiscal/nfe/{id:\d+}/consultar', [N::class, 'consultar'], ['perm' => 'fiscal.emitir']);

    $r->post('/fiscal/nfe/{id:\d+}/cancelar', [N::class, 'cancelar'], ['perm' => 'fiscal.cancelar']);
    $r->post('/fiscal/nfe/{id:\d+}/carta-correcao', [N::class, 'cartaCorrecao'], ['perm' => 'fiscal.emitir']);
    $r->get('/fiscal/nfe/{id:\d+}/eventos/{ev:\d+}/xml', [N::class, 'eventoXml'], ['perm' => 'fiscal.ver']);
    $r->post('/fiscal/nfe/{id:\d+}/email', [N::class, 'email'], ['perm' => 'fiscal.emitir']);
    // Links assinados enviados ao destinatário por e-mail (sem login; HMAC + validade).
    $r->get('/nfe/{id:\d+}/{exp:\d+}/{sig:[a-f0-9]{64}}/xml', [P::class, 'xml'], ['public' => true]);
    $r->get('/nfe/{id:\d+}/{exp:\d+}/{sig:[a-f0-9]{64}}/danfe', [P::class, 'danfe'], ['public' => true]);
    $r->get('/fiscal/remessas', [R::class, 'index'], ['perm' => 'fiscal.ver']);
    $r->get('/fiscal/remessas/nova', [R::class, 'nova'], ['perm' => 'fiscal.emitir']);
    $r->post('/fiscal/remessas', [R::class, 'emitir'], ['perm' => 'fiscal.emitir']);
    $r->post('/fiscal/nfe/{id:\d+}/retornos', [R::class, 'retorno'], ['perm' => 'fiscal.emitir']);
    $r->get('/fiscal/inutilizacoes', [I::class, 'index'], ['perm' => 'fiscal.ver']);
    $r->post('/fiscal/inutilizacoes', [I::class, 'criar'], ['perm' => 'fiscal.cancelar']);

    $r->get('/fiscal/configuracoes', [C::class, 'index'], ['perm' => 'fiscal.configurar']);
    $r->post('/fiscal/configuracoes', [C::class, 'salvar'], ['perm' => 'fiscal.configurar']);
    $r->post('/fiscal/configuracoes/emitente', [C::class, 'emitente'], ['perm' => 'fiscal.configurar']);
    $r->post('/fiscal/configuracoes/certificado', [C::class, 'certificado'], ['perm' => 'fiscal.configurar']);
    $r->post('/fiscal/configuracoes/certificado/remover', [C::class, 'removerCertificado'], ['perm' => 'fiscal.configurar']);
};

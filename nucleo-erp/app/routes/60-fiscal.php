<?php

declare(strict_types=1);

use Erp\Core\Router;
use Erp\Http\Fiscal\ConfiguracoesController as C;
use Erp\Http\Fiscal\NfeController as N;

/** Fiscal: NF-e modelo 55 (emissão a partir da venda faturada), arquivos XML/DANFE e configurações. */
return static function (Router $r): void {
    $r->get('/fiscal/nfe', [N::class, 'index'], ['perm' => 'fiscal.ver']);
    $r->get('/fiscal/nfe/nova', [N::class, 'nova'], ['perm' => 'fiscal.emitir']);
    $r->post('/fiscal/nfe', [N::class, 'emitir'], ['perm' => 'fiscal.emitir']);
    $r->get('/fiscal/nfe/{id:\d+}', [N::class, 'ver'], ['perm' => 'fiscal.ver']);
    $r->get('/fiscal/nfe/{id:\d+}/xml', [N::class, 'xml'], ['perm' => 'fiscal.ver']);
    $r->get('/fiscal/nfe/{id:\d+}/danfe', [N::class, 'danfe'], ['perm' => 'fiscal.ver']);
    $r->post('/fiscal/nfe/{id:\d+}/reemitir', [N::class, 'reemitir'], ['perm' => 'fiscal.emitir']);
    $r->post('/fiscal/nfe/{id:\d+}/transmitir', [N::class, 'transmitir'], ['perm' => 'fiscal.emitir']);
    $r->post('/fiscal/nfe/{id:\d+}/consultar', [N::class, 'consultar'], ['perm' => 'fiscal.emitir']);

    $r->get('/fiscal/configuracoes', [C::class, 'index'], ['perm' => 'fiscal.configurar']);
    $r->post('/fiscal/configuracoes', [C::class, 'salvar'], ['perm' => 'fiscal.configurar']);
    $r->post('/fiscal/configuracoes/emitente', [C::class, 'emitente'], ['perm' => 'fiscal.configurar']);
    $r->post('/fiscal/configuracoes/certificado', [C::class, 'certificado'], ['perm' => 'fiscal.configurar']);
    $r->post('/fiscal/configuracoes/certificado/remover', [C::class, 'removerCertificado'], ['perm' => 'fiscal.configurar']);
};

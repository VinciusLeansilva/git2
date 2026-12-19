<?php

declare(strict_types=1);

use Erp\Core\Response;
use Erp\Core\Router;
use Erp\Http\Controladoria\DfcController as Dfc;
use Erp\Http\Controladoria\DreController as Dre;
use Erp\Http\Controladoria\OrcamentoController as Orc;
use Erp\Http\Controladoria\SolicitacoesController as Sol;

/** Controladoria: DRE, fluxo de caixa, orçamento (grade, orçado x realizado, políticas) e solicitações acima do orçamento. */
return static function (Router $r): void {
    $r->get('/controladoria/dre', [Dre::class, 'index'], ['perm' => 'controladoria.ver']);
    $r->get('/controladoria/dre/exportar.csv', [Dre::class, 'exportar'], ['perm' => 'controladoria.ver']);
    $r->get('/controladoria/dre/lancamentos', [Dre::class, 'lancamentos'], ['perm' => 'controladoria.ver']);

    $r->get('/controladoria/dfc', [Dfc::class, 'index'], ['perm' => 'controladoria.ver']);
    $r->get('/controladoria/dfc/exportar.csv', [Dfc::class, 'exportar'], ['perm' => 'controladoria.ver']);

    $ver = ['controladoria.ver', 'controladoria.orcamento'];
    $r->get('/controladoria/orcamento', [Orc::class, 'index'], ['perm' => $ver]);
    $r->get('/controladoria/orcamento/exportar.csv', [Orc::class, 'exportar'], ['perm' => $ver]);
    $r->post('/controladoria/orcamento/versoes', [Orc::class, 'criarVersao'], ['perm' => 'controladoria.orcamento']);
    $r->get('/controladoria/orcamento/versoes/{id:\d+}', [Orc::class, 'grade'], ['perm' => $ver]);
    $r->post('/controladoria/orcamento/versoes/{id:\d+}', [Orc::class, 'salvarGrade'], ['perm' => 'controladoria.orcamento']);
    $r->post('/controladoria/orcamento/versoes/{id:\d+}/copiar', [Orc::class, 'copiarVersao'], ['perm' => 'controladoria.orcamento']);
    $r->post('/controladoria/orcamento/versoes/{id:\d+}/aprovar', [Orc::class, 'aprovarVersao'], ['perm' => 'controladoria.aprovar']);
    $r->post('/controladoria/orcamento/politicas', [Orc::class, 'salvarPolitica'], ['perm' => 'controladoria.aprovar']);
    $r->post('/controladoria/orcamento/politicas/{id:\d+}/remover', [Orc::class, 'removerPolitica'], ['perm' => 'controladoria.aprovar']);

    $r->get('/controladoria/orcamento/solicitacoes', [Sol::class, 'index'], ['perm' => 'controladoria.aprovar']);
    // Detalhe: aprovadores ou o próprio solicitante (conferido no controlador), alvo das notificações.
    $r->get('/controladoria/orcamento/solicitacoes/{id:\d+}', [Sol::class, 'ver']);
    $r->post('/controladoria/orcamento/solicitacoes/{id:\d+}/aprovar', [Sol::class, 'aprovar'], ['perm' => 'controladoria.aprovar']);
    $r->post('/controladoria/orcamento/solicitacoes/{id:\d+}/rejeitar', [Sol::class, 'rejeitar'], ['perm' => 'controladoria.aprovar']);
    // Endereço antigo usado em notificações já enviadas.
    $r->get('/controladoria/aprovacoes', static fn () => Response::redirectInternal('/controladoria/orcamento/solicitacoes'), ['perm' => 'controladoria.aprovar']);
};

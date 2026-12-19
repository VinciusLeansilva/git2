<?php

declare(strict_types=1);

use Erp\Core\Router;
use Erp\Http\Crm\FunilController as F;
use Erp\Http\Crm\OportunidadesController as O;

/** CRM: funil de oportunidades (kanban), ficha da oportunidade com atividades, ganho e perda. */
return static function (Router $r): void {
    $r->get('/crm', [F::class, 'index'], ['perm' => 'crm.ver']);
    $r->get('/crm/oportunidades', [F::class, 'lista'], ['perm' => 'crm.ver']);
    $r->post('/api/crm/oportunidades/{id:\d+}/mover', [F::class, 'mover'], ['perm' => 'crm.editar']);

    $r->get('/crm/nova', [O::class, 'atalhoNova'], ['perm' => 'crm.editar']);
    $r->get('/crm/oportunidades/nova', [O::class, 'novo'], ['perm' => 'crm.editar']);
    $r->post('/crm/oportunidades', [O::class, 'criar'], ['perm' => 'crm.editar']);
    $r->get('/crm/oportunidades/{id:\d+}', [O::class, 'ver'], ['perm' => 'crm.ver']);
    $r->get('/crm/oportunidades/{id:\d+}/editar', [O::class, 'editar'], ['perm' => 'crm.editar']);
    $r->post('/crm/oportunidades/{id:\d+}', [O::class, 'atualizar'], ['perm' => 'crm.editar']);
    $r->post('/crm/oportunidades/{id:\d+}/mover', [O::class, 'mover'], ['perm' => 'crm.editar']);
    $r->post('/crm/oportunidades/{id:\d+}/atividades', [O::class, 'atividade'], ['perm' => 'crm.editar']);
    $r->post('/crm/oportunidades/{id:\d+}/ganhar', [O::class, 'ganhar'], ['perm' => 'crm.editar']);
    $r->post('/crm/oportunidades/{id:\d+}/perder', [O::class, 'perder'], ['perm' => 'crm.editar']);
    $r->post('/crm/oportunidades/{id:\d+}/reabrir', [O::class, 'reabrir'], ['perm' => 'crm.editar']);
    $r->post('/crm/atividades/{id:\d+}/concluir', [O::class, 'concluir'], ['perm' => 'crm.editar']);
};

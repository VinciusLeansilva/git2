<?php
// Colaboradores, ferramentas, maquina de estados, atrasos e depreciacao.
declare(strict_types=1);

function status_f(Client $c, int $id): string
{
    return $c->get("/api/ferramentas/$id")->json()['status'];
}

test('colaboradores_crud', function () {
    $c = client();
    $col = mk_col($c);
    eq(true, $col['ativo']);
    st(409, $c->post('/api/colaboradores', ['matricula' => 'M1', 'nome' => 'X']));
    eq(false, st(200, $c->put("/api/colaboradores/{$col['id']}", ['matricula' => 'M1', 'nome' => 'Novo', 'ativo' => false]))->json()['ativo']);
    eq(1, count($c->get('/api/colaboradores')->json()));
    st(404, $c->get('/api/colaboradores/99'));
    st(204, $c->delete("/api/colaboradores/{$col['id']}"));
});

test('ferramenta_crud_e_validacao', function () {
    $c = client();
    $t = mk_tool($c);
    eq('DISPONIVEL', $t['status']);
    eq(false, $t['atrasada']);
    eq(0, $t['depreciacao_acumulada_cents']);
    st(409, $c->post('/api/ferramentas', $t));
    $base = ['codigo_patrimonial' => 'F9', 'descricao' => 'd', 'valor_aquisicao_cents' => 100, 'valor_residual_cents' => 0,
        'vida_util_meses' => 10, 'data_aquisicao' => '2026-01-01'];
    st(422, $c->post('/api/ferramentas', array_merge($base, ['vida_util_meses' => 0])));
    st(422, $c->post('/api/ferramentas', array_merge($base, ['valor_residual_cents' => 200])));
    st(422, $c->post('/api/ferramentas', array_merge($base, ['data_aquisicao' => 'xx'])));
    st(422, $c->post('/api/ferramentas', array_merge($base, ['centro_custo_id' => 999])));
    $r = st(200, $c->put("/api/ferramentas/{$t['id']}", array_merge($base, ['codigo_patrimonial' => 'F1', 'descricao' => 'Nova'])));
    eq('Nova', $r->json()['descricao']);
    st(404, $c->get('/api/ferramentas/999'));
    st(204, $c->delete("/api/ferramentas/{$t['id']}"));
});

test('emprestar_devolver', function () {
    $c = client();
    $t = mk_tool($c);
    $col = mk_col($c);
    $b = ['colaborador_id' => $col['id'], 'previsao_devolucao' => '2026-05-10'];
    eq('EMPRESTADA', st(200, $c->post("/api/ferramentas/{$t['id']}/emprestar", $b))->json()['status']);
    st(409, $c->post("/api/ferramentas/{$t['id']}/emprestar", $b));
    st(409, $c->post("/api/ferramentas/{$t['id']}/baixar"));
    st(409, $c->post("/api/ferramentas/{$t['id']}/manutencao/iniciar", ['descricao' => 'x']));
    st(409, $c->delete("/api/ferramentas/{$t['id']}"));
    eq('DISPONIVEL', st(200, $c->post("/api/ferramentas/{$t['id']}/devolver"))->json()['status']);
    st(409, $c->post("/api/ferramentas/{$t['id']}/devolver"));
    $h = $c->get("/api/ferramentas/{$t['id']}/historico")->json();
    eq(1, count($h['emprestimos']));
    ok($h['emprestimos'][0]['data_devolucao'] !== null, 'data_devolucao');
    eq(date('Y-m-d'), $h['emprestimos'][0]['data_saida']);
    st(409, $c->delete("/api/colaboradores/{$col['id']}"), 'colaborador com historico');
    st(409, $c->delete("/api/ferramentas/{$t['id']}"), 'ferramenta com historico');
});

test('emprestar_colaborador_inativo_ou_inexistente', function () {
    $c = client();
    $t = mk_tool($c);
    $col = mk_col($c, 'M1', false);
    $b = ['colaborador_id' => $col['id'], 'previsao_devolucao' => '2026-05-10'];
    st(409, $c->post("/api/ferramentas/{$t['id']}/emprestar", $b));
    st(404, $c->post("/api/ferramentas/{$t['id']}/emprestar", array_merge($b, ['colaborador_id' => 999])));
    st(404, $c->post('/api/ferramentas/999/emprestar', $b));
    st(422, $c->post("/api/ferramentas/{$t['id']}/emprestar", array_merge($b, ['previsao_devolucao' => 'x'])));
    eq('DISPONIVEL', status_f($c, $t['id']));
});

test('manutencao_ciclo', function () {
    $c = client();
    $t = mk_tool($c);
    st(409, $c->post("/api/ferramentas/{$t['id']}/manutencao/concluir", ['custo_cents' => 1]));
    eq('MANUTENCAO', st(200, $c->post("/api/ferramentas/{$t['id']}/manutencao/iniciar", ['descricao' => 'troca de mandril']))->json()['status']);
    $col = mk_col($c);
    st(409, $c->post("/api/ferramentas/{$t['id']}/emprestar", ['colaborador_id' => $col['id'], 'previsao_devolucao' => '2026-05-10']));
    st(422, $c->post("/api/ferramentas/{$t['id']}/manutencao/concluir", ['custo_cents' => -1]));
    eq('DISPONIVEL', st(200, $c->post("/api/ferramentas/{$t['id']}/manutencao/concluir", ['custo_cents' => 4500]))->json()['status']);
    $h = $c->get("/api/ferramentas/{$t['id']}/historico")->json();
    eq(4500, $h['manutencoes'][0]['custo_cents']);
    ok($h['manutencoes'][0]['data_fim'] !== null, 'data_fim');
});

test('baixar_terminal', function () {
    $c = client();
    $t = mk_tool($c);
    eq('BAIXADA', st(200, $c->post("/api/ferramentas/{$t['id']}/baixar"))->json()['status']);
    st(409, $c->post("/api/ferramentas/{$t['id']}/baixar"));
    $col = mk_col($c);
    st(409, $c->post("/api/ferramentas/{$t['id']}/emprestar", ['colaborador_id' => $col['id'], 'previsao_devolucao' => '2026-05-10']));
    st(409, $c->post("/api/ferramentas/{$t['id']}/manutencao/iniciar", ['descricao' => 'x']));
    st(409, $c->post("/api/ferramentas/{$t['id']}/devolver"));
});

test('baixar_de_manutencao', function () {
    $c = client();
    $t = mk_tool($c);
    st(200, $c->post("/api/ferramentas/{$t['id']}/manutencao/iniciar", ['descricao' => 'x']));
    eq('BAIXADA', st(200, $c->post("/api/ferramentas/{$t['id']}/baixar"))->json()['status']);
    ok($c->get("/api/ferramentas/{$t['id']}/historico")->json()['manutencoes'][0]['data_fim'] !== null, 'manutencao encerrada');
});

test('atrasadas_e_flag', function () {
    $c = client();
    $t1 = mk_tool($c, 'F1');
    $t2 = mk_tool($c, 'F2');
    $col = mk_col($c);
    $c->post("/api/ferramentas/{$t1['id']}/emprestar", ['colaborador_id' => $col['id'], 'previsao_devolucao' => '2026-05-10']);
    $c->post("/api/ferramentas/{$t2['id']}/emprestar", ['colaborador_id' => $col['id'], 'previsao_devolucao' => '2026-05-20']);
    $r = st(200, $c->get('/api/ferramentas/alertas/atrasadas', ['data' => '2026-05-15']))->json();
    eq([$t1['id']], array_column($r, 'id'));
    eq([], $c->get('/api/ferramentas/alertas/atrasadas', ['data' => '2026-05-10'])->json());
    eq(2, count($c->get('/api/ferramentas/alertas/atrasadas', ['data' => '2026-06-01'])->json()));
    st(422, $c->get('/api/ferramentas/alertas/atrasadas', ['data' => 'bad']));
    $lst = array_column($c->get('/api/ferramentas', ['data' => '2026-05-15'])->json(), null, 'id');
    eq(true, $lst[$t1['id']]['atrasada']);
    eq(false, $lst[$t2['id']]['atrasada']);
    $c->post("/api/ferramentas/{$t1['id']}/devolver");
    eq(1, count($c->get('/api/ferramentas/alertas/atrasadas', ['data' => '2026-06-01'])->json()));
});

test('atrasadas_inclui_colaborador_no_topo', function () {
    $c = client();
    $t = mk_tool($c);
    $col = mk_col($c);
    st(200, $c->post("/api/ferramentas/{$t['id']}/emprestar", ['colaborador_id' => $col['id'],
        'previsao_devolucao' => '2026-05-10', 'obs' => null]));
    $r = $c->get('/api/ferramentas/alertas/atrasadas', ['data' => '2026-05-15'])->json()[0];
    eq('Joao', $r['colaborador_nome']);
    eq($col['id'], $r['colaborador_id']);
    eq('2026-05-10', $r['previsao_devolucao']);
    eq('2026-05-10', $r['emprestimo']['previsao_devolucao']);
    eq('', $r['emprestimo']['obs']);
    eq(true, $r['atrasada']);
    eq('EMPRESTADA', $r['status']);
});

test('depreciacao_mensal_e_idempotente', function () {
    $c = client();
    $t = mk_tool($c); // (120000-12000)/12 = 9000
    $r = deprec($c, '2026-02');
    eq(9000, $r['total_cents']);
    eq('2026-02', $r['competencia']);
    eq(1, count($r['gerados']));
    eq($t['id'], $r['gerados'][0]['ferramenta_id']);
    eq(0, $r['ja_existentes']);
    $ls = $c->get('/api/lancamentos')->json();
    eq(1, count($ls));
    eq('DEPREC', $ls[0]['origem']);
    eq('2026-02-28', $ls[0]['data']);
    eq($r['gerados'][0]['lancamento_id'], $ls[0]['id']);
    $des = conta_id($c, '6.1.02');
    $acu = conta_id($c, '1.2.02');
    eq([[$des, 'D', 9000], [$acu, 'C', 9000]], array_map(fn($p) => [$p['conta_id'], $p['tipo'], $p['valor_cents']], $ls[0]['partidas']));
    $again = deprec($c, '2026-02');
    eq(0, $again['total_cents']);
    eq([], $again['gerados']);
    eq(1, $again['ja_existentes']);
    eq(1, count($c->get('/api/lancamentos')->json()));
    eq(9000, $c->get("/api/ferramentas/{$t['id']}")->json()['depreciacao_acumulada_cents']);
    eq('2026-02', $c->get("/api/ferramentas/{$t['id']}/historico")->json()['depreciacoes'][0]['competencia']);
});

test('depreciacao_nao_inicia_no_mes_da_aquisicao', function () {
    $c = client();
    mk_tool($c);
    eq(0, deprec($c, '2026-01')['total_cents']);
    eq(0, deprec($c, '2025-12')['total_cents']);
    eq([], $c->get('/api/lancamentos')->json());
});

test('depreciacao_ultimo_mes_absorve_e_para', function () {
    $c = client();
    $t = mk_tool($c, 'F1', ['valor_aquisicao_cents' => 10000, 'valor_residual_cents' => 0, 'vida_util_meses' => 3,
        'data_aquisicao' => '2026-01-31']);
    $vals = [];
    foreach (['2026-02', '2026-03', '2026-04', '2026-05'] as $comp) {
        $vals[] = deprec($c, $comp)['total_cents'];
    }
    eq([3333, 3333, 3334, 0], $vals);
    eq(10000, $c->get("/api/ferramentas/{$t['id']}")->json()['depreciacao_acumulada_cents']);
});

test('depreciacao_ignora_baixada_e_usa_cc', function () {
    $c = client();
    $cc = st(201, $c->post('/api/centros-custo', ['codigo' => 'CC1', 'nome' => 'Obra']))->json()['id'];
    mk_tool($c, 'F1', ['centro_custo_id' => $cc]);
    $t2 = mk_tool($c, 'F2');
    st(200, $c->post("/api/ferramentas/{$t2['id']}/baixar"));
    eq(9000, deprec($c, '2026-02')['total_cents']);
    $l = $c->get('/api/lancamentos')->json()[0];
    $d = array_values(array_filter($l['partidas'], fn($p) => $p['tipo'] === 'D'))[0];
    eq($cc, $d['centro_custo_id']);
    $dre = $c->get('/api/relatorios/dre', ['centro_custo_id' => $cc])->json();
    eq(9000, $dre['despesas_cents']);
    st(409, $c->delete("/api/centros-custo/$cc"), 'cc em uso');
});

test('depreciacao_competencia_invalida', function () {
    $c = client();
    st(422, $c->post('/api/ferramentas/depreciacao', null, ['competencia' => '2026-13']));
    st(422, $c->post('/api/ferramentas/depreciacao', null, ['competencia' => '202602']));
    st(422, $c->post('/api/ferramentas/depreciacao'));
});

test('depreciacao_7_centavos_em_14_meses_soma_exato', function () {
    $c = client();
    $t = mk_tool($c, 'F1', ['valor_aquisicao_cents' => 7, 'valor_residual_cents' => 0, 'vida_util_meses' => 14,
        'data_aquisicao' => '2026-01-10']);
    $total = 0;
    $y = 2026;
    $m = 2;
    for ($i = 0; $i < 16; $i++) { // 14 competencias + 2 apos o fim
        $r = deprec($c, sprintf('%04d-%02d', $y, $m));
        $total += $r['total_cents'];
        foreach ($r['gerados'] as $g) {
            ok($g['valor_cents'] > 0, 'valor positivo');
        }
        if (++$m > 12) {
            $y++;
            $m = 1;
        }
    }
    eq(7, $total);
    eq(7, $c->get("/api/ferramentas/{$t['id']}")->json()['depreciacao_acumulada_cents']);
    $deps = $c->get("/api/ferramentas/{$t['id']}/historico")->json()['depreciacoes'];
    eq(7, count($deps));
    foreach ($deps as $d) {
        eq(1, $d['valor_cents']);
    }
});

test('depreciacao_nunca_excede_e_ultimo_mes_leva_saldo', function () {
    $c = client();
    $t = mk_tool($c, 'F1', ['valor_aquisicao_cents' => 10000, 'valor_residual_cents' => 1000, 'vida_util_meses' => 3,
        'data_aquisicao' => '2026-01-31']);
    eq(3000, deprec($c, '2026-02')['total_cents']);
    eq(6000, deprec($c, '2026-04')['total_cents'], 'saldo restante no ultimo mes');
    eq(9000, $c->get("/api/ferramentas/{$t['id']}")->json()['depreciacao_acumulada_cents']);
    eq(0, deprec($c, '2026-03')['total_cents']);
});

test('depreciacao_valor_zero_ignorado', function () {
    $c = client();
    mk_tool($c, 'F1', ['valor_aquisicao_cents' => 500, 'valor_residual_cents' => 500, 'vida_util_meses' => 12,
        'data_aquisicao' => '2026-01-01']);
    $r = deprec($c, '2026-02');
    eq([], $r['gerados']);
    eq(0, $r['total_cents']);
});

test('depreciacao_balancete_fecha', function () {
    $c = client();
    mk_tool($c);
    mk_tool($c, 'F2', ['valor_aquisicao_cents' => 99999, 'valor_residual_cents' => 1, 'vida_util_meses' => 7]);
    foreach (['2026-02', '2026-03', '2026-04'] as $comp) {
        deprec($c, $comp);
    }
    $b = $c->get('/api/relatorios/balancete')->json();
    eq($b['total_debitos_cents'], $b['total_creditos_cents']);
    // 99998/7 = 14285.43 -> 14285 ; F1 9000 -> 3 meses de (9000 + 14285)
    eq(3 * (9000 + 14285), $b['total_debitos_cents']);
});

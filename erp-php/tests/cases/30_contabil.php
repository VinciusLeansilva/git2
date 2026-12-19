<?php
// Plano de contas, centros de custo, lancamentos, titulos, balancete e DRE.
declare(strict_types=1);

test('plano_seed', function () {
    $c = client();
    $cod = array_column($c->get('/api/contas')->json(), 'codigo');
    foreach (['1.1.01', '1.1.02', '1.1.03', '1.2.01', '1.2.02', '2.1.01', '2.1.02', '3.1.01', '4.1.01', '4.2.01', '5.1.01',
                 '6.1.01', '6.1.02'] as $x) {
        ok(in_array($x, $cod, true), $x);
    }
    $nomes = array_column($c->get('/api/contas')->json(), 'nome');
    ok(in_array('Depreciação acumulada', $nomes, true), 'nome com acento');
});

test('contas_crud', function () {
    $c = client();
    $r = st(201, $c->post('/api/contas', ['codigo' => '1.1.09', 'nome' => 'Aplicacoes', 'tipo' => 'ATIVO', 'natureza' => 'D',
        'analitica' => true]));
    $cid = $r->json()['id'];
    eq(true, $r->json()['analitica']);
    st(409, $c->post('/api/contas', ['codigo' => '1.1.09', 'nome' => 'Dup', 'tipo' => 'ATIVO', 'natureza' => 'D']));
    st(422, $c->post('/api/contas', ['codigo' => '9', 'nome' => 'Ruim', 'tipo' => 'XXX', 'natureza' => 'D']));
    eq('Aplic', st(200, $c->put("/api/contas/$cid", ['codigo' => '1.1.09', 'nome' => 'Aplic', 'tipo' => 'ATIVO',
        'natureza' => 'D', 'analitica' => true]))->json()['nome']);
    st(200, $c->get("/api/contas/$cid"));
    st(204, $c->delete("/api/contas/$cid"));
    st(404, $c->get("/api/contas/$cid"));
});

test('conta_com_movimento_nao_exclui', function () {
    $c = client();
    $cx = conta_id($c, '1.1.01');
    $cap = conta_id($c, '3.1.01');
    st(201, lanc($c, [P($cx, 'D', 100), P($cap, 'C', 100)]));
    st(409, $c->delete("/api/contas/$cx"));
});

test('centros_custo_crud', function () {
    $c = client();
    $r = st(201, $c->post('/api/centros-custo', ['codigo' => 'CC1', 'nome' => 'Obra', 'ativo' => true]));
    $i = $r->json()['id'];
    st(409, $c->post('/api/centros-custo', ['codigo' => 'CC1', 'nome' => 'Dup']));
    eq(false, st(200, $c->put("/api/centros-custo/$i", ['codigo' => 'CC1', 'nome' => 'Obra2', 'ativo' => false]))->json()['ativo']);
    eq(1, count($c->get('/api/centros-custo')->json()));
    st(204, $c->delete("/api/centros-custo/$i"));
    st(404, $c->delete("/api/centros-custo/$i"));
});

test('lancamento_balanceado', function () {
    $c = client();
    $cx = conta_id($c, '1.1.01');
    $cap = conta_id($c, '3.1.01');
    $b = st(201, lanc($c, [P($cx, 'D', 100000), P($cap, 'C', 100000)]))->json();
    eq('MANUAL', $b['origem']);
    eq(null, $b['origem_id']);
    eq(2, count($b['partidas']));
    eq($b['id'], $c->get("/api/lancamentos/{$b['id']}")->json()['id']);
    st(404, $c->get('/api/lancamentos/9999'));
});

test('lancamento_desbalanceado_422', function () {
    $c = client();
    $cx = conta_id($c, '1.1.01');
    $cap = conta_id($c, '3.1.01');
    $r = st(422, lanc($c, [P($cx, 'D', 100), P($cap, 'C', 99)]));
    ok(str_contains($r->body, 'desbalanceadas'), 'mensagem');
    eq(['body'], $r->json()['detail'][0]['loc']);
    eq([], $c->get('/api/lancamentos')->json());
});

test('lancamento_regras_422', function () {
    $c = client();
    $cx = conta_id($c, '1.1.01');
    $cap = conta_id($c, '3.1.01');
    st(422, lanc($c, [P($cx, 'D', 100)]));
    st(422, lanc($c, []));
    st(422, lanc($c, [P($cx, 'D', 0), P($cap, 'C', 0)]));
    st(422, lanc($c, [P($cx, 'D', -5), P($cap, 'C', -5)]));
    st(422, lanc($c, [P($cx, 'X', 5), P($cap, 'C', 5)]));
    st(422, lanc($c, [P($cx, 'D', 5), P(9999, 'C', 5)]));
    st(422, lanc($c, [P($cx, 'D', 5, 9999), P($cap, 'C', 5)]));
    st(422, lanc($c, [P($cx, 'D', 5), P($cap, 'C', 5)], '10/03/2026'));
    st(422, lanc($c, [P($cx, 'D', 5), P($cap, 'C', 5)], '2026-02-30'));
    eq([], $c->get('/api/lancamentos')->json());
});

test('lancamento_conta_sintetica_422', function () {
    $c = client();
    $sint = st(201, $c->post('/api/contas', ['codigo' => '1.1', 'nome' => 'Circulante', 'tipo' => 'ATIVO', 'natureza' => 'D',
        'analitica' => false]))->json();
    st(422, lanc($c, [P($sint['id'], 'D', 5), P(conta_id($c, '3.1.01'), 'C', 5)]));
});

test('lancamento_imutavel', function () {
    $c = client();
    $i = st(201, lanc($c, [P(conta_id($c, '1.1.01'), 'D', 5), P(conta_id($c, '3.1.01'), 'C', 5)]))->json()['id'];
    st(405, $c->put("/api/lancamentos/$i", []));
    st(405, $c->delete("/api/lancamentos/$i"));
});

test('lancamentos_filtro_periodo', function () {
    $c = client();
    $cx = conta_id($c, '1.1.01');
    $cap = conta_id($c, '3.1.01');
    lanc($c, [P($cx, 'D', 5), P($cap, 'C', 5)], '2026-01-10');
    lanc($c, [P($cx, 'D', 7), P($cap, 'C', 7)], '2026-03-10');
    $r = $c->get('/api/lancamentos', ['inicio' => '2026-02-01', 'fim' => '2026-12-31'])->json();
    eq(1, count($r));
    eq('2026-03-10', $r[0]['data']);
});

test('titulos_fluxo', function () {
    $c = client();
    $p = mk_parceiro($c);
    $r = st(201, $c->post('/api/titulos', ['tipo' => 'PAGAR', 'parceiro_id' => $p['id'], 'descricao' => 'Aluguel',
        'valor_cents' => 50000, 'vencimento' => '2026-04-05', 'conta_contrapartida_id' => conta_id($c, '6.1.01')]));
    eq('ABERTO', $r->json()['status']);
    $tid = $r->json()['id'];
    eq(1, count($c->get('/api/titulos', ['tipo' => 'PAGAR', 'status' => 'ABERTO'])->json()));
    eq([], $c->get('/api/titulos', ['tipo' => 'RECEBER'])->json());
    $cx = conta_id($c, '1.1.01');
    $b = st(200, $c->post("/api/titulos/$tid/baixar", ['data_pagamento' => '2026-04-05', 'conta_id' => $cx]));
    eq('PAGO', $b->json()['status']);
    eq('2026-04-05', $b->json()['data_pagamento']);
    st(409, $c->post("/api/titulos/$tid/baixar", ['data_pagamento' => '2026-04-06', 'conta_id' => $cx]));
    st(409, $c->post("/api/titulos/$tid/cancelar"));
    $ls = $c->get('/api/lancamentos')->json();
    eq(1, count($ls));
    eq('TITULO', $ls[0]['origem']);
    $pares = array_map(fn($x) => [$x['tipo'], $x['valor_cents'], $x['conta_id']], $ls[0]['partidas']);
    eq([['D', 50000, conta_id($c, '6.1.01')], ['C', 50000, $cx]], $pares);
});

test('titulo_receber_baixa_usa_clientes', function () {
    $c = client();
    $p = mk_parceiro($c);
    $tid = st(201, $c->post('/api/titulos', ['tipo' => 'RECEBER', 'parceiro_id' => $p['id'], 'valor_cents' => 300,
        'vencimento' => '2026-04-05']))->json()['id'];
    $bancos = conta_id($c, '1.1.02');
    $t = st(200, $c->post("/api/titulos/$tid/baixar", ['data_pagamento' => '2026-04-07', 'conta_id' => $bancos]))->json();
    eq(conta_id($c, '1.1.03'), $t['conta_contrapartida_id']);
    $pp = $c->get('/api/lancamentos')->json()[0]['partidas'];
    eq([[$bancos, 'D'], [conta_id($c, '1.1.03'), 'C']], array_map(fn($x) => [$x['conta_id'], $x['tipo']], $pp));
});

test('titulo_baixa_conta_invalida_e_cancelar', function () {
    $c = client();
    $p = mk_parceiro($c);
    $tid = st(201, $c->post('/api/titulos', ['tipo' => 'RECEBER', 'parceiro_id' => $p['id'], 'descricao' => 'x',
        'valor_cents' => 100, 'vencimento' => '2026-04-05']))->json()['id'];
    st(422, $c->post("/api/titulos/$tid/baixar", ['data_pagamento' => '2026-04-05', 'conta_id' => conta_id($c, '4.1.01')]));
    st(422, $c->post("/api/titulos/$tid/baixar", ['data_pagamento' => '2026-04-05', 'conta_id' => 9999]));
    eq('CANCELADO', st(200, $c->post("/api/titulos/$tid/cancelar"))->json()['status']);
    st(409, $c->post("/api/titulos/$tid/cancelar"));
    st(404, $c->post('/api/titulos/999/cancelar'));
    st(404, $c->post('/api/titulos/999/baixar', ['data_pagamento' => '2026-04-05', 'conta_id' => conta_id($c, '1.1.01')]));
});

test('titulo_validacoes', function () {
    $c = client();
    $p = mk_parceiro($c);
    $base = ['tipo' => 'PAGAR', 'parceiro_id' => $p['id'], 'descricao' => 'x', 'valor_cents' => 100,
        'vencimento' => '2026-04-05', 'conta_contrapartida_id' => conta_id($c, '6.1.01')];
    st(422, $c->post('/api/titulos', array_merge($base, ['valor_cents' => 0])));
    st(422, $c->post('/api/titulos', array_merge($base, ['tipo' => 'X'])));
    st(422, $c->post('/api/titulos', array_merge($base, ['vencimento' => 'amanha'])));
    st(404, $c->post('/api/titulos', array_merge($base, ['parceiro_id' => 999])));
    st(404, $c->post('/api/titulos', array_merge($base, ['conta_contrapartida_id' => 999])));
    st(422, $c->post('/api/titulos', array_merge($base, ['valor_cents' => 10.5])));
    st(422, $c->post('/api/titulos', array_merge($base, ['descricao' => str_repeat('d', 121)])));
});

test('titulo_pagar_exige_contrapartida', function () {
    $c = client();
    $p = mk_parceiro($c);
    $base = ['tipo' => 'PAGAR', 'parceiro_id' => $p['id'], 'descricao' => 'x', 'valor_cents' => 100, 'vencimento' => '2026-04-05'];
    st(422, $c->post('/api/titulos', $base));
    st(422, $c->post('/api/titulos', $base + ['conta_contrapartida_id' => null]));
    st(201, $c->post('/api/titulos', $base + ['conta_contrapartida_id' => conta_id($c, '6.1.01')]));
    st(201, $c->post('/api/titulos', array_merge($base, ['tipo' => 'RECEBER'])));
});

function seed_dre(Client $c): int
{
    $cx = conta_id($c, '1.1.01');
    $cap = conta_id($c, '3.1.01');
    $rec = conta_id($c, '4.1.01');
    $ded = conta_id($c, '4.2.01');
    $imp = conta_id($c, '2.1.02');
    $cmv = conta_id($c, '5.1.01');
    $desp = conta_id($c, '6.1.01');
    $cc = st(201, $c->post('/api/centros-custo', ['codigo' => 'CC1', 'nome' => 'Obra']))->json()['id'];
    st(201, lanc($c, [P($cx, 'D', 500000), P($cap, 'C', 500000)], '2026-01-02'));
    st(201, lanc($c, [P($cx, 'D', 100000), P($rec, 'C', 100000)], '2026-03-02'));
    st(201, lanc($c, [P($ded, 'D', 10000), P($imp, 'C', 10000)], '2026-03-02'));
    st(201, lanc($c, [P($cmv, 'D', 30000, $cc), P($cx, 'C', 30000)], '2026-03-03'));
    st(201, lanc($c, [P($desp, 'D', 5000, $cc), P($cx, 'C', 5000)], '2026-03-04'));
    return $cc;
}

test('balancete', function () {
    $c = client();
    seed_dre($c);
    $b = st(200, $c->get('/api/relatorios/balancete', ['inicio' => '2026-03-01', 'fim' => '2026-03-31']))->json();
    eq(145000, $b['total_debitos_cents']);
    eq($b['total_debitos_cents'], $b['total_creditos_cents'], 'D == C');
    $by = array_column($b['contas'], null, 'codigo');
    eq(500000, $by['1.1.01']['saldo_anterior_cents']);
    eq(100000, $by['1.1.01']['debitos_cents']);
    eq(35000, $by['1.1.01']['creditos_cents']);
    eq(565000, $by['1.1.01']['saldo_final_cents']);
    eq(100000, $by['4.1.01']['saldo_final_cents'], 'natureza credora');
    eq('2026-03-01', $b['inicio']);
    // periodo completo: soma de saldos finais devedores == credores
    $t = $c->get('/api/relatorios/balancete')->json();
    eq($t['total_debitos_cents'], $t['total_creditos_cents']);
    eq(null, $t['inicio']);
});

test('balancete_vazio', function () {
    $b = client()->get('/api/relatorios/balancete')->json();
    eq([], $b['contas']);
    eq(0, $b['total_debitos_cents']);
});

test('dre', function () {
    $c = client();
    $cc = seed_dre($c);
    $d = st(200, $c->get('/api/relatorios/dre', ['inicio' => '2026-01-01', 'fim' => '2026-12-31']))->json();
    eq(100000, $d['receita_bruta_cents']);
    eq(10000, $d['deducoes_cents']);
    eq(90000, $d['receita_liquida_cents']);
    eq(30000, $d['custos_cents']);
    eq(60000, $d['lucro_bruto_cents']);
    eq(5000, $d['despesas_cents']);
    eq(55000, $d['resultado_cents']);
    eq(null, $d['centro_custo_id']);
    $f = $c->get('/api/relatorios/dre', ['centro_custo_id' => $cc])->json();
    eq(0, $f['receita_bruta_cents']);
    eq(30000, $f['custos_cents']);
    eq(5000, $f['despesas_cents']);
    eq(-35000, $f['resultado_cents']);
    eq($cc, $f['centro_custo_id']);
});

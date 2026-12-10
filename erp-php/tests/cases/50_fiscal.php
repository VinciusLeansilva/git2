<?php
// Regras fiscais: CST/CSOSN, PIS/COFINS NT, totais, IE, qtd, homologacao.
declare(strict_types=1);

test('pis_cofins_nt_zerados_e_totais', function () {
    [$c, $p] = nfe_ctx();
    $prod = mk_produto($c, 'NT', ['cst_pis' => '04', 'aliq_pis' => 1.65, 'cst_cofins' => '06', 'aliq_cofins' => 7.6,
        'cst_icms' => '40']);
    $n = st(201, emitir($c, $p, $prod, 2))->json();
    $x = xml_of($c, $n);
    eq('04', xv($x, '//n:PIS/n:PISNT/n:CST'));
    eq('06', xv($x, '//n:COFINS/n:COFINSNT/n:CST'));
    foreach (['vPIS', 'vCOFINS', 'vICMS', 'vBC'] as $t) {
        eq('0.00', xv($x, "//n:ICMSTot/n:$t"), $t);
    }
    $d = $c->get("/api/nfe/{$n['id']}")->json()['itens'][0];
    foreach (['pis_valor_cents', 'cofins_valor_cents', 'icms_valor_cents', 'pis_base_cents', 'icms_base_cents', 'cofins_base_cents'] as $k) {
        eq(0, $d[$k], $k);
    }
    $ls = $c->get('/api/lancamentos')->json();
    eq(1, count($ls), 'nada de tributos contabilizados');
    ok(str_starts_with($ls[0]['historico'], 'Venda'), 'apenas venda');
});

test('totais_igualam_soma_das_tags', function () {
    [$c, $p] = nfe_ctx();
    $a = mk_produto($c, 'A');
    $b = mk_produto($c, 'B', ['cst_pis' => '05', 'cst_cofins' => '99', 'aliq_cofins' => 3.0, 'cst_icms' => '41']);
    $n = st(201, $c->post('/api/nfe', ['parceiro_id' => $p['id'], 'vencimento' => '2026-06-30',
        'itens' => [['produto_id' => $a['id'], 'qtd' => 3, 'valor_unit_cents' => 3333],
            ['produto_id' => $b['id'], 'qtd' => 1.5, 'valor_unit_cents' => 777]]]))->json();
    $x = xml_of($c, $n);
    foreach (['vICMS' => '//n:det/n:imposto/n:ICMS//n:vICMS', 'vPIS' => '//n:det/n:imposto/n:PIS//n:vPIS',
                 'vCOFINS' => '//n:det/n:imposto/n:COFINS//n:vCOFINS', 'vProd' => '//n:det/n:prod/n:vProd',
                 'vBC' => '//n:det/n:imposto/n:ICMS//n:vBC'] as $tag => $q) {
        $soma = 0;
        foreach ($x->query($q) as $e) {
            $soma += cents($e->textContent);
        }
        eq(cents(xv($x, "//n:ICMSTot/n:$tag")), $soma, $tag);
    }
    eq('99', xv($x, '//n:det[2]/n:imposto/n:COFINS/n:COFINSOutr/n:CST'));
    // 1.5 * 777 = 1165.5 -> 1166 ; COFINS 3% de 1166 = 34.98 -> 35
    eq('11.66', xv($x, '//n:det[2]/n:prod/n:vProd'));
    eq('0.35', xv($x, '//n:det[2]//n:COFINSOutr/n:vCOFINS'));
    eq('3.0000', xv($x, '//n:det[2]//n:COFINSOutr/n:pCOFINS'));
    // tributos contabilizados == soma do XML
    $imp = cents(xv($x, '//n:ICMSTot/n:vICMS')) + cents(xv($x, '//n:ICMSTot/n:vPIS')) + cents(xv($x, '//n:ICMSTot/n:vCOFINS'));
    $trib = array_values(array_filter($c->get('/api/lancamentos')->json(), fn($l) => str_starts_with($l['historico'], 'Tributos')));
    eq($imp, $trib[0]['partidas'][0]['valor_cents']);
});

test('icms_40_41_50_mapeia_cst', function () {
    [$c, $p] = nfe_ctx();
    foreach (['40', '41', '50'] as $cst) {
        $prod = mk_produto($c, "I$cst", ['cst_icms' => $cst]);
        $x = xml_of($c, st(201, emitir($c, $p, $prod))->json());
        eq($cst, xv($x, '//n:ICMS/n:ICMS40/n:CST'));
        eq(null, xv($x, '//n:ICMS/n:ICMS40/n:vICMS'));
    }
});

test('codigos_nao_implementados_422', function () {
    $c = client();
    foreach ([['cst_icms', '10'], ['cst_icms', '60'], ['cst_icms', '101'], ['cst_icms', 'abc'], ['cst_icms', '900'],
                 ['cst_pis', '03'], ['cst_pis', '00'], ['cst_pis', '50'], ['cst_cofins', '03'], ['cst_cofins', '100'],
                 ['cst_pis', '١١']] as [$campo, $valor]) {
        st(422, $c->post('/api/produtos', prod_body('X', [$campo => $valor])), "$campo=$valor");
    }
});

test('codigos_aceitos', function () {
    $c = client();
    foreach (['00', '40', '41', '50', '102', '103', '300', '400'] as $cst) {
        st(201, $c->post('/api/produtos', prod_body("X$cst", ['cst_icms' => $cst])), $cst);
    }
    foreach (['01', '02', '04', '05', '06', '07', '08', '09', '49', '99'] as $cst) {
        st(201, $c->post('/api/produtos', prod_body("Y$cst", ['cst_pis' => $cst, 'cst_cofins' => $cst])), $cst);
    }
});

test('crt3_rejeita_csosn_na_emissao', function () {
    [$c, $p] = nfe_ctx();
    $prod = mk_produto($c, 'SN', ['cst_icms' => '102']);
    $r = st(422, emitir($c, $p, $prod));
    ok(str_contains($r->detail(), 'CRT'), 'mensagem CRT');
    eq([], $c->get('/api/nfe')->json());
    eq(1, $c->get('/api/empresa')->json()['prox_numero_nfe']);
});

test('crt12_rejeita_cst_na_emissao', function () {
    foreach ([1, 2] as $crt) {
        reset_db();
        $c = client();
        mk_empresa($c, $crt);
        $p = mk_parceiro($c);
        $prod = mk_produto($c, 'C');
        $r = st(422, emitir($c, $p, $prod));
        ok(str_contains($r->detail(), 'CRT'), 'mensagem CRT');
    }
});

test('simples_csosn_xml', function () {
    foreach (['102', '103', '300', '400'] as $csosn) {
        reset_db();
        $c = client();
        mk_empresa($c, 1);
        $p = mk_parceiro($c);
        $prod = mk_produto($c, 'S', ['cst_icms' => $csosn, 'aliq_icms' => 0]);
        $x = xml_of($c, st(201, emitir($c, $p, $prod))->json());
        eq($csosn, xv($x, '//n:ICMS/n:ICMSSN102/n:CSOSN'));
        eq('0.00', xv($x, '//n:ICMSTot/n:vICMS'));
    }
});

test('empresa_sem_ie_nao_emite', function () {
    $c = client();
    st(200, $c->put('/api/empresa', array_merge(empresa_payload(), ['ie' => ''])));
    $r = st(422, emitir($c, mk_parceiro($c), mk_produto($c)));
    ok(str_contains($r->detail(), 'IE'), 'mensagem IE');
});

test('empresa_ie_isento_explicito', function () {
    $c = client();
    eq('ISENTO', st(200, $c->put('/api/empresa', array_merge(empresa_payload(), ['ie' => 'isento'])))->json()['ie']);
    $x = xml_of($c, st(201, emitir($c, mk_parceiro($c), mk_produto($c)))->json());
    eq('ISENTO', xv($x, '//n:emit/n:IE'));
});

test('qtd_mais_de_4_casas_422', function () {
    [$c, $p, $prod] = nfe_ctx();
    st(422, emitir($c, $p, $prod, 1.00001));
    st(422, emitir($c, $p, $prod, 0.00001));
    $r = st(201, emitir($c, $p, $prod, 1.2345));
    eq(12345, $r->json()['valor_total_cents']);
    eq(1.2345, $r->json()['itens'][0]['qtd']);
    eq('1.2345', xv(xml_of($c, $r->json()), '//n:det/n:prod/n:qCom'));
});

test('valor_item_excedendo_limite_422', function () {
    [$c, $p, $prod] = nfe_ctx();
    st(422, $c->post('/api/nfe', ['parceiro_id' => $p['id'], 'vencimento' => '2026-06-30',
        'itens' => [['produto_id' => $prod['id'], 'qtd' => 1e9, 'valor_unit_cents' => 10 ** 13]]]));
    // soma de itens acima do limite
    st(422, $c->post('/api/nfe', ['parceiro_id' => $p['id'], 'vencimento' => '2026-06-30',
        'itens' => [['produto_id' => $prod['id'], 'qtd' => 1, 'valor_unit_cents' => 10 ** 13],
            ['produto_id' => $prod['id'], 'qtd' => 1, 'valor_unit_cents' => 1]]]));
    eq([], $c->get('/api/nfe')->json());
});

test('valores_grandes_exatos_sem_float', function () {
    [$c, $p] = nfe_ctx();
    $prod = mk_produto($c, 'G', ['aliq_icms' => 17.99, 'aliq_pis' => 0.65, 'aliq_cofins' => 3.0]);
    // 999999.9999 * 1000000 cents = 999999999900 cents (exato)
    $n = st(201, $c->post('/api/nfe', ['parceiro_id' => $p['id'], 'vencimento' => '2026-06-30',
        'itens' => [['produto_id' => $prod['id'], 'qtd' => 999999.9999, 'valor_unit_cents' => 1000000]]]))->json();
    eq(999999999900, $n['valor_total_cents']);
    // ICMS: 999999999900 * 17.99% = 179899999982.01 -> 179899999982
    eq(179899999982, $n['itens'][0]['icms_valor_cents']);
    // PIS: * 0.65% = 6499999999.35 -> 6499999999
    eq(6499999999, $n['itens'][0]['pis_valor_cents']);
    eq('9999999999.00', xv(xml_of($c, $n), '//n:ICMSTot/n:vNF'));
});

test('dest_xnome_homologacao', function () {
    [$c, $p, $prod] = nfe_ctx();
    $x = xml_of($c, st(201, emitir($c, $p, $prod))->json());
    eq(HOMOLOG, xv($x, '//n:dest/n:xNome'));
    eq('Cliente Um', $c->get("/api/parceiros/{$p['id']}")->json()['nome'], 'cadastro intacto');
});

test('ind_ie_dest_1_exige_ie', function () {
    $c = client();
    mk_empresa($c);
    $body = ['tipo' => 'CLIENTE', 'cpf_cnpj' => '11222333000181', 'nome' => 'PJ', 'ind_ie_dest' => 1, 'ie' => ''];
    $p = st(201, $c->post('/api/parceiros', $body))->json();
    $prod = mk_produto($c, 'Q');
    $r = st(422, emitir($c, $p, $prod));
    ok(str_contains($r->detail(), 'IE'), 'mensagem');
    st(200, $c->put("/api/parceiros/{$p['id']}", array_merge($body, ['ie' => '111222333444'])));
    $x = xml_of($c, st(201, emitir($c, $p, $prod))->json());
    eq('111222333444', xv($x, '//n:dest/n:IE'));
    eq('11222333000181', xv($x, '//n:dest/n:CNPJ'));
    eq('1', xv($x, '//n:dest/n:indIEDest'));
});

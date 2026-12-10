<?php
// Empresa, parceiros, produtos.
declare(strict_types=1);

test('empresa_validacao', function () {
    $c = client();
    $p = empresa_payload();
    st(422, $c->put('/api/empresa', array_merge($p, ['cnpj' => '11.222.333/0001-82'])));
    st(422, $c->put('/api/empresa', array_merge($p, ['cnpj' => '00000000000000'])));
    st(422, $c->put('/api/empresa', array_merge($p, ['crt' => 7])));
    st(422, $c->put('/api/empresa', array_merge($p, ['cod_municipio' => '123'])));
    st(422, $c->put('/api/empresa', array_merge($p, ['uf' => 'S1'])));
    st(422, $c->put('/api/empresa', array_merge($p, ['cep' => '123'])));
    $ok = st(200, $c->put('/api/empresa', array_merge($p, ['uf' => 'sp'])))->json();
    eq('11222333000181', $ok['cnpj']);
    eq('SP', $ok['uf']);
    eq(1, $ok['id']);
    eq($ok, st(200, $c->get('/api/empresa'))->json());
});

test('empresa_prox_numero_e_serie', function () {
    $c = client();
    $r = st(200, $c->put('/api/empresa', array_merge(empresa_payload(), ['prox_numero_nfe' => 500])));
    eq(500, $r->json()['prox_numero_nfe']);
    eq(500, $c->get('/api/empresa')->json()['prox_numero_nfe']);
    st(422, $c->put('/api/empresa', array_merge(empresa_payload(), ['prox_numero_nfe' => 0])));
    st(422, $c->put('/api/empresa', array_merge(empresa_payload(), ['prox_numero_nfe' => -3])));
    eq(500, st(200, $c->put('/api/empresa', empresa_payload()))->json()['prox_numero_nfe'], 'omitido mantem');
    st(422, $c->put('/api/empresa', array_merge(empresa_payload(), ['serie_nfe' => 0])));
});

test('ie_validacao', function () {
    $c = client();
    st(422, $c->put('/api/empresa', array_merge(empresa_payload(), ['ie' => 'abc'])));
    st(422, $c->put('/api/empresa', array_merge(empresa_payload(), ['ie' => '1'])));
    eq('ISENTO', st(200, $c->put('/api/empresa', array_merge(empresa_payload(), ['ie' => 'isento'])))->json()['ie']);
    eq('123456789', st(200, $c->put('/api/empresa', array_merge(empresa_payload(), ['ie' => '123.456.789'])))->json()['ie']);
});

test('parceiros_crud_e_cpf_cnpj', function () {
    $c = client();
    $p = ['tipo' => 'FORNECEDOR', 'cpf_cnpj' => '11.222.333/0001-81', 'nome' => 'Forn'];
    $r = st(201, $c->post('/api/parceiros', $p));
    eq('11222333000181', $r->json()['cpf_cnpj']);
    eq(9, $r->json()['ind_ie_dest']);
    $i = $r->json()['id'];
    st(409, $c->post('/api/parceiros', $p));
    st(422, $c->post('/api/parceiros', array_merge($p, ['cpf_cnpj' => '123'])));
    st(422, $c->post('/api/parceiros', array_merge($p, ['cpf_cnpj' => '529.982.247-26'])));
    st(422, $c->post('/api/parceiros', array_merge($p, ['cpf_cnpj' => '111.111.111-11'])));
    st(422, $c->post('/api/parceiros', array_merge($p, ['cpf_cnpj' => '11.222.333/0001-82'])));
    st(422, $c->post('/api/parceiros', array_merge($p, ['cpf_cnpj' => '529.982.247-25', 'tipo' => 'X'])));
    st(422, $c->post('/api/parceiros', array_merge($p, ['cpf_cnpj' => '529.982.247-25', 'ind_ie_dest' => 3])));
    eq('Novo', st(200, $c->put("/api/parceiros/$i", array_merge($p, ['nome' => 'Novo'])))->json()['nome']);
    st(404, $c->put('/api/parceiros/999', $p));
    eq(1, count($c->get('/api/parceiros')->json()));
    $r = st(204, $c->delete("/api/parceiros/$i"));
    eq('', $r->body);
    st(404, $c->get("/api/parceiros/$i"));
    eq('parceiro nao encontrado(a)', $c->get("/api/parceiros/$i")->detail());
});

test('cpf_valido_aceito', function () {
    $c = client();
    $r = st(201, $c->post('/api/parceiros', ['tipo' => 'CLIENTE', 'cpf_cnpj' => '529.982.247-25', 'nome' => 'PF']));
    eq('52998224725', $r->json()['cpf_cnpj']);
});

test('produtos_crud', function () {
    $c = client();
    $produto = mk_produto($c);
    eq(18.0, $produto['aliq_icms']);
    eq(1.65, $produto['aliq_pis']);
    $base = $produto;
    unset($base['id']);
    st(409, $c->post('/api/produtos', $base));
    st(422, $c->post('/api/produtos', array_merge($base, ['codigo' => 'P2', 'ncm' => '123'])));
    st(422, $c->post('/api/produtos', array_merge($base, ['codigo' => 'P2', 'cfop' => '12'])));
    st(422, $c->post('/api/produtos', array_merge($base, ['codigo' => 'P2', 'cfop' => '8102'])));
    st(422, $c->post('/api/produtos', array_merge($base, ['codigo' => 'P2', 'preco_cents' => -1])));
    eq('Nova', st(200, $c->put("/api/produtos/{$produto['id']}", array_merge($base, ['descricao' => 'Nova'])))->json()['descricao']);
    st(404, $c->get('/api/produtos/999'));
    $min = st(201, $c->post('/api/produtos', ['codigo' => 'M', 'descricao' => 'd', 'ncm' => '84713012', 'cfop' => '5102',
        'preco_cents' => 5]))->json();
    eq('UN', $min['unidade']);
    eq('00', $min['cst_icms']);
    eq('01', $min['cst_pis']);
    eq(0.0, $min['aliq_icms']);
});

test('produto_e_parceiro_usados_nao_excluem', function () {
    $c = client();
    mk_empresa($c);
    $p = mk_parceiro($c);
    $prod = mk_produto($c);
    st(201, emitir($c, $p, $prod));
    st(409, $c->delete("/api/produtos/{$prod['id']}"));
    st(409, $c->delete("/api/parceiros/{$p['id']}"));
});

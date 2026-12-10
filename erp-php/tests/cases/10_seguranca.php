<?php
// Cabecalhos, erros sem vazamento, limites e caracteres de controle.
declare(strict_types=1);

test('headers_de_seguranca', function () {
    $c = client();
    foreach (['/', '/api/empresa', '/api/me'] as $p) {
        $r = $c->get($p);
        eq('nosniff', $r->header('x-content-type-options'), $p);
        eq('DENY', $r->header('x-frame-options'), $p);
        eq('same-origin', $r->header('referrer-policy'), $p);
        $csp = (string)$r->header('content-security-policy');
        ok(str_contains($csp, "default-src 'self'") && str_contains($csp, "frame-ancestors 'none'"), "CSP $p");
    }
    ok($c->get('/api/empresa')->header('x-powered-by') === null, 'sem X-Powered-By');
});

test('excecao_generica_nao_vaza_e_faz_rollback', function () {
    global $DATA;
    $c = client();
    mk_empresa($c);
    $p = mk_parceiro($c);
    $prod = mk_produto($c, 'A', ['preco_cents' => 1000]);
    $r = $c->post('/api/nfe', ['parceiro_id' => $p['id'], 'vencimento' => '2026-06-30',
        'itens' => [['produto_id' => $prod['id'], 'qtd' => 1]]], [], ['X-Test-Fault: nfe_lancamento_2']);
    st(500, $r);
    eq(['detail' => 'Erro interno'], $r->json());
    ok(!str_contains($r->body, 'passwd'), 'nao vaza mensagem');
    eq('DENY', $r->header('x-frame-options'));
    ok(str_contains((string)@file_get_contents("$DATA/logs/erp.log"), 'passwd'), 'erro registrado no log protegido');
    // rollback completo
    eq([], $c->get('/api/nfe')->json());
    eq([], $c->get('/api/titulos')->json());
    eq([], $c->get('/api/lancamentos')->json());
    eq(1, $c->get('/api/empresa')->json()['prox_numero_nfe']);
});

function parc(array $kw = []): array
{
    return array_merge(['tipo' => 'CLIENTE', 'cpf_cnpj' => CPF_OK, 'nome' => 'Fulano'], $kw);
}

test('campos_opcionais_aceitam_null', function () {
    $c = client();
    $r = st(201, $c->post('/api/parceiros', parc(['email' => null, 'ie' => null, 'obs' => null, 'logradouro' => null])));
    eq('', $r->json()['email']);
    eq('', $r->json()['ie']);
    $r = st(200, $c->put('/api/empresa', array_merge(empresa_payload(), ['ie' => null, 'nome_fantasia' => null])));
    eq('', $r->json()['nome_fantasia']);
});

test('campo_obrigatorio_null_rejeitado', function () {
    $c = client();
    $r = st(422, $c->post('/api/parceiros', parc(['nome' => null])));
    eq(['body', 'nome'], $r->json()['detail'][0]['loc']);
    st(422, $c->put('/api/empresa', array_merge(empresa_payload(), ['uf' => null])));
    st(422, $c->post('/api/produtos', prod_body('U', ['unidade' => null])));
});

test('caracteres_de_controle_rejeitados', function () {
    $c = client();
    foreach (["\x00", "\x01", "\x08", "\x0b", "\x0c", "\x0e", "\x1f"] as $ch) {
        st(422, $c->post('/api/parceiros', parc(['nome' => "a{$ch}b"])), bin2hex($ch));
        st(422, $c->post('/api/centros-custo', ['codigo' => "X$ch", 'nome' => 'n']), bin2hex($ch));
        st(422, $c->post('/api/parceiros', parc(['cpf_cnpj' => CPF_OK . $ch])), 'cpf ' . bin2hex($ch));
    }
});

test('tab_e_newline_permitidos', function () {
    $c = client();
    st(201, $c->post('/api/centros-custo', ['codigo' => 'A', 'nome' => "linha1\nlinha2\tx\r"]));
});

test('max_length_strings', function () {
    $c = client();
    st(422, $c->post('/api/parceiros', parc(['nome' => str_repeat('a', 61)])));
    st(201, $c->post('/api/parceiros', parc(['nome' => str_repeat('a', 60)])));
    st(422, $c->post('/api/parceiros', parc(['cpf_cnpj' => '11222333000181', 'nome' => 'b', 'email' => str_repeat('e', 200)])));
    // contagem por caractere (UTF-8), nao por byte
    st(201, $c->post('/api/parceiros', parc(['cpf_cnpj' => '11222333000181', 'nome' => str_repeat('é', 60)])));
});

test('ncm_cfop_somente_digitos_ascii', function () {
    $c = client();
    $base = ['codigo' => 'Z', 'descricao' => 'd', 'ncm' => '84713012', 'cfop' => '5102', 'preco_cents' => 1];
    st(422, $c->post('/api/produtos', array_merge($base, ['ncm' => '٨٤٧١٣٠١٢'])));
    st(422, $c->post('/api/produtos', array_merge($base, ['cfop' => '５１０２'])));
    st(422, $c->post('/api/produtos', array_merge($base, ['ncm' => "84713012\n"])));
    st(422, $c->post('/api/produtos', array_merge($base, ['cfop' => "5102\n"])));
    st(201, $c->post('/api/produtos', $base));
});

test('cpf_com_digitos_unicode_rejeitado', function () {
    st(422, client()->post('/api/parceiros', parc(['cpf_cnpj' => '٥٢٩٩٨٢٢٤٧٢٥'])));
});

test('limites_numericos', function () {
    $c = client();
    $p = mk_parceiro($c);
    $b = ['codigo' => 'L', 'descricao' => 'd', 'ncm' => '84713012', 'cfop' => '5102'];
    st(422, $c->post('/api/produtos', $b + ['preco_cents' => 10 ** 13 + 1]));
    st(422, $c->post('/api/produtos', $b + ['preco_cents' => -1]));
    st(422, $c->post('/api/produtos', $b + ['preco_cents' => 10.5]));
    st(422, $c->post('/api/produtos', $b + ['preco_cents' => '100']));
    st(422, $c->post('/api/produtos', $b + ['preco_cents' => true]));
    st(422, $c->post('/api/produtos', $b + ['preco_cents' => 1, 'aliq_icms' => 100.01]));
    $base = ['tipo' => 'RECEBER', 'parceiro_id' => $p['id'], 'descricao' => 'x', 'vencimento' => '2026-04-05'];
    st(422, $c->post('/api/titulos', $base + ['valor_cents' => 10 ** 13 + 1]));
    st(201, $c->post('/api/titulos', $base + ['valor_cents' => 10 ** 13]));
    st(422, $c->req('POST', '/api/titulos', null, [], [],
        '{"tipo":"RECEBER","parceiro_id":1180591620717411303424,"descricao":"x","vencimento":"2026-04-05","valor_cents":100}'));
});

test('lancamento_limites', function () {
    $c = client();
    $cx = conta_id($c, '1.1.01');
    $cap = conta_id($c, '3.1.01');
    $ok = ['data' => '2026-03-10', 'historico' => 'h', 'partidas' => [P($cx, 'D', 1), P($cap, 'C', 1)]];
    st(422, $c->post('/api/lancamentos', array_merge($ok, ['historico' => str_repeat('h', 501)])));
    st(201, $c->post('/api/lancamentos', array_merge($ok, ['historico' => str_repeat('h', 500)])));
    $many = [];
    for ($i = 0; $i < 101; $i++) {
        $many[] = P($cx, 'D', 1);
        $many[] = P($cap, 'C', 1);
    }
    st(422, $c->post('/api/lancamentos', array_merge($ok, ['partidas' => $many])));
    st(201, $c->post('/api/lancamentos', array_merge($ok, ['partidas' => array_slice($many, 0, 200)])));
    st(422, $c->post('/api/lancamentos', array_merge($ok, ['partidas' => [P($cx, 'D', 10 ** 13 + 1), P($cap, 'C', 10 ** 13 + 1)]])));
});

test('nfe_item_limites', function () {
    $c = client();
    mk_empresa($c);
    $p = mk_parceiro($c);
    $prod = mk_produto($c);
    $base = ['parceiro_id' => $p['id'], 'vencimento' => '2026-06-30'];
    $item = fn(array $k = []) => array_merge(['produto_id' => $prod['id'], 'qtd' => 1], $k);
    st(422, $c->post('/api/nfe', $base + ['itens' => [$item(['qtd' => 1e9 + 1])]]));
    st(422, $c->post('/api/nfe', $base + ['itens' => [$item(['valor_unit_cents' => 10 ** 13 + 1])]]));
    st(422, $c->post('/api/nfe', $base + ['itens' => array_fill(0, 991, $item())]));
    st(422, $c->post('/api/nfe', $base + ['itens' => [$item()], 'natureza_op' => str_repeat('n', 61)]));
    st(422, $c->post('/api/nfe', $base + ['itens' => [$item()], 'forma_pag' => "01\n"]));
    st(422, $c->req('POST', '/api/nfe', null, [], [],
        '{"parceiro_id":1,"vencimento":"2026-06-30","itens":[{"produto_id":1,"qtd":NaN}]}'));
    st(422, $c->req('POST', '/api/nfe', null, [], [],
        '{"parceiro_id":1,"vencimento":"2026-06-30","itens":[{"produto_id":1,"qtd":Infinity}]}'));
    eq([], $c->get('/api/nfe')->json());
});

test('ferramenta_limites', function () {
    $c = client();
    $base = ['codigo_patrimonial' => 'F', 'descricao' => 'd', 'valor_aquisicao_cents' => 100, 'vida_util_meses' => 12,
        'data_aquisicao' => '2026-01-01'];
    st(422, $c->post('/api/ferramentas', array_merge($base, ['valor_aquisicao_cents' => 10 ** 13 + 1])));
    st(422, $c->post('/api/ferramentas', array_merge($base, ['descricao' => str_repeat('x', 121)])));
    st(422, $c->post('/api/ferramentas', array_merge($base, ['vida_util_meses' => 1201])));
    st(201, $c->post('/api/ferramentas', $base));
});

test('query_patterns_ascii', function () {
    $c = client();
    st(422, $c->get('/api/lancamentos', ['inicio' => '٢٠٢٦-٠١-٠١']));
    st(422, $c->post('/api/ferramentas/depreciacao', null, ['competencia' => '٢٠٢٦-٠٢']));
    st(422, $c->get('/api/titulos', ['tipo' => 'X']));
    st(422, $c->get('/api/relatorios/dre', ['centro_custo_id' => 'abc']));
});

test('sql_injection_e_unicode_em_texto', function () {
    $c = client();
    $nome = "Zé'; DROP TABLE parceiros;-- 日本 😀";
    $r = st(201, $c->post('/api/parceiros', ['tipo' => 'AMBOS', 'cpf_cnpj' => '52998224725', 'nome' => $nome]));
    eq($nome, $r->json()['nome']);
    eq(1, count($c->get('/api/parceiros')->json()));
    st(422, $c->get('/api/lancamentos', ['inicio' => "2026-01-01' OR 1=1 --"]));
});

test('corpo_nao_json_rejeitado', function () {
    $c = client();
    $r = $c->req('POST', '/api/centros-custo', null, [], ['Content-Type: application/x-www-form-urlencoded'], 'codigo=A&nome=B');
    // curl acrescenta o content-type json apenas quando ha corpo json; aqui forcamos form
    ok(in_array($r->status, [422], true), 'form-urlencoded rejeitado: ' . $r->status);
    st(422, $c->req('POST', '/api/centros-custo', null, [], [], '[1,2]'));
    st(422, $c->req('POST', '/api/centros-custo', null, [], [], '"texto"'));
    st(422, $c->req('POST', '/api/centros-custo'));
});

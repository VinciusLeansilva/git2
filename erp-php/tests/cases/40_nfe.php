<?php
// Emissao de NF-e, XML 4.00, numeracao, rollback.
declare(strict_types=1);

function nfe_ctx(int $crt = 3): array
{
    $c = client();
    mk_empresa($c, $crt);
    return [$c, mk_parceiro($c), mk_produto($c)];
}

test('emitir_nfe_completa', function () {
    [$c, $p, $prod] = nfe_ctx();
    $n = st(201, emitir($c, $p, $prod))->json();
    eq(1, $n['numero']);
    eq(1, $n['serie']);
    eq('GERADA', $n['status']);
    eq(20000, $n['valor_total_cents']);
    ok(!array_key_exists('xml', $n), 'sem xml no JSON');
    $ch = $n['chave'];
    eq(44, strlen($ch));
    ok(ctype_digit($ch), 'chave numerica');
    eq((string)dv_chave(substr($ch, 0, 43)), $ch[43], 'DV mod 11');
    eq('35', substr($ch, 0, 2));
    eq(date('ym'), substr($ch, 2, 4), 'AAMM');
    eq('11222333000181', substr($ch, 6, 14));
    eq('55', substr($ch, 20, 2));
    eq('001', substr($ch, 22, 3));
    eq('000000001', substr($ch, 25, 9));
    eq('1', $ch[34]);
    ok((bool)preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}-03:00$/', $n['dh_emi']), 'dh_emi ' . $n['dh_emi']);
    eq(2.0, $n['itens'][0]['qtd']);
    ok(is_int($n['titulo_id']), 'titulo_id');
    eq(2, st(201, emitir($c, $p, $prod))->json()['numero']);
    eq(3, $c->get('/api/empresa')->json()['prox_numero_nfe']);
});

test('xml_estrutura', function () {
    [$c, $p, $prod] = nfe_ctx();
    $n = st(201, emitir($c, $p, $prod))->json();
    $r = st(200, $c->get("/api/nfe/{$n['id']}/xml"));
    ok(str_starts_with((string)$r->header('content-type'), 'application/xml'), 'content-type');
    ok(str_contains((string)$r->header('content-disposition'), "attachment; filename=\"{$n['chave']}-nfe.xml\""), 'disposition');
    eq('nosniff', $r->header('x-content-type-options'));
    $d = new DOMDocument();
    ok($d->loadXML($r->body), 'parse');
    $root = $d->documentElement;
    eq('NFe', $root->localName);
    eq(NS, $root->namespaceURI);
    $x = new DOMXPath($d);
    $x->registerNamespace('n', NS);
    eq(0, $x->query('//n:Signature')->length);
    eq(0, $d->getElementsByTagName('Signature')->length);
    ok(!str_contains($r->body, '<Signature'), 'sem Signature');
    $inf = $x->query('/n:NFe/n:infNFe')->item(0);
    eq('4.00', $inf->getAttribute('versao'));
    eq('NFe' . $n['chave'], $inf->getAttribute('Id'));
    eq('2', xv($x, '//n:ide/n:tpAmb'));
    eq('55', xv($x, '//n:ide/n:mod'));
    eq($n['chave'][43], xv($x, '//n:ide/n:cDV'));
    eq(substr($n['chave'], 35, 8), xv($x, '//n:ide/n:cNF'));
    eq('11222333000181', xv($x, '//n:emit/n:CNPJ'));
    eq('52998224725', xv($x, '//n:dest/n:CPF'));
    eq('1', $x->query('//n:det')->item(0)->getAttribute('nItem'));
    eq('2.0000', xv($x, '//n:det/n:prod/n:qCom'));
    eq('200.00', xv($x, '//n:det/n:prod/n:vProd'));
    eq('200.00', xv($x, '//n:total/n:ICMSTot/n:vNF'));
    eq('9', xv($x, '//n:transp/n:modFrete'));
    eq('200.00', xv($x, '//n:pag/n:detPag/n:vPag'));
    eq('00', xv($x, '//n:det/n:imposto/n:ICMS/n:ICMS00/n:CST'));
    eq('18.0000', xv($x, '//n:ICMS00/n:pICMS'));
    eq('36.00', xv($x, '//n:det/n:imposto/n:ICMS/n:ICMS00/n:vICMS'));
    eq('3.30', xv($x, '//n:det/n:imposto/n:PIS/n:PISAliq/n:vPIS'));
    eq('1.6500', xv($x, '//n:PISAliq/n:pPIS'));
    eq('15.20', xv($x, '//n:det/n:imposto/n:COFINS/n:COFINSAliq/n:vCOFINS'));
    // ordem dos elementos igual a versao Python
    $ordem = [];
    foreach ($inf->childNodes as $ch) {
        $ordem[] = $ch->localName;
    }
    eq(['ide', 'emit', 'dest', 'det', 'total', 'transp', 'pag'], $ordem);
    $ide = [];
    foreach ($x->query('//n:ide/*') as $e) {
        $ide[] = $e->localName;
    }
    eq(['cUF', 'cNF', 'natOp', 'mod', 'serie', 'nNF', 'dhEmi', 'tpNF', 'idDest', 'cMunFG', 'tpImp', 'tpEmis', 'cDV', 'tpAmb',
        'finNFe', 'indFinal', 'indPres', 'procEmi', 'verProc'], $ide);
    $tot = [];
    foreach ($x->query('//n:ICMSTot/*') as $e) {
        $tot[] = $e->localName;
    }
    eq(['vBC', 'vICMS', 'vICMSDeson', 'vFCP', 'vBCST', 'vST', 'vFCPST', 'vFCPSTRet', 'vProd', 'vFrete', 'vSeg', 'vDesc', 'vII',
        'vIPI', 'vIPIDevol', 'vPIS', 'vCOFINS', 'vOutro', 'vNF'], $tot);
    // namespace padrao declarado uma unica vez, na raiz
    eq(1, substr_count($r->body, 'xmlns='));
    ok(str_contains($r->body, '<NFe xmlns="http://www.portalfiscal.inf.br/nfe"><infNFe versao="4.00" Id="NFe'), 'raiz');
});

test('xml_simples_usa_csosn', function () {
    foreach ([1, 2] as $crt) {
        reset_db();
        $c = client();
        mk_empresa($c, $crt);
        $p = mk_parceiro($c);
        $prod = mk_produto($c, 'SN', ['cst_icms' => '102']);
        $n = st(201, emitir($c, $p, $prod))->json();
        $x = xml_of($c, $n);
        ok($x->query('//n:det/n:imposto/n:ICMS//n:CSOSN')->length === 1, 'CSOSN');
        ok($x->query('//n:det/n:imposto/n:ICMS//n:CST')->length === 0, 'sem CST');
        eq((string)$crt, xv($x, '//n:emit/n:CRT'));
    }
});

test('emissao_gera_titulo_e_lancamentos', function () {
    [$c, $p, $prod] = nfe_ctx();
    $n = st(201, emitir($c, $p, $prod))->json();
    $ts = $c->get('/api/titulos', ['tipo' => 'RECEBER'])->json();
    eq(1, count($ts));
    eq(20000, $ts[0]['valor_cents']);
    eq($n['id'], $ts[0]['nfe_id']);
    eq('2026-06-30', $ts[0]['vencimento']);
    eq($n['titulo_id'], $ts[0]['id']);
    $ls = $c->get('/api/lancamentos')->json();
    eq(2, count($ls));
    foreach ($ls as $l) {
        eq('NFE', $l['origem']);
        eq($n['id'], $l['origem_id']);
    }
    $sets = array_map(function ($l) {
        $s = array_map(fn($p) => "{$p['conta_id']}:{$p['tipo']}:{$p['valor_cents']}", $l['partidas']);
        sort($s);
        return implode(',', $s);
    }, $ls);
    $cli = conta_id($c, '1.1.03');
    $rec = conta_id($c, '4.1.01');
    $ded = conta_id($c, '4.2.01');
    $imp = conta_id($c, '2.1.02');
    $it = 3600 + 330 + 1520;
    $a = ["$cli:D:20000", "$rec:C:20000"];
    sort($a);
    $b = ["$ded:D:$it", "$imp:C:$it"];
    sort($b);
    ok(in_array(implode(',', $a), $sets, true), 'venda');
    ok(in_array(implode(',', $b), $sets, true), 'tributos');
    $bal = $c->get('/api/relatorios/balancete')->json();
    eq($bal['total_debitos_cents'], $bal['total_creditos_cents']);
});

test('valor_unit_customizado_half_up_multiplos_itens', function () {
    [$c, $p, $prod] = nfe_ctx();
    $n = st(201, $c->post('/api/nfe', ['parceiro_id' => $p['id'], 'vencimento' => '2026-06-30', 'forma_pag' => '01',
        'itens' => [['produto_id' => $prod['id'], 'qtd' => 1.5, 'valor_unit_cents' => 3333],
            ['produto_id' => $prod['id'], 'qtd' => 1]]]))->json();
    eq(5000 + 10000, $n['valor_total_cents'], '1.5*3333=4999.5 -> 5000');
    $d = $c->get("/api/nfe/{$n['id']}")->json();
    eq($d['valor_total_cents'], array_sum(array_column($d['itens'], 'valor_cents')));
    $x = xml_of($c, $n);
    eq('2', $x->query('//n:det')->item(1)->getAttribute('nItem'));
    eq('150.00', xv($x, '//n:ICMSTot/n:vNF'));
    $soma = 0;
    foreach ($x->query('//n:det/n:prod/n:vProd') as $e) {
        $soma += cents($e->textContent);
    }
    eq(cents(xv($x, '//n:ICMSTot/n:vNF')), $soma, 'vNF == soma vProd');
    eq(cents(xv($x, '//n:ICMSTot/n:vProd')), $soma);
});

test('nfe_validacoes', function () {
    [$c, $p, $prod] = nfe_ctx();
    $base = ['parceiro_id' => $p['id'], 'itens' => [['produto_id' => $prod['id'], 'qtd' => 1]], 'vencimento' => '2026-06-30'];
    st(422, $c->post('/api/nfe', array_merge($base, ['itens' => []])));
    st(422, $c->post('/api/nfe', array_merge($base, ['itens' => [['produto_id' => $prod['id'], 'qtd' => 0]]])));
    st(422, $c->post('/api/nfe', array_merge($base, ['itens' => [['produto_id' => $prod['id'], 'qtd' => -1]]])));
    st(422, $c->post('/api/nfe', array_merge($base, ['vencimento' => 'x'])));
    st(404, $c->post('/api/nfe', array_merge($base, ['parceiro_id' => 999])));
    st(404, $c->post('/api/nfe', array_merge($base, ['itens' => [['produto_id' => 999, 'qtd' => 1]]])));
    eq([], $c->get('/api/nfe')->json());
    eq(1, $c->get('/api/empresa')->json()['prox_numero_nfe']);
});

test('empresa_nao_configurada_409', function () {
    $c = client();
    $p = mk_parceiro($c);
    $prod = mk_produto($c);
    st(409, emitir($c, $p, $prod));
});

test('get_list_e_404', function () {
    [$c, $p, $prod] = nfe_ctx();
    $n = st(201, emitir($c, $p, $prod))->json();
    $l = $c->get('/api/nfe')->json();
    eq([$n['id']], array_column($l, 'id'));
    ok(!array_key_exists('xml', $l[0]), 'lista sem xml');
    st(404, $c->get('/api/nfe/999'));
    st(404, $c->get('/api/nfe/999/xml'));
});

test('rollback_atomico_em_erro_de_negocio', function () {
    [$c, $p, $prod] = nfe_ctx();
    // remove a conta de impostos: o 2o lancamento falha (409) depois de nfe/titulo/1o lancamento ja gravados
    st(204, $c->delete('/api/contas/' . conta_id($c, '2.1.02')));
    $r = st(409, emitir($c, $p, $prod));
    ok(str_contains($r->detail(), '2.1.02'), 'mensagem');
    eq([], $c->get('/api/nfe')->json());
    eq([], $c->get('/api/titulos')->json());
    eq([], $c->get('/api/lancamentos')->json());
    eq(1, $c->get('/api/empresa')->json()['prox_numero_nfe']);
});

test('unique_serie_numero', function () {
    $c = client();
    mk_empresa($c);
    $pdo = db_direct();
    $pdo->exec("INSERT INTO parceiros (tipo, cpf_cnpj, nome) VALUES ('CLIENTE','1','a')");
    $ins = $pdo->prepare('INSERT INTO nfes (numero, serie, chave, dh_emi, parceiro_id, natureza_op, valor_total_cents, xml)'
        . " VALUES (?,?,?,?,1,'x',1,'x')");
    $ins->execute([1, 1, 'a', 'd']);
    $ins->execute([1, 2, 'b', 'd']);
    try {
        $ins->execute([1, 1, 'c', 'd']);
        throw new AssertFail('UNIQUE(serie, numero) nao aplicado');
    } catch (PDOException $e) {
        ok(str_contains($e->getMessage(), 'UNIQUE'), 'violacao UNIQUE');
    }
    // emissao com numero ja usado -> 409 e nada gravado
    $pdo = null;
    $prod = mk_produto($c);
    $parc = mk_parceiro($c);
    $r = st(409, emitir($c, $parc, $prod));
    ok(str_contains($r->detail(), 'ja utilizado'), 'mensagem');
    eq(1, $c->get('/api/empresa')->json()['prox_numero_nfe'], 'numero nao consumido');
});

test('numeracao_concorrente_sem_duplicar', function () {
    [$c, $p, $prod] = nfe_ctx();
    $mh = curl_multi_init();
    $hs = [];
    $body = ['parceiro_id' => $p['id'], 'vencimento' => '2026-06-30', 'itens' => [['produto_id' => $prod['id'], 'qtd' => 1]]];
    for ($i = 0; $i < 8; $i++) {
        $h = $c->handle('POST', 'http://' . HOST . ':' . PORT . '/api/nfe', $body);
        curl_multi_add_handle($mh, $h);
        $hs[] = $h;
    }
    do {
        $s = curl_multi_exec($mh, $running);
        if ($running) {
            curl_multi_select($mh, 1.0);
        }
    } while ($running && $s === CURLM_OK);
    $nums = [];
    foreach ($hs as $h) {
        $r = Client::parse($h, curl_multi_getcontent($h), null);
        st(201, $r, 'emissao concorrente');
        $nums[] = $r->json()['numero'];
        curl_multi_remove_handle($mh, $h);
    }
    curl_multi_close($mh);
    sort($nums);
    eq(range(1, 8), $nums);
    eq(9, $c->get('/api/empresa')->json()['prox_numero_nfe']);
    eq(8, count(array_unique(array_column($c->get('/api/nfe')->json(), 'chave'))));
});

test('xml_comentario_fora_da_raiz', function () {
    [$c, $p, $prod] = nfe_ctx();
    $n = st(201, emitir($c, $p, $prod))->json();
    $raw = $c->get("/api/nfe/{$n['id']}/xml")->body;
    ok(str_starts_with($raw, '<?xml version="1.0" encoding="UTF-8"?>'), 'declaracao');
    ok(strpos($raw, '<!--') !== false && strpos($raw, '<!--') < strpos($raw, '<NFe'), 'comentario antes da raiz');
    $d = new DOMDocument();
    $d->loadXML($raw);
    $x = new DOMXPath($d);
    eq(0, $x->query('/*//comment()')->length, 'nenhum comentario dentro de NFe');
    eq(1, $x->query('/comment()')->length);
});

test('emissao_usa_prox_numero_configurado', function () {
    $c = client();
    st(200, $c->put('/api/empresa', array_merge(empresa_payload(), ['prox_numero_nfe' => 77])));
    $n = st(201, emitir($c, mk_parceiro($c), mk_produto($c)))->json();
    eq(77, $n['numero']);
    eq('000000077', substr($n['chave'], 25, 9));
});

test('caracteres_especiais_escapados_no_xml', function () {
    $c = client();
    st(200, $c->put('/api/empresa', array_merge(empresa_payload(), ['razao_social' => 'A & B <Ltda> "X"'])));
    $prod = mk_produto($c, 'E&1', ['descricao' => 'Parafuso <5mm> & porca']);
    $n = st(201, emitir($c, mk_parceiro($c), $prod, 1, ['natureza_op' => "VENDA & CIA"]))->json();
    $x = xml_of($c, $n);
    eq('A & B <Ltda> "X"', xv($x, '//n:emit/n:xNome'));
    eq('Parafuso <5mm> & porca', xv($x, '//n:prod/n:xProd'));
    eq('VENDA & CIA', xv($x, '//n:ide/n:natOp'));
});

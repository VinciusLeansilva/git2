<?php
// Setup inicial, login/logout, sessao, rate limit.
declare(strict_types=1);

test('00_setup_primeiro_acesso', function () {
    global $DATA;
    $c = new Client();
    eq(['configurado' => false], st(200, $c->get('/api/setup'))->json());
    st(401, $c->get('/api/me'));
    $r = st(409, $c->post('/api/login', ['usuario' => USUARIO, 'senha' => SENHA]));
    ok(str_contains($r->detail(), 'setup'), 'login antes do setup orienta para /setup.php');
    st(422, $c->post('/api/setup', ['usuario' => USUARIO, 'senha' => 'curta']));
    st(422, $c->post('/api/setup', ['usuario' => "a\x01b", 'senha' => SENHA]));
    st(422, $c->post('/api/setup', ['usuario' => 'com espaco', 'senha' => SENHA]));
    ok(!is_file("$DATA/config.php"), 'config nao criado em setup invalido');
    // codigo de instalacao de uso unico (data/setup_token.txt): sem o arquivo, falha fechada e gera um
    @unlink("$DATA/setup_token.txt");
    st(403, $c->post('/api/setup', ['usuario' => USUARIO, 'senha' => SENHA]));
    ok(is_file("$DATA/setup_token.txt") && strlen(trim(file_get_contents("$DATA/setup_token.txt"))) === 32, 'codigo gerado no servidor');
    ok(!is_file("$DATA/config.php"), 'config nao criado sem codigo');
    file_put_contents("$DATA/setup_token.txt", "abc123token\n");
    st(403, $c->post('/api/setup', ['usuario' => USUARIO, 'senha' => SENHA]));
    st(403, $c->post('/api/setup', ['usuario' => USUARIO, 'senha' => SENHA, 'codigo' => 'errado']));
    ok(!is_file("$DATA/config.php"), 'config nao criado com codigo invalido');
    $r = st(201, $c->post('/api/setup', ['usuario' => USUARIO, 'senha' => SENHA, 'codigo' => 'abc123token']));
    clearstatcache();
    ok(!is_file("$DATA/setup_token.txt"), 'codigo de instalacao apagado apos o uso');
    eq(['usuario' => USUARIO], $r->json());
    ok(isset($c->cookies['erp_session']), 'setup ja inicia sessao');
    eq(['usuario' => USUARIO], st(200, $c->get('/api/me'))->json());
    eq(['configurado' => true], st(200, $c->get('/api/setup'))->json());
    // setup indisponivel depois de configurado (nao permite sobrescrever o admin)
    st(404, (new Client())->post('/api/setup', ['usuario' => 'hacker', 'senha' => 'outrasenha123']));
    $cfg = file_get_contents("$DATA/config.php");
    ok(str_contains($cfg, 'senha_hash') && !str_contains($cfg, SENHA), 'senha guardada apenas como hash');
});

test('00_arquivos_protegidos', function () {
    $c = new Client();
    foreach (['/data/config.php', '/data/erp.sqlite', '/lib/db.php', '/lib/auth.php', '/data/', '/lib/', '/router-dev.php',
                 '/.htaccess', '/data/logs/erp.log'] as $p) {
        st(403, $c->get($p), $p);
    }
    // setup.php redireciona apos configurado
    $r = $c->get('/setup.php');
    eq(302, $r->status, 'setup.php apos configurado');
});

test('api_exige_sessao', function () {
    $c = new Client();
    foreach (['/api/me', '/api/empresa', '/api/parceiros', '/api/nfe', '/api/ferramentas', '/api/titulos',
                 '/api/relatorios/dre', '/api/lancamentos', '/api/contas', '/api/colaboradores', '/api/nfe/1/xml'] as $p) {
        $r = st(401, $c->get($p), $p);
        eq('nosniff', $r->header('x-content-type-options'), 'headers em 401');
    }
    st(401, $c->post('/api/parceiros', []));
    st(401, $c->put('/api/empresa', []));
    st(401, $c->delete('/api/parceiros/1'));
    st(401, $c->post('/api/ferramentas/depreciacao', null, ['competencia' => '2026-01']));
    // 401 tem precedencia sobre 422 (como dependencias do FastAPI)
    st(401, $c->put('/api/parceiros/abc', ['x' => 1]));
});

test('login_ok_define_cookie_seguro_e_regenera_id', function () {
    $c = new Client();
    $c->cookies['erp_session'] = 'sessaoantigafixadaporatacante123456';
    $r = st(200, $c->post('/api/login', ['usuario' => USUARIO, 'senha' => SENHA]));
    eq(['usuario' => USUARIO], $r->json());
    $sc = strtolower(implode("\n", $r->headers['set-cookie'] ?? []));
    ok(str_contains($sc, 'httponly'), 'HttpOnly');
    ok(str_contains($sc, 'samesite=strict'), 'SameSite=Strict');
    ok(!preg_match('/;\s*secure/', $sc), 'sem Secure em HTTP');
    ok(str_contains($sc, 'max-age=43200'), 'Max-Age 12h');
    ok($c->cookies['erp_session'] !== 'sessaoantigafixadaporatacante123456', 'session id regenerado');
    eq(['usuario' => USUARIO], st(200, $c->get('/api/me'))->json());
});

test('login_secure_com_https', function () {
    $c = new Client();
    $r = st(200, $c->req('POST', '/api/login', ['usuario' => USUARIO, 'senha' => SENHA], [], ['X-Forwarded-Proto: https']));
    ok((bool)preg_match('/;\s*secure/i', implode("\n", $r->headers['set-cookie'])), 'Secure sob HTTPS');
});

test('login_invalido', function () {
    foreach ([['admin', 'errada'], ['outro', SENHA], ['', ''], ['admin', SENHA . 'x']] as [$u, $s]) {
        $c = new Client();
        $r = st(401, $c->post('/api/login', ['usuario' => $u, 'senha' => $s]), "$u/$s");
        ok(!isset($r->headers['set-cookie']), 'sem cookie em falha');
        st(401, $c->get('/api/me'));
    }
});

test('login_corpo_invalido_nao_ecoa', function () {
    $c = new Client();
    st(422, $c->post('/api/login', ['usuario' => 'a']));
    st(422, $c->post('/api/login', ['usuario' => str_repeat('a', 1000), 'senha' => 'x']));
    $r = st(422, $c->post('/api/login', ['usuario' => str_repeat('a', 500), 'senha' => 'segredo-enviado']));
    ok(!str_contains($r->body, 'segredo-enviado'), 'nao ecoa senha');
    ok(!array_key_exists('input', $r->json()['detail'][0]), 'sem input');
    eq(['body', 'usuario'], $r->json()['detail'][0]['loc']);
    st(422, $c->req('POST', '/api/login', null, [], [], '{"usuario": "a", '));
});

test('logout_encerra_sessao', function () {
    $c = client();
    $old = $c->cookies['erp_session'];
    st(200, $c->get('/api/me'));
    eq(['ok' => true], st(200, $c->post('/api/logout'))->json());
    st(401, $c->get('/api/me'));
    // o id antigo nao pode ser reutilizado
    $c2 = new Client();
    $c2->cookies['erp_session'] = $old;
    st(401, $c2->get('/api/me'));
    // logout sem sessao e idempotente
    st(200, (new Client())->post('/api/logout'));
});

test('cookie_adulterado', function () {
    $c = client();
    $tok = $c->cookies['erp_session'];
    $c->cookies['erp_session'] = substr($tok, 0, -2) . (substr($tok, -2) !== 'aa' ? 'aa' : 'bb');
    st(401, $c->get('/api/me'));
    $c->cookies['erp_session'] = 'lixo';
    st(401, $c->get('/api/me'));
    $c->cookies['erp_session'] = '../../etc/passwd';
    st(401, $c->get('/api/me'));
});

test('rate_limit_login', function () {
    $c = new Client();
    for ($i = 0; $i < 5; $i++) {
        st(401, $c->post('/api/login', ['usuario' => 'admin', 'senha' => 'x']));
    }
    $r = st(429, $c->post('/api/login', ['usuario' => 'admin', 'senha' => SENHA]), 'bloqueado mesmo com senha certa');
    eq('60', $r->header('retry-after'));
    ok(!isset($r->headers['set-cookie']), 'sem cookie quando bloqueado');
    // a janela expira: simula 61s no passado
    db_direct()->exec('UPDATE login_falhas SET ts = ts - 61');
    st(200, $c->post('/api/login', ['usuario' => 'admin', 'senha' => SENHA]));
});

test('rotas_inexistentes_e_metodos', function () {
    $c = client();
    st(404, $c->get('/api/naoexiste'));
    st(404, (new Client())->get('/api/naoexiste'));
    st(405, $c->put('/api/lancamentos/1', []));
    st(405, $c->delete('/api/lancamentos/1'));
    st(422, $c->get('/api/parceiros/abc'));
});

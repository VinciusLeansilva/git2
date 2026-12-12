-- o02 (como erp_owner): selos de auditoria detectam adulteracao (xid8). Usa COMMITs reais (selar so enxerga transacoes terminadas);
-- as adulteracoes acontecem dentro de transacoes que terminam em ROLLBACK.
SET ROLE erp_owner;
SET search_path = tap, erp, ext;
\ir ../_ctx.sql
SELECT plan(13);

-- 1) uma escrita auditada COMMITADA e a selagem
SELECT pg_temp.ctx(1, NULL, 'migracao');
SELECT set_config('app.usuario_id', '1', false), set_config('app.origem', 'migracao', false);
INSERT INTO erp.usuarios(nome,email,senha_hash,perfil) VALUES ('Selo Teste','selo@t.com','$argon2id$x','VISUALIZADOR');
SELECT cmp_ok(audit.selar(), '>', 0::bigint, 'selar cria o primeiro selo (cobre as linhas das migracoes/seeds e do teste)');
SELECT is_empty($$SELECT * FROM audit.verificar_selos()$$, 'verificar_selos: cadeia integra');
SELECT is((SELECT hash_anterior IS NULL FROM audit.selos ORDER BY id LIMIT 1), true, 'primeiro selo sem hash_anterior');
SELECT is((SELECT quantidade > 0 FROM audit.selos ORDER BY id LIMIT 1), true, 'selo registra a quantidade de linhas');

-- 2) adulteracao de conteudo (UPDATE com o gatilho append-only desligado pelo dono)
BEGIN;
ALTER TABLE audit.audit_logs DISABLE TRIGGER a20_somente_anexar;
UPDATE audit.audit_logs SET dados_novos = jsonb_set(dados_novos, '{nome}', '"adulterado"') WHERE tabela = 'usuarios' AND registro_id = (SELECT id::text FROM erp.usuarios WHERE email = 'selo@t.com') AND acao = 'INSERT';
SELECT is((SELECT motivo FROM audit.verificar_selos()), 'hash difere: conteudo de audit_logs foi alterado', 'UPDATE em audit_logs e detectado');
ROLLBACK;
-- 3) remocao de linha
BEGIN;
ALTER TABLE audit.audit_logs DISABLE TRIGGER a20_somente_anexar;
DELETE FROM audit.audit_logs WHERE id = (SELECT min(id) FROM audit.audit_logs);
SELECT alike((SELECT motivo FROM audit.verificar_selos()), 'quantidade difere%', 'DELETE em audit_logs e detectado');
ROLLBACK;
-- 4) adulteracao do proprio selo
BEGIN;
ALTER TABLE audit.selos DISABLE TRIGGER a20_somente_anexar;
UPDATE audit.selos SET hash = sha256('forjado') WHERE id = (SELECT min(id) FROM audit.selos);
SELECT is((SELECT selo_id FROM audit.verificar_selos()), (SELECT min(id) FROM audit.selos), 'selo adulterado e detectado');
ROLLBACK;
SELECT is_empty($$SELECT * FROM audit.verificar_selos()$$, 'apos ROLLBACK das adulteracoes a cadeia volta a ser integra');

-- 5) segundo selo encadeado
INSERT INTO erp.usuarios(nome,email,senha_hash,perfil) VALUES ('Selo Teste 2','selo2@t.com','$argon2id$x','VISUALIZADOR');
SELECT cmp_ok(audit.selar(), '>', 1::bigint, 'segundo selo');
SELECT is((SELECT s2.hash_anterior = s1.hash FROM audit.selos s2 JOIN audit.selos s1 ON s1.id = s2.id - 1 ORDER BY s2.id DESC LIMIT 1), true, 'encadeamento: hash_anterior = hash do selo anterior');
SELECT is((SELECT s2.xid_de = s1.xid_ate FROM audit.selos s2 JOIN audit.selos s1 ON s1.id = s2.id - 1 ORDER BY s2.id DESC LIMIT 1), true, 'faixas de xid contiguas');
SELECT is_empty($$SELECT * FROM audit.verificar_selos()$$, 'cadeia de 2 selos integra');
SELECT is(audit.selar(), NULL::bigint, 'sem linhas novas nao ha selo novo');
SELECT * FROM finish();
RESET ROLE;

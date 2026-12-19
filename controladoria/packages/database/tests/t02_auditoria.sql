-- t02: trilha de auditoria (contexto, diff antes/depois, mascara, append-only, eventos, particoes)
BEGIN;
\ir _ctx.sql
SELECT plan(32);
SELECT pg_temp.ctx(1);

CREATE TEMP TABLE fx(uid bigint);
WITH n AS (INSERT INTO erp.usuarios(nome,email,senha_hash,perfil)
           VALUES ('Ana Teste','ana@exemplo.com','$argon2id$v=19$m=65536,t=3,p=4$AAAA$BBBB','VISUALIZADOR') RETURNING id)
INSERT INTO fx SELECT id FROM n;

SELECT is((SELECT count(*)::int FROM audit.audit_logs WHERE tabela='usuarios' AND registro_id=(SELECT uid::text FROM fx) AND acao='INSERT'), 1, 'INSERT audita 1 linha');
SELECT is((SELECT usuario_id FROM audit.audit_logs WHERE tabela='usuarios' AND registro_id=(SELECT uid::text FROM fx)), 1::bigint, 'auditoria guarda usuario do contexto');
SELECT is((SELECT host(ip) FROM audit.audit_logs WHERE tabela='usuarios' AND registro_id=(SELECT uid::text FROM fx)), '10.1.2.3', 'auditoria guarda IP');
SELECT is((SELECT request_id::text FROM audit.audit_logs WHERE tabela='usuarios' AND registro_id=(SELECT uid::text FROM fx)), 'aaaaaaaa-0000-4000-8000-000000000001', 'auditoria guarda request_id');
SELECT is((SELECT origem||'/'||user_agent FROM audit.audit_logs WHERE tabela='usuarios' AND registro_id=(SELECT uid::text FROM fx)), 'api/pgtap/1.0', 'origem e user_agent');
SELECT is((SELECT dados_novos->>'senha_hash' FROM audit.audit_logs WHERE tabela='usuarios' AND registro_id=(SELECT uid::text FROM fx)), '***', 'senha_hash mascarada no INSERT');
SELECT is((SELECT dados_novos->>'nome' FROM audit.audit_logs WHERE tabela='usuarios' AND registro_id=(SELECT uid::text FROM fx)), 'Ana Teste', 'valores novos completos no INSERT');
SELECT ok((SELECT dados_anteriores IS NULL FROM audit.audit_logs WHERE tabela='usuarios' AND registro_id=(SELECT uid::text FROM fx)), 'INSERT sem dados_anteriores');

-- UPDATE: somente chaves alteradas
UPDATE erp.usuarios SET nome='Ana Souza' WHERE id=(SELECT uid FROM fx);
SELECT is((SELECT campos_alterados FROM audit.audit_logs WHERE tabela='usuarios' AND acao='UPDATE' AND registro_id=(SELECT uid::text FROM fx)), ARRAY['nome'], 'UPDATE: campos_alterados = {nome}');
SELECT is((SELECT dados_anteriores::text||dados_novos::text FROM audit.audit_logs WHERE tabela='usuarios' AND acao='UPDATE' AND registro_id=(SELECT uid::text FROM fx)),
          '{"nome": "Ana Teste"}{"nome": "Ana Souza"}', 'UPDATE: antes/depois somente do campo alterado (sem versao/atualizado_em)');
-- UPDATE sem mudanca relevante nao audita
SELECT is((SELECT count(*)::int FROM audit.audit_logs WHERE tabela='usuarios' AND registro_id=(SELECT uid::text FROM fx)), 2, 'ate aqui 2 linhas');
UPDATE erp.usuarios SET nome='Ana Souza' WHERE id=(SELECT uid FROM fx);
UPDATE erp.usuarios SET ultimo_login_em=now() WHERE id=(SELECT uid FROM fx);
SELECT is((SELECT count(*)::int FROM audit.audit_logs WHERE tabela='usuarios' AND registro_id=(SELECT uid::text FROM fx)), 2, 'UPDATE sem mudanca relevante nao grava auditoria');
-- mascara no UPDATE
UPDATE erp.usuarios SET senha_hash='$argon2id$v=19$m=65536,t=3,p=4$CCCC$DDDD' WHERE id=(SELECT uid FROM fx);
SELECT is((SELECT (dados_novos->>'senha_hash')||(dados_anteriores->>'senha_hash') FROM audit.audit_logs WHERE tabela='usuarios' AND registro_id=(SELECT uid::text FROM fx) AND 'senha_hash'=ANY(campos_alterados)), '******', 'senha_hash mascarada no UPDATE');
-- inativacao
UPDATE erp.usuarios SET ativo=false, motivo_inativacao='desligamento da empresa' WHERE id=(SELECT uid FROM fx);
SELECT is((SELECT count(*)::int FROM audit.audit_logs WHERE tabela='usuarios' AND acao='INATIVACAO' AND registro_id=(SELECT uid::text FROM fx)), 1, 'acao INATIVACAO');
UPDATE erp.usuarios SET ativo=true WHERE id=(SELECT uid FROM fx);
SELECT is((SELECT count(*)::int FROM audit.audit_logs WHERE tabela='usuarios' AND acao='REATIVACAO' AND registro_id=(SELECT uid::text FROM fx)), 1, 'acao REATIVACAO');

-- contexto ausente / invalido => CT009
SELECT pg_temp.ctx(NULL);
SELECT throws_ok($$UPDATE erp.usuarios SET nome='X Y' WHERE id=(SELECT uid FROM fx)$$, 'CT009', NULL, 'UPDATE sem usuario no contexto => CT009');
SELECT throws_ok($$INSERT INTO erp.usuarios(nome,email,senha_hash,perfil) VALUES ('Sem Ctx','semctx@exemplo.com','$argon2id$x','VISUALIZADOR')$$, 'CT009', NULL, 'INSERT sem contexto => CT009');
SELECT pg_temp.ctx(1, NULL);
SELECT throws_ok($$UPDATE erp.usuarios SET nome='X Y' WHERE id=(SELECT uid FROM fx)$$, 'CT009', NULL, 'origem api sem IP => CT009');
SELECT pg_temp.ctx(1, 'nao-e-ip');
SELECT throws_ok($$UPDATE erp.usuarios SET nome='X Y' WHERE id=(SELECT uid FROM fx)$$, 'CT009', NULL, 'IP invalido => CT009');
SELECT pg_temp.ctx(1, NULL, 'qualquer');
SELECT throws_ok($$UPDATE erp.usuarios SET nome='X Y' WHERE id=(SELECT uid FROM fx)$$, 'CT009', NULL, 'origem invalida => CT009');
SELECT pg_temp.ctx(1, NULL, 'job');
SELECT throws_ok($$UPDATE erp.usuarios SET nome='Ana Job' WHERE id=(SELECT uid FROM fx)$$, 'CT009', NULL, 'origem job so para membros de erp_job (sessao erp_app => CT009)');
SELECT pg_temp.ctx(1, NULL, 'migracao');
SELECT throws_ok($$UPDATE erp.usuarios SET nome='Ana Job' WHERE id=(SELECT uid FROM fx)$$, 'CT009', NULL, 'origem migracao so para membros de erp_owner (sessao erp_app => CT009)');
SELECT pg_temp.ctx(1);

-- erp_app nao escreve na auditoria
SELECT throws_ok($$UPDATE audit.audit_logs SET tabela='x'$$, '42501', NULL, 'erp_app nao faz UPDATE em audit_logs');
SELECT throws_ok($$DELETE FROM audit.audit_logs$$, '42501', NULL, 'erp_app nao faz DELETE em audit_logs');
SELECT throws_ok($$INSERT INTO audit.audit_logs(tabela,registro_id,acao) VALUES ('x','1','INSERT')$$, '42501', NULL, 'erp_app nao faz INSERT em audit_logs');
SELECT throws_ok($$INSERT INTO audit.selos(xid_de,xid_ate,quantidade,hash) VALUES ('1','2',0,'\x00')$$, '42501', NULL, 'erp_app nao escreve em selos');
SELECT throws_ok($$TRUNCATE audit.audit_logs$$, '42501', NULL, 'erp_app nao faz TRUNCATE em audit_logs');

-- eventos
SELECT lives_ok($$SELECT audit.registrar_evento('LOGIN_SUCESSO','usuarios','1','{"ip":"x"}')$$, 'registrar_evento');
SELECT is((SELECT acao::text||'/'||evento FROM audit.audit_logs WHERE tabela='usuarios' AND acao='EVENTO' AND registro_id='1'), 'EVENTO/LOGIN_SUCESSO', 'evento gravado');
SELECT pg_temp.ctx(NULL);
SELECT throws_ok($$SELECT audit.registrar_evento('LOGIN_FALHA','usuarios','1','{}')$$, 'CT009', NULL, 'evento sem contexto => CT009');
SELECT pg_temp.ctx(1);

-- particoes
SELECT is((SELECT count(*)::int FROM pg_inherits i JOIN pg_class p ON p.oid=i.inhparent WHERE p.relname='audit_logs' AND p.relnamespace='audit'::regnamespace), 15, 'particoes: mes-1..mes+12 + DEFAULT');
-- (garantir_particoes / particao_default_com_linhas: somente erp_job; ver tests/job/j01_manutencao.sql)
SELECT is((SELECT relispartition FROM pg_class WHERE oid='audit.audit_logs_default'::regclass), true, 'particao DEFAULT');

SELECT * FROM finish();
ROLLBACK;

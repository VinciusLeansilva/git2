-- j01 (login membro SOMENTE de erp_job): manutencao de auditoria, expurgo de sessoes; sem acesso a dados de negocio.
BEGIN;
\ir ../_ctx.sql
SELECT plan(15);
SELECT pg_temp.ctx(1, NULL, 'job');
SELECT lives_ok($$SELECT audit.registrar_evento('EXPORTACAO','relatorios','1','{}')$$, 'S5: origem job sem app.ip e aceita para membro de erp_job');
SELECT lives_ok($$SELECT audit.selar()$$, 'S1: erp_job executa audit.selar (READ COMMITTED)');
SELECT lives_ok($$SELECT * FROM audit.verificar_selos()$$, 'S1: erp_job executa verificar_selos');
SELECT is((SELECT count(*)::int FROM audit.verificar_selos()), 0, 'S1: cadeia de selos integra');
SELECT is(audit.garantir_particoes(12), 0, 'M6: garantir_particoes(12) idempotente (a migracao pre-criou -1..+12)');
SELECT is((SELECT count(*)::int FROM pg_inherits i JOIN pg_class p ON p.oid=i.inhparent WHERE p.relname='audit_logs' AND p.relnamespace='audit'::regnamespace), 15, 'M6: particoes -1..+12 + DEFAULT');
SELECT is(audit.particao_default_com_linhas(), 0::bigint, 'particao DEFAULT sem linhas');
SELECT lives_ok($$SELECT audit.garantir_particoes()$$, 'M6: garantir_particoes() assume 12 meses a frente');
SELECT lives_ok($$DELETE FROM erp.sessoes_refresh WHERE expira_em < now() - interval '30 days'$$, 'S3: erp_job executa o expurgo de sessoes expiradas (DELETE)');
SELECT throws_ok($$INSERT INTO erp.sessoes_refresh(usuario_id, token_hash, familia_id, expira_em) VALUES (1,'\x0102030405060708090a0b0c0d0e0f101112131415161718191a1b1c1d1e1f20',gen_random_uuid(),now()+interval '1 day')$$, '42501', NULL, 'S3: erp_job nao cria sessoes');
SELECT throws_ok($$SELECT count(*) FROM erp.lancamentos$$, '42501', NULL, 'erp_job nao le dados de negocio');
SELECT throws_ok($$UPDATE erp.usuarios SET nome='x yz'$$, '42501', NULL, 'erp_job nao altera usuarios');
SELECT throws_ok($$SELECT erp.fechar_mes(1,'2020-01-01','x')$$, '42501', NULL, 'erp_job nao fecha mes');
SELECT pg_temp.ctx(1, '10.0.0.1', 'migracao');
SELECT throws_ok($$SELECT audit.registrar_evento('EXPORTACAO','relatorios','1','{}')$$, 'CT009', NULL, 'S5: origem migracao para erp_job => CT009');
SELECT pg_temp.ctx(1, NULL, 'api');
SELECT throws_ok($$SELECT audit.registrar_evento('EXPORTACAO','relatorios','1','{}')$$, 'CT009', NULL, 'S5: origem api sem IP => CT009 mesmo para erp_job');
SELECT * FROM finish();
ROLLBACK;

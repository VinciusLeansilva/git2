-- o01 (como erp_owner): defesas em profundidade que nao aparecem para erp_app (que sequer tem o privilegio):
-- gatilhos de DELETE/UPDATE/TRUNCATE (CT003), invariantes do fechamento independentes de fechar_mes, append-only da auditoria.
BEGIN;
SET LOCAL ROLE erp_owner;
SET LOCAL search_path = tap, erp, ext;
\ir ../_ctx.sql
SELECT plan(38);
SELECT throws_ok('TRUNCATE erp.lancamentos CASCADE', 'CT003', NULL, 'TRUNCATE em lancamentos => CT003');
SELECT throws_ok('TRUNCATE erp.lancamentos_rateio', 'CT003', NULL, 'TRUNCATE em rateio => CT003');
SELECT throws_ok('TRUNCATE erp.fechamentos_mensais CASCADE', 'CT003', NULL, 'TRUNCATE em fechamentos_mensais => CT003');
SELECT throws_ok('TRUNCATE erp.lancamentos_liquidacoes CASCADE', 'CT003', NULL, 'TRUNCATE em liquidacoes => CT003');
\ir ../_fixture.sql
\ir ../_helpers.sql
CREATE TEMP TABLE r(k text PRIMARY KEY, v bigint);
CREATE FUNCTION pg_temp.r(p text) RETURNS bigint LANGUAGE sql STABLE AS $$ SELECT v FROM r WHERE k=p $$;
INSERT INTO r SELECT 'L', pg_temp.novo_lanc('RECEBER','REC',100,pg_temp.m(3)+2);
INSERT INTO r SELECT 'Q', pg_temp.pagar(pg_temp.r('L'), 40, pg_temp.m(3)+3);
WITH n AS (INSERT INTO erp.transferencias(empresa_id,conta_origem_id,conta_destino_id,data_transferencia,valor,descricao) VALUES (pg_temp.id('EA'),pg_temp.id('BA'),pg_temp.id('CXA'),pg_temp.m(3)+4,10,'t') RETURNING id) INSERT INTO r SELECT 'T', id FROM n;
INSERT INTO r SELECT 'F', pg_temp.fechar('EA', 3);

-- exclusao fisica proibida (soft delete) em TODAS as tabelas de negocio
SELECT throws_ok('DELETE FROM erp.lancamentos', 'CT003', NULL, 'DELETE em lancamentos => CT003');
SELECT throws_ok('DELETE FROM erp.lancamentos_rateio', 'CT003', NULL, 'DELETE em rateio => CT003');
SELECT throws_ok('DELETE FROM erp.usuarios', 'CT003', NULL, 'DELETE em usuarios => CT003');
SELECT throws_ok('DELETE FROM erp.empresas_unidades', 'CT003', NULL, 'DELETE em empresas_unidades => CT003');
SELECT throws_ok('DELETE FROM erp.plano_contas', 'CT003', NULL, 'DELETE em plano_contas => CT003');
SELECT throws_ok('DELETE FROM erp.centros_custo', 'CT003', NULL, 'DELETE em centros_custo => CT003');
SELECT throws_ok('DELETE FROM erp.parceiros', 'CT003', NULL, 'DELETE em parceiros => CT003');
SELECT throws_ok('DELETE FROM erp.contas_bancarias', 'CT003', NULL, 'DELETE em contas_bancarias => CT003');
SELECT throws_ok('DELETE FROM erp.lancamentos_liquidacoes', 'CT003', NULL, 'DELETE em liquidacoes => CT003');
SELECT throws_ok('DELETE FROM erp.transferencias', 'CT003', NULL, 'DELETE em transferencias => CT003');
SELECT throws_ok('DELETE FROM erp.fechamentos_mensais', 'CT003', NULL, 'DELETE em fechamentos_mensais => CT003');
SELECT throws_ok('DELETE FROM erp.fechamentos_saldos_competencia', 'CT003', NULL, 'DELETE em saldos de competencia => CT003');
SELECT throws_ok('DELETE FROM erp.fechamentos_saldos_caixa', 'CT003', NULL, 'DELETE em saldos de caixa => CT003');

-- tabelas INSERT-ONLY: UPDATE bloqueado por gatilho mesmo para o dono
SELECT throws_ok('UPDATE erp.lancamentos_liquidacoes SET observacao=''x''', 'CT003', NULL, 'UPDATE em liquidacoes => CT003');
SELECT throws_ok('UPDATE erp.transferencias SET descricao=''x''', 'CT003', NULL, 'UPDATE em transferencias => CT003');
SELECT throws_ok('UPDATE erp.fechamentos_mensais SET observacao=''x''', 'CT003', NULL, 'UPDATE em fechamentos_mensais => CT003');
SELECT throws_ok('UPDATE erp.fechamentos_saldos_competencia SET valor=0', 'CT003', NULL, 'UPDATE em snapshot de competencia => CT003');
SELECT throws_ok('UPDATE erp.fechamentos_saldos_caixa SET entradas=0', 'CT003', NULL, 'UPDATE em snapshot de caixa => CT003');
INSERT INTO erp.usuarios_unidades_acesso(usuario_id, unidade_id) VALUES (pg_temp.id('VIS'), pg_temp.id('EA'));
SELECT throws_ok('UPDATE erp.usuarios_unidades_acesso SET unidade_id=unidade_id', 'CT003', NULL, 'UPDATE em tabela de vinculo => CT003');
SELECT lives_ok('DELETE FROM erp.usuarios_unidades_acesso', 'vinculo de escopo admite DELETE fisico (auditado)');
SELECT is_empty($$SELECT c.relname FROM pg_class c WHERE c.relnamespace = 'erp'::regnamespace AND c.relkind = 'r' AND c.relname NOT IN ('sessoes_refresh','usuarios_unidades_acesso','usuarios_centros_custo_acesso') AND NOT EXISTS (SELECT 1 FROM pg_trigger t WHERE t.tgrelid = c.oid AND t.tgname = 'a30_sem_delete')$$, 'toda tabela de negocio tem o gatilho a30_sem_delete (exceto vinculos de escopo e sessoes)');
SELECT is_empty($$SELECT c.relname FROM pg_class c WHERE c.relnamespace = 'erp'::regnamespace AND c.relkind = 'r' AND c.relname <> 'sessoes_refresh' AND NOT EXISTS (SELECT 1 FROM pg_trigger t WHERE t.tgrelid = c.oid AND t.tgname = 'a31_sem_truncate')$$, 'toda tabela de negocio tem o gatilho a31_sem_truncate');
SELECT is_empty($$SELECT c.relname FROM pg_class c WHERE c.relnamespace = 'erp'::regnamespace AND c.relkind = 'r' AND c.relname NOT IN ('sessoes_refresh','fechamentos_saldos_competencia','fechamentos_saldos_caixa') AND NOT EXISTS (SELECT 1 FROM pg_trigger t WHERE t.tgrelid = c.oid AND t.tgname = 'z90_auditoria')$$, 'toda tabela de negocio (exceto sessoes e snapshots) tem o gatilho de auditoria');

-- fechamento: invariantes no proprio gatilho (inclusive para insercao direta do dono)
SELECT throws_ok($$INSERT INTO erp.fechamentos_mensais(empresa_id,competencia,total_receitas,total_despesas,resultado,hash_saldos) VALUES ((SELECT id FROM fx WHERE k='EA'),(date_trunc('month', current_date) - interval '1 month')::date,0,0,0,sha256('x'))$$, 'CT005', NULL, 'insercao direta nao pula meses');
SELECT throws_ok($$INSERT INTO erp.fechamentos_mensais(empresa_id,competencia,total_receitas,total_despesas,resultado,hash_saldos) VALUES ((SELECT id FROM fx WHERE k='EB'),date_trunc('month', current_date)::date,0,0,0,sha256('x'))$$, 'CT005', NULL, 'insercao direta nao fecha o mes corrente');
SELECT throws_ok($$INSERT INTO erp.fechamentos_mensais(empresa_id,competencia,total_receitas,total_despesas,resultado,hash_saldos) VALUES ((SELECT id FROM fx WHERE k='EA'),(date_trunc('month', current_date) - interval '2 month')::date,10,0,0,sha256('x'))$$, '23514', NULL, 'resultado = receitas - despesas');
SELECT is((SELECT count(*)::int FROM erp.fechamentos_saldos_competencia WHERE fechamento_id=pg_temp.r('F')), 1, 'snapshot do mes fechado');
-- os triggers de periodo valem tambem para o dono (nao ha bypass por privilegio)
SELECT throws_ok($$SELECT pg_temp.novo_lanc('PAGAR','DESP',1,pg_temp.m(3)+1)$$, 'CT001', NULL, 'dono tambem respeita o periodo fechado');
SELECT throws_ok($$UPDATE erp.lancamentos SET descricao='x' WHERE id=(SELECT v FROM r WHERE k='L')$$, 'CT001', NULL, 'dono: UPDATE em periodo fechado => CT001');
-- fechamento sem contexto
SELECT pg_temp.ctx(NULL);
SELECT throws_ok($$SELECT erp.fechar_mes((SELECT id FROM fx WHERE k='EB'), (date_trunc('month', current_date) - interval '5 month')::date)$$, 'CT009', NULL, 'dono sem contexto => CT009');
SELECT pg_temp.ctx(1);

-- auditoria append-only inclusive para o dono
SELECT throws_ok('UPDATE audit.audit_logs SET tabela=''x''', 'CT003', NULL, 'dono: UPDATE em audit_logs => CT003');
SELECT throws_ok('DELETE FROM audit.audit_logs', 'CT003', NULL, 'dono: DELETE em audit_logs => CT003');
SELECT throws_ok('TRUNCATE audit.audit_logs', 'CT003', NULL, 'dono: TRUNCATE em audit_logs => CT003');
SELECT throws_ok($$TRUNCATE audit.audit_logs_default$$, 'CT003', NULL, 'dono: TRUNCATE de particao => CT003');

SELECT * FROM finish();
ROLLBACK;

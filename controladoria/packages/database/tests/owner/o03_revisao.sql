-- o03 (como erp_owner): adulteracoes que so o dono consegue tentar e que devem ser DETECTADAS (revisao: S1 selos, C1 espelho do estorno)
BEGIN;
SET LOCAL ROLE erp_owner;
SET LOCAL search_path = tap, erp, ext;
\ir ../_ctx.sql
SELECT plan(9);
SELECT pg_temp.ctx(1, NULL, 'migracao');
\ir ../_fixture.sql
\ir ../_helpers.sql
CREATE TEMP TABLE r(k text PRIMARY KEY, v bigint);
CREATE FUNCTION pg_temp.r(p text) RETURNS bigint LANGUAGE sql STABLE AS $$ SELECT v FROM r WHERE k=p $$;

-- ---- S1: selos em cadeia linear
SELECT is((SELECT count(*)::int FROM pg_constraint WHERE conrelid='audit.selos'::regclass AND conname IN ('uq_selos_xid_de','uq_selos_hash_anterior')), 2, 'S1: UNIQUE (xid_de) e UNIQUE (hash_anterior) existem');
SELECT ok((SELECT pg_get_constraintdef(oid) LIKE '%NULLS NOT DISTINCT%' FROM pg_constraint WHERE conname='uq_selos_hash_anterior'), 'S1: uq_selos_hash_anterior e NULLS NOT DISTINCT (um unico genesis)');
INSERT INTO audit.selos(xid_de, xid_ate, quantidade, hash_anterior, hash) SELECT '5', '6', 1, NULL, '\x01' WHERE NOT EXISTS (SELECT 1 FROM audit.selos);
SELECT throws_ok($$INSERT INTO audit.selos(xid_de, xid_ate, quantidade, hash_anterior, hash) SELECT xid_de, (xid_ate::text::bigint + 1)::text::xid8, 1, '\xaa', '\xbb' FROM audit.selos ORDER BY id LIMIT 1$$, '23505', NULL, 'S1: dois selos com o mesmo xid_de => 23505');
SELECT throws_ok($$INSERT INTO audit.selos(xid_de, xid_ate, quantidade, hash_anterior, hash) VALUES ('900000000000', '900000000001', 1, NULL, '\xcc')$$, '23505', NULL, 'S1: segundo genesis (hash_anterior NULL) => 23505');
-- ---- S6: eventos
SELECT lives_ok($$SELECT audit._registrar_evento('FECHAMENTO','fechamentos_mensais','1','{}')$$, 'S6: o dono grava FECHAMENTO pela funcao interna');
SELECT throws_ok($$SELECT audit.registrar_evento('FECHAMENTO','fechamentos_mensais','1','{}')$$, 'CT005', NULL, 'S6: a funcao publica recusa FECHAMENTO (reservado)');

-- ---- C1: o espelho do estorno e conferido no COMMIT mesmo se alguem desligar os gatilhos de regra
INSERT INTO r SELECT 'O', pg_temp.novo_lanc('RECEBER','REC',1000,pg_temp.m(3)+4);
SET CONSTRAINTS ALL IMMEDIATE; SET CONSTRAINTS ALL DEFERRED;
SELECT pg_temp.fechar('EA', 3);
INSERT INTO r SELECT 'E', pg_temp.estornar(pg_temp.r('O'), pg_temp.m(1)+2);
SET CONSTRAINTS ALL IMMEDIATE; SET CONSTRAINTS ALL DEFERRED;
SELECT lives_ok($$SELECT erp.verificar_rateio((SELECT v FROM r WHERE k='E'))$$, 'C1: espelho identico: verificar_rateio(estorno) passa');
ALTER TABLE erp.lancamentos_rateio DISABLE TRIGGER b10_regras;
UPDATE erp.lancamentos_rateio SET centro_custo_id = (SELECT id FROM fx WHERE k='CC2'), unidade_id = (SELECT id FROM fx WHERE k='UA') WHERE lancamento_id = (SELECT v FROM r WHERE k='E');
SELECT throws_ok($$SELECT erp.verificar_rateio((SELECT v FROM r WHERE k='E'))$$, 'CT002', NULL, 'C1: rateio do estorno adulterado (CC diferente, soma igual) => CT002 pela verificacao diferida');
SELECT throws_ok($$SET CONSTRAINTS ALL IMMEDIATE$$, 'CT002', NULL, 'C1: a verificacao diferida dispara de fato (constraint trigger) no COMMIT/IMMEDIATE');
SELECT * FROM finish();
ROLLBACK;

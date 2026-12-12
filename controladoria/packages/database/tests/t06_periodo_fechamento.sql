-- t06: fechamento mensal (marca d'agua), travas de periodo, snapshots, segregacao de funcoes
BEGIN;
\ir _ctx.sql
SELECT plan(54);
\ir _fixture.sql
\ir _helpers.sql
CREATE TEMP TABLE r(k text PRIMARY KEY, v bigint);
CREATE FUNCTION pg_temp.r(p text) RETURNS bigint LANGUAGE sql STABLE AS $$ SELECT v FROM r WHERE k=p $$;

-- dados do mes m(3): RECEITA 1000 + DESPESAS 300/200 + intercompany 40; um deles pago no mes
INSERT INTO r SELECT 'R1', pg_temp.novo_lanc('RECEBER','REC',1000,pg_temp.m(3) + 4);
INSERT INTO r SELECT 'D1', pg_temp.novo_lanc('PAGAR','DESP',300,pg_temp.m(3) + 9);
INSERT INTO r SELECT 'D2', pg_temp.novo_lanc('PAGAR','DESP2',200,pg_temp.m(3) + 14,'EA','CC2');
INSERT INTO r SELECT 'DI', pg_temp.novo_lanc('PAGAR','DESP',40,pg_temp.m(3) + 3,'EA','CC1','PARB');
INSERT INTO r SELECT 'AB', pg_temp.novo_lanc('RECEBER','REC',500,pg_temp.m(1) + 2);    -- competencia de um mes mais recente
SELECT pg_temp.pagar(pg_temp.r('R1'), 600, pg_temp.m(3) + 20);                           -- entrada de caixa dentro do mes
SELECT pg_temp.pagar(pg_temp.r('D1'), 300, pg_temp.m(2) + 1);                            -- pago em mes posterior
SET CONSTRAINTS ALL IMMEDIATE; SET CONSTRAINTS ALL DEFERRED;

SELECT is(erp.periodo_fechado(pg_temp.id('EA'), pg_temp.m(5)), false, 'sem fechamentos nada e fechado');

-- segregacao de funcoes e pre-condicoes de fechar_mes
SELECT throws_ok($$SELECT erp.fechar_mes((SELECT id FROM fx WHERE k='EA'), (SELECT m FROM (SELECT (date_trunc('month', erp.hoje()) - interval '3 month')::date m) q), 'x')$$, 'CT005', NULL, 'usuario 1 (Sistema, inativo, ADMINISTRADOR) nao fecha');
SELECT pg_temp.ctx(pg_temp.id('ADM'));
SELECT throws_ok($$SELECT erp.fechar_mes((SELECT id FROM fx WHERE k='EA'), (date_trunc('month', erp.hoje()) - interval '3 month')::date, 'x')$$, 'CT005', NULL, 'ADMINISTRADOR nao fecha: somente CONTROLLER');
SELECT pg_temp.ctx(NULL);
SELECT throws_ok($$SELECT erp.fechar_mes((SELECT id FROM fx WHERE k='EA'), (date_trunc('month', erp.hoje()) - interval '3 month')::date, 'x')$$, 'CT009', NULL, 'sem contexto => CT009');
SELECT pg_temp.ctx(pg_temp.id('CTRL'));
SELECT throws_ok($$SELECT erp.fechar_mes((SELECT id FROM fx WHERE k='EA'), date_trunc('month', erp.hoje())::date, 'x')$$, 'CT005', NULL, 'nao fecha o mes corrente');
SELECT throws_ok($$SELECT erp.fechar_mes((SELECT id FROM fx WHERE k='EA'), (date_trunc('month', erp.hoje()) + interval '1 month')::date, 'x')$$, 'CT005', NULL, 'nao fecha mes futuro');
SELECT throws_ok($$SELECT erp.fechar_mes((SELECT id FROM fx WHERE k='EA'), (date_trunc('month', erp.hoje()) - interval '3 month')::date + 1, 'x')$$, 'CT005', NULL, 'competencia deve ser dia 1');
SELECT throws_ok($$SELECT erp.fechar_mes((SELECT id FROM fx WHERE k='FA'), (date_trunc('month', erp.hoje()) - interval '3 month')::date, 'x')$$, 'CT007', NULL, 'fecha apenas EMPRESA');
SELECT throws_ok($$SELECT erp.fechar_mes((SELECT id FROM fx WHERE k='EA'), NULL, 'x')$$, 'CT005', NULL, 'competencia nula');
SELECT pg_temp.ctx(1);
SELECT throws_ok($$INSERT INTO erp.fechamentos_mensais(empresa_id,competencia,total_receitas,total_despesas,resultado,hash_saldos) VALUES ((SELECT id FROM fx WHERE k='EA'),(date_trunc('month', erp.hoje()) - interval '3 month')::date,0,0,0,'\x00')$$, '42501', NULL, 'erp_app nao insere em fechamentos_mensais');
SELECT throws_ok($$INSERT INTO erp.fechamentos_saldos_competencia(fechamento_id,empresa_id,competencia,plano_conta_id,centro_custo_id,valor) VALUES (1,1,erp.hoje(),1,1,1)$$, '42501', NULL, 'erp_app nao insere em fechamentos_saldos_competencia');
SELECT throws_ok($$INSERT INTO erp.fechamentos_saldos_caixa(fechamento_id,empresa_id,competencia,conta_bancaria_id,entradas,saidas) VALUES (1,1,erp.hoje(),1,1,1)$$, '42501', NULL, 'erp_app nao insere em fechamentos_saldos_caixa');

-- fecha o primeiro mes (m3): todos os meses anteriores tambem ficam congelados (marca d'agua)
INSERT INTO r SELECT 'F3', pg_temp.fechar('EA', 3);
SELECT is(erp.periodo_fechado(pg_temp.id('EA'), pg_temp.m(3) + 27), true, 'dia dentro do mes fechado');
SELECT is(erp.periodo_fechado(pg_temp.id('EA'), pg_temp.m(9)), true, 'meses ANTES do primeiro fechamento tambem ficam fechados (marca d''agua)');
SELECT is(erp.periodo_fechado(pg_temp.id('EA'), pg_temp.m(2)), false, 'mes seguinte segue aberto');
SELECT is(erp.periodo_fechado(pg_temp.id('EB'), pg_temp.m(9)), false, 'outra empresa nao e afetada');
SELECT is((SELECT concat_ws('/', total_receitas, total_despesas, resultado) FROM erp.fechamentos_mensais WHERE id=pg_temp.r('F3')), '1000.00/540.00/460.00', 'totais do fechamento (receitas/despesas/resultado)');
SELECT is((SELECT sum(valor) FROM erp.fechamentos_saldos_competencia WHERE fechamento_id=pg_temp.r('F3')), 460.00, 'snapshot por conta/CC soma o resultado');
SELECT is((SELECT count(*)::int FROM erp.fechamentos_saldos_competencia WHERE fechamento_id=pg_temp.r('F3')), 4, 'snapshot: grao conta x CC x unidade x contraparte (inclui intercompany separado)');
SELECT is((SELECT valor FROM erp.fechamentos_saldos_competencia WHERE fechamento_id=pg_temp.r('F3') AND contraparte_empresa_id=pg_temp.id('EB')), -40.00, 'linha intercompany preserva contraparte_empresa_id');
SELECT is((SELECT sum(valor_assinado) FROM erp.lancamentos_rateio WHERE empresa_id=pg_temp.id('EA') AND competencia=pg_temp.m(3) AND vigente), 460.00, 'snapshot = agregacao viva');
SELECT is((SELECT concat_ws('/', entradas, saidas, plano_conta_id=pg_temp.id('REC')) FROM erp.fechamentos_saldos_caixa WHERE fechamento_id=pg_temp.r('F3') AND conta_bancaria_id=pg_temp.id('BA')), '600.00/0.00/t', 'snapshot de caixa: entrada de 600 na conta BA');
SELECT is((SELECT count(*)::int FROM erp.fechamentos_saldos_caixa WHERE fechamento_id=pg_temp.r('F3')), 1, 'snapshot de caixa: so o que foi liquidado dentro do mes');
SELECT is((SELECT hash_saldos FROM erp.fechamentos_mensais WHERE id=pg_temp.r('F3')), erp.hash_saldos_fechamento(pg_temp.r('F3')), 'hash_saldos = hash recalculado dos snapshots gravados');
SELECT is((SELECT hash_saldos FROM erp.fechamentos_mensais WHERE id=pg_temp.r('F3')), erp.hash_saldos_apurado(pg_temp.id('EA'), pg_temp.m(3)), 'hash_saldos = hash da reagregacao viva (job de verificacao)');
SELECT is((SELECT count(*)::int FROM audit.audit_logs WHERE evento='FECHAMENTO' AND registro_id=pg_temp.r('F3')::text), 1, 'evento FECHAMENTO auditado');
SELECT is((SELECT usuario_id FROM audit.audit_logs WHERE tabela='fechamentos_mensais' AND acao='INSERT' AND registro_id=pg_temp.r('F3')::text), pg_temp.id('CTRL'), 'auditoria do fechamento registra o CONTROLLER do contexto');
SELECT is((SELECT fechado_por FROM erp.fechamentos_mensais WHERE id=pg_temp.r('F3')), pg_temp.id('CTRL'), 'fechado_por = CONTROLLER do contexto');
SELECT throws_ok($$UPDATE erp.fechamentos_mensais SET observacao='x'$$, '42501', NULL, 'fechamentos_mensais imutavel para erp_app');
SELECT throws_ok($$DELETE FROM erp.fechamentos_mensais$$, '42501', NULL, 'fechamentos_mensais sem DELETE');

-- sequencialidade
SELECT pg_temp.ctx(pg_temp.id('CTRL'));
SELECT throws_ok($$SELECT erp.fechar_mes((SELECT id FROM fx WHERE k='EA'), (date_trunc('month', erp.hoje()) - interval '3 month')::date, 'de novo')$$, 'CT005', NULL, 'mes ja fechado');
SELECT throws_ok($$SELECT erp.fechar_mes((SELECT id FROM fx WHERE k='EA'), (date_trunc('month', erp.hoje()) - interval '4 month')::date, 'x')$$, 'CT005', NULL, 'nao fecha mes anterior ao ultimo fechado');
SELECT throws_ok($$SELECT erp.fechar_mes((SELECT id FROM fx WHERE k='EA'), (date_trunc('month', erp.hoje()) - interval '1 month')::date, 'x')$$, 'CT005', NULL, 'nao pula meses (sequencial)');
SELECT pg_temp.ctx(1);

-- travas no periodo fechado
SELECT throws_ok($$SELECT pg_temp.novo_lanc('PAGAR','DESP',10,pg_temp.m(3) + 5)$$, 'CT001', NULL, 'INSERT em mes fechado => CT001');
SELECT throws_ok($$SELECT pg_temp.novo_lanc('PAGAR','DESP',10,pg_temp.m(9))$$, 'CT001', NULL, 'INSERT em mes ANTERIOR ao primeiro fechamento => CT001');
SELECT lives_ok($$SELECT pg_temp.novo_lanc('PAGAR','DESP',10,pg_temp.m(3) + 5,'EB','CCB')$$, 'outra empresa continua aberta');
SELECT throws_ok($$UPDATE erp.lancamentos SET descricao='alterado' WHERE id=(SELECT v FROM r WHERE k='R1')$$, 'CT001', NULL, 'UPDATE em mes fechado => CT001');
SELECT throws_ok($$UPDATE erp.lancamentos SET status='CANCELADO', motivo_cancelamento='tentando cancelar' WHERE id=(SELECT v FROM r WHERE k='D2')$$, 'CT001', NULL, 'cancelar em mes fechado => CT001');
SELECT throws_ok($$UPDATE erp.lancamentos SET data_competencia=(date_trunc('month', erp.hoje()) - interval '1 month')::date WHERE id=(SELECT v FROM r WHERE k='D1')$$, 'CT001', NULL, 'mover lancamento para FORA do mes fechado => CT001');
SELECT throws_ok($$UPDATE erp.lancamentos SET data_competencia=(date_trunc('month', erp.hoje()) - interval '3 month')::date WHERE id=(SELECT v FROM r WHERE k='AB')$$, 'CT001', NULL, 'mover lancamento PARA o mes fechado => CT001');
SELECT throws_ok($$UPDATE erp.lancamentos SET valor_total=1 WHERE id=(SELECT v FROM r WHERE k='D2')$$, 'CT001', NULL, 'alterar valor em mes fechado => CT001');
SELECT throws_ok($$INSERT INTO erp.lancamentos_rateio(lancamento_id,centro_custo_id,unidade_id,tipo_rateio,valor) VALUES ((SELECT v FROM r WHERE k='D1'),(SELECT id FROM fx WHERE k='CC1'),(SELECT id FROM fx WHERE k='UA'),'VALOR',1)$$, 'CT001', NULL, 'rateio novo em mes fechado => CT001');
SELECT throws_ok($$UPDATE erp.lancamentos_rateio SET ativo=false WHERE lancamento_id=(SELECT v FROM r WHERE k='D1')$$, 'CT001', NULL, 'inativar rateio em mes fechado => CT001');
SELECT throws_ok($$SELECT pg_temp.pagar((SELECT v FROM r WHERE k='AB'), 10, (date_trunc('month', erp.hoje()) - interval '3 month')::date + 2)$$, 'CT001', NULL, 'liquidacao datada em mes fechado => CT001');
SELECT throws_ok($$INSERT INTO erp.transferencias(empresa_id,conta_origem_id,conta_destino_id,data_transferencia,valor,descricao) VALUES ((SELECT id FROM fx WHERE k='EA'),(SELECT id FROM fx WHERE k='BA'),(SELECT id FROM fx WHERE k='CXA'),(date_trunc('month', erp.hoje()) - interval '3 month')::date + 2,10,'t')$$, 'CT001', NULL, 'transferencia em mes fechado => CT001');
-- pagar, em mes ABERTO, titulo cuja competencia esta FECHADA: permitido
SELECT lives_ok($$SELECT pg_temp.pagar((SELECT v FROM r WHERE k='R1'), 400, (date_trunc('month', erp.hoje()) - interval '2 month')::date + 5)$$, 'pagar em mes aberto titulo de competencia fechada: permitido');
SELECT is((SELECT status::text||'/'||valor_pago||'/'||data_pagamento FROM erp.lancamentos WHERE id=pg_temp.r('R1')), 'LIQUIDADO/1000.00/'||(pg_temp.m(2)+5), 'titulo de competencia fechada atualiza status/valor_pago/data_pagamento');
SELECT is((SELECT versao FROM erp.lancamentos WHERE id=pg_temp.r('R1')) > 1, true, 'fluxo de pagamento permitido na lista branca');

-- fecha m(2); segundo fechamento sequencial; mes sem movimento em outra empresa
SELECT lives_ok($$SELECT pg_temp.fechar('EA', 2)$$, 'fecha o mes seguinte (sequencial)');
SELECT is(erp.periodo_fechado(pg_temp.id('EA'), pg_temp.m(2) + 10), true, 'marca d''agua avanca');
SELECT throws_ok($$SELECT pg_temp.fechar('EB', 6)$$, 'CT005', NULL, 'primeiro fechamento da empresa B: so o mes mais antigo com movimento (m3), nao um mes anterior');
SELECT lives_ok($$SELECT pg_temp.fechar('EB', 3)$$, 'primeiro fechamento da empresa B no mes mais antigo com movimento');
SELECT is((SELECT total_receitas||'/'||total_despesas||'/'||resultado FROM erp.fechamentos_mensais WHERE empresa_id=pg_temp.id('EB')), '0.00/10.00/-10.00', 'fechamento da empresa B: totais do mes');
-- controller inativo
WITH n AS (INSERT INTO erp.usuarios(nome,email,senha_hash,perfil) VALUES ('Ctrl Inativo','ci@t.com','$argon2id$x','CONTROLLER') RETURNING id) INSERT INTO r SELECT 'CI', id FROM n;
UPDATE erp.usuarios SET ativo=false, motivo_inativacao='desligado da empresa' WHERE id=pg_temp.r('CI');
SELECT set_config('app.usuario_id', pg_temp.r('CI')::text, true);
SELECT throws_ok($$SELECT erp.fechar_mes((SELECT id FROM fx WHERE k='EA'), (date_trunc('month', erp.hoje()) - interval '1 month')::date, 'x')$$, 'CT005', NULL, 'CONTROLLER inativo nao fecha');
SELECT pg_temp.ctx(1);

SELECT * FROM finish();
ROLLBACK;

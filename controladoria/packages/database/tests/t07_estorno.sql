-- t07: estorno (somente com periodo da competencia do original FECHADO), status ESTORNADO e reversao
BEGIN;
\ir _ctx.sql
SELECT plan(27);
\ir _fixture.sql
\ir _helpers.sql
CREATE TEMP TABLE r(k text PRIMARY KEY, v bigint);
CREATE FUNCTION pg_temp.r(p text) RETURNS bigint LANGUAGE sql STABLE AS $$ SELECT v FROM r WHERE k=p $$;

INSERT INTO r SELECT 'A', pg_temp.novo_lanc('RECEBER','REC',1000,pg_temp.m(3)+4);     -- aberto
INSERT INTO r SELECT 'P', pg_temp.novo_lanc('PAGAR','DESP',300,pg_temp.m(3)+5);       -- parcial
INSERT INTO r SELECT 'L', pg_temp.novo_lanc('PAGAR','DESP2',200,pg_temp.m(3)+6);      -- liquidado
INSERT INTO r SELECT 'C', pg_temp.novo_lanc('PAGAR','DESP',50,pg_temp.m(3)+7);        -- cancelado
INSERT INTO r SELECT 'O', pg_temp.novo_lanc('PAGAR','DESP',70,pg_temp.m(1)+7);        -- mes aberto
SELECT pg_temp.pagar(pg_temp.r('P'), 100, pg_temp.m(3)+10);
SELECT pg_temp.pagar(pg_temp.r('L'), 200, pg_temp.m(3)+11);
UPDATE erp.lancamentos SET status='CANCELADO', motivo_cancelamento='cancelado antes do fechamento' WHERE id=pg_temp.r('C');
SET CONSTRAINTS ALL IMMEDIATE; SET CONSTRAINTS ALL DEFERRED;

-- periodo ABERTO: estorno proibido (corrige-se editando ou cancelando)
SELECT throws_ok($$SELECT pg_temp.estornar((SELECT v FROM r WHERE k='O'), erp.hoje())$$, 'CT005', NULL, 'estorno com periodo do original ABERTO => CT005');
SELECT pg_temp.fechar('EA', 3);

-- estorno de titulo ABERTO: original vira ESTORNADO
INSERT INTO r SELECT 'EA', pg_temp.estornar(pg_temp.r('A'), pg_temp.m(1)+2);
SELECT is((SELECT concat_ws('/', origem, status, movimenta_caixa, valor_assinado, sinal, estorno_de_id=pg_temp.r('A')) FROM erp.lancamentos WHERE id=pg_temp.r('EA')), 'ESTORNO/EFETIVADO/f/-1000.00/-1/t', 'estorno: EFETIVADO, sem caixa, sinal invertido');
SELECT is((SELECT status::text FROM erp.lancamentos WHERE id=pg_temp.r('A')), 'ESTORNADO', 'original ABERTO => ESTORNADO');
SELECT is((SELECT acao::text FROM audit.audit_logs WHERE tabela='lancamentos' AND registro_id=pg_temp.r('EA')::text AND acao='ESTORNO'), 'ESTORNO', 'auditoria registra acao ESTORNO (usuario, IP, valores)');
SELECT is((SELECT count(*)::int FROM erp.lancamentos_rateio WHERE lancamento_id=pg_temp.r('EA') AND ativo), 1, 'rateio do original espelhado no estorno');
SELECT is((SELECT sum(valor_assinado) FROM erp.lancamentos_rateio WHERE lancamento_id IN (pg_temp.r('A'), pg_temp.r('EA')) AND vigente), 0.00, 'DRE: original + estorno = 0');
SELECT is((SELECT descricao||valor_total FROM erp.lancamentos WHERE id=pg_temp.r('A')), 'lancamento de teste1000.00', 'original intacto (apenas status)');
SELECT is((SELECT competencia FROM erp.lancamentos_rateio WHERE lancamento_id=pg_temp.r('EA') AND ativo), pg_temp.m(1), 'estorno cai no mes ABERTO');
SELECT throws_ok($$SELECT pg_temp.estornar((SELECT v FROM r WHERE k='A'), (date_trunc('month', erp.hoje()) - interval '1 month')::date + 3)$$, 'CT005', NULL, 'segundo estorno ativo do mesmo original => CT005');
SELECT throws_ok($$SELECT pg_temp.estornar((SELECT v FROM r WHERE k='EA'), erp.hoje())$$, 'CT005', NULL, 'nao se estorna um estorno');
SELECT throws_ok($$SELECT pg_temp.estornar((SELECT v FROM r WHERE k='C'), erp.hoje())$$, 'CT005', NULL, 'nao se estorna lancamento CANCELADO');
SELECT throws_ok($$SELECT pg_temp.estornar((SELECT v FROM r WHERE k='A'), (date_trunc('month', erp.hoje()) - interval '3 month')::date + 3)$$, 'CT001', NULL, 'estorno com competencia em mes fechado => CT001');
SELECT throws_ok($$INSERT INTO erp.lancamentos(empresa_id,tipo,origem,descricao,plano_conta_id,valor_total,data_competencia,data_vencimento,status,movimenta_caixa,estorno_de_id,motivo_estorno) VALUES ((SELECT id FROM fx WHERE k='EA'),'PAGAR','ESTORNO','x',(SELECT id FROM fx WHERE k='DESP'),299,erp.hoje(),erp.hoje(),'EFETIVADO',false,(SELECT v FROM r WHERE k='P'),'estorno de teste de integracao')$$, 'CT005', NULL, 'estorno com valor/tipo diferentes do original => CT005');
SELECT throws_ok($$INSERT INTO erp.lancamentos(empresa_id,tipo,origem,descricao,plano_conta_id,valor_total,data_competencia,data_vencimento,status,movimenta_caixa,estorno_de_id,motivo_estorno) VALUES ((SELECT id FROM fx WHERE k='EA'),'PAGAR','MANUAL','x',(SELECT id FROM fx WHERE k='DESP'),300,erp.hoje(),erp.hoje(),'EFETIVADO',false,(SELECT v FROM r WHERE k='P'),'estorno de teste de integracao')$$, '23514', NULL, 'estorno_de_id exige origem ESTORNO');
SELECT throws_ok($$UPDATE erp.lancamentos SET status='CANCELADO', motivo_cancelamento='cancelar o original estornado' WHERE id=(SELECT v FROM r WHERE k='A')$$, 'CT001', NULL, 'original (mes fechado) nao se cancela');
SELECT throws_ok($$SELECT pg_temp.pagar((SELECT v FROM r WHERE k='A'), 10, erp.hoje())$$, 'CT005', NULL, 'sem liquidacao em titulo ESTORNADO');

-- estorno de PARCIAL: ESTORNADO, valor_pago preservado; de LIQUIDADO: continua LIQUIDADO
INSERT INTO r SELECT 'EP', pg_temp.estornar(pg_temp.r('P'), pg_temp.m(1)+3);
SELECT is((SELECT status::text||'/'||valor_pago FROM erp.lancamentos WHERE id=pg_temp.r('P')), 'ESTORNADO/100.00', 'original PARCIAL => ESTORNADO, valor_pago preservado (caixa e fato)');
INSERT INTO r SELECT 'EL', pg_temp.estornar(pg_temp.r('L'), pg_temp.m(1)+4);
SELECT is((SELECT status::text FROM erp.lancamentos WHERE id=pg_temp.r('L')), 'LIQUIDADO', 'original LIQUIDADO permanece LIQUIDADO');
SELECT throws_ok($$UPDATE erp.lancamentos SET status='ESTORNADO' WHERE id=(SELECT v FROM r WHERE k='O')$$, 'CT005', NULL, 'ESTORNADO so por estorno real');

-- cancelar o estorno (periodo aberto) devolve o original ao estado de pagamento
UPDATE erp.lancamentos SET status='CANCELADO', motivo_cancelamento='estorno lancado por engano' WHERE id=pg_temp.r('EA');
SELECT is((SELECT status::text FROM erp.lancamentos WHERE id=pg_temp.r('A')), 'ABERTO', 'cancelar estorno: original volta a ABERTO');
UPDATE erp.lancamentos SET status='CANCELADO', motivo_cancelamento='estorno lancado por engano' WHERE id=pg_temp.r('EP');
SELECT is((SELECT status::text FROM erp.lancamentos WHERE id=pg_temp.r('P')), 'PARCIAL', 'cancelar estorno: original volta a PARCIAL');
SELECT is((SELECT sum(valor_assinado) FROM erp.lancamentos_rateio WHERE lancamento_id IN (pg_temp.r('A'), pg_temp.r('EA')) AND vigente), 1000.00, 'estorno cancelado deixa de compor a DRE');
-- novo estorno permitido depois que o anterior foi cancelado
SELECT lives_ok($$SELECT pg_temp.estornar((SELECT v FROM r WHERE k='A'), (date_trunc('month', erp.hoje()) - interval '1 month')::date + 8)$$, 'novo estorno depois de cancelar o anterior');

-- reclassificacao = estorno + novo lancamento RECLASSIFICACAO (sem caixa) ligado ao original
SELECT lives_ok($$INSERT INTO erp.lancamentos(empresa_id,tipo,origem,descricao,plano_conta_id,valor_total,data_competencia,data_vencimento,status,movimenta_caixa,lancamento_relacionado_id)
  VALUES ((SELECT id FROM fx WHERE k='EA'),'PAGAR','RECLASSIFICACAO','reclassificacao para outra conta',(SELECT id FROM fx WHERE k='DESP2'),200,(date_trunc('month', erp.hoje()) - interval '1 month')::date + 4,erp.hoje(),'EFETIVADO',false,(SELECT v FROM r WHERE k='L'))$$, 'lancamento RECLASSIFICACAO (EFETIVADO, sem caixa) aceito (rateio vem na sequencia)');
SELECT throws_ok($$INSERT INTO erp.lancamentos(empresa_id,tipo,origem,descricao,plano_conta_id,valor_total,data_competencia,data_vencimento) VALUES ((SELECT id FROM fx WHERE k='EA'),'PAGAR','RECLASSIFICACAO','x',(SELECT id FROM fx WHERE k='DESP2'),200,erp.hoje(),erp.hoje())$$, '23514', NULL, 'RECLASSIFICACAO exige relacionado e nao movimenta caixa');
-- campos "ativos" nao se aplicam ao estorno: conta/CC inativados depois do original
UPDATE erp.plano_contas SET ativo=false, motivo_inativacao='conta encerrada apos o fechamento' WHERE id=pg_temp.id('DESP');
UPDATE erp.centros_custo SET ativo=false, motivo_inativacao='cc encerrado apos o fechamento' WHERE id=pg_temp.id('CC1');
SELECT lives_ok($$SELECT pg_temp.estornar((SELECT v FROM r WHERE k='P'), (date_trunc('month', erp.hoje()) - interval '1 month')::date + 9)$$, 'estorno de lancamento cuja conta/CC ja foram inativados: permitido (checagem de ativo nao se aplica)');
SELECT is((SELECT count(*)::int FROM erp.lancamentos WHERE estorno_de_id IS NOT NULL AND status<>'CANCELADO'), 3, 'estornos ativos: A (novo), L e P (novo); os cancelados nao contam');

SELECT * FROM finish();
ROLLBACK;

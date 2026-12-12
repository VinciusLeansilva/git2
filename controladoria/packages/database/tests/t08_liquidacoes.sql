-- t08: liquidacoes (regime de caixa), abatimento, transferencias
BEGIN;
\ir _ctx.sql
SELECT plan(37);
\ir _fixture.sql
\ir _helpers.sql
CREATE TEMP TABLE r(k text PRIMARY KEY, v bigint);
CREATE FUNCTION pg_temp.r(p text) RETURNS bigint LANGUAGE sql STABLE AS $$ SELECT v FROM r WHERE k=p $$;
INSERT INTO r SELECT 'P', pg_temp.novo_lanc('PAGAR','DESP',100,pg_temp.m(0));
INSERT INTO r SELECT 'R', pg_temp.novo_lanc('RECEBER','REC',100,pg_temp.m(0));
INSERT INTO r SELECT 'PB', pg_temp.novo_lanc('PAGAR','DESP',100,pg_temp.m(0),'EB','CCB');

SELECT throws_ok($$SELECT pg_temp.pagar((SELECT v FROM r WHERE k='P'), 100.01, erp.hoje())$$, 'CT005', NULL, 'pagamento acima do saldo => CT005');
INSERT INTO r SELECT 'L1', pg_temp.pagar(pg_temp.r('P'), 40, pg_temp.m(0)+1);
SELECT is((SELECT status::text||'/'||valor_pago||'/'||coalesce(data_pagamento::text,'-') FROM erp.lancamentos WHERE id=pg_temp.r('P')), 'PARCIAL/40.00/-', 'parcial => PARCIAL, sem data_pagamento');
SELECT throws_ok($$SELECT pg_temp.pagar((SELECT v FROM r WHERE k='P'), 60.01, erp.hoje())$$, 'CT005', NULL, 'saldo restante respeitado');
INSERT INTO r SELECT 'L2', pg_temp.pagar(pg_temp.r('P'), 60, pg_temp.m(0)+3);
SELECT is((SELECT status::text||'/'||valor_pago||'/'||data_pagamento FROM erp.lancamentos WHERE id=pg_temp.r('P')), 'LIQUIDADO/100.00/'||(pg_temp.m(0)+3), 'total => LIQUIDADO com data_pagamento da ultima liquidacao');
SELECT is((SELECT concat_ws('/', valor_assinado, empresa_id=pg_temp.id('EA'), plano_conta_id=pg_temp.id('DESP'), competencia=pg_temp.m(0)) FROM erp.lancamentos_liquidacoes WHERE id=pg_temp.r('L2')), '-60.00/t/t/t', 'denormalizados da liquidacao (PAGAR => valor_assinado negativo)');
SELECT throws_ok($$SELECT pg_temp.pagar((SELECT v FROM r WHERE k='P'), 1, erp.hoje())$$, 'CT005', NULL, 'titulo LIQUIDADO nao recebe mais pagamento');
-- reversao reabre
WITH n AS (INSERT INTO erp.lancamentos_liquidacoes(lancamento_id,forma,conta_bancaria_id,data_pagamento,valor,estorno_de_id,motivo_estorno)
   SELECT lancamento_id,forma,conta_bancaria_id,pg_temp.m(0)+5,valor,id,'reversao de teste de integracao' FROM erp.lancamentos_liquidacoes WHERE id=pg_temp.r('L2') RETURNING id) INSERT INTO r SELECT 'RV', id FROM n;
SELECT is((SELECT status::text||'/'||valor_pago||'/'||coalesce(data_pagamento::text,'-') FROM erp.lancamentos WHERE id=pg_temp.r('P')), 'PARCIAL/40.00/-', 'reversao da liquidacao reabre o titulo (LIQUIDADO => PARCIAL)');
SELECT is((SELECT valor_assinado FROM erp.lancamentos_liquidacoes WHERE id=pg_temp.r('RV')), 60.00, 'reversao tem sinal invertido');
SELECT throws_ok($$INSERT INTO erp.lancamentos_liquidacoes(lancamento_id,forma,conta_bancaria_id,data_pagamento,valor,estorno_de_id,motivo_estorno) SELECT lancamento_id,forma,conta_bancaria_id,erp.hoje(),valor,id,'reversao de teste de integracao' FROM erp.lancamentos_liquidacoes WHERE id=(SELECT v FROM r WHERE k='L2')$$, 'CT005', NULL, 'uma reversao por liquidacao (o indice unico e reforco)');
SELECT throws_ok($$INSERT INTO erp.lancamentos_liquidacoes(lancamento_id,forma,conta_bancaria_id,data_pagamento,valor,estorno_de_id,motivo_estorno) SELECT lancamento_id,forma,conta_bancaria_id,erp.hoje(),valor,id,'reversao de teste de integracao' FROM erp.lancamentos_liquidacoes WHERE id=(SELECT v FROM r WHERE k='RV')$$, 'CT005', NULL, 'nao se reverte uma reversao');
SELECT throws_ok($$INSERT INTO erp.lancamentos_liquidacoes(lancamento_id,forma,conta_bancaria_id,data_pagamento,valor,estorno_de_id,motivo_estorno) SELECT lancamento_id,forma,conta_bancaria_id,erp.hoje(),valor-1,id,'reversao de teste de integracao' FROM erp.lancamentos_liquidacoes WHERE id=(SELECT v FROM r WHERE k='L1')$$, 'CT005', NULL, 'reversao com valor diferente da original');
-- imutabilidade
SELECT throws_ok($$UPDATE erp.lancamentos_liquidacoes SET valor=1$$, '42501', NULL, 'liquidacao e INSERT-ONLY (sem UPDATE para erp_app)');
SELECT throws_ok($$DELETE FROM erp.lancamentos_liquidacoes$$, '42501', NULL, 'liquidacao sem DELETE');
-- forma e referencias
SELECT throws_ok($$INSERT INTO erp.lancamentos_liquidacoes(lancamento_id,forma,data_pagamento,valor) VALUES ((SELECT v FROM r WHERE k='R'),'BANCARIA',erp.hoje(),10)$$, '23514', NULL, 'BANCARIA exige conta bancaria');
SELECT throws_ok($$SELECT pg_temp.pagar((SELECT v FROM r WHERE k='R'), 10, erp.hoje(), 'BB')$$, 'CT007', NULL, 'conta bancaria de outra empresa');
SELECT throws_ok($$INSERT INTO erp.lancamentos_liquidacoes(lancamento_id,forma,conta_bancaria_id,data_pagamento,valor,lancamento_abatimento_id) VALUES ((SELECT v FROM r WHERE k='R'),'BANCARIA',(SELECT id FROM fx WHERE k='BA'),erp.hoje(),10,(SELECT v FROM r WHERE k='P'))$$, '23514', NULL, 'BANCARIA nao tem lancamento_abatimento');
SELECT throws_ok($$INSERT INTO erp.lancamentos_liquidacoes(lancamento_id,forma,data_pagamento,valor) VALUES ((SELECT v FROM r WHERE k='R'),'ABATIMENTO',erp.hoje(),10)$$, '23514', NULL, 'ABATIMENTO exige lancamento_abatimento');
SELECT throws_ok($$INSERT INTO erp.lancamentos_liquidacoes(lancamento_id,forma,data_pagamento,valor) VALUES ((SELECT v FROM r WHERE k='R'),'COMPENSACAO',erp.hoje(),10)$$, '22P02', NULL, 'forma COMPENSACAO foi removida');
SELECT throws_ok($$UPDATE erp.contas_bancarias SET saldo_inicial=5 WHERE id=(SELECT id FROM fx WHERE k='BA')$$, 'CT003', NULL, 'saldo_inicial imutavel apos movimento');

-- ABATIMENTO: titulo PAGAR 100 pago com 95 bancarios + 5 de desconto obtido (lancamento DESCONTO RECEBER 5 EFETIVADO)
INSERT INTO r SELECT 'PD', pg_temp.novo_lanc('PAGAR','DESP',100,pg_temp.m(0)+2);
CREATE FUNCTION pg_temp.novo_desconto(p_rel bigint, p_valor numeric, p_tipo erp.tipo_lancamento DEFAULT 'RECEBER', p_emp text DEFAULT 'EA') RETURNS bigint LANGUAGE plpgsql AS $$
DECLARE v bigint;
BEGIN
  INSERT INTO erp.lancamentos(empresa_id,tipo,origem,descricao,plano_conta_id,valor_total,data_competencia,data_vencimento,status,movimenta_caixa,lancamento_relacionado_id)
  VALUES (pg_temp.id(p_emp),p_tipo,'DESCONTO','desconto obtido',pg_temp.id('REC2'),p_valor,pg_temp.m(0)+2,pg_temp.m(0)+2,'EFETIVADO',false,p_rel) RETURNING id INTO v;
  INSERT INTO erp.lancamentos_rateio(lancamento_id,centro_custo_id,unidade_id,tipo_rateio,valor) VALUES (v,pg_temp.id('CC1'),pg_temp.id('EA'),'VALOR',p_valor);
  RETURN v;
END $$;
INSERT INTO r SELECT 'DESC', pg_temp.novo_desconto(pg_temp.r('PD'), 5);
SELECT pg_temp.pagar(pg_temp.r('PD'), 95, pg_temp.m(0)+4);
WITH n AS (INSERT INTO erp.lancamentos_liquidacoes(lancamento_id,forma,data_pagamento,valor,lancamento_abatimento_id) VALUES (pg_temp.r('PD'),'ABATIMENTO',pg_temp.m(0)+4,5,pg_temp.r('DESC')) RETURNING id) INSERT INTO r SELECT 'AB', id FROM n;
SELECT is((SELECT status::text||'/'||valor_pago FROM erp.lancamentos WHERE id=pg_temp.r('PD')), 'LIQUIDADO/100.00', 'BANCARIA 95 + ABATIMENTO 5 liquidam o titulo de 100');
SELECT is((SELECT conta_bancaria_id FROM erp.lancamentos_liquidacoes WHERE id=pg_temp.r('AB')), NULL::bigint, 'ABATIMENTO nao movimenta conta bancaria');
SELECT has_index('erp','lancamentos_liquidacoes','uq_liq_abatimento','desconto so abate uma vez (indice unico parcial)');
INSERT INTO r SELECT 'PD2', pg_temp.novo_lanc('PAGAR','DESP',100,pg_temp.m(0)+2);
SELECT throws_ok($$INSERT INTO erp.lancamentos_liquidacoes(lancamento_id,forma,data_pagamento,valor,lancamento_abatimento_id) VALUES ((SELECT v FROM r WHERE k='PD2'),'ABATIMENTO',erp.hoje(),5,(SELECT v FROM r WHERE k='P'))$$, 'CT005', NULL, 'abatimento deve apontar lancamento origem DESCONTO EFETIVADO');
INSERT INTO r SELECT 'DESC2', pg_temp.novo_desconto(pg_temp.r('PD2'), 5);
SELECT throws_ok($$INSERT INTO erp.lancamentos_liquidacoes(lancamento_id,forma,data_pagamento,valor,lancamento_abatimento_id) VALUES ((SELECT v FROM r WHERE k='PD2'),'ABATIMENTO',erp.hoje(),4,(SELECT v FROM r WHERE k='DESC2'))$$, 'CT005', NULL, 'valor do abatimento = valor_total do lancamento de desconto');
INSERT INTO r SELECT 'DESC3', pg_temp.novo_desconto(pg_temp.r('PD2'), 5, 'PAGAR');
SELECT throws_ok($$INSERT INTO erp.lancamentos_liquidacoes(lancamento_id,forma,data_pagamento,valor,lancamento_abatimento_id) VALUES ((SELECT v FROM r WHERE k='PD2'),'ABATIMENTO',erp.hoje(),5,(SELECT v FROM r WHERE k='DESC3'))$$, 'CT005', NULL, 'desconto deve ter tipo oposto ao titulo');
SELECT throws_ok($$INSERT INTO erp.lancamentos_liquidacoes(lancamento_id,forma,data_pagamento,valor,lancamento_abatimento_id) VALUES ((SELECT v FROM r WHERE k='PD'),'ABATIMENTO',erp.hoje(),5,(SELECT v FROM r WHERE k='DESC2'))$$, 'CT005', NULL, 'desconto deve estar relacionado ao titulo liquidado');

-- parentes que nao aceitam liquidacao
UPDATE erp.lancamentos SET status='CANCELADO', motivo_cancelamento='titulo duplicado no sistema' WHERE id=pg_temp.r('PD2');
SELECT throws_ok($$SELECT pg_temp.pagar((SELECT v FROM r WHERE k='PD2'), 10, erp.hoje())$$, 'CT005', NULL, 'sem liquidacao em lancamento CANCELADO');
SELECT throws_ok($$SELECT pg_temp.pagar((SELECT v FROM r WHERE k='DESC'), 5, erp.hoje())$$, 'CT005', NULL, 'sem liquidacao em lancamento EFETIVADO (sem caixa)');
SELECT throws_ok($$UPDATE erp.lancamentos SET status='CANCELADO', motivo_cancelamento='cancelando titulo pago em parte' WHERE id=(SELECT v FROM r WHERE k='P')$$, 'CT005', NULL, 'cancelar com pagamento => CT005');

-- transferencias
WITH n AS (INSERT INTO erp.transferencias(empresa_id,conta_origem_id,conta_destino_id,data_transferencia,valor,descricao) VALUES (pg_temp.id('EA'),pg_temp.id('BA'),pg_temp.id('CXA'),pg_temp.m(0)+1,150,'saque') RETURNING id) INSERT INTO r SELECT 'T1', id FROM n;
SELECT throws_ok($$INSERT INTO erp.transferencias(empresa_id,conta_origem_id,conta_destino_id,data_transferencia,valor,descricao) VALUES ((SELECT id FROM fx WHERE k='EA'),(SELECT id FROM fx WHERE k='BA'),(SELECT id FROM fx WHERE k='BA'),erp.hoje(),1,'x')$$, '23514', NULL, 'origem <> destino');
UPDATE erp.contas_bancarias SET ativo=false, motivo_inativacao='conta encerrada no banco' WHERE id=pg_temp.id('CXA');
SELECT throws_ok($$SELECT pg_temp.pagar((SELECT v FROM r WHERE k='R'), 10, erp.hoje(), 'CXA')$$, 'CT007', NULL, 'conta bancaria inativa em liquidacao');
SELECT throws_ok($$INSERT INTO erp.transferencias(empresa_id,conta_origem_id,conta_destino_id,data_transferencia,valor,descricao) VALUES ((SELECT id FROM fx WHERE k='EA'),(SELECT id FROM fx WHERE k='BA'),(SELECT id FROM fx WHERE k='BB'),erp.hoje(),1,'x')$$, 'CT007', NULL, 'contas de empresas diferentes');
SELECT throws_ok($$INSERT INTO erp.transferencias(empresa_id,conta_origem_id,conta_destino_id,data_transferencia,valor,descricao) VALUES ((SELECT id FROM fx WHERE k='EA'),(SELECT id FROM fx WHERE k='BA'),(SELECT id FROM fx WHERE k='CXA'),erp.hoje(),1,'conta inativa')$$, 'CT007', NULL, 'conta destino inativa');
SELECT throws_ok($$INSERT INTO erp.transferencias(empresa_id,conta_origem_id,conta_destino_id,data_transferencia,valor,descricao) VALUES ((SELECT id FROM fx WHERE k='EA'),(SELECT id FROM fx WHERE k='BA'),(SELECT id FROM fx WHERE k='CXA'),erp.hoje(),0,'x')$$, '23514', NULL, 'valor positivo');
SELECT lives_ok($$INSERT INTO erp.transferencias(empresa_id,conta_origem_id,conta_destino_id,data_transferencia,valor,descricao,estorno_de_id,motivo_estorno) SELECT empresa_id,conta_origem_id,conta_destino_id,erp.hoje(),valor,'reversao',id,'reversao de teste de integracao' FROM erp.transferencias WHERE id=(SELECT v FROM r WHERE k='T1')$$, 'reversao de transferencia');
SELECT throws_ok($$INSERT INTO erp.transferencias(empresa_id,conta_origem_id,conta_destino_id,data_transferencia,valor,descricao,estorno_de_id,motivo_estorno) SELECT empresa_id,conta_origem_id,conta_destino_id,erp.hoje(),valor,'reversao 2',id,'reversao de teste de integracao' FROM erp.transferencias WHERE id=(SELECT v FROM r WHERE k='T1')$$, '23505', NULL, 'uma reversao por transferencia');
SELECT throws_ok($$UPDATE erp.transferencias SET valor=1$$, '42501', NULL, 'transferencia INSERT-ONLY');

SELECT * FROM finish();
ROLLBACK;

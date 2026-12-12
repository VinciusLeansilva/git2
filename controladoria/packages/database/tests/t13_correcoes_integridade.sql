-- t13: correcoes de revisao (integridade): C1 estorno imutavel/espelho, H1 liquidacao x estorno, H2 desconto abatido,
--      H4 primeiro fechamento, M4 motivo obrigatorio em estornos/reversoes. (H3 e concorrencia: tests/concorrencia.sh; H5/M1/M2: t09.)
BEGIN;
\ir _ctx.sql
SELECT plan(60);
\ir _fixture.sql
\ir _helpers.sql
CREATE TEMP TABLE r(k text PRIMARY KEY, v bigint);
CREATE FUNCTION pg_temp.r(p text) RETURNS bigint LANGUAGE sql STABLE AS $$ SELECT v FROM r WHERE k=p $$;
-- reversao de liquidacao (linha nova com estorno_de_id e motivo)
CREATE FUNCTION pg_temp.reverter(p_liq bigint, p_data date, p_motivo text DEFAULT 'reversao de teste de integracao') RETURNS bigint LANGUAGE sql AS $$
  INSERT INTO erp.lancamentos_liquidacoes(lancamento_id,forma,conta_bancaria_id,lancamento_abatimento_id,data_pagamento,valor,estorno_de_id,motivo_estorno)
  SELECT lancamento_id,forma,conta_bancaria_id,lancamento_abatimento_id,p_data,valor,id,p_motivo FROM erp.lancamentos_liquidacoes WHERE id=p_liq RETURNING id $$;

-- ===================================================== cenario: titulos de m(3), fechamento de m(3), estornos em m(1)
INSERT INTO r SELECT 'O',  pg_temp.novo_lanc('RECEBER','REC',1000,pg_temp.m(3)+4);      -- ABERTO
INSERT INTO r SELECT 'P',  pg_temp.novo_lanc('PAGAR','DESP',300,pg_temp.m(3)+5);        -- PARCIAL (100 pagos)
INSERT INTO r SELECT 'L',  pg_temp.novo_lanc('PAGAR','DESP2',200,pg_temp.m(3)+6);       -- LIQUIDADO
INSERT INTO r SELECT 'P2', pg_temp.novo_lanc('PAGAR','DESP',300,pg_temp.m(3)+7);        -- PARCIAL (100 + 50)
INSERT INTO r SELECT 'LP',  pg_temp.pagar(pg_temp.r('P'), 100, pg_temp.m(3)+10);
INSERT INTO r SELECT 'LL',  pg_temp.pagar(pg_temp.r('L'), 200, pg_temp.m(3)+11);
INSERT INTO r SELECT 'LP2a', pg_temp.pagar(pg_temp.r('P2'), 100, pg_temp.m(3)+12);
INSERT INTO r SELECT 'LP2b', pg_temp.pagar(pg_temp.r('P2'), 50, pg_temp.m(3)+13);
SET CONSTRAINTS ALL IMMEDIATE; SET CONSTRAINTS ALL DEFERRED;
SELECT pg_temp.fechar('EA', 3);

-- ===================================================== C1: estorno salvo e imutavel
INSERT INTO r SELECT 'E', pg_temp.estornar(pg_temp.r('O'), pg_temp.m(1)+2);
SELECT throws_ok($$UPDATE erp.lancamentos SET valor_total=999 WHERE id=(SELECT v FROM r WHERE k='E')$$, 'CT003', NULL, 'C1: estorno: valor_total imutavel');
SELECT throws_ok($$UPDATE erp.lancamentos SET plano_conta_id=(SELECT id FROM fx WHERE k='REC2') WHERE id=(SELECT v FROM r WHERE k='E')$$, 'CT003', NULL, 'C1: estorno: plano_conta imutavel');
SELECT throws_ok($$UPDATE erp.lancamentos SET data_competencia=erp.hoje() WHERE id=(SELECT v FROM r WHERE k='E')$$, 'CT003', NULL, 'C1: estorno: data_competencia imutavel');
SELECT throws_ok($$UPDATE erp.lancamentos SET descricao='reescrito' WHERE id=(SELECT v FROM r WHERE k='E')$$, 'CT003', NULL, 'C1: estorno: descricao imutavel');
SELECT throws_ok($$UPDATE erp.lancamentos SET parceiro_id=(SELECT id FROM fx WHERE k='PAR') WHERE id=(SELECT v FROM r WHERE k='E')$$, 'CT003', NULL, 'C1: estorno: parceiro imutavel');
SELECT throws_ok($$UPDATE erp.lancamentos SET motivo_estorno='outro motivo qualquer ok' WHERE id=(SELECT v FROM r WHERE k='E')$$, 'CT003', NULL, 'C1/M4: estorno: motivo_estorno imutavel');
SELECT throws_ok($$INSERT INTO erp.lancamentos_rateio(lancamento_id,centro_custo_id,unidade_id,tipo_rateio,valor) VALUES ((SELECT v FROM r WHERE k='E'),(SELECT id FROM fx WHERE k='CC2'),(SELECT id FROM fx WHERE k='UA'),'VALOR',1)$$, 'CT003', NULL, 'C1: INSERT direto de rateio em estorno => CT003');
SELECT throws_ok($$UPDATE erp.lancamentos_rateio SET ativo=false WHERE lancamento_id=(SELECT v FROM r WHERE k='E')$$, 'CT003', NULL, 'C1: UPDATE direto de rateio de estorno => CT003');
SELECT is((SELECT count(*)::int FROM erp.lancamentos_rateio WHERE lancamento_id=pg_temp.r('E') AND ativo), 1, 'C1: o espelho (AFTER INSERT do estorno) continua funcionando');
SELECT is((SELECT concat_ws('/', e.centro_custo_id=o.centro_custo_id, e.unidade_id=o.unidade_id, e.valor=o.valor) FROM erp.lancamentos_rateio e, erp.lancamentos_rateio o
            WHERE e.lancamento_id=pg_temp.r('E') AND o.lancamento_id=pg_temp.r('O') AND e.ativo AND o.ativo), 't/t/t', 'C1: rateio do estorno = rateio do original (cc, unidade, valor)');
SELECT lives_ok($$SET CONSTRAINTS ALL IMMEDIATE$$, 'C1: verificacao diferida do estorno (espelho identico) passa');
SET CONSTRAINTS ALL DEFERRED;
SELECT has_function('erp','verificar_rateio',ARRAY['bigint'],'C1: verificar_rateio existe (confere o espelho do estorno; teste de adulteracao em owner/o03)');
UPDATE erp.lancamentos SET status='CANCELADO', motivo_cancelamento='estorno lancado por engano' WHERE id=pg_temp.r('E');
SELECT is((SELECT status::text FROM erp.lancamentos WHERE id=pg_temp.r('E')), 'CANCELADO', 'C1: cancelar o estorno (com motivo, periodo aberto) continua permitido');
SELECT is((SELECT count(*)::int FROM erp.lancamentos_rateio WHERE lancamento_id=pg_temp.r('E') AND vigente), 0, 'C1: cancelar o estorno propaga ao rateio espelhado (nivel de gatilho > 1 permitido)');

-- ===================================================== H1: titulo com estorno ativo
INSERT INTO r SELECT 'EP', pg_temp.estornar(pg_temp.r('P'), pg_temp.m(1)+3);
SELECT is((SELECT status::text||'/'||valor_pago FROM erp.lancamentos WHERE id=pg_temp.r('P')), 'ESTORNADO/100.00', 'H1: PARCIAL + estorno ativo => ESTORNADO');
SELECT throws_ok($$SELECT pg_temp.pagar((SELECT v FROM r WHERE k='P'), 10, erp.hoje())$$, 'CT005', NULL, 'H1: nova liquidacao em titulo com estorno ativo => CT005');
SELECT lives_ok($$SELECT pg_temp.reverter((SELECT v FROM r WHERE k='LP'), erp.hoje())$$, 'H1: REVERSAO de liquidacao continua permitida com titulo ESTORNADO');
SELECT is((SELECT status::text||'/'||valor_pago FROM erp.lancamentos WHERE id=pg_temp.r('P')), 'ESTORNADO/0.00', 'H1: ESTORNADO permanece apos reverter tudo (pago 0 < total)');
-- LIQUIDADO + estorno => continua LIQUIDADO; ao reverter a liquidacao => ESTORNADO
INSERT INTO r SELECT 'EL', pg_temp.estornar(pg_temp.r('L'), pg_temp.m(1)+4);
SELECT is((SELECT status::text FROM erp.lancamentos WHERE id=pg_temp.r('L')), 'LIQUIDADO', 'H1: LIQUIDADO + estorno ativo permanece LIQUIDADO (pago = total)');
SELECT throws_ok($$SELECT pg_temp.pagar((SELECT v FROM r WHERE k='L'), 1, erp.hoje())$$, 'CT005', NULL, 'H1: nova liquidacao em titulo LIQUIDADO com estorno => CT005');
SELECT lives_ok($$SELECT pg_temp.reverter((SELECT v FROM r WHERE k='LL'), erp.hoje())$$, 'H1: reverter a liquidacao do titulo LIQUIDADO estornado');
SELECT is((SELECT status::text||'/'||valor_pago||'/'||coalesce(data_pagamento::text,'-') FROM erp.lancamentos WHERE id=pg_temp.r('L')), 'ESTORNADO/0.00/-', 'H1: estorno ativo e pago < total => ESTORNADO (sem data_pagamento)');
-- cancelar o estorno recalcula a partir dos pagamentos
UPDATE erp.lancamentos SET status='CANCELADO', motivo_cancelamento='estorno desfeito, titulo volta ao normal' WHERE id=pg_temp.r('EL');
SELECT is((SELECT status::text FROM erp.lancamentos WHERE id=pg_temp.r('L')), 'ABERTO', 'H1: cancelar o estorno recalcula (pago 0 => ABERTO)');
INSERT INTO r SELECT 'EP2', pg_temp.estornar(pg_temp.r('P2'), pg_temp.m(1)+5);
SELECT lives_ok($$SELECT pg_temp.reverter((SELECT v FROM r WHERE k='LP2a'), erp.hoje())$$, 'H1: reverter so a primeira liquidacao de P2');
SELECT is((SELECT status::text||'/'||valor_pago FROM erp.lancamentos WHERE id=pg_temp.r('P2')), 'ESTORNADO/50.00', 'H1: parcialmente revertido continua ESTORNADO');
UPDATE erp.lancamentos SET status='CANCELADO', motivo_cancelamento='estorno desfeito, titulo volta ao normal' WHERE id=pg_temp.r('EP2');
SELECT is((SELECT status::text||'/'||valor_pago FROM erp.lancamentos WHERE id=pg_temp.r('P2')), 'PARCIAL/50.00', 'H1: cancelar o estorno => PARCIAL com os pagamentos restantes');
SELECT lives_ok($$SELECT pg_temp.pagar((SELECT v FROM r WHERE k='P2'), 10, erp.hoje())$$, 'H1: sem estorno ativo volta a aceitar liquidacoes');

-- ===================================================== H2: DESCONTO abatido por liquidacao ABATIMENTO
INSERT INTO r SELECT 'T', pg_temp.novo_lanc('PAGAR','DESP',100,pg_temp.m(0)+2);
CREATE FUNCTION pg_temp.novo_desconto(p_rel bigint, p_valor numeric) RETURNS bigint LANGUAGE plpgsql AS $$
DECLARE v bigint;
BEGIN
  INSERT INTO erp.lancamentos(empresa_id,tipo,origem,descricao,plano_conta_id,valor_total,data_competencia,data_vencimento,status,movimenta_caixa,lancamento_relacionado_id)
  VALUES (pg_temp.id('EA'),'RECEBER','DESCONTO','desconto obtido',pg_temp.id('REC2'),p_valor,pg_temp.m(0)+2,pg_temp.m(0)+2,'EFETIVADO',false,p_rel) RETURNING id INTO v;
  INSERT INTO erp.lancamentos_rateio(lancamento_id,centro_custo_id,unidade_id,tipo_rateio,valor) VALUES (v,pg_temp.id('CC1'),pg_temp.id('EA'),'VALOR',p_valor);
  RETURN v;
END $$;
INSERT INTO r SELECT 'D', pg_temp.novo_desconto(pg_temp.r('T'), 5);
INSERT INTO r SELECT 'LAB', id FROM (SELECT pg_temp.pagar(pg_temp.r('T'), 95, pg_temp.m(0)+4) AS id) x;
WITH n AS (INSERT INTO erp.lancamentos_liquidacoes(lancamento_id,forma,data_pagamento,valor,lancamento_abatimento_id) VALUES (pg_temp.r('T'),'ABATIMENTO',pg_temp.m(0)+4,5,pg_temp.r('D')) RETURNING id) INSERT INTO r SELECT 'AB', id FROM n;
SELECT throws_ok($$UPDATE erp.lancamentos SET status='CANCELADO', motivo_cancelamento='cancelando o desconto usado' WHERE id=(SELECT v FROM r WHERE k='D')$$, 'CT005', NULL, 'H2: desconto abatido nao se cancela');
SELECT throws_ok($$UPDATE erp.lancamentos SET valor_total=4 WHERE id=(SELECT v FROM r WHERE k='D')$$, 'CT005', NULL, 'H2: desconto abatido: valor_total imutavel (CT005)');
SELECT throws_ok($$UPDATE erp.lancamentos SET plano_conta_id=(SELECT id FROM fx WHERE k='REC') WHERE id=(SELECT v FROM r WHERE k='D')$$, 'CT005', NULL, 'H2: desconto abatido: plano_conta imutavel (CT005)');
SELECT lives_ok($$UPDATE erp.lancamentos SET descricao='desconto obtido (renomeado)' WHERE id=(SELECT v FROM r WHERE k='D')$$, 'H2: demais campos do desconto continuam editaveis');
SELECT lives_ok($$SELECT pg_temp.reverter((SELECT v FROM r WHERE k='AB'), pg_temp.m(0)+6)$$, 'H2: reverter a liquidacao ABATIMENTO (nao revalida status/valor do desconto)');
SELECT is((SELECT status::text||'/'||valor_pago FROM erp.lancamentos WHERE id=pg_temp.r('T')), 'PARCIAL/95.00', 'H2: titulo volta a PARCIAL (95 bancarios) apos reverter o abatimento');
SELECT lives_ok($$UPDATE erp.lancamentos SET status='CANCELADO', motivo_cancelamento='desconto revertido, cancelando' WHERE id=(SELECT v FROM r WHERE k='D')$$, 'H2: apos reverter o abatimento o desconto pode ser cancelado');

-- ===================================================== M4: motivo obrigatorio em estorno e reversoes
SELECT throws_ok($$INSERT INTO erp.lancamentos(empresa_id,tipo,origem,descricao,plano_conta_id,valor_total,data_competencia,data_vencimento,status,movimenta_caixa,estorno_de_id)
  SELECT empresa_id,tipo,'ESTORNO','sem motivo',plano_conta_id,valor_total,erp.hoje(),erp.hoje(),'EFETIVADO',false,id FROM erp.lancamentos WHERE id=(SELECT v FROM r WHERE k='O')$$,
  'CT005', NULL, 'M4: estorno sem motivo_estorno => CT005');
SELECT throws_ok($$INSERT INTO erp.lancamentos(empresa_id,tipo,origem,descricao,plano_conta_id,valor_total,data_competencia,data_vencimento,status,movimenta_caixa,estorno_de_id,motivo_estorno)
  SELECT empresa_id,tipo,'ESTORNO','motivo curto',plano_conta_id,valor_total,erp.hoje(),erp.hoje(),'EFETIVADO',false,id,'curto' FROM erp.lancamentos WHERE id=(SELECT v FROM r WHERE k='O')$$,
  'CT005', NULL, 'M4: estorno com motivo curto => CT005');
SELECT throws_ok($$INSERT INTO erp.lancamentos(empresa_id,tipo,origem,descricao,plano_conta_id,valor_total,data_competencia,data_vencimento,status,movimenta_caixa,estorno_de_id,motivo_estorno)
  SELECT empresa_id,tipo,'ESTORNO','motivo so espacos',plano_conta_id,valor_total,erp.hoje(),erp.hoje(),'EFETIVADO',false,id,'   x         ' FROM erp.lancamentos WHERE id=(SELECT v FROM r WHERE k='O')$$,
  'CT005', NULL, 'M4: estorno com motivo so de espacos (>= 10 apos trim) => CT005');
SELECT lives_ok($$SELECT pg_temp.estornar((SELECT v FROM r WHERE k='O'), erp.hoje())$$, 'M4: estorno com motivo valido e aceito');
INSERT INTO r SELECT 'N', pg_temp.novo_lanc('PAGAR','DESP',5,pg_temp.m(0)+1);
SELECT is((SELECT motivo_estorno FROM erp.lancamentos WHERE id=pg_temp.r('N')), NULL, 'M4: lancamento comum nao guarda motivo_estorno (descartado)');
SELECT throws_ok($$INSERT INTO erp.lancamentos_liquidacoes(lancamento_id,forma,conta_bancaria_id,data_pagamento,valor,estorno_de_id)
  SELECT lancamento_id,forma,conta_bancaria_id,erp.hoje(),valor,id FROM erp.lancamentos_liquidacoes WHERE id=(SELECT v FROM r WHERE k='LAB')$$, 'CT005', NULL, 'M4: reversao de liquidacao sem motivo => CT005');
SELECT throws_ok($$SELECT pg_temp.reverter((SELECT v FROM r WHERE k='LAB'), erp.hoje(), 'curto')$$, 'CT005', NULL, 'M4: reversao de liquidacao com motivo curto => CT005');
SELECT lives_ok($$SELECT pg_temp.reverter((SELECT v FROM r WHERE k='LAB'), erp.hoje())$$, 'M4: reversao de liquidacao com motivo valido');
WITH n AS (INSERT INTO erp.transferencias(empresa_id,conta_origem_id,conta_destino_id,data_transferencia,valor,descricao) VALUES (pg_temp.id('EA'),pg_temp.id('BA'),pg_temp.id('CXA'),pg_temp.m(0)+1,150,'saque') RETURNING id) INSERT INTO r SELECT 'TR', id FROM n;
SELECT throws_ok($$INSERT INTO erp.transferencias(empresa_id,conta_origem_id,conta_destino_id,data_transferencia,valor,descricao,estorno_de_id)
  SELECT empresa_id,conta_origem_id,conta_destino_id,erp.hoje(),valor,'reversao',id FROM erp.transferencias WHERE id=(SELECT v FROM r WHERE k='TR')$$, 'CT005', NULL, 'M4: reversao de transferencia sem motivo => CT005');
SELECT lives_ok($$INSERT INTO erp.transferencias(empresa_id,conta_origem_id,conta_destino_id,data_transferencia,valor,descricao,estorno_de_id,motivo_estorno)
  SELECT empresa_id,conta_origem_id,conta_destino_id,erp.hoje(),valor,'reversao',id,'transferencia lancada em duplicidade' FROM erp.transferencias WHERE id=(SELECT v FROM r WHERE k='TR')$$, 'M4: reversao de transferencia com motivo valido');
SELECT is((SELECT count(*)::int FROM pg_constraint WHERE connamespace='erp'::regnamespace AND conname IN ('ck_lanc_motivo_estorno','ck_liq_motivo_estorno','ck_transf_motivo_estorno')), 3, 'M4: CHECKs de motivo_estorno nas 3 tabelas (reforco do gatilho)');

-- ===================================================== H4: primeiro fechamento = mes mais antigo COM movimento
WITH n AS (INSERT INTO erp.contas_bancarias(empresa_id,descricao,tipo,data_saldo_inicial) VALUES (pg_temp.id('EB'),'Caixa B','CAIXA','2020-01-01') RETURNING id) INSERT INTO fx SELECT 'BB2', id FROM n;
INSERT INTO r SELECT 'TB1', pg_temp.novo_lanc('PAGAR','DESP',50,pg_temp.m(5)+3,'EB','CCB');                 -- lancamento em m5
INSERT INTO r SELECT 'LB1', pg_temp.pagar(pg_temp.r('TB1'), 50, pg_temp.m(8)+1, 'BB');                     -- liquidacao em m8 (a mais antiga)
INSERT INTO erp.transferencias(empresa_id,conta_origem_id,conta_destino_id,data_transferencia,valor,descricao) VALUES (pg_temp.id('EB'),pg_temp.id('BB'),pg_temp.id('BB2'),pg_temp.m(7)+2,20,'transf m7');
SET CONSTRAINTS ALL IMMEDIATE; SET CONSTRAINTS ALL DEFERRED;
SELECT throws_ok($$SELECT pg_temp.fechar('EB', 5)$$, 'CT005', NULL, 'H4: primeiro fechamento no mes do lancamento (m5) com movimento mais antigo => CT005');
SELECT throws_ok($$SELECT pg_temp.fechar('EB', 7)$$, 'CT005', NULL, 'H4: primeiro fechamento no mes da transferencia (m7) com liquidacao mais antiga => CT005');
SELECT throws_ok($$SELECT pg_temp.fechar('EB', 9)$$, 'CT005', NULL, 'H4: primeiro fechamento em mes SEM movimento anterior ao mais antigo (m9) => CT005');
SELECT lives_ok($$SELECT pg_temp.fechar('EB', 8)$$, 'H4: primeiro fechamento no mes mais antigo com movimento (liquidacao em m8)');
SELECT lives_ok($$SELECT pg_temp.fechar('EB', 7)$$, 'H4: m7 (sequencial)');
SELECT lives_ok($$SELECT pg_temp.fechar('EB', 6)$$, 'H4: m6 (sem movimento, sequencial)');
SELECT lives_ok($$SELECT pg_temp.fechar('EB', 5)$$, 'H4: m5 (sequencial)');
SELECT is((SELECT count(*)::int FROM erp.fechamentos_mensais WHERE empresa_id=pg_temp.id('EB')), 4, 'H4: cada mes congelado tem fechamento proprio (m8..m5)');
SELECT is((SELECT count(*)::int FROM erp.fechamentos_saldos_competencia WHERE empresa_id=pg_temp.id('EB') AND competencia=pg_temp.m(5)), 1, 'H4: snapshot de competencia de m5 existe');
SELECT is((SELECT count(*)::int FROM erp.fechamentos_saldos_caixa WHERE empresa_id=pg_temp.id('EB') AND competencia=pg_temp.m(7)), 2, 'H4: snapshot de caixa de m7 (2 pernas da transferencia)');
SELECT is((SELECT saidas::numeric FROM erp.fechamentos_saldos_caixa WHERE empresa_id=pg_temp.id('EB') AND competencia=pg_temp.m(8)), 50.00, 'H4: snapshot de caixa de m8 (liquidacao)');
-- dado anterior ao primeiro mes fechado (watermark) e impossivel
SELECT throws_ok($$SELECT pg_temp.novo_lanc('PAGAR','DESP',1,pg_temp.m(9)+3,'EB','CCB')$$, 'CT001', NULL, 'H4: lancamento anterior ao primeiro mes fechado => CT001');
SELECT throws_ok($$SELECT pg_temp.pagar((SELECT v FROM r WHERE k='TB1'), 1, pg_temp.m(9)+3, 'BB')$$, 'CT001', NULL, 'H4: liquidacao anterior ao primeiro mes fechado => CT001');
SELECT throws_ok($$INSERT INTO erp.transferencias(empresa_id,conta_origem_id,conta_destino_id,data_transferencia,valor,descricao) VALUES ((SELECT id FROM fx WHERE k='EB'),(SELECT id FROM fx WHERE k='BB'),(SELECT id FROM fx WHERE k='BB2'),(SELECT pg_temp.m(9)+3),1,'x')$$, 'CT001', NULL, 'H4: transferencia anterior ao primeiro mes fechado => CT001');
-- empresa sem nenhum movimento: qualquer mes
WITH n AS (INSERT INTO erp.empresas_unidades(tipo,parent_id,codigo,nome,cnpj) VALUES ('EMPRESA',pg_temp.id('G'),'T_EC','Empresa C','34028316000103') RETURNING id) INSERT INTO fx SELECT 'EC', id FROM n;
SELECT lives_ok($$SELECT pg_temp.fechar('EC', 9)$$, 'H4: empresa sem movimento pode fechar qualquer mes encerrado');

SELECT * FROM finish();
ROLLBACK;

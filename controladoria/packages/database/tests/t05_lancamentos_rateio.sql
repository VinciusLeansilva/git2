-- t05: lancamentos (soft delete/cancelamento), rateio (fato da DRE), colunas denormalizadas, bloqueio otimista
BEGIN;
\ir _ctx.sql
SELECT plan(65);
\ir _fixture.sql
\ir _helpers.sql

CREATE TEMP TABLE r(k text PRIMARY KEY, v bigint);
INSERT INTO r SELECT 'L1', pg_temp.novo_lanc('RECEBER','REC',1000.00,pg_temp.m(0));
INSERT INTO r SELECT 'L2', pg_temp.novo_lanc('PAGAR','DESP',250.55,pg_temp.m(0));
CREATE FUNCTION pg_temp.r(p text) RETURNS bigint LANGUAGE sql STABLE AS $$ SELECT v FROM r WHERE k=p $$;
SELECT lives_ok($$SET CONSTRAINTS ALL IMMEDIATE$$, 'lancamento + rateio consistentes passam nas verificacoes diferidas');
SET CONSTRAINTS ALL DEFERRED;

-- defaults e colunas geradas
SELECT is((SELECT status::text||'/'||valor_pago||'/'||movimenta_caixa||'/'||origem FROM erp.lancamentos WHERE id=pg_temp.r('L1')), 'ABERTO/0.00/true/MANUAL', 'defaults: ABERTO, valor_pago 0, movimenta_caixa, MANUAL');
SELECT is((SELECT sinal::int FROM erp.lancamentos WHERE id=pg_temp.r('L1')), 1, 'RECEBER: sinal +1');
SELECT is((SELECT sinal::int FROM erp.lancamentos WHERE id=pg_temp.r('L2')), -1, 'PAGAR: sinal -1');
SELECT is((SELECT valor_assinado FROM erp.lancamentos WHERE id=pg_temp.r('L2')), -250.55, 'PAGAR: valor_assinado negativo');
SELECT is((SELECT valor_assinado FROM erp.lancamentos_rateio WHERE lancamento_id=pg_temp.r('L2')), -250.55, 'rateio herda valor_assinado do pai');
SELECT throws_ok($$INSERT INTO erp.lancamentos(empresa_id,tipo,descricao,plano_conta_id,valor_total,data_competencia,data_vencimento) VALUES ((SELECT id FROM fx WHERE k='EA'),'PAGAR','zero',(SELECT id FROM fx WHERE k='DESP'),0,current_date,current_date)$$, '23514', NULL, 'valor_total > 0');
SELECT throws_ok($$INSERT INTO erp.lancamentos(empresa_id,tipo,descricao,plano_conta_id,valor_total,data_competencia,data_vencimento) VALUES ((SELECT id FROM fx WHERE k='EA'),'PAGAR','neg',(SELECT id FROM fx WHERE k='DESP'),-5,current_date,current_date)$$, '23514', NULL, 'valor_total negativo rejeitado');
SELECT is((SELECT valor_total FROM erp.lancamentos WHERE id=pg_temp.r('L1')) + 0.10 + 0.20, 1000.30, 'aritmetica decimal exata (0,10+0,20)');
SELECT ok(NOT has_table_privilege('erp_app','erp.lancamentos','DELETE'), 'erp_app sem DELETE em lancamentos');

-- validacoes de referencia
UPDATE erp.plano_contas SET ativo=false, motivo_inativacao='conta inativa para o teste' WHERE id=pg_temp.id('DESP3');
SELECT throws_ok($$SELECT pg_temp.novo_lanc('PAGAR','C2',10,current_date)$$, 'CT007', NULL, 'conta sintetica nao recebe lancamento');
SELECT throws_ok($$SELECT pg_temp.novo_lanc('PAGAR','DESP3',10,current_date)$$, 'CT007', NULL, 'conta inativa nao recebe lancamento') ;
SELECT throws_ok($$SELECT pg_temp.novo_lanc('PAGAR','DESP',10,current_date,'EA','CCB')$$, 'CT007', NULL, 'CC de outra empresa');
SELECT throws_ok($$SELECT pg_temp.novo_lanc('PAGAR','DESP',10,current_date,'EA','CCS')$$, 'CT007', NULL, 'CC sintetico nao recebe rateio');
SELECT throws_ok($$SELECT pg_temp.novo_lanc('PAGAR','DESP',10,current_date,'FA')$$, 'CT007', NULL, 'empresa_id deve ser EMPRESA');
SELECT throws_ok($$INSERT INTO erp.lancamentos(empresa_id,tipo,descricao,plano_conta_id,valor_total,data_competencia,data_vencimento,conta_bancaria_id) VALUES ((SELECT id FROM fx WHERE k='EA'),'PAGAR','x',(SELECT id FROM fx WHERE k='DESP'),10,current_date,current_date,(SELECT id FROM fx WHERE k='BB'))$$, 'CT007', NULL, 'conta bancaria de outra empresa');
SELECT throws_ok($$INSERT INTO erp.lancamentos(empresa_id,tipo,descricao,plano_conta_id,valor_total,data_competencia,data_vencimento,status) VALUES ((SELECT id FROM fx WHERE k='EA'),'PAGAR','x',(SELECT id FROM fx WHERE k='DESP'),10,current_date,current_date,'LIQUIDADO')$$, 'CT005', NULL, 'nasce ABERTO ou EFETIVADO (nao liquidado)');
SELECT throws_ok($$INSERT INTO erp.lancamentos(empresa_id,tipo,descricao,plano_conta_id,valor_total,data_competencia,data_vencimento,status,movimenta_caixa) VALUES ((SELECT id FROM fx WHERE k='EA'),'PAGAR','x',(SELECT id FROM fx WHERE k='DESP'),10,current_date,current_date,'ABERTO',false)$$, '23514', NULL, 'sem movimento de caixa => so EFETIVADO/CANCELADO');
SELECT throws_ok($$INSERT INTO erp.lancamentos(empresa_id,tipo,descricao,plano_conta_id,valor_total,data_competencia,data_vencimento,origem) VALUES ((SELECT id FROM fx WHERE k='EA'),'PAGAR','x',(SELECT id FROM fx WHERE k='DESP'),10,current_date,current_date,'JUROS')$$, '23514', NULL, 'JUROS exige lancamento_relacionado_id');
SELECT throws_ok($$INSERT INTO erp.lancamentos(empresa_id,tipo,descricao,plano_conta_id,valor_total,data_competencia,data_vencimento,parcela_numero,parcela_total) VALUES ((SELECT id FROM fx WHERE k='EA'),'PAGAR','x',(SELECT id FROM fx WHERE k='DESP'),10,current_date,current_date,3,2)$$, '23514', NULL, 'parcela_numero <= parcela_total');

-- intercompany: contraparte denormalizada, imutavel
INSERT INTO r SELECT 'LI', pg_temp.novo_lanc('PAGAR','DESP',50,pg_temp.m(0),'EA','CC1','PARB');
SELECT is((SELECT contraparte_empresa_id FROM erp.lancamentos WHERE id=pg_temp.r('LI')), pg_temp.id('EB'), 'contraparte_empresa_id vem do parceiro');
SELECT is((SELECT contraparte_empresa_id FROM erp.lancamentos_rateio WHERE lancamento_id=pg_temp.r('LI')), pg_temp.id('EB'), 'rateio herda contraparte');
SELECT is((SELECT contraparte_empresa_id FROM erp.lancamentos WHERE id=pg_temp.r('L1')), NULL::bigint, 'sem parceiro intercompany => contraparte NULL');
SELECT throws_ok($$UPDATE erp.lancamentos SET parceiro_id=(SELECT id FROM fx WHERE k='PAR') WHERE id=(SELECT v FROM r WHERE k='LI')$$, 'CT003', NULL, 'parceiro_id imutavel (contraparte e snapshot)');
SELECT throws_ok($$UPDATE erp.lancamentos SET contraparte_empresa_id=NULL WHERE id=(SELECT v FROM r WHERE k='LI')$$, 'CT003', NULL, 'contraparte_empresa_id imutavel');
SELECT throws_ok($$UPDATE erp.lancamentos SET empresa_id=(SELECT id FROM fx WHERE k='EB') WHERE id=(SELECT v FROM r WHERE k='L1')$$, 'CT003', NULL, 'empresa_id imutavel');
SELECT throws_ok($$UPDATE erp.lancamentos SET tipo='PAGAR' WHERE id=(SELECT v FROM r WHERE k='L1')$$, 'CT003', NULL, 'tipo imutavel');

-- colunas denormalizadas do rateio nao sao forjaveis
INSERT INTO r SELECT 'LF', pg_temp.novo_lanc('RECEBER','REC',100,pg_temp.m(0));
UPDATE erp.lancamentos_rateio SET ativo=false WHERE lancamento_id=pg_temp.r('LF');
INSERT INTO erp.lancamentos_rateio(lancamento_id,centro_custo_id,unidade_id,tipo_rateio,valor,empresa_id,data_competencia,competencia,plano_conta_id,valor_assinado,vigente,contraparte_empresa_id)
VALUES (pg_temp.r('LF'), pg_temp.id('CC1'), pg_temp.id('EA'), 'VALOR', 100, 999, '1999-01-01','1999-01-01', 1, 987654.32, false, 1);
SELECT is((SELECT concat_ws('/', empresa_id=pg_temp.id('EA'), data_competencia=pg_temp.m(0), competencia=pg_temp.m(0), plano_conta_id=pg_temp.id('REC'), valor_assinado, vigente, contraparte_empresa_id IS NULL)
             FROM erp.lancamentos_rateio WHERE lancamento_id=pg_temp.r('LF') AND ativo), 't/t/t/t/100.00/t/t', 'denormalizados sobrescritos pelo gatilho');
SELECT is((SELECT count(*)::int FROM erp.lancamentos_rateio WHERE lancamento_id=pg_temp.r('LF') AND ativo), 1, 'reinsercao apos inativacao: 1 linha ativa');
SELECT lives_ok($$SET CONSTRAINTS ALL IMMEDIATE$$, 'inativar + reinserir linhas fecha a conta');
SET CONSTRAINTS ALL DEFERRED;
UPDATE erp.lancamentos_rateio SET vigente=false WHERE lancamento_id=pg_temp.r('LF') AND ativo;
SELECT is((SELECT vigente FROM erp.lancamentos_rateio WHERE lancamento_id=pg_temp.r('LF') AND ativo), true, 'vigente nao e escrevivel pela aplicacao');
SELECT throws_ok($$UPDATE erp.lancamentos_rateio SET valor=1 WHERE lancamento_id=(SELECT v FROM r WHERE k='LF') AND ativo$$, 'CT003', NULL, 'rateio: valor imutavel (edicao = inativar + inserir)');
SELECT throws_ok($$UPDATE erp.lancamentos_rateio SET ativo=true WHERE lancamento_id=(SELECT v FROM r WHERE k='LF') AND NOT ativo$$, 'CT003', NULL, 'rateio: nao reativa linha inativada');
SELECT is((SELECT inativado_por FROM erp.lancamentos_rateio WHERE lancamento_id=pg_temp.r('LF') AND NOT ativo), 1::bigint, 'inativado_por forcado');
SELECT throws_ok($$INSERT INTO erp.lancamentos_rateio(lancamento_id,centro_custo_id,unidade_id,tipo_rateio,valor) VALUES ((SELECT v FROM r WHERE k='LF'),(SELECT id FROM fx WHERE k='CC1'),(SELECT id FROM fx WHERE k='EA'),'VALOR',1)$$, '23505', NULL, 'linha ativa duplicada (lancamento, cc, unidade)');
SELECT throws_ok($$INSERT INTO erp.lancamentos_rateio(lancamento_id,centro_custo_id,unidade_id,tipo_rateio,valor) VALUES ((SELECT v FROM r WHERE k='LF'),(SELECT id FROM fx WHERE k='CC2'),(SELECT id FROM fx WHERE k='EA'),'VALOR',1)$$, 'CT007', NULL, 'CC com unidade padrao exige a mesma unidade');
SELECT throws_ok($$INSERT INTO erp.lancamentos_rateio(lancamento_id,centro_custo_id,unidade_id,tipo_rateio,valor) VALUES ((SELECT v FROM r WHERE k='LF'),(SELECT id FROM fx WHERE k='CC1'),(SELECT id FROM fx WHERE k='UB'),'VALOR',1)$$, 'CT007', NULL, 'unidade fora da subarvore da empresa');
SELECT throws_ok($$INSERT INTO erp.lancamentos_rateio(lancamento_id,centro_custo_id,unidade_id,tipo_rateio,valor) VALUES ((SELECT v FROM r WHERE k='LF'),(SELECT id FROM fx WHERE k='CCB'),(SELECT id FROM fx WHERE k='EA'),'VALOR',1)$$, 'CT007', NULL, 'CC de outra empresa no rateio');
SELECT throws_ok($$INSERT INTO erp.lancamentos_rateio(lancamento_id,centro_custo_id,unidade_id,tipo_rateio,percentual,valor) VALUES ((SELECT v FROM r WHERE k='LF'),(SELECT id FROM fx WHERE k='CC1'),(SELECT id FROM fx WHERE k='UA'),'VALOR',50,1)$$, '23514', NULL, 'VALOR nao tem percentual');
SELECT throws_ok($$INSERT INTO erp.lancamentos_rateio(lancamento_id,centro_custo_id,unidade_id,tipo_rateio,valor) VALUES ((SELECT v FROM r WHERE k='LF'),(SELECT id FROM fx WHERE k='CC1'),(SELECT id FROM fx WHERE k='UA'),'PERCENTUAL',1)$$, '23514', NULL, 'PERCENTUAL exige percentual');

-- verificacoes diferidas (CT002)
SELECT throws_ok($t$DO $b$ DECLARE v bigint; BEGIN
  v := pg_temp.novo_lanc('PAGAR','DESP',100,pg_temp.m(0));
  UPDATE erp.lancamentos_rateio SET ativo=false WHERE lancamento_id=v;
  INSERT INTO erp.lancamentos_rateio(lancamento_id,centro_custo_id,unidade_id,tipo_rateio,valor) VALUES (v,pg_temp.id('CC1'),pg_temp.id('EA'),'VALOR',99.99);
  SET CONSTRAINTS ALL IMMEDIATE; END $b$$t$, 'CT002', NULL, 'soma do rateio diferente do total => CT002');
SELECT throws_ok($t$DO $b$ BEGIN
  INSERT INTO erp.lancamentos(empresa_id,tipo,descricao,plano_conta_id,valor_total,data_competencia,data_vencimento) VALUES (pg_temp.id('EA'),'PAGAR','sem rateio',pg_temp.id('DESP'),10,pg_temp.m(0),pg_temp.m(0));
  SET CONSTRAINTS ALL IMMEDIATE; END $b$$t$, 'CT002', NULL, 'lancamento sem rateio => CT002 no commit');
SELECT throws_ok($t$DO $b$ DECLARE v bigint; BEGIN
  v := pg_temp.novo_lanc('PAGAR','DESP',100,pg_temp.m(0));
  UPDATE erp.lancamentos_rateio SET ativo=false WHERE lancamento_id=v;
  INSERT INTO erp.lancamentos_rateio(lancamento_id,centro_custo_id,unidade_id,tipo_rateio,percentual,valor) VALUES
    (v,pg_temp.id('CC1'),pg_temp.id('EA'),'PERCENTUAL',60,60),(v,pg_temp.id('CC2'),pg_temp.id('UA'),'PERCENTUAL',30,30);
  SET CONSTRAINTS ALL IMMEDIATE; END $b$$t$, 'CT002', NULL, 'percentuais somam 90 => CT002');
SELECT throws_ok($t$DO $b$ DECLARE v bigint; BEGIN
  v := pg_temp.novo_lanc('PAGAR','DESP',100,pg_temp.m(0));
  UPDATE erp.lancamentos_rateio SET ativo=false WHERE lancamento_id=v;
  INSERT INTO erp.lancamentos_rateio(lancamento_id,centro_custo_id,unidade_id,tipo_rateio,percentual,valor) VALUES
    (v,pg_temp.id('CC1'),pg_temp.id('EA'),'PERCENTUAL',60,70),(v,pg_temp.id('CC2'),pg_temp.id('UA'),'PERCENTUAL',40,30);
  SET CONSTRAINTS ALL IMMEDIATE; END $b$$t$, 'CT002', NULL, 'valor da linha PERCENTUAL diverge de base*pct => CT002');
SELECT throws_ok($t$DO $b$ BEGIN
  UPDATE erp.lancamentos SET valor_total=2000 WHERE id=(SELECT v FROM r WHERE k='L1');
  SET CONSTRAINTS ALL IMMEDIATE; END $b$$t$, 'CT002', NULL, 'alterar valor_total sem refazer rateio => CT002');
SELECT lives_ok($t$DO $b$ DECLARE v bigint; BEGIN   -- misto: VALOR 40 + PERCENTUAL 50%/50% sobre o restante (60)
  v := pg_temp.novo_lanc('PAGAR','DESP',100,pg_temp.m(0),'EA','CC1');
  UPDATE erp.lancamentos_rateio SET ativo=false WHERE lancamento_id=v;
  INSERT INTO erp.lancamentos_rateio(lancamento_id,centro_custo_id,unidade_id,tipo_rateio,valor) VALUES (v,pg_temp.id('CC1'),pg_temp.id('EA'),'VALOR',40);
  INSERT INTO erp.lancamentos_rateio(lancamento_id,centro_custo_id,unidade_id,tipo_rateio,percentual,valor) VALUES
    (v,pg_temp.id('CC1'),pg_temp.id('UA'),'PERCENTUAL',50,30),(v,pg_temp.id('CC2'),pg_temp.id('UA'),'PERCENTUAL',50,30);
  SET CONSTRAINTS ALL IMMEDIATE; END $b$$t$, 'rateio misto VALOR + PERCENTUAL ok');
SET CONSTRAINTS ALL DEFERRED;
SELECT lives_ok($t$DO $b$ DECLARE v bigint; BEGIN   -- 3 x 33,333333% de 100,00 => 33,33 / 33,33 / 33,34 (maior resto)
  v := pg_temp.novo_lanc('PAGAR','DESP',100,pg_temp.m(0));
  UPDATE erp.lancamentos_rateio SET ativo=false WHERE lancamento_id=v;
  INSERT INTO erp.lancamentos_rateio(lancamento_id,centro_custo_id,unidade_id,tipo_rateio,percentual,valor) VALUES
    (v,pg_temp.id('CC1'),pg_temp.id('EA'),'PERCENTUAL',33.333333,33.33),(v,pg_temp.id('CC1'),pg_temp.id('UA'),'PERCENTUAL',33.333333,33.33),
    (v,pg_temp.id('CC2'),pg_temp.id('UA'),'PERCENTUAL',33.333334,33.34);
  SET CONSTRAINTS ALL IMMEDIATE; END $b$$t$, 'dizima 33,33/33,33/33,34 aceita (soma exata, tolerancia 0,0001%)');

-- cancelamento (soft delete) com justificativa
SELECT throws_ok($$UPDATE erp.lancamentos SET status='CANCELADO' WHERE id=(SELECT v FROM r WHERE k='L2')$$, 'CT005', NULL, 'cancelar sem motivo => CT005');
SELECT throws_ok($$UPDATE erp.lancamentos SET status='CANCELADO', motivo_cancelamento='curto' WHERE id=(SELECT v FROM r WHERE k='L2')$$, 'CT005', NULL, 'motivo < 10 caracteres => CT005');
UPDATE erp.lancamentos SET status='CANCELADO', motivo_cancelamento='lancamento duplicado', cancelado_por=555, cancelado_em='2000-01-01' WHERE id=pg_temp.r('L2');
SELECT is((SELECT cancelado_por FROM erp.lancamentos WHERE id=pg_temp.r('L2')), 1::bigint, 'cancelado_por forcado ao usuario do contexto');
SELECT ok((SELECT cancelado_em > now() - interval '1 minute' FROM erp.lancamentos WHERE id=pg_temp.r('L2')), 'cancelado_em forcado');
SELECT is((SELECT bool_or(vigente) FROM erp.lancamentos_rateio WHERE lancamento_id=pg_temp.r('L2')), false, 'cancelamento propaga vigente=false ao rateio');
SELECT is((SELECT acao::text FROM audit.audit_logs WHERE tabela='lancamentos' AND registro_id=pg_temp.r('L2')::text ORDER BY id DESC LIMIT 1), 'CANCELAMENTO', 'auditoria acao CANCELAMENTO');
SELECT throws_ok($$UPDATE erp.lancamentos SET descricao='editando cancelado' WHERE id=(SELECT v FROM r WHERE k='L2')$$, 'CT003', NULL, 'lancamento cancelado e imutavel');
SELECT throws_ok($$UPDATE erp.lancamentos SET status='ABERTO', motivo_cancelamento=NULL, cancelado_em=NULL, cancelado_por=NULL WHERE id=(SELECT v FROM r WHERE k='L2')$$, 'CT003', NULL, 'cancelamento nao desfaz');
SELECT throws_ok($$INSERT INTO erp.lancamentos_rateio(lancamento_id,centro_custo_id,unidade_id,tipo_rateio,valor) VALUES ((SELECT v FROM r WHERE k='L2'),(SELECT id FROM fx WHERE k='CC1'),(SELECT id FROM fx WHERE k='UA'),'VALOR',1)$$, 'CT003', NULL, 'nao altera rateio de lancamento cancelado');
SELECT lives_ok($$SET CONSTRAINTS ALL IMMEDIATE$$, 'lancamento cancelado nao exige rateio ativo somado');
SET CONSTRAINTS ALL DEFERRED;

-- propagacao pai -> rateio e bloqueio otimista
UPDATE erp.lancamentos SET data_competencia = pg_temp.m(1), plano_conta_id = pg_temp.id('REC2') WHERE id=pg_temp.r('L1');
SELECT is((SELECT concat_ws('/', data_competencia = pg_temp.m(1), competencia = pg_temp.m(1), plano_conta_id = pg_temp.id('REC2')) FROM erp.lancamentos_rateio WHERE lancamento_id=pg_temp.r('L1') AND ativo), 't/t/t', 'mudanca de competencia/conta propaga ao rateio');
SELECT is((SELECT versao FROM erp.lancamentos WHERE id=pg_temp.r('L1')), 2, 'versao incrementa a cada UPDATE');
SELECT is((SELECT versao FROM erp.lancamentos_rateio WHERE lancamento_id=pg_temp.r('L1') AND ativo) >= 1, true, 'rateio tem versao');
UPDATE erp.lancamentos SET descricao='velha' WHERE id=pg_temp.r('L1') AND versao=1;
SELECT is((SELECT descricao FROM erp.lancamentos WHERE id=pg_temp.r('L1')), 'lancamento de teste', 'UPDATE ... WHERE versao=<velha> nao altera nada (bloqueio otimista)');
SELECT throws_ok($$UPDATE erp.lancamentos SET valor_pago=10 WHERE id=(SELECT v FROM r WHERE k='L1')$$, 'CT005', NULL, 'valor_pago so muda por liquidacao');
SELECT throws_ok($$UPDATE erp.lancamentos SET status='LIQUIDADO', valor_pago=1000.00, data_pagamento=current_date WHERE id=(SELECT v FROM r WHERE k='L1')$$, 'CT005', NULL, 'status LIQUIDADO sem liquidacoes => CT005');
-- auditoria de lancamento
SELECT is((SELECT count(*)::int FROM audit.audit_logs WHERE tabela='lancamentos' AND registro_id=pg_temp.r('L1')::text AND acao='INSERT' AND usuario_id=1 AND host(ip)='10.1.2.3'), 1, 'INSERT de lancamento auditado com usuario e IP');
SELECT is((SELECT dados_anteriores->>'data_competencia' IS NOT NULL AND dados_novos->>'plano_conta_id' IS NOT NULL FROM audit.audit_logs WHERE tabela='lancamentos' AND registro_id=pg_temp.r('L1')::text AND acao='UPDATE' ORDER BY id DESC LIMIT 1), true, 'UPDATE audita antes/depois');

SELECT * FROM finish();
ROLLBACK;

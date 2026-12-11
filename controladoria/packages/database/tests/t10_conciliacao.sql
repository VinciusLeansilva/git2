-- t10: conciliacao bancaria (extratos OFX/CSV, FITID, soma exata, status derivado)
BEGIN;
\ir _ctx.sql
SELECT plan(31);
\ir _fixture.sql
\ir _helpers.sql
CREATE TEMP TABLE r(k text PRIMARY KEY, v bigint);
CREATE FUNCTION pg_temp.r(p text) RETURNS bigint LANGUAGE sql STABLE AS $$ SELECT v FROM r WHERE k=p $$;

INSERT INTO r SELECT 'P1', pg_temp.novo_lanc('PAGAR','DESP',100,pg_temp.m(0));
INSERT INTO r SELECT 'P2', pg_temp.novo_lanc('PAGAR','DESP',60,pg_temp.m(0));
INSERT INTO r SELECT 'R1', pg_temp.novo_lanc('RECEBER','REC',500,pg_temp.m(0));
INSERT INTO r SELECT 'LQ1', pg_temp.pagar(pg_temp.r('P1'), 100, pg_temp.m(0)+1);
INSERT INTO r SELECT 'LQ2', pg_temp.pagar(pg_temp.r('P2'), 60, pg_temp.m(0)+1);
INSERT INTO r SELECT 'LQ3', pg_temp.pagar(pg_temp.r('R1'), 500, pg_temp.m(0)+2);

WITH n AS (INSERT INTO erp.extratos_importacoes(conta_bancaria_id,formato,arquivo_nome,arquivo_sha256,data_inicio,data_fim,saldo_final_extrato,qtd_transacoes)
  VALUES (pg_temp.id('BA'),'OFX','extrato.ofx',sha256('arquivo1'),pg_temp.m(0),pg_temp.m(0)+10,1000,4) RETURNING id) INSERT INTO r SELECT 'IMP', id FROM n;
SELECT throws_ok($$INSERT INTO erp.extratos_importacoes(conta_bancaria_id,formato,arquivo_nome,arquivo_sha256,data_inicio,data_fim,qtd_transacoes) VALUES ((SELECT id FROM fx WHERE k='BA'),'OFX','extrato2.ofx',sha256('arquivo1'),current_date,current_date,1)$$, '23505', NULL, 'mesmo arquivo (sha256) nao e importado duas vezes na conta');
SELECT lives_ok($$INSERT INTO erp.extratos_importacoes(conta_bancaria_id,formato,arquivo_nome,arquivo_sha256,data_inicio,data_fim,qtd_transacoes) VALUES ((SELECT id FROM fx WHERE k='CXA'),'CSV','extrato.csv',sha256('arquivo1'),current_date,current_date,1)$$, 'mesmo arquivo em outra conta e outro caso');
SELECT throws_ok($$INSERT INTO erp.extratos_importacoes(conta_bancaria_id,formato,arquivo_nome,arquivo_sha256,data_inicio,data_fim,qtd_transacoes) VALUES ((SELECT id FROM fx WHERE k='BA'),'OFX','x',sha256('a2'),current_date,current_date - 1,1)$$, '23514', NULL, 'data_fim >= data_inicio');
SELECT throws_ok($$UPDATE erp.extratos_importacoes SET arquivo_nome='x'$$, '42501', NULL, 'importacao INSERT-ONLY');

CREATE FUNCTION pg_temp.tx(p_fitid text, p_data date, p_valor numeric) RETURNS bigint LANGUAGE sql AS
$$ INSERT INTO erp.extratos_transacoes(importacao_id,conta_bancaria_id,fitid,data_movimento,valor,descricao) VALUES (pg_temp.r('IMP'), 999, p_fitid, p_data, p_valor, 'mov '||p_fitid) RETURNING id $$;
INSERT INTO r SELECT 'T1', pg_temp.tx('F1', pg_temp.m(0)+1, -160);     -- debito agrupado (lote): LQ1 + LQ2
INSERT INTO r SELECT 'T2', pg_temp.tx('F2', pg_temp.m(0)+2, 500);
INSERT INTO r SELECT 'T3', pg_temp.tx('F3', pg_temp.m(0)+3, -35.90);
SELECT is((SELECT conta_bancaria_id FROM erp.extratos_transacoes WHERE id=pg_temp.r('T1')), pg_temp.id('BA'), 'conta_bancaria_id denormalizada a partir da importacao');
SELECT is((SELECT status::text FROM erp.extratos_transacoes WHERE id=pg_temp.r('T1')), 'PENDENTE', 'nasce PENDENTE');
SELECT throws_ok($$SELECT pg_temp.tx('F1', pg_temp.m(0)+1, -160)$$, '23505', NULL, 'FITID repetido (mesma data e valor) em arquivo sobreposto => dedupe');
SELECT lives_ok($$SELECT pg_temp.tx('F1', current_date + 1, -160)$$, 'banco que repete FITID com data/valor diferentes: aceito');
SELECT throws_ok($$SELECT pg_temp.tx('F9', current_date, 0)$$, '23514', NULL, 'valor <> 0');
SELECT throws_ok($$UPDATE erp.extratos_transacoes SET valor=1 WHERE id=(SELECT v FROM r WHERE k='T1')$$, 'CT003', NULL, 'dados do extrato imutaveis');
SELECT throws_ok($$UPDATE erp.extratos_transacoes SET status='CONCILIADO' WHERE id=(SELECT v FROM r WHERE k='T1')$$, 'CT008', NULL, 'CONCILIADO so por conciliacao exata');

-- conciliacao em lote: 1 linha de extrato (-160) = 2 liquidacoes (-100, -60)
CREATE FUNCTION pg_temp.conc(p_tx bigint, p_liq bigint, p_valor numeric) RETURNS bigint LANGUAGE sql AS
$$ INSERT INTO erp.conciliacoes(extrato_transacao_id,conta_bancaria_id,liquidacao_id,valor) VALUES (p_tx, 999, p_liq, p_valor) RETURNING id $$;
INSERT INTO r SELECT 'C1', pg_temp.conc(pg_temp.r('T1'), pg_temp.r('LQ1'), -100);
SELECT is((SELECT status::text FROM erp.extratos_transacoes WHERE id=pg_temp.r('T1')), 'PENDENTE', 'soma parcial (-100 de -160) mantem PENDENTE');
SELECT throws_ok($$SELECT pg_temp.conc((SELECT v FROM r WHERE k='T1'), (SELECT v FROM r WHERE k='LQ2'), -59.99)$$, 'CT008', NULL, 'valor da conciliacao deve igualar o valor_assinado da liquidacao');
SELECT throws_ok($$SELECT pg_temp.conc((SELECT v FROM r WHERE k='T1'), (SELECT v FROM r WHERE k='LQ1'), -100)$$, '23505', NULL, 'liquidacao so concilia uma vez (ativa)');
INSERT INTO r SELECT 'C2', pg_temp.conc(pg_temp.r('T1'), pg_temp.r('LQ2'), -60);
SELECT is((SELECT status::text FROM erp.extratos_transacoes WHERE id=pg_temp.r('T1')), 'CONCILIADO', 'soma exata (-160) => CONCILIADO (lote)');
INSERT INTO r SELECT 'C3', pg_temp.conc(pg_temp.r('T2'), pg_temp.r('LQ3'), 500);
SELECT is((SELECT status::text FROM erp.extratos_transacoes WHERE id=pg_temp.r('T2')), 'CONCILIADO', 'credito conciliado');
-- desfazer
UPDATE erp.conciliacoes SET ativo=false, desfeita_motivo='conciliacao feita na linha errada' WHERE id=pg_temp.r('C2');
SELECT is((SELECT status::text FROM erp.extratos_transacoes WHERE id=pg_temp.r('T1')), 'PENDENTE', 'desfazer conciliacao volta a PENDENTE');
SELECT is((SELECT desfeita_por FROM erp.conciliacoes WHERE id=pg_temp.r('C2')), 1::bigint, 'desfeita_por forcado');
SELECT throws_ok($$UPDATE erp.conciliacoes SET ativo=true WHERE id=(SELECT v FROM r WHERE k='C2')$$, 'CT003', NULL, 'conciliacao desfeita nao reativa');
SELECT throws_ok($$UPDATE erp.conciliacoes SET ativo=false, desfeita_motivo='curto' WHERE id=(SELECT v FROM r WHERE k='C1')$$, 'CT005', NULL, 'desfazer exige motivo >= 10');
SELECT lives_ok($$SELECT pg_temp.conc((SELECT v FROM r WHERE k='T1'), (SELECT v FROM r WHERE k='LQ2'), -60)$$, 'refazer apos desfazer');
-- regras de lado/conta
INSERT INTO r SELECT 'LQCX', pg_temp.pagar(pg_temp.novo_lanc('PAGAR','DESP',5,pg_temp.m(0)), 5, pg_temp.m(0)+4, 'CXA');
SELECT throws_ok($$SELECT pg_temp.conc((SELECT v FROM r WHERE k='T3'), (SELECT v FROM r WHERE k='LQCX'), -5)$$, 'CT008', NULL, 'liquidacao de outra conta bancaria');
WITH n AS (INSERT INTO erp.transferencias(empresa_id,conta_origem_id,conta_destino_id,data_transferencia,valor,descricao) VALUES (pg_temp.id('EA'),pg_temp.id('BA'),pg_temp.id('CXA'),pg_temp.m(0)+3,35.90,'saque') RETURNING id) INSERT INTO r SELECT 'TR', id FROM n;
INSERT INTO erp.conciliacoes(extrato_transacao_id,conta_bancaria_id,transferencia_id,valor) VALUES (pg_temp.r('T3'),1,pg_temp.r('TR'),-35.90);
SELECT is((SELECT status::text FROM erp.extratos_transacoes WHERE id=pg_temp.r('T3')), 'CONCILIADO', 'perna de origem da transferencia = debito na conta BA');
SELECT throws_ok($$INSERT INTO erp.conciliacoes(extrato_transacao_id,conta_bancaria_id,transferencia_id,valor) VALUES ((SELECT v FROM r WHERE k='T2'),1,(SELECT v FROM r WHERE k='TR'),-35.90)$$, '23505', NULL, 'transferencia/conta ja conciliada');
SELECT throws_ok($$INSERT INTO erp.conciliacoes(extrato_transacao_id,conta_bancaria_id,liquidacao_id,transferencia_id,valor) VALUES ((SELECT v FROM r WHERE k='T2'),1,(SELECT v FROM r WHERE k='LQ3'),(SELECT v FROM r WHERE k='TR'),1)$$, '23514', NULL, 'exatamente um alvo (liquidacao XOR transferencia)');
SELECT throws_ok($$INSERT INTO erp.conciliacoes(extrato_transacao_id,conta_bancaria_id,valor) VALUES ((SELECT v FROM r WHERE k='T2'),1,1)$$, '23514', NULL, 'sem alvo');
-- IGNORADO
SELECT throws_ok($$UPDATE erp.extratos_transacoes SET status='IGNORADO' WHERE id=(SELECT v FROM r WHERE k='T2')$$, 'CT005', NULL, 'ignorar exige motivo');
SELECT throws_ok($$UPDATE erp.extratos_transacoes SET status='IGNORADO', ignorado_motivo='lancamento ja conciliado' WHERE id=(SELECT v FROM r WHERE k='T2')$$, 'CT008', NULL, 'nao ignora transacao com conciliacao ativa');
WITH n AS (SELECT pg_temp.tx('F77', pg_temp.m(0)+9, -12.34) AS id) INSERT INTO r SELECT 'T4', id FROM n;
UPDATE erp.extratos_transacoes SET status='IGNORADO', ignorado_motivo='tarifa ja lancada manualmente' WHERE id=pg_temp.r('T4');
SELECT is((SELECT status::text FROM erp.extratos_transacoes WHERE id=pg_temp.r('T4')), 'IGNORADO', 'ignorar com motivo');
SELECT throws_ok($$SELECT pg_temp.conc((SELECT v FROM r WHERE k='T4'), (SELECT v FROM r WHERE k='LQCX'), -5)$$, 'CT008', NULL, 'nao concilia transacao IGNORADA');
UPDATE erp.extratos_transacoes SET status='PENDENTE' WHERE id=pg_temp.r('T4');
SELECT is((SELECT status::text||coalesce(ignorado_motivo,'') FROM erp.extratos_transacoes WHERE id=pg_temp.r('T4')), 'PENDENTE', 'reverter IGNORADO limpa o motivo (historico na auditoria)');

SELECT * FROM finish();
ROLLBACK;

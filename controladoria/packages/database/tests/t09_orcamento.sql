-- t09: orcamento (versoes, aprovacao por CC, congelamento), politicas, controle de solicitacoes, orcado x realizado
BEGIN;
\ir _ctx.sql
SELECT plan(75);
\ir _fixture.sql
\ir _helpers.sql
CREATE TEMP TABLE r(k text PRIMARY KEY, v bigint);
CREATE FUNCTION pg_temp.r(p text) RETURNS bigint LANGUAGE sql STABLE AS $$ SELECT v FROM r WHERE k=p $$;
CREATE FUNCTION pg_temp.ano() RETURNS smallint LANGUAGE sql STABLE AS $$ SELECT extract(year FROM current_date)::smallint $$;
CREATE FUNCTION pg_temp.mes() RETURNS smallint LANGUAGE sql STABLE AS $$ SELECT extract(month FROM current_date)::smallint $$;
CREATE FUNCTION pg_temp.versao(p_tipo erp.tipo_orcamento, p_emp text DEFAULT 'EA') RETURNS bigint LANGUAGE sql AS
$$ INSERT INTO erp.orcamentos_versoes(empresa_id,ano,nome,tipo) VALUES (pg_temp.id(p_emp), pg_temp.ano(), 'versao de teste', p_tipo) RETURNING id $$;
CREATE FUNCTION pg_temp.linha(p_versao bigint, p_mes int, p_conta text, p_cc text, p_valor numeric) RETURNS bigint LANGUAGE sql AS
$$ INSERT INTO erp.orcamentos(versao_id,ano,mes,plano_conta_id,centro_custo_id,valor_previsto) VALUES (p_versao, pg_temp.ano(), p_mes, pg_temp.id(p_conta), pg_temp.id(p_cc), p_valor) RETURNING id $$;
-- leva a versao ate APROVADO como CONTROLLER (aprova todos os CCs com linhas)
CREATE FUNCTION pg_temp.aprovar_versao(p_versao bigint) RETURNS void LANGUAGE plpgsql AS $$
DECLARE v_antes text := current_setting('app.usuario_id', true);
BEGIN
  PERFORM set_config('app.usuario_id', pg_temp.id('CTRL')::text, true);
  UPDATE erp.orcamentos_versoes SET status='EM_APROVACAO' WHERE id=p_versao;
  UPDATE erp.orcamentos_aprovacoes_cc SET status='APROVADO' WHERE versao_id=p_versao;
  UPDATE erp.orcamentos_versoes SET status='APROVADO' WHERE id=p_versao;
  PERFORM set_config('app.usuario_id', v_antes, true);
END $$;

-- ---------- versoes e linhas
INSERT INTO r SELECT 'V1', pg_temp.versao('BUDGET');
INSERT INTO r SELECT 'LR', pg_temp.linha(pg_temp.r('V1'), pg_temp.mes(), 'REC', 'CC1', 5000);
INSERT INTO r SELECT 'LD', pg_temp.linha(pg_temp.r('V1'), pg_temp.mes(), 'DESP', 'CC1', 1000);
INSERT INTO r SELECT 'LD2', pg_temp.linha(pg_temp.r('V1'), pg_temp.mes(), 'DESP', 'CC2', 400);
SELECT is((SELECT valor_assinado FROM erp.orcamentos WHERE id=pg_temp.r('LR')), 5000.00, 'orcamentos.valor_assinado: RECEITA positivo');
SELECT is((SELECT valor_assinado FROM erp.orcamentos WHERE id=pg_temp.r('LD')), -1000.00, 'orcamentos.valor_assinado: DESPESA negativo');
SELECT is((SELECT empresa_id FROM erp.orcamentos WHERE id=pg_temp.r('LD')), pg_temp.id('EA'), 'empresa_id denormalizada da versao');
SELECT is((SELECT competencia FROM erp.orcamentos WHERE id=pg_temp.r('LD')), make_date(pg_temp.ano()::int, pg_temp.mes()::int, 1), 'competencia gerada (ano, mes)');
SELECT throws_ok($$SELECT pg_temp.linha((SELECT v FROM r WHERE k='V1'), extract(month FROM current_date)::int, 'DESP', 'CC1', 1)$$, '23505', NULL, 'grao duplicado (versao, ano, mes, conta, CC, unidade NULL)');
SELECT throws_ok($$SELECT pg_temp.linha((SELECT v FROM r WHERE k='V1'), 13, 'DESP', 'CC1', 1)$$, '23514', NULL, 'mes 1..12');
SELECT throws_ok($$SELECT pg_temp.linha((SELECT v FROM r WHERE k='V1'), 1, 'C2', 'CC1', 1)$$, 'CT007', NULL, 'orcamento em conta sintetica');
SELECT throws_ok($$SELECT pg_temp.linha((SELECT v FROM r WHERE k='V1'), 1, 'DESP', 'CCB', 1)$$, 'CT007', NULL, 'CC de outra empresa');
SELECT throws_ok($$SELECT pg_temp.linha((SELECT v FROM r WHERE k='V1'), 1, 'DESP', 'CCS', 1)$$, 'CT007', NULL, 'CC sintetico');
SELECT throws_ok($$SELECT pg_temp.linha((SELECT v FROM r WHERE k='V1'), 1, 'DESP', 'CC1', -1)$$, '23514', NULL, 'valor_previsto >= 0');
SELECT throws_ok($$INSERT INTO erp.orcamentos(versao_id,ano,mes,plano_conta_id,centro_custo_id,valor_previsto) VALUES ((SELECT v FROM r WHERE k='V1'),2000,1,(SELECT id FROM fx WHERE k='DESP'),(SELECT id FROM fx WHERE k='CC1'),1)$$, 'CT007', NULL, 'ano da linha deve ser o da versao');
SELECT throws_ok($$INSERT INTO erp.orcamentos(versao_id,ano,mes,plano_conta_id,centro_custo_id,unidade_id,valor_previsto) VALUES ((SELECT v FROM r WHERE k='V1'),extract(year FROM current_date),2,(SELECT id FROM fx WHERE k='DESP'),(SELECT id FROM fx WHERE k='CC2'),(SELECT id FROM fx WHERE k='EA'),1)$$, 'CT007', NULL, 'unidade opcional, mas validada contra o CC');
SELECT lives_ok($$UPDATE erp.orcamentos SET valor_previsto=0 WHERE id=(SELECT v FROM r WHERE k='LD2')$$, 'linha "removida" com valor_previsto=0 (sem DELETE)');
SELECT ok(NOT has_table_privilege('erp_app','erp.orcamentos','DELETE'), 'orcamentos sem DELETE');
UPDATE erp.orcamentos SET valor_previsto=400 WHERE id=pg_temp.r('LD2');
SELECT throws_ok($$UPDATE erp.orcamentos_versoes SET status='APROVADO' WHERE id=(SELECT v FROM r WHERE k='V1')$$, 'CT005', NULL, 'RASCUNHO nao vai direto a APROVADO');

-- ---------- aprovacao por CC
UPDATE erp.orcamentos_versoes SET status='EM_APROVACAO' WHERE id=pg_temp.r('V1');
SELECT is((SELECT count(*)::int FROM erp.orcamentos_aprovacoes_cc WHERE versao_id=pg_temp.r('V1') AND status='PENDENTE'), 2, 'EM_APROVACAO cria 1 pendencia por CC com linhas');
SELECT throws_ok($$INSERT INTO erp.orcamentos(versao_id,ano,mes,plano_conta_id,centro_custo_id,valor_previsto) VALUES ((SELECT v FROM r WHERE k='V1'),extract(year FROM current_date),5,(SELECT id FROM fx WHERE k='DESP'),(SELECT id FROM fx WHERE k='CC1'),1)$$, 'CT003', NULL, 'linhas congeladas fora do RASCUNHO');
SELECT throws_ok($$UPDATE erp.orcamentos SET valor_previsto=1 WHERE id=(SELECT v FROM r WHERE k='LD')$$, 'CT003', NULL, 'linha congelada em EM_APROVACAO');
SELECT throws_ok($$UPDATE erp.orcamentos_versoes SET status='APROVADO' WHERE id=(SELECT v FROM r WHERE k='V1')$$, 'CT005', NULL, 'aprovacao exige todos os CCs aprovados');
SELECT pg_temp.ctx(pg_temp.id('GEST2'));
SELECT throws_ok($$UPDATE erp.orcamentos_aprovacoes_cc SET status='APROVADO' WHERE versao_id=(SELECT v FROM r WHERE k='V1') AND centro_custo_id=(SELECT id FROM fx WHERE k='CC1')$$, 'CT005', NULL, 'so o gestor do CC (ou delegado/CONTROLLER) aprova o CC');
SELECT pg_temp.ctx(pg_temp.id('GEST'));
SELECT lives_ok($$UPDATE erp.orcamentos_aprovacoes_cc SET status='APROVADO', decidido_por=999 WHERE versao_id=(SELECT v FROM r WHERE k='V1') AND centro_custo_id=(SELECT id FROM fx WHERE k='CC1')$$, 'gestor aprova o proprio CC');
SELECT is((SELECT decidido_por FROM erp.orcamentos_aprovacoes_cc WHERE versao_id=pg_temp.r('V1') AND centro_custo_id=pg_temp.id('CC1')), pg_temp.id('GEST'), 'decidido_por forcado');
SELECT throws_ok($$UPDATE erp.orcamentos_aprovacoes_cc SET status='REJEITADO' WHERE versao_id=(SELECT v FROM r WHERE k='V1') AND centro_custo_id=(SELECT id FROM fx WHERE k='CC1')$$, 'CT005', NULL, 'rejeicao exige motivo (>= 10 caracteres)');
SELECT pg_temp.ctx(pg_temp.id('CTRL'));
UPDATE erp.orcamentos_aprovacoes_cc SET status='APROVADO' WHERE versao_id=pg_temp.r('V1') AND centro_custo_id=pg_temp.id('CC2');
SELECT pg_temp.ctx(pg_temp.id('ADM'));
SELECT throws_ok($$UPDATE erp.orcamentos_versoes SET status='APROVADO' WHERE id=(SELECT v FROM r WHERE k='V1')$$, 'CT005', NULL, 'aprovacao final somente por CONTROLLER');
SELECT pg_temp.ctx(pg_temp.id('CTRL'));
UPDATE erp.orcamentos_versoes SET status='APROVADO', aprovado_por=999, aprovado_em='2000-01-01' WHERE id=pg_temp.r('V1');
SELECT is((SELECT aprovado_por FROM erp.orcamentos_versoes WHERE id=pg_temp.r('V1')), pg_temp.id('CTRL'), 'aprovado_por forcado ao CONTROLLER do contexto');
SELECT ok((SELECT aprovado_em > now() - interval '1 minute' FROM erp.orcamentos_versoes WHERE id=pg_temp.r('V1')), 'aprovado_em forcado');
SELECT pg_temp.ctx(1);
SELECT throws_ok($$UPDATE erp.orcamentos_versoes SET nome='renomeando aprovada' WHERE id=(SELECT v FROM r WHERE k='V1')$$, 'CT003', NULL, 'versao APROVADA congelada');
SELECT throws_ok($$UPDATE erp.orcamentos SET valor_previsto=1 WHERE id=(SELECT v FROM r WHERE k='LD')$$, 'CT003', NULL, 'linhas de versao APROVADA congeladas');
SELECT throws_ok($$UPDATE erp.orcamentos_versoes SET status='CANCELADO', motivo_cancelamento='cancelando aprovada' WHERE id=(SELECT v FROM r WHERE k='V1')$$, 'CT005', NULL, 'cancelamento so de RASCUNHO/EM_APROVACAO');
-- um APROVADO por (empresa, ano, tipo)
INSERT INTO r SELECT 'V2', pg_temp.versao('BUDGET');
INSERT INTO r SELECT 'V2L', pg_temp.linha(pg_temp.r('V2'), 1, 'DESP', 'CC1', 10);
SELECT throws_ok($$SELECT pg_temp.aprovar_versao((SELECT v FROM r WHERE k='V2'))$$, '23505', NULL, 'segunda versao BUDGET APROVADA no mesmo ano/empresa => unique');
SELECT is((SELECT count(*)::int FROM erp.orcamentos_versoes WHERE status='APROVADO'), 1, 'apenas 1 aprovada');

-- cancelamento de versao (soft delete com justificativa)
SELECT throws_ok($$UPDATE erp.orcamentos_versoes SET status='CANCELADO' WHERE id=(SELECT v FROM r WHERE k='V2')$$, 'CT005', NULL, 'cancelar versao sem motivo => CT005');
SELECT throws_ok($$UPDATE erp.orcamentos_versoes SET status='CANCELADO', motivo_cancelamento='curto' WHERE id=(SELECT v FROM r WHERE k='V2')$$, 'CT005', NULL, 'motivo de cancelamento curto => CT005');
UPDATE erp.orcamentos_versoes SET status='CANCELADO', motivo_cancelamento='versao criada por engano', cancelado_por=999 WHERE id=pg_temp.r('V2');
SELECT is((SELECT cancelado_por FROM erp.orcamentos_versoes WHERE id=pg_temp.r('V2')), 1::bigint, 'cancelado_por forcado');
SELECT throws_ok($$UPDATE erp.orcamentos SET valor_previsto=0 WHERE id=(SELECT v FROM r WHERE k='V2L')$$, 'CT003', NULL, 'linhas de versao cancelada congeladas');

-- FORECAST novo substitui o anterior
INSERT INTO r SELECT 'F1', pg_temp.versao('FORECAST');
INSERT INTO r SELECT 'F1L', pg_temp.linha(pg_temp.r('F1'), pg_temp.mes(), 'DESP', 'CC1', 800);
SELECT pg_temp.aprovar_versao(pg_temp.r('F1'));
INSERT INTO r SELECT 'F2', pg_temp.versao('FORECAST');
INSERT INTO r SELECT 'F2L', pg_temp.linha(pg_temp.r('F2'), pg_temp.mes(), 'DESP', 'CC1', 1200);
SELECT pg_temp.aprovar_versao(pg_temp.r('F2'));
SELECT is((SELECT status::text FROM erp.orcamentos_versoes WHERE id=pg_temp.r('F1')), 'SUBSTITUIDO', 'novo FORECAST aprovado => anterior SUBSTITUIDO');
SELECT is((SELECT status::text FROM erp.orcamentos_versoes WHERE id=pg_temp.r('V1')), 'APROVADO', 'BUDGET aprovado permanece');

-- ---------- politicas
SELECT throws_ok($$INSERT INTO erp.orcamento_politicas(empresa_id,modo,tolerancia_percentual) VALUES ((SELECT id FROM fx WHERE k='EA'),'ALERTA',101)$$, '23514', NULL, 'tolerancia 0..100');
INSERT INTO erp.orcamento_politicas(empresa_id,plano_conta_id,centro_custo_id,modo,tolerancia_percentual,base_apuracao) VALUES (pg_temp.id('EA'),pg_temp.id('DESP'),pg_temp.id('CC1'),'BLOQUEIO',10,'MENSAL');
SELECT throws_ok($$INSERT INTO erp.orcamento_politicas(empresa_id,plano_conta_id,centro_custo_id,modo) VALUES ((SELECT id FROM fx WHERE k='EA'),(SELECT id FROM fx WHERE k='DESP'),(SELECT id FROM fx WHERE k='CC1'),'ALERTA')$$, '23505', NULL, 'politica unica por (empresa, conta, CC) com NULLs iguais');
SELECT lives_ok($$INSERT INTO erp.orcamento_politicas(empresa_id,modo) VALUES ((SELECT id FROM fx WHERE k='EA'),'ALERTA')$$, 'politica padrao da empresa (conta e CC nulos)');
SELECT throws_ok($$INSERT INTO erp.orcamento_politicas(empresa_id,modo) VALUES ((SELECT id FROM fx WHERE k='EA'),'BLOQUEIO')$$, '23505', NULL, 'apenas 1 politica padrao por empresa');

-- base ACUMULADO_ANO: realizado = soma de janeiro ate a competencia
INSERT INTO erp.orcamento_politicas(empresa_id,plano_conta_id,centro_custo_id,modo,base_apuracao) VALUES (pg_temp.id('EA'),pg_temp.id('DESP2'),pg_temp.id('CC1'),'ALERTA','ACUMULADO_ANO');
SELECT pg_temp.novo_lanc('PAGAR','DESP2',100,make_date(pg_temp.ano()::int,1,5),'EA','CC1');
SELECT pg_temp.novo_lanc('PAGAR','DESP2',100,pg_temp.m(0)+1,'EA','CC1');
SELECT is((SELECT realizado FROM erp.analisar_orcamento(pg_temp.id('EA'), pg_temp.id('DESP2'), pg_temp.id('CC1'), pg_temp.m(0), 0, NULL)), 200.00, 'base ACUMULADO_ANO: realizado = janeiro..competencia');

-- ---------- analisar_orcamento (FORECAST aprovado prevalece: orcado 1200)
INSERT INTO r SELECT 'RZ', pg_temp.novo_lanc('PAGAR','DESP',300,pg_temp.m(0)+1,'EA','CC1');
SELECT is((SELECT orcado||'/'||realizado||'/'||comprometido||'/'||saldo_disponivel||'/'||excede||'/'||modo||'/'||tolerancia_percentual FROM erp.analisar_orcamento(pg_temp.id('EA'), pg_temp.id('DESP'), pg_temp.id('CC1'), pg_temp.m(0), 0, NULL)),
          '1200.00/300.00/0.00/900.00/false/BLOQUEIO/10.00', 'analisar: FORECAST prevalece; realizado = |rateio vigente|; politica CC+conta');
SELECT is((SELECT excede FROM erp.analisar_orcamento(pg_temp.id('EA'), pg_temp.id('DESP'), pg_temp.id('CC1'), pg_temp.m(0), 1020.01, NULL)), true, '300 + 1020,01 > 1200 * 1,10 = 1320');
SELECT is((SELECT excede FROM erp.analisar_orcamento(pg_temp.id('EA'), pg_temp.id('DESP'), pg_temp.id('CC1'), pg_temp.m(0), 1020, NULL)), false, 'tolerancia de 10%: limite exato 1320 nao excede');
SELECT is((SELECT modo::text FROM erp.analisar_orcamento(pg_temp.id('EA'), pg_temp.id('DESP2'), pg_temp.id('CC1'), pg_temp.m(0), 0, NULL)), 'ALERTA', 'sem politica especifica: padrao da empresa (ALERTA)');
SELECT is((SELECT orcado FROM erp.analisar_orcamento(pg_temp.id('EA'), pg_temp.id('DESP2'), pg_temp.id('CC1'), pg_temp.m(0), 0, NULL)), 0.00, 'sem orcamento: orcado 0');
SELECT throws_ok($$SELECT * FROM erp.analisar_orcamento((SELECT id FROM fx WHERE k='FA'), 1, 1, current_date, 0, NULL)$$, 'CT007', NULL, 'analisar exige EMPRESA');

-- ---------- solicitacoes de despesa
CREATE FUNCTION pg_temp.sol(p_valor numeric, p_conta text DEFAULT 'DESP', p_cc text DEFAULT 'CC1', p_status erp.status_solicitacao DEFAULT 'PENDENTE') RETURNS bigint LANGUAGE sql AS
$$ INSERT INTO erp.solicitacoes_despesa(empresa_id,centro_custo_id,plano_conta_id,descricao,valor,competencia_prevista,status,orcado,realizado,comprometido,saldo_disponivel,excede_orcamento,modo_controle,solicitante_id)
   VALUES (pg_temp.id('EA'), pg_temp.id(p_cc), pg_temp.id(p_conta), 'solicitacao de teste', p_valor, pg_temp.m(0), p_status, 123456, 1, 2, 3, true, 'ALERTA', pg_temp.id('CTRL')) RETURNING id $$;
SELECT pg_temp.ctx(pg_temp.id('GEST'));
INSERT INTO r SELECT 'S1', pg_temp.sol(500);
SELECT is((SELECT concat_ws('/', orcado, realizado, comprometido, saldo_disponivel, excede_orcamento, modo_controle, solicitante_id=pg_temp.id('GEST'), versao_orcamento_id=pg_temp.r('F2')) FROM erp.solicitacoes_despesa WHERE id=pg_temp.r('S1')),
          '1200.00/300.00/0.00/900.00/f/BLOQUEIO/t/t', 'snapshot SEMPRE sobrescrito pelo gatilho (valores da API ignorados); solicitante forcado');
INSERT INTO r SELECT 'S2', pg_temp.sol(1100);   -- 300+1100 = 1400 > 1320
SELECT is((SELECT excede_orcamento||'/'||modo_controle FROM erp.solicitacoes_despesa WHERE id=pg_temp.r('S2')), 'true/BLOQUEIO', 'excedente detectado');
SELECT pg_temp.ctx(pg_temp.id('CTRL'));
SELECT throws_ok($$UPDATE erp.solicitacoes_despesa SET status='APROVADA' WHERE id=(SELECT v FROM r WHERE k='S2')$$, 'CT004', NULL, 'BLOQUEIO + excede => nao pode ser APROVADA (CT004)');
SELECT throws_ok($$UPDATE erp.solicitacoes_despesa SET status='APROVADA', justificativa_excesso='justificativa longa o bastante' WHERE id=(SELECT v FROM r WHERE k='S2')$$, 'CT004', NULL, 'justificativa nao libera BLOQUEIO');
-- aprovador != solicitante
SELECT pg_temp.ctx(pg_temp.id('GEST'));
SELECT throws_ok($$UPDATE erp.solicitacoes_despesa SET status='APROVADA' WHERE id=(SELECT v FROM r WHERE k='S1')$$, 'CT005', NULL, 'aprovador nao pode ser o solicitante');
SELECT pg_temp.ctx(pg_temp.id('CTRL'));
UPDATE erp.solicitacoes_despesa SET status='APROVADA', aprovador_id=999, decidido_em='2000-01-01' WHERE id=pg_temp.r('S1');
SELECT is((SELECT aprovador_id FROM erp.solicitacoes_despesa WHERE id=pg_temp.r('S1')), pg_temp.id('CTRL'), 'aprovador_id forcado ao usuario do contexto');
SELECT ok((SELECT decidido_em > now() - interval '1 minute' FROM erp.solicitacoes_despesa WHERE id=pg_temp.r('S1')), 'decidido_em forcado');
SELECT is((SELECT comprometido FROM erp.analisar_orcamento(pg_temp.id('EA'), pg_temp.id('DESP'), pg_temp.id('CC1'), pg_temp.m(0), 0, NULL)), 500.00, 'solicitacao APROVADA vira comprometido');
SELECT is((SELECT comprometido FROM erp.analisar_orcamento(pg_temp.id('EA'), pg_temp.id('DESP'), pg_temp.id('CC1'), pg_temp.m(0), 0, pg_temp.r('S1'))), 0.00, 'p_excluir_solicitacao_id exclui a propria');
-- ALERTA com excesso
UPDATE erp.orcamento_politicas SET ativo=false, motivo_inativacao='trocando para alerta apenas' WHERE plano_conta_id=pg_temp.id('DESP');
SELECT pg_temp.ctx(pg_temp.id('GEST'));
INSERT INTO r SELECT 'S3', pg_temp.sol(2000);
SELECT is((SELECT excede_orcamento||'/'||modo_controle FROM erp.solicitacoes_despesa WHERE id=pg_temp.r('S3')), 'true/ALERTA', 'sem a politica especifica vale o padrao ALERTA');
SELECT pg_temp.ctx(pg_temp.id('CTRL'));
SELECT throws_ok($$UPDATE erp.solicitacoes_despesa SET status='APROVADA' WHERE id=(SELECT v FROM r WHERE k='S3')$$, 'CT005', NULL, 'ALERTA + excesso: aprovacao exige justificativa');
SELECT throws_ok($$UPDATE erp.solicitacoes_despesa SET status='APROVADA', justificativa_excesso='curta' WHERE id=(SELECT v FROM r WHERE k='S3')$$, 'CT005', NULL, 'justificativa >= 10 caracteres');
SELECT pg_temp.ctx(pg_temp.id('ADM'));
SELECT throws_ok($$UPDATE erp.solicitacoes_despesa SET status='APROVADA', justificativa_excesso='excesso autorizado pela diretoria' WHERE id=(SELECT v FROM r WHERE k='S3')$$, 'CT005', NULL, 'ALERTA + excesso: aprovador precisa ser CONTROLLER');
SELECT pg_temp.ctx(pg_temp.id('CTRL'));
SELECT lives_ok($$UPDATE erp.solicitacoes_despesa SET status='APROVADA', justificativa_excesso='excesso autorizado pela diretoria' WHERE id=(SELECT v FROM r WHERE k='S3')$$, 'CONTROLLER com justificativa aprova excesso em ALERTA');
-- rejeicao e cancelamento exigem motivo
SELECT pg_temp.ctx(pg_temp.id('GEST'));
INSERT INTO r SELECT 'S4', pg_temp.sol(10);
SELECT pg_temp.ctx(pg_temp.id('CTRL'));
SELECT throws_ok($$UPDATE erp.solicitacoes_despesa SET status='REJEITADA' WHERE id=(SELECT v FROM r WHERE k='S4')$$, 'CT005', NULL, 'REJEITADA exige motivo_decisao');
SELECT lives_ok($$UPDATE erp.solicitacoes_despesa SET status='REJEITADA', motivo_decisao='fora da politica de gastos' WHERE id=(SELECT v FROM r WHERE k='S4')$$, 'rejeitar com motivo');
SELECT pg_temp.ctx(pg_temp.id('GEST'));
INSERT INTO r SELECT 'S5', pg_temp.sol(10);
SELECT throws_ok($$UPDATE erp.solicitacoes_despesa SET status='CANCELADA' WHERE id=(SELECT v FROM r WHERE k='S5')$$, 'CT005', NULL, 'CANCELADA exige motivo');
SELECT lives_ok($$UPDATE erp.solicitacoes_despesa SET status='CANCELADA', motivo_cancelamento='nao e mais necessaria' WHERE id=(SELECT v FROM r WHERE k='S5')$$, 'cancelar com motivo');
SELECT throws_ok($$UPDATE erp.solicitacoes_despesa SET status='PENDENTE' WHERE id=(SELECT v FROM r WHERE k='S5')$$, 'CT003', NULL, 'solicitacao cancelada e final');
SELECT pg_temp.ctx(1);

-- ---------- lancamento a partir de solicitacao
SELECT throws_ok($$INSERT INTO erp.lancamentos(empresa_id,tipo,origem,descricao,plano_conta_id,valor_total,data_competencia,data_vencimento,solicitacao_id) VALUES ((SELECT id FROM fx WHERE k='EA'),'PAGAR','SOLICITACAO','x',(SELECT id FROM fx WHERE k='DESP'),500,current_date,current_date,(SELECT v FROM r WHERE k='S2'))$$, 'CT005', NULL, 'solicitacao nao APROVADA nao gera lancamento');
SELECT throws_ok($$INSERT INTO erp.lancamentos(empresa_id,tipo,origem,descricao,plano_conta_id,valor_total,data_competencia,data_vencimento,solicitacao_id) VALUES ((SELECT id FROM fx WHERE k='EA'),'PAGAR','SOLICITACAO','x',(SELECT id FROM fx WHERE k='DESP2'),500,current_date,current_date,(SELECT v FROM r WHERE k='S1'))$$, 'CT005', NULL, 'conta diferente da solicitacao');
SELECT throws_ok($$INSERT INTO erp.lancamentos(empresa_id,tipo,origem,descricao,plano_conta_id,valor_total,data_competencia,data_vencimento,solicitacao_id) VALUES ((SELECT id FROM fx WHERE k='EB'),'PAGAR','SOLICITACAO','x',(SELECT id FROM fx WHERE k='DESP'),500,current_date,current_date,(SELECT v FROM r WHERE k='S1'))$$, 'CT005', NULL, 'empresa diferente da solicitacao');
INSERT INTO erp.lancamentos(empresa_id,tipo,origem,descricao,plano_conta_id,valor_total,data_competencia,data_vencimento,solicitacao_id) VALUES (pg_temp.id('EA'),'PAGAR','SOLICITACAO','despesa aprovada',pg_temp.id('DESP'),500,pg_temp.m(0)+2,pg_temp.m(0)+2,pg_temp.r('S1'));
SELECT is((SELECT status::text FROM erp.solicitacoes_despesa WHERE id=pg_temp.r('S1')), 'EFETIVADA', 'lancamento com solicitacao_id => solicitacao EFETIVADA na mesma transacao');
SELECT throws_ok($$INSERT INTO erp.lancamentos(empresa_id,tipo,origem,descricao,plano_conta_id,valor_total,data_competencia,data_vencimento,solicitacao_id) VALUES ((SELECT id FROM fx WHERE k='EA'),'PAGAR','SOLICITACAO','de novo',(SELECT id FROM fx WHERE k='DESP'),500,current_date,current_date,(SELECT v FROM r WHERE k='S1'))$$, 'CT005', NULL, 'solicitacao so gera um lancamento');
SELECT is((SELECT comprometido FROM erp.analisar_orcamento(pg_temp.id('EA'), pg_temp.id('DESP'), pg_temp.id('CC1'), pg_temp.m(0), 0, NULL)), 2000.00, 'EFETIVADA deixa de ser comprometida (S3 APROVADA continua)');

-- lancamentos realizados NUNCA sao bloqueados pelo orcamento (fatos contabeis)
UPDATE erp.orcamento_politicas SET ativo=true WHERE plano_conta_id=pg_temp.id('DESP');
SELECT lives_ok($$SELECT pg_temp.novo_lanc('PAGAR','DESP',999999,pg_temp.m(0)+3,'EA','CC1')$$, 'lancamento MANUAL acima do orcado, mesmo com politica BLOQUEIO, e aceito');
SELECT ok(NOT EXISTS (SELECT 1 FROM information_schema.columns WHERE table_schema='erp' AND table_name='lancamentos' AND column_name IN ('excede_orcamento','justificativa_excesso')), 'lancamentos nao tem colunas de excesso de orcamento');

SELECT * FROM finish();
ROLLBACK;

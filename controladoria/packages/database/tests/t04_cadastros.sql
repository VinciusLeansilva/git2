-- t04: cadastros estruturais (plano de contas hierarquico, centros de custo, parceiros, contas bancarias, parametros)
BEGIN;
\ir _ctx.sql
SELECT plan(56);
\ir _fixture.sql

-- plano_contas_tipos (seed) e privilegios
SELECT is((SELECT count(*)::int FROM erp.plano_contas_tipos), 15, 'seed: 15 tipos de conta');
SELECT is((SELECT ordem_dre::int FROM erp.plano_contas_tipos WHERE codigo='DESPESA_FIXA'), 50, 'DESPESA_FIXA ordem_dre 50');
SELECT throws_ok($$INSERT INTO erp.plano_contas_tipos(codigo,descricao,natureza,grupo_dfc) VALUES ('X','x','RECEITA','OPERACIONAL')$$, '42501', NULL, 'erp_app so le plano_contas_tipos');

-- plano de contas
SELECT is((SELECT caminho::text||'/'||nivel FROM erp.plano_contas WHERE codigo_estrutural='91.2'), '91.2/2', 'caminho ltree e nivel derivados do codigo');
SELECT is((SELECT count(*)::int FROM erp.plano_contas WHERE caminho <@ '91'::ext.ltree), 3, 'subarvore ltree da conta 91 = 3 contas');
SELECT throws_ok($$INSERT INTO erp.plano_contas(codigo_estrutural,nome,tipo,conta_pai_id,analitica) VALUES ('93.1','Fora do pai','DESPESA_FIXA',(SELECT id FROM fx WHERE k='C2'),true)$$, 'CT007', NULL, 'codigo filho deve estender o codigo do pai');
SELECT throws_ok($$INSERT INTO erp.plano_contas(codigo_estrutural,nome,tipo,conta_pai_id,analitica) VALUES ('92.1.1','Filha de analitica','DESPESA_FIXA',(SELECT id FROM fx WHERE k='DESP'),true)$$, 'CT007', NULL, 'pai deve ser sintetico');
SELECT throws_ok($$INSERT INTO erp.plano_contas(codigo_estrutural,nome,tipo,conta_pai_id,analitica) VALUES ('92.9.9','Pulou nivel','DESPESA_FIXA',(SELECT id FROM fx WHERE k='C2'),true)$$, 'CT007', NULL, 'filho so um nivel abaixo do pai');
SELECT throws_ok($$INSERT INTO erp.plano_contas(codigo_estrutural,nome,tipo,analitica) VALUES ('94.1','Nivel 2 sem pai','DESPESA_FIXA',true)$$, '23514', NULL, 'nivel 1 <=> sem pai');
SELECT throws_ok($$INSERT INTO erp.plano_contas(codigo_estrutural,nome,analitica) VALUES ('95','Analitica sem tipo',true)$$, '23514', NULL, 'analitica exige tipo');
SELECT throws_ok($$INSERT INTO erp.plano_contas(codigo_estrutural,nome,analitica) VALUES ('9a','Codigo invalido',false)$$, '23514', NULL, 'codigo_estrutural so digitos e pontos');
SELECT throws_ok($$INSERT INTO erp.plano_contas(codigo_estrutural,nome,analitica) VALUES ('92','Duplicada',false)$$, '23505', NULL, 'codigo_estrutural unico');
WITH n AS (INSERT INTO erp.plano_contas(codigo_estrutural,nome,tipo,analitica) VALUES ('96','Sintetica tipada','DESPESA_FIXA',false) RETURNING id) INSERT INTO fx SELECT 'C6', id FROM n;
SELECT throws_ok($$INSERT INTO erp.plano_contas(codigo_estrutural,nome,tipo,conta_pai_id) VALUES ('96.1','Tipo difere do pai','RECEITA_BRUTA',(SELECT id FROM fx WHERE k='C6'))$$, 'CT007', NULL, 'tipo do filho deve ser igual ao do pai tipado');
SELECT throws_ok($$UPDATE erp.plano_contas SET codigo_estrutural='97.1' WHERE id=(SELECT id FROM fx WHERE k='DESP')$$, 'CT003', NULL, 'codigo_estrutural imutavel');
SELECT throws_ok($$UPDATE erp.plano_contas SET conta_pai_id=(SELECT id FROM fx WHERE k='C1') WHERE id=(SELECT id FROM fx WHERE k='DESP')$$, 'CT003', NULL, 'conta_pai_id imutavel');
SELECT throws_ok($$UPDATE erp.plano_contas SET analitica=true, tipo='DESPESA_FIXA' WHERE id=(SELECT id FROM fx WHERE k='C2')$$, 'CT007', NULL, 'conta com filhos nao vira analitica');
SELECT lives_ok($$UPDATE erp.plano_contas SET nome='Aluguel e condominio' WHERE id=(SELECT id FROM fx WHERE k='DESP')$$, 'renomear conta ok');
SELECT throws_ok($$UPDATE erp.plano_contas SET ativo=false, motivo_inativacao='conta sintetica encerrada' WHERE id=(SELECT id FROM fx WHERE k='C2')$$, 'CT007', NULL, 'inativar sintetica com filhas ativas => CT007');
SELECT lives_ok($$UPDATE erp.plano_contas SET ativo=false, motivo_inativacao='conta analitica nao usada mais' WHERE id=(SELECT id FROM fx WHERE k='DESP3')$$, 'inativar analitica com justificativa');

-- centros de custo
SELECT is((SELECT caminho::text FROM erp.centros_custo WHERE id=pg_temp.id('CC1')), pg_temp.id('CC1')::text, 'CC raiz: caminho = id');
WITH n AS (INSERT INTO erp.centros_custo(codigo,nome,empresa_id,parent_id) VALUES ('T_CC1A','CC 1 filho',pg_temp.id('EA'),pg_temp.id('CCS')) RETURNING id) INSERT INTO fx SELECT 'CCF', id FROM n;
SELECT is((SELECT caminho::text FROM erp.centros_custo WHERE id=pg_temp.id('CCF')), pg_temp.id('CCS')||'.'||pg_temp.id('CCF'), 'CC filho: caminho = pai.caminho || id');
SELECT throws_ok($$INSERT INTO erp.centros_custo(codigo,nome,empresa_id,parent_id) VALUES ('T_X','x',(SELECT id FROM fx WHERE k='EB'),(SELECT id FROM fx WHERE k='CCS'))$$, 'CT007', NULL, 'pai de outra empresa');
SELECT throws_ok($$INSERT INTO erp.centros_custo(codigo,nome,empresa_id,parent_id) VALUES ('T_X','x',(SELECT id FROM fx WHERE k='EA'),(SELECT id FROM fx WHERE k='CC1'))$$, 'CT007', NULL, 'pai de CC deve ser sintetico (analitico=false)');
SELECT throws_ok($$INSERT INTO erp.centros_custo(codigo,nome,empresa_id) VALUES ('T_X','x',(SELECT id FROM fx WHERE k='FA'))$$, 'CT007', NULL, 'empresa_id deve ser EMPRESA');
SELECT throws_ok($$INSERT INTO erp.centros_custo(codigo,nome,empresa_id,unidade_id) VALUES ('T_X','x',(SELECT id FROM fx WHERE k='EA'),(SELECT id FROM fx WHERE k='UB'))$$, 'CT007', NULL, 'unidade do CC deve estar na subarvore da empresa');
SELECT lives_ok($$INSERT INTO erp.centros_custo(codigo,nome,empresa_id,unidade_id) VALUES ('T_OK','ok',(SELECT id FROM fx WHERE k='EA'),(SELECT id FROM fx WHERE k='FA'))$$, 'unidade FILIAL dentro da empresa ok');
SELECT throws_ok($$UPDATE erp.centros_custo SET parent_id=NULL WHERE id=(SELECT id FROM fx WHERE k='CCF')$$, 'CT003', NULL, 'parent_id do CC imutavel');
SELECT throws_ok($$UPDATE erp.centros_custo SET empresa_id=(SELECT id FROM fx WHERE k='EB') WHERE id=(SELECT id FROM fx WHERE k='CC1')$$, 'CT003', NULL, 'empresa_id do CC imutavel');
SELECT throws_ok($$UPDATE erp.centros_custo SET ativo=false, motivo_inativacao='encerrando o CC pai inteiro' WHERE id=(SELECT id FROM fx WHERE k='CCS')$$, 'CT007', NULL, 'inativar CC com filhos ativos => CT007');
SELECT throws_ok($$UPDATE erp.centros_custo SET ativo=false WHERE id=(SELECT id FROM fx WHERE k='CC2')$$, 'CT005', NULL, 'inativar CC sem justificativa => CT005');
SELECT lives_ok($$UPDATE erp.centros_custo SET ativo=false, motivo_inativacao='CC desativado pela diretoria' WHERE id=(SELECT id FROM fx WHERE k='CC2')$$, 'inativar CC com justificativa');
SELECT throws_ok($$INSERT INTO erp.centros_custo(codigo,nome,empresa_id,gestor_id) VALUES ('T_X','x',(SELECT id FROM fx WHERE k='EA'),999999)$$, '23503', NULL, 'gestor_id e FK de usuarios');
-- usuarios.centro_custo_id (lotacao) e delegacoes
SELECT lives_ok($$UPDATE erp.usuarios SET centro_custo_id=(SELECT id FROM fx WHERE k='CC1') WHERE id=(SELECT id FROM fx WHERE k='GEST')$$, 'lotacao do usuario em CC');
SELECT lives_ok($$UPDATE erp.usuarios SET perfil='GESTOR_AREA', centro_custo_id=NULL WHERE id=(SELECT id FROM fx WHERE k='GEST2')$$, 'GESTOR_AREA sem lotacao e permitido');
INSERT INTO erp.usuarios_centros_custo_acesso(usuario_id, centro_custo_id) VALUES (pg_temp.id('GEST2'), pg_temp.id('CC1'));
SELECT is((SELECT count(*)::int FROM audit.audit_logs WHERE tabela='usuarios_centros_custo_acesso' AND acao='INSERT'), 1, 'delegacao de CC auditada');
DELETE FROM erp.usuarios_centros_custo_acesso WHERE usuario_id=pg_temp.id('GEST2');
SELECT is((SELECT count(*)::int FROM audit.audit_logs WHERE tabela='usuarios_centros_custo_acesso' AND acao='DELETE'), 1, 'remocao de delegacao auditada');

-- parceiros
SELECT throws_ok($$INSERT INTO erp.parceiros(tipo,nome,documento) VALUES ('CLIENTE','CPF ruim','12345678900')$$, '23514', NULL, 'CPF invalido');
SELECT throws_ok($$INSERT INTO erp.parceiros(tipo,nome,documento) VALUES ('CLIENTE','CNPJ ruim','11222333000199')$$, '23514', NULL, 'CNPJ invalido');
SELECT throws_ok($$INSERT INTO erp.parceiros(tipo,nome,documento) VALUES ('CLIENTE','Dup','52998224725')$$, '23505', NULL, 'documento unico');
SELECT lives_ok($$INSERT INTO erp.parceiros(tipo,nome) VALUES ('CLIENTE','Sem documento 1'),('FORNECEDOR','Sem documento 2')$$, 'documento NULL repetido ok');
SELECT throws_ok($$INSERT INTO erp.parceiros(tipo,nome,empresa_grupo_id) VALUES ('AMBOS','Aponta filial',(SELECT id FROM fx WHERE k='FA'))$$, 'CT007', NULL, 'empresa_grupo_id deve ser EMPRESA');
SELECT throws_ok($$INSERT INTO erp.parceiros(tipo,nome,email) VALUES ('AMBOS','Email ruim','xx')$$, '23514', NULL, 'email do parceiro valido');
SELECT lives_ok($$UPDATE erp.parceiros SET ativo=false, motivo_inativacao='parceiro encerrou atividades' WHERE id=(SELECT id FROM fx WHERE k='PAR')$$, 'inativar parceiro com justificativa');
SELECT is((SELECT acao::text FROM audit.audit_logs WHERE tabela='parceiros' AND registro_id=pg_temp.id('PAR')::text ORDER BY id DESC LIMIT 1), 'INATIVACAO', 'inativacao auditada como INATIVACAO');

-- contas bancarias
SELECT throws_ok($$INSERT INTO erp.contas_bancarias(empresa_id,descricao,tipo,data_saldo_inicial) VALUES ((SELECT id FROM fx WHERE k='EA'),'Corrente sem dados','CORRENTE','2020-01-01')$$, '23514', NULL, 'conta nao-CAIXA exige banco/agencia/numero');
SELECT throws_ok($$INSERT INTO erp.contas_bancarias(empresa_id,descricao,tipo,banco_codigo,agencia,numero,data_saldo_inicial) VALUES ((SELECT id FROM fx WHERE k='EA'),'Dup','CORRENTE','001','1234','55555-0','2020-01-01')$$, '23505', NULL, 'banco/agencia/numero unico por empresa');
SELECT lives_ok($$INSERT INTO erp.contas_bancarias(empresa_id,descricao,tipo,banco_codigo,agencia,numero,data_saldo_inicial) VALUES ((SELECT id FROM fx WHERE k='EB'),'Mesmo numero outra empresa','CORRENTE','001','1234','55555-0','2020-01-01')$$, 'mesmo banco/agencia/numero em OUTRA empresa ok');
SELECT throws_ok($$INSERT INTO erp.contas_bancarias(empresa_id,descricao,tipo,banco_codigo,agencia,numero,data_saldo_inicial) VALUES ((SELECT id FROM fx WHERE k='EA'),'Banco curto','CORRENTE','01','1','1','2020-01-01')$$, '23514', NULL, 'banco_codigo com 3 digitos');
SELECT throws_ok($$INSERT INTO erp.contas_bancarias(empresa_id,descricao,tipo,data_saldo_inicial) VALUES ((SELECT id FROM fx WHERE k='UA'),'Em unidade','CAIXA','2020-01-01')$$, 'CT007', NULL, 'conta pertence a EMPRESA');
SELECT throws_ok($$UPDATE erp.contas_bancarias SET empresa_id=(SELECT id FROM fx WHERE k='EB') WHERE id=(SELECT id FROM fx WHERE k='BA')$$, 'CT003', NULL, 'empresa_id da conta imutavel');
SELECT lives_ok($$UPDATE erp.contas_bancarias SET saldo_inicial=100.50 WHERE id=(SELECT id FROM fx WHERE k='BA')$$, 'saldo_inicial editavel enquanto sem movimento');

-- parametros_empresa
SELECT lives_ok($$INSERT INTO erp.parametros_empresa(empresa_id,centro_custo_padrao_id,conta_tarifas_bancarias_id) VALUES ((SELECT id FROM fx WHERE k='EA'),(SELECT id FROM fx WHERE k='CC1'),(SELECT id FROM fx WHERE k='DESP2'))$$, 'parametros validos');
SELECT throws_ok($$INSERT INTO erp.parametros_empresa(empresa_id,conta_juros_pagos_id) VALUES ((SELECT id FROM fx WHERE k='EB'),(SELECT id FROM fx WHERE k='C2'))$$, 'CT007', NULL, 'conta de parametro deve ser analitica');
SELECT throws_ok($$INSERT INTO erp.parametros_empresa(empresa_id,centro_custo_padrao_id) VALUES ((SELECT id FROM fx WHERE k='EB'),(SELECT id FROM fx WHERE k='CC1'))$$, 'CT007', NULL, 'CC padrao deve ser da mesma empresa');
SELECT is((SELECT dias_tolerancia_conciliacao::int FROM erp.parametros_empresa WHERE empresa_id=pg_temp.id('EA')), 3, 'tolerancia de conciliacao padrao 3 dias');

-- auditoria dos cadastros
SELECT ok((SELECT count(*) FROM audit.audit_logs WHERE tabela IN ('plano_contas','centros_custo','contas_bancarias','parceiros','parametros_empresa')) >= 10, 'cadastros sao auditados');

SELECT * FROM finish();
ROLLBACK;

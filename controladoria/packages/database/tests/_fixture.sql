-- Fixture comum (rodada DENTRO da transacao do teste; some no ROLLBACK). Requer \ir _ctx.sql antes.
-- Estrutura: GRUPO > EMPRESA A (EA) > FILIAL (FA) > UNIDADE (UA); EMPRESA B (EB) > UNIDADE (UB).
-- CCs: CC1, CC2 (analiticos, EA, CC2 com unidade_id=UA), CCS (sintetico, EA), CCB (EB).
-- Contas: 1 (sintetica), 1.1 receita, 1.2 receita 2, 2 (sintetica), 2.1 despesa fixa, 2.2 despesa variavel, 3.1 despesa financeira (sem uso).
-- Usuarios: CTRL (CONTROLLER), GEST (GESTOR_AREA, gestor de CC1), VIS (VISUALIZADOR), ADM (ADMINISTRADOR), GEST2 (outro gestor).
-- Ids ficam em fx(k,id); use pg_temp.id('CHAVE').
SELECT pg_temp.ctx(1);
CREATE TEMP TABLE fx(k text PRIMARY KEY, id bigint);
CREATE FUNCTION pg_temp.id(p text) RETURNS bigint LANGUAGE sql STABLE AS $$ SELECT id FROM fx WHERE k=p $$;

WITH n AS (INSERT INTO erp.empresas_unidades(tipo,codigo,nome) VALUES ('GRUPO','T_GRP','Grupo teste') RETURNING id) INSERT INTO fx SELECT 'G', id FROM n;
WITH n AS (INSERT INTO erp.empresas_unidades(tipo,parent_id,codigo,nome,cnpj) VALUES ('EMPRESA',pg_temp.id('G'),'T_EA','Empresa A','60701190000104') RETURNING id) INSERT INTO fx SELECT 'EA', id FROM n;
WITH n AS (INSERT INTO erp.empresas_unidades(tipo,parent_id,codigo,nome,cnpj) VALUES ('FILIAL',pg_temp.id('EA'),'T_FA','Filial A','11444777000161') RETURNING id) INSERT INTO fx SELECT 'FA', id FROM n;
WITH n AS (INSERT INTO erp.empresas_unidades(tipo,parent_id,codigo,nome) VALUES ('UNIDADE_NEGOCIO',pg_temp.id('FA'),'T_UA','Unidade A') RETURNING id) INSERT INTO fx SELECT 'UA', id FROM n;
WITH n AS (INSERT INTO erp.empresas_unidades(tipo,parent_id,codigo,nome,cnpj) VALUES ('EMPRESA',pg_temp.id('G'),'T_EB','Empresa B','45997418000153') RETURNING id) INSERT INTO fx SELECT 'EB', id FROM n;
WITH n AS (INSERT INTO erp.empresas_unidades(tipo,parent_id,codigo,nome) VALUES ('UNIDADE_NEGOCIO',pg_temp.id('EB'),'T_UB','Unidade B') RETURNING id) INSERT INTO fx SELECT 'UB', id FROM n;

WITH n AS (INSERT INTO erp.usuarios(nome,email,senha_hash,perfil) VALUES ('Controller','ctrl@t.com','$argon2id$x','CONTROLLER') RETURNING id) INSERT INTO fx SELECT 'CTRL', id FROM n;
WITH n AS (INSERT INTO erp.usuarios(nome,email,senha_hash,perfil) VALUES ('Gestor','gest@t.com','$argon2id$x','GESTOR_AREA') RETURNING id) INSERT INTO fx SELECT 'GEST', id FROM n;
WITH n AS (INSERT INTO erp.usuarios(nome,email,senha_hash,perfil) VALUES ('Gestor 2','gest2@t.com','$argon2id$x','GESTOR_AREA') RETURNING id) INSERT INTO fx SELECT 'GEST2', id FROM n;
WITH n AS (INSERT INTO erp.usuarios(nome,email,senha_hash,perfil) VALUES ('Visualizador','vis@t.com','$argon2id$x','VISUALIZADOR') RETURNING id) INSERT INTO fx SELECT 'VIS', id FROM n;
WITH n AS (INSERT INTO erp.usuarios(nome,email,senha_hash,perfil) VALUES ('Admin','adm@t.com','$argon2id$x','ADMINISTRADOR') RETURNING id) INSERT INTO fx SELECT 'ADM', id FROM n;

WITH n AS (INSERT INTO erp.centros_custo(codigo,nome,empresa_id,gestor_id) VALUES ('T_CC1','CC 1',pg_temp.id('EA'),pg_temp.id('GEST')) RETURNING id) INSERT INTO fx SELECT 'CC1', id FROM n;
WITH n AS (INSERT INTO erp.centros_custo(codigo,nome,empresa_id,unidade_id) VALUES ('T_CC2','CC 2 (unidade A)',pg_temp.id('EA'),pg_temp.id('UA')) RETURNING id) INSERT INTO fx SELECT 'CC2', id FROM n;
WITH n AS (INSERT INTO erp.centros_custo(codigo,nome,empresa_id,analitico) VALUES ('T_CCS','CC sintetico',pg_temp.id('EA'),false) RETURNING id) INSERT INTO fx SELECT 'CCS', id FROM n;
WITH n AS (INSERT INTO erp.centros_custo(codigo,nome,empresa_id) VALUES ('T_CCB','CC empresa B',pg_temp.id('EB')) RETURNING id) INSERT INTO fx SELECT 'CCB', id FROM n;

WITH n AS (INSERT INTO erp.plano_contas(codigo_estrutural,nome,analitica) VALUES ('91','Receitas (sint.)',false) RETURNING id) INSERT INTO fx SELECT 'C1', id FROM n;
WITH n AS (INSERT INTO erp.plano_contas(codigo_estrutural,nome,tipo,conta_pai_id,analitica) VALUES ('91.1','Receita de vendas','RECEITA_BRUTA',pg_temp.id('C1'),true) RETURNING id) INSERT INTO fx SELECT 'REC', id FROM n;
WITH n AS (INSERT INTO erp.plano_contas(codigo_estrutural,nome,tipo,conta_pai_id,analitica) VALUES ('91.2','Receita de servicos','RECEITA_BRUTA',pg_temp.id('C1'),true) RETURNING id) INSERT INTO fx SELECT 'REC2', id FROM n;
WITH n AS (INSERT INTO erp.plano_contas(codigo_estrutural,nome,analitica) VALUES ('92','Despesas (sint.)',false) RETURNING id) INSERT INTO fx SELECT 'C2', id FROM n;
WITH n AS (INSERT INTO erp.plano_contas(codigo_estrutural,nome,tipo,conta_pai_id,analitica) VALUES ('92.1','Aluguel','DESPESA_FIXA',pg_temp.id('C2'),true) RETURNING id) INSERT INTO fx SELECT 'DESP', id FROM n;
WITH n AS (INSERT INTO erp.plano_contas(codigo_estrutural,nome,tipo,conta_pai_id,analitica) VALUES ('92.2','Comissoes','DESPESA_VARIAVEL',pg_temp.id('C2'),true) RETURNING id) INSERT INTO fx SELECT 'DESP2', id FROM n;
WITH n AS (INSERT INTO erp.plano_contas(codigo_estrutural,nome,tipo,conta_pai_id,analitica) VALUES ('92.3','Despesas financeiras','DESPESA_FINANCEIRA',pg_temp.id('C2'),true) RETURNING id) INSERT INTO fx SELECT 'DESP3', id FROM n;

WITH n AS (INSERT INTO erp.contas_bancarias(empresa_id,descricao,tipo,banco_codigo,agencia,numero,data_saldo_inicial) VALUES (pg_temp.id('EA'),'Banco A','CORRENTE','001','1234','55555-0','2020-01-01') RETURNING id) INSERT INTO fx SELECT 'BA', id FROM n;
WITH n AS (INSERT INTO erp.contas_bancarias(empresa_id,descricao,tipo,data_saldo_inicial) VALUES (pg_temp.id('EA'),'Caixa A','CAIXA','2020-01-01') RETURNING id) INSERT INTO fx SELECT 'CXA', id FROM n;
WITH n AS (INSERT INTO erp.contas_bancarias(empresa_id,descricao,tipo,banco_codigo,agencia,numero,data_saldo_inicial) VALUES (pg_temp.id('EB'),'Banco B','CORRENTE','237','4321','11111-1','2020-01-01') RETURNING id) INSERT INTO fx SELECT 'BB', id FROM n;
WITH n AS (INSERT INTO erp.parceiros(tipo,nome,documento) VALUES ('AMBOS','Parceiro Externo','52998224725') RETURNING id) INSERT INTO fx SELECT 'PAR', id FROM n;
WITH n AS (INSERT INTO erp.parceiros(tipo,nome,documento,empresa_grupo_id) VALUES ('AMBOS','Empresa B como parceiro','45997418000153',pg_temp.id('EB')) RETURNING id) INSERT INTO fx SELECT 'PARB', id FROM n;

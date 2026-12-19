-- t03: organizacao (arvore de empresas/unidades), usuarios, identidade nao forjavel, inativacao com justificativa
BEGIN;
\ir _ctx.sql
SELECT plan(57);
SELECT pg_temp.ctx(1);

CREATE TEMP TABLE fx(k text PRIMARY KEY, id bigint);
CREATE FUNCTION pg_temp.id(p text) RETURNS bigint LANGUAGE sql AS $$ SELECT id FROM fx WHERE k=p $$;
CREATE FUNCTION pg_temp.guarda(p text, p_id bigint) RETURNS void LANGUAGE sql AS $$ INSERT INTO fx VALUES (p,p_id) $$;

WITH n AS (INSERT INTO erp.empresas_unidades(tipo,codigo,nome) VALUES ('GRUPO','GRP','Grupo') RETURNING id) INSERT INTO fx SELECT 'G', id FROM n;
WITH n AS (INSERT INTO erp.empresas_unidades(tipo,parent_id,codigo,nome,cnpj) VALUES ('EMPRESA',pg_temp.id('G'),'EMP1','Empresa 1','60701190000104') RETURNING id) INSERT INTO fx SELECT 'E1', id FROM n;
WITH n AS (INSERT INTO erp.empresas_unidades(tipo,parent_id,codigo,nome,cnpj) VALUES ('FILIAL',pg_temp.id('E1'),'FIL1','Filial 1','11444777000161') RETURNING id) INSERT INTO fx SELECT 'F1', id FROM n;
WITH n AS (INSERT INTO erp.empresas_unidades(tipo,parent_id,codigo,nome) VALUES ('UNIDADE_NEGOCIO',pg_temp.id('F1'),'UN1','Unidade 1') RETURNING id) INSERT INTO fx SELECT 'U1', id FROM n;
WITH n AS (INSERT INTO erp.empresas_unidades(tipo,parent_id,codigo,nome) VALUES ('UNIDADE_NEGOCIO',pg_temp.id('U1'),'UN2','Unidade 2 (sub)') RETURNING id) INSERT INTO fx SELECT 'U2', id FROM n;

SELECT is((SELECT caminho::text FROM erp.empresas_unidades WHERE id=pg_temp.id('U1')),
          pg_temp.id('G')||'.'||pg_temp.id('E1')||'.'||pg_temp.id('F1')||'.'||pg_temp.id('U1'), 'caminho = pai.caminho || id');
SELECT is((SELECT count(*)::int FROM erp.empresas_unidades WHERE caminho <@ (SELECT caminho FROM erp.empresas_unidades WHERE id=pg_temp.id('E1'))), 4, 'subarvore ltree: empresa+filial+2 unidades');
SELECT is(erp.empresa_da_unidade(pg_temp.id('U2')), pg_temp.id('E1'), 'empresa_da_unidade(unidade) = EMPRESA ancestral');
SELECT is(erp.empresa_da_unidade(pg_temp.id('E1')), pg_temp.id('E1'), 'empresa_da_unidade(empresa) = ela mesma');
SELECT is(erp.empresa_da_unidade(pg_temp.id('G')), NULL::bigint, 'GRUPO nao tem empresa');
SELECT has_check('erp','empresas_unidades','CHECK de id < 2^31 (chave int4 do advisory lock)');
-- regras de tipo/pai (CT007) e CHECKs
SELECT throws_ok($$INSERT INTO erp.empresas_unidades(tipo,parent_id,codigo,nome) VALUES ('GRUPO',(SELECT id FROM fx WHERE k='G'),'GRP2','x')$$, '23514', NULL, 'GRUPO nao pode ter pai');
SELECT throws_ok($$INSERT INTO erp.empresas_unidades(tipo,codigo,nome,cnpj) VALUES ('EMPRESA','EMPX','x','60701190000104')$$, '23514', NULL, 'EMPRESA exige pai');
SELECT throws_ok($$INSERT INTO erp.empresas_unidades(tipo,parent_id,codigo,nome) VALUES ('EMPRESA',(SELECT id FROM fx WHERE k='G'),'EMPX','x')$$, '23514', NULL, 'EMPRESA exige CNPJ');
SELECT throws_ok($$INSERT INTO erp.empresas_unidades(tipo,parent_id,codigo,nome,cnpj) VALUES ('EMPRESA',(SELECT id FROM fx WHERE k='G'),'EMPX','x','11222333000182')$$, '23514', NULL, 'CNPJ invalido');
SELECT throws_ok($$INSERT INTO erp.empresas_unidades(tipo,parent_id,codigo,nome,cnpj) VALUES ('EMPRESA',(SELECT id FROM fx WHERE k='G'),'EMPX','x','11444777000161'),('EMPRESA',(SELECT id FROM fx WHERE k='G'),'EMPY','y','11444777000161')$$, '23505', NULL, 'CNPJ unico');
SELECT throws_ok($$INSERT INTO erp.empresas_unidades(tipo,parent_id,codigo,nome) VALUES ('UNIDADE_NEGOCIO',(SELECT id FROM fx WHERE k='G'),'UNX','x')$$, 'CT007', NULL, 'UNIDADE_NEGOCIO nao pode ser filha direta do GRUPO');
SELECT throws_ok($$INSERT INTO erp.empresas_unidades(tipo,parent_id,codigo,nome,cnpj) VALUES ('EMPRESA',(SELECT id FROM fx WHERE k='E1'),'EMPX','x','11444777000161')$$, 'CT007', NULL, 'EMPRESA deve estar sob GRUPO');
SELECT throws_ok($$INSERT INTO erp.empresas_unidades(tipo,parent_id,codigo,nome,cnpj) VALUES ('FILIAL',(SELECT id FROM fx WHERE k='G'),'FILX','x','11444777000161')$$, 'CT007', NULL, 'FILIAL deve estar sob EMPRESA');
SELECT throws_ok($$INSERT INTO erp.empresas_unidades(tipo,parent_id,codigo,nome) VALUES ('UNIDADE_NEGOCIO',(SELECT id FROM fx WHERE k='E1'),'un-x','x')$$, '23514', NULL, 'codigo [A-Z0-9_]');
SELECT throws_ok($$UPDATE erp.empresas_unidades SET parent_id=(SELECT id FROM fx WHERE k='E1') WHERE id=(SELECT id FROM fx WHERE k='U2')$$, 'CT003', NULL, 'parent_id imutavel');
SELECT throws_ok($$UPDATE erp.empresas_unidades SET tipo='FILIAL', cnpj='11444777000161' WHERE id=(SELECT id FROM fx WHERE k='U2')$$, 'CT003', NULL, 'tipo imutavel');
SELECT throws_ok($$UPDATE erp.empresas_unidades SET caminho='1.2' WHERE id=(SELECT id FROM fx WHERE k='U2')$$, 'CT003', NULL, 'caminho imutavel');

-- identidade nao forjavel
SELECT throws_ok($$INSERT INTO erp.usuarios(nome,email,senha_hash,perfil,criado_por,criado_em,atualizado_por,versao)
   VALUES ('Beto Forjado','forjado@exemplo.com','$argon2id$v=19$m=1,t=1,p=1$A$B','CONTROLLER',999,'2001-01-01',999,77)$$, '42501', NULL, 'INSERT em usuarios nao aceita colunas de identidade (privilegio por coluna)');
WITH n AS (INSERT INTO erp.usuarios(nome,email,senha_hash,perfil)
   VALUES ('Beto Silva','Beto@Exemplo.com','$argon2id$v=19$m=1,t=1,p=1$A$B','CONTROLLER') RETURNING id) INSERT INTO fx SELECT 'USR', id FROM n;
SELECT is((SELECT criado_por FROM erp.usuarios WHERE id=pg_temp.id('USR')), 1::bigint, 'criado_por forcado ao usuario do contexto');
SELECT ok((SELECT criado_em > now() - interval '1 minute' FROM erp.usuarios WHERE id=pg_temp.id('USR')), 'criado_em forcado a now()');
SELECT is((SELECT coalesce(atualizado_por::text,'')||'/'||versao FROM erp.usuarios WHERE id=pg_temp.id('USR')), '/1', 'atualizado_* nulo e versao=1 no INSERT');
SELECT throws_ok($$UPDATE erp.usuarios SET criado_por=2 WHERE id=(SELECT id FROM fx WHERE k='USR')$$, '42501', NULL, 'criado_por: sem privilegio de coluna em usuarios (a regra CT003 do gatilho e coberta em outras tabelas e em owner/o01)');
SELECT throws_ok($$UPDATE erp.usuarios SET criado_em=now() - interval '1 day' WHERE id=(SELECT id FROM fx WHERE k='USR')$$, '42501', NULL, 'criado_em: sem privilegio de coluna em usuarios');
SELECT throws_ok($$UPDATE erp.usuarios SET atualizado_por=555, versao=999 WHERE id=(SELECT id FROM fx WHERE k='USR')$$, '42501', NULL, 'atualizado_por/versao: sem privilegio de coluna');
UPDATE erp.usuarios SET nome='Beto S.' WHERE id=pg_temp.id('USR');
SELECT is((SELECT atualizado_por||'/'||versao FROM erp.usuarios WHERE id=pg_temp.id('USR')), '1/2', 'atualizado_por e versao forcados pelo gatilho (versao+1)');
SELECT ok((SELECT atualizado_em > now() - interval '1 minute' FROM erp.usuarios WHERE id=pg_temp.id('USR')), 'atualizado_em forcado');
SELECT is((SELECT count(*)::int FROM erp.usuarios WHERE versao=2 AND id=pg_temp.id('USR')), 1, 'bloqueio otimista: UPDATE ... WHERE versao=2 casa');
UPDATE erp.usuarios SET nome='Beto T.' WHERE id=pg_temp.id('USR') AND versao=1;
SELECT is((SELECT nome FROM erp.usuarios WHERE id=pg_temp.id('USR')), 'Beto S.', 'UPDATE com versao velha nao atualiza nada');

-- usuarios: email citext unico, hash argon2id, formato
SELECT throws_ok($$INSERT INTO erp.usuarios(nome,email,senha_hash,perfil) VALUES ('Dup','beto@exemplo.COM','$argon2id$x','VISUALIZADOR')$$, '23505', NULL, 'email unico case-insensitive (citext)');
SELECT throws_ok($$INSERT INTO erp.usuarios(nome,email,senha_hash,perfil) VALUES ('Md5','md5@exemplo.com','md5abcdef','VISUALIZADOR')$$, '23514', NULL, 'senha_hash precisa ser argon2id');
SELECT throws_ok($$INSERT INTO erp.usuarios(nome,email,senha_hash,perfil) VALUES ('Mail','sem-arroba','$argon2id$x','VISUALIZADOR')$$, '23514', NULL, 'email com formato valido');
SELECT is((SELECT count(*)::int FROM erp.usuarios WHERE email='BETO@exemplo.com'), 1, 'comparacao de email case-insensitive (ext no search_path)');
SELECT is((SELECT ativo FROM erp.usuarios WHERE id=1), false, 'usuario 1 Sistema inativo (seed)');
SELECT throws_ok($$INSERT INTO erp.usuarios(nome,email,senha_hash,perfil,ativo) VALUES ('Nasce Inativo','ni@exemplo.com','$argon2id$x','VISUALIZADOR',false)$$, 'CT005', NULL, 'usuario nasce ativo');

-- inativacao com justificativa (soft delete de cadastro)
SELECT throws_ok($$UPDATE erp.usuarios SET ativo=false WHERE id=(SELECT id FROM fx WHERE k='USR')$$, 'CT005', NULL, 'inativar sem motivo => CT005');
SELECT throws_ok($$UPDATE erp.usuarios SET ativo=false, motivo_inativacao='curto' WHERE id=(SELECT id FROM fx WHERE k='USR')$$, 'CT005', NULL, 'motivo curto => CT005');
SELECT throws_ok($$UPDATE erp.usuarios SET ativo=false, motivo_inativacao='         x         ' WHERE id=(SELECT id FROM fx WHERE k='USR')$$, 'CT005', NULL, 'motivo so espacos => CT005');
SELECT throws_ok($$UPDATE erp.usuarios SET inativado_por=555, inativado_em='2000-01-01' WHERE id=(SELECT id FROM fx WHERE k='USR')$$, '42501', NULL, 'inativado_por/em: sem privilegio de coluna (forcados por gatilho)');
UPDATE erp.usuarios SET ativo=false, motivo_inativacao='Desligado em 2026' WHERE id=pg_temp.id('USR');
SELECT is((SELECT inativado_por FROM erp.usuarios WHERE id=pg_temp.id('USR')), 1::bigint, 'inativado_por forcado (nao forjavel)');
SELECT ok((SELECT inativado_em > now()-interval '1 minute' FROM erp.usuarios WHERE id=pg_temp.id('USR')), 'inativado_em forcado');
UPDATE erp.usuarios SET motivo_inativacao='tentando alterar o motivo depois' WHERE id=pg_temp.id('USR');
SELECT is((SELECT motivo_inativacao FROM erp.usuarios WHERE id=pg_temp.id('USR')), 'Desligado em 2026', 'motivo congelado enquanto inativo');
UPDATE erp.usuarios SET ativo=true WHERE id=pg_temp.id('USR');
SELECT is((SELECT concat(motivo_inativacao, inativado_em::text, inativado_por::text) FROM erp.usuarios WHERE id=pg_temp.id('USR')), '', 'reativacao limpa motivo/inativado_*');
-- hierarquia: inativar no com filhos ativos
SELECT throws_ok($$UPDATE erp.empresas_unidades SET ativo=false, motivo_inativacao='encerrando a filial inteira' WHERE id=(SELECT id FROM fx WHERE k='F1')$$, 'CT007', NULL, 'inativar no com filhos ativos => CT007');
UPDATE erp.empresas_unidades SET ativo=false, motivo_inativacao='encerrando a unidade 2' WHERE id=pg_temp.id('U2');
UPDATE erp.empresas_unidades SET ativo=false, motivo_inativacao='encerrando a unidade 1' WHERE id=pg_temp.id('U1');
SELECT is((SELECT ativo FROM erp.empresas_unidades WHERE id=pg_temp.id('U1')), false, 'inativa filhos primeiro, depois o pai');
SELECT throws_ok($$INSERT INTO erp.empresas_unidades(tipo,parent_id,codigo,nome) VALUES ('UNIDADE_NEGOCIO',(SELECT id FROM fx WHERE k='U1'),'UN3','filha de inativa')$$, 'CT007', NULL, 'nao cria filho sob no inativo');

-- escopo de acesso e sessoes
INSERT INTO erp.usuarios_unidades_acesso(usuario_id, unidade_id) VALUES (pg_temp.id('USR'), pg_temp.id('E1'));
SELECT is((SELECT count(*)::int FROM audit.audit_logs WHERE tabela='usuarios_unidades_acesso' AND acao='INSERT'), 1, 'vinculo de escopo e auditado');
DELETE FROM erp.usuarios_unidades_acesso WHERE usuario_id=pg_temp.id('USR');
SELECT is((SELECT count(*)::int FROM audit.audit_logs WHERE tabela='usuarios_unidades_acesso' AND acao='DELETE'), 1, 'remocao de escopo (delete fisico permitido) e auditada');
SELECT throws_ok($$UPDATE erp.usuarios_unidades_acesso SET unidade_id=1$$, '42501', NULL, 'vinculo e insert/delete apenas');
INSERT INTO erp.sessoes_refresh(usuario_id, token_hash, familia_id, expira_em) VALUES (pg_temp.id('USR'), '\x0102030405060708090a0b0c0d0e0f101112131415161718191a1b1c1d1e1f20', gen_random_uuid(), now()+interval '7 days');
UPDATE erp.sessoes_refresh SET revogado_em=now(), motivo_revogacao='logout' WHERE usuario_id=pg_temp.id('USR');
SELECT throws_ok($$DELETE FROM erp.sessoes_refresh$$, '42501', NULL, 'erp_app nao exclui sessoes (expurgo de expirados e do erp_job)');
SELECT is((SELECT count(*)::int FROM audit.audit_logs WHERE tabela='sessoes_refresh'), 2, 'sessoes_refresh e auditada (INSERT e UPDATE de revogacao)');
SELECT is((SELECT dados_novos->>'token_hash' FROM audit.audit_logs WHERE tabela='sessoes_refresh' AND acao='INSERT'), '***', 'token_hash mascarado na auditoria');
SELECT throws_ok($$UPDATE erp.sessoes_refresh SET token_hash='\x0102030405060708090a0b0c0d0e0f101112131415161718191a1b1c1d1e1f21'$$, '42501', NULL, 'erp_app so atualiza revogado_em/motivo_revogacao/substituido_por');
SELECT throws_ok($$INSERT INTO erp.sessoes_refresh(usuario_id, token_hash, familia_id, expira_em) VALUES (1, '\x0102030405060708090a0b0c0d0e0f101112131415161718191a1b1c1d1e1f22', gen_random_uuid(), now()+interval '1 day')$$, 'CT005', NULL, 'sessao so para usuario ativo (Sistema esta inativo)');
SELECT throws_ok($$TRUNCATE erp.sessoes_refresh$$, '42501', NULL, 'erp_app nao faz TRUNCATE em sessoes_refresh');
SELECT ok(EXISTS (SELECT 1 FROM pg_trigger WHERE tgrelid='erp.sessoes_refresh'::regclass AND tgname='a31_sem_truncate'), 'sessoes_refresh: gatilho anti-TRUNCATE presente');
SELECT throws_ok($$INSERT INTO erp.sessoes_refresh(usuario_id, token_hash, familia_id, expira_em) VALUES ((SELECT id FROM fx WHERE k='USR'), '\x00', gen_random_uuid(), now())$$, '23514', NULL, 'token_hash deve ter 32 bytes (sha256)');

SELECT * FROM finish();
ROLLBACK;

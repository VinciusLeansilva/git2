-- a01 (login membro SOMENTE de erp_admin): administracao de usuarios e acessos; segregacao em relacao a erp_app.
BEGIN;
\ir ../_ctx.sql
SELECT plan(23);
SELECT pg_temp.ctx(1);
CREATE TEMP TABLE fx(k text PRIMARY KEY, id bigint);

-- ---- S2: erp_admin cria e altera usuarios
WITH n AS (INSERT INTO erp.usuarios(nome,email,senha_hash,perfil) VALUES ('Admin Teste','admin-teste@t.com','$argon2id$v=19$a','ADMINISTRADOR') RETURNING id) INSERT INTO fx SELECT 'U', id FROM n;
WITH n AS (INSERT INTO erp.usuarios(nome,email,senha_hash,perfil) VALUES ('Outro Usuario','outro@t.com','$argon2id$v=19$b','VISUALIZADOR') RETURNING id) INSERT INTO fx SELECT 'V', id FROM n;
SELECT is((SELECT count(*)::int FROM fx), 2, 'S2: erp_admin insere usuarios');
SELECT lives_ok($$UPDATE erp.usuarios SET perfil='CONTROLLER', centro_custo_id=NULL, email='outro2@t.com' WHERE id=(SELECT id FROM fx WHERE k='V')$$, 'S2: erp_admin altera perfil e email de OUTRO usuario');
SELECT is((SELECT perfil::text FROM erp.usuarios WHERE id=(SELECT id FROM fx WHERE k='V')), 'CONTROLLER', 'S2: perfil alterado');
SELECT throws_ok($$UPDATE erp.usuarios SET criado_por=1 WHERE id=(SELECT id FROM fx WHERE k='V')$$, '42501', NULL, 'S2: erp_admin nao forja colunas de identidade');
SELECT throws_ok($$UPDATE erp.usuarios SET nome='x yz' WHERE id=(SELECT id FROM fx WHERE k='V')$$, '42501', NULL, 'S2: erp_admin nao altera nome (apenas as colunas de administracao)');
-- hash/senha: senha_alterada_em acompanha a troca
SELECT lives_ok($$UPDATE erp.usuarios SET senha_hash='$argon2id$v=19$novo' WHERE id=(SELECT id FROM fx WHERE k='V')$$, 'S2: erp_admin troca senha_hash');
SELECT ok((SELECT senha_alterada_em >= now() - interval '1 minute' FROM erp.usuarios WHERE id=(SELECT id FROM fx WHERE k='V')), 'S2: senha_alterada_em atualizado na troca de senha');
-- inativacao com motivo
SELECT throws_ok($$UPDATE erp.usuarios SET ativo=false WHERE id=(SELECT id FROM fx WHERE k='V')$$, 'CT005', NULL, 'S2: inativar exige motivo');
SELECT lives_ok($$UPDATE erp.usuarios SET ativo=false, motivo_inativacao='desligado da empresa' WHERE id=(SELECT id FROM fx WHERE k='V')$$, 'S2: inativacao com motivo');

-- ---- S2: ninguem altera o proprio perfil; usuario 1 protegido
SELECT pg_temp.ctx((SELECT id FROM fx WHERE k='U'));
SELECT throws_ok($$UPDATE erp.usuarios SET perfil='VISUALIZADOR' WHERE id=(SELECT id FROM fx WHERE k='U')$$, 'CT005', NULL, 'S2: usuario nao altera o proprio perfil (contexto = linha)');
SELECT lives_ok($$UPDATE erp.usuarios SET email='admin-teste2@t.com' WHERE id=(SELECT id FROM fx WHERE k='U')$$, 'S2: o proprio email pode ser alterado');
SELECT pg_temp.ctx((SELECT id FROM fx WHERE k='U'));
SELECT throws_ok($$UPDATE erp.usuarios SET perfil='VISUALIZADOR' WHERE id=1$$, 'CT003', NULL, 'S2: perfil do usuario Sistema so por erp_owner (CT003)');
SELECT throws_ok($$UPDATE erp.usuarios SET ativo=true WHERE id=1$$, 'CT003', NULL, 'S2: ativo do usuario Sistema so por erp_owner (CT003)');
SELECT throws_ok($$UPDATE erp.usuarios SET senha_hash='$argon2id$z' WHERE id=1$$, 'CT003', NULL, 'S2: senha do usuario Sistema so por erp_owner (CT003)');

-- ---- acessos de escopo (somente erp_admin escreve)
SELECT pg_temp.ctx(1);
INSERT INTO erp.usuarios_unidades_acesso(usuario_id, unidade_id) SELECT (SELECT id FROM fx WHERE k='U'), id FROM erp.empresas_unidades WHERE codigo='DEMO_MATRIZ';
SELECT is((SELECT count(*)::int FROM erp.usuarios_unidades_acesso WHERE usuario_id=(SELECT id FROM fx WHERE k='U')), 1, 'S2: erp_admin concede acesso a unidade');
DELETE FROM erp.usuarios_unidades_acesso WHERE usuario_id=(SELECT id FROM fx WHERE k='U');
SELECT is((SELECT count(*)::int FROM erp.usuarios_unidades_acesso WHERE usuario_id=(SELECT id FROM fx WHERE k='U')), 0, 'S2: erp_admin remove acesso');

-- ---- erp_admin nao e uma segunda API de negocio
SELECT throws_ok($$INSERT INTO erp.lancamentos(empresa_id,tipo,descricao,plano_conta_id,valor_total,data_competencia,data_vencimento) VALUES (1,'PAGAR','x',1,1,erp.hoje(),erp.hoje())$$, '42501', NULL, 'erp_admin nao escreve lancamentos');
SELECT throws_ok($$UPDATE erp.centros_custo SET nome='x'$$, '42501', NULL, 'erp_admin nao altera cadastros de negocio');
SELECT throws_ok($$SELECT erp.fechar_mes(1, '2020-01-01', 'x')$$, '42501', NULL, 'erp_admin nao fecha mes');
SELECT throws_ok($$SELECT * FROM audit.audit_logs LIMIT 1$$, '42501', NULL, 'erp_admin nao le a trilha de auditoria');
SELECT lives_ok($$SELECT audit.registrar_evento('SENHA_ALTERADA','usuarios','1','{}')$$, 'erp_admin registra eventos permitidos');
-- erp_admin tambem exige app.ip (sessao da API), independente da origem
SELECT pg_temp.ctx(1, NULL, 'api');
SELECT throws_ok($$UPDATE erp.usuarios SET email='admin-teste3@t.com' WHERE id=(SELECT id FROM fx WHERE k='U')$$, 'CT009', NULL, 'S5: erp_admin sem app.ip => CT009');
SELECT pg_temp.ctx(1, NULL, 'job');
SELECT throws_ok($$UPDATE erp.usuarios SET email='admin-teste3@t.com' WHERE id=(SELECT id FROM fx WHERE k='U')$$, 'CT009', NULL, 'S5: origem job para erp_admin => CT009');

SELECT * FROM finish();
ROLLBACK;

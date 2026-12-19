-- s01 (login membro SOMENTE de erp_app): privilegios por coluna, locks consultivos, contexto de auditoria, eventos, sequences.
-- Usa os dados do seed demo (nao cria usuarios: erp_app nao pode).
BEGIN;
\ir ../_ctx.sql
SELECT plan(32);
SELECT pg_temp.ctx(1);

-- ---- S2: usuarios
SELECT throws_ok($$INSERT INTO erp.usuarios(nome,email,senha_hash,perfil) VALUES ('Intruso','intruso@t.com','$argon2id$x','ADMINISTRADOR')$$, '42501', NULL, 'S2: erp_app nao cria usuarios');
SELECT throws_ok($$UPDATE erp.usuarios SET perfil='ADMINISTRADOR' WHERE id=1$$, '42501', NULL, 'S2: erp_app nao altera perfil');
SELECT throws_ok($$UPDATE erp.usuarios SET ativo=true WHERE id=1$$, '42501', NULL, 'S2: erp_app nao altera ativo');
SELECT throws_ok($$UPDATE erp.usuarios SET senha_hash='$argon2id$y' WHERE id=1$$, '42501', NULL, 'S2: erp_app nao altera senha_hash');
SELECT throws_ok($$UPDATE erp.usuarios SET email='x@y.com' WHERE id=1$$, '42501', NULL, 'S2: erp_app nao altera email');
SELECT throws_ok($$UPDATE erp.usuarios SET motivo_inativacao='abcdefghijkl' WHERE id=1$$, '42501', NULL, 'S2: erp_app nao altera motivo_inativacao');
SELECT lives_ok($$UPDATE erp.usuarios SET tentativas_login_falhas=1, bloqueado_ate=now(), ultimo_login_em=now(), nome='Sistema', metadata='{}' WHERE id=1$$, 'S2: erp_app atualiza nome, tentativas, bloqueio, ultimo login e metadata');
SELECT throws_ok($$INSERT INTO erp.usuarios_unidades_acesso(usuario_id,unidade_id) VALUES (1,1)$$, '42501', NULL, 'S2: erp_app nao concede acesso a unidades');
SELECT throws_ok($$DELETE FROM erp.usuarios_unidades_acesso$$, '42501', NULL, 'S2: erp_app nao remove acesso a unidades');
SELECT throws_ok($$INSERT INTO erp.usuarios_centros_custo_acesso(usuario_id,centro_custo_id) VALUES (1,1)$$, '42501', NULL, 'S2: erp_app nao concede acesso a CCs');

-- ---- S4: advisory locks
SELECT throws_ok($$SELECT pg_advisory_xact_lock(7301, 1)$$, '42501', NULL, 'S4: erp_app nao toma a chave de fechamento (pg_advisory_xact_lock)');
SELECT throws_ok($$SELECT pg_advisory_xact_lock_shared(7301, 1)$$, '42501', NULL, 'S4: erp_app nao toma lock compartilhado direto');
SELECT throws_ok($$SELECT pg_try_advisory_lock(7301)$$, '42501', NULL, 'S4: pg_try_advisory_lock negado');
SELECT throws_ok($$SELECT erp.travar_periodo_exclusivo(1)$$, '42501', NULL, 'S4: lock exclusivo do periodo so para o dono');
SELECT lives_ok($$SELECT erp.travar_periodo(1)$$, 'S4: lock compartilhado via funcao SECURITY DEFINER continua disponivel');
SELECT lives_ok($$SELECT erp.travar_orcamento(1,1,1)$$, 'S4: travar_orcamento (SECURITY DEFINER) disponivel');
-- escritores continuam funcionando (gatilhos chamam as funcoes de lock)
SELECT lives_ok($$
  WITH e AS (SELECT id FROM erp.empresas_unidades WHERE codigo='DEMO_MATRIZ'),
       c AS (SELECT p.id FROM erp.plano_contas p JOIN erp.plano_contas_tipos t ON t.codigo=p.tipo WHERE p.analitica AND t.natureza='DESPESA' ORDER BY p.id LIMIT 1),
       k AS (SELECT id FROM erp.centros_custo WHERE codigo='DEMO_ADM'),
       l AS (INSERT INTO erp.lancamentos(empresa_id,tipo,descricao,plano_conta_id,valor_total,data_competencia,data_vencimento)
             SELECT e.id,'PAGAR','escritor apos hardening',c.id,10,erp.hoje(),erp.hoje() FROM e, c RETURNING id, empresa_id)
  INSERT INTO erp.lancamentos_rateio(lancamento_id,centro_custo_id,unidade_id,tipo_rateio,valor) SELECT l.id,k.id,l.empresa_id,'VALOR',10 FROM l, k$$, 'S4: erp_app grava lancamento+rateio normalmente (locks via SECURITY DEFINER)');
SET CONSTRAINTS ALL IMMEDIATE;
SET CONSTRAINTS ALL DEFERRED;

-- ---- S1: manutencao de auditoria so para erp_job
SELECT throws_ok($$SELECT audit.selar()$$, '42501', NULL, 'S1: erp_app nao executa audit.selar');
SELECT throws_ok($$SELECT * FROM audit.verificar_selos()$$, '42501', NULL, 'S1: erp_app nao executa audit.verificar_selos');
SELECT throws_ok($$SELECT audit.garantir_particoes(3)$$, '42501', NULL, 'S1: erp_app nao executa audit.garantir_particoes');
SELECT throws_ok($$SELECT audit.particao_default_com_linhas()$$, '42501', NULL, 'S1: erp_app nao executa particao_default_com_linhas');

-- ---- S5: contexto coerente com a sessao
SELECT pg_temp.ctx(1, NULL, 'api');
SELECT throws_ok($$UPDATE erp.usuarios SET nome='Sistema' WHERE id=1$$, 'CT009', NULL, 'S5: erp_app sem app.ip => CT009');
SELECT pg_temp.ctx(1, '10.0.0.1', 'migracao');
SELECT throws_ok($$UPDATE erp.usuarios SET nome='Sistema' WHERE id=1$$, 'CT009', NULL, 'S5: origem migracao para quem nao e erp_owner => CT009');
SELECT pg_temp.ctx(1, '10.0.0.1', 'job');
SELECT throws_ok($$UPDATE erp.usuarios SET nome='Sistema' WHERE id=1$$, 'CT009', NULL, 'S5: origem job para quem nao e erp_job => CT009');
SELECT pg_temp.ctx(1);
SELECT set_config('app.user_agent', repeat('x', 900), true);
UPDATE erp.usuarios SET nome='Sistema ' WHERE id=1;
SELECT is((SELECT length(user_agent) FROM audit.audit_logs WHERE tabela='usuarios' AND registro_id='1' ORDER BY id DESC LIMIT 1), 512, 'S5: user_agent truncado em 512 caracteres');

-- ---- S6: eventos
SELECT throws_ok($$SELECT audit._registrar_evento('LOGIN_FALHA','usuarios','1','{}')$$, '42501', NULL, 'S6: funcao interna de eventos sem EXECUTE para a aplicacao');
SELECT throws_ok($$SELECT audit.registrar_evento('FECHAMENTO','fechamentos_mensais','1','{}')$$, 'CT005', NULL, 'S6: FECHAMENTO e reservado');
SELECT throws_ok($$SELECT audit.registrar_evento('QUALQUER_COISA','usuarios','1','{}')$$, 'CT005', NULL, 'S6: evento fora da lista de permitidos');
SELECT lives_ok($$SELECT audit.registrar_evento('TOKEN_REUSO_DETECTADO','usuarios','1','{"familia":"x"}')$$, 'S6: evento permitido');
SELECT throws_ok($$SELECT audit.registrar_evento('EXPORTACAO', repeat('t',64), '1', '{}')$$, 'CT005', NULL, 'S6: tabela > 63 caracteres');
SELECT throws_ok($$SELECT audit.registrar_evento('EXPORTACAO', 't', repeat('9',201), '{}')$$, 'CT005', NULL, 'S6: registro_id > 200 caracteres');
SELECT throws_ok($$SELECT audit.registrar_evento('EXPORTACAO', 't', '1', jsonb_build_object('x', repeat('y', 20000)))$$, 'CT005', NULL, 'S6: dados > 16 KB');

SELECT * FROM finish();
ROLLBACK;

-- 0013_permissoes.sql  --  erp_owner  --  matriz de privilegios (ultima migracao do conjunto atual).
-- Pools/roles de grupo (todos NOLOGIN; os logins sao membros, criados fora das migracoes):
--   erp_app    : API de negocio. SELECT em erp; INSERT por COLUNA (sem a coluna identidade "id": OVERRIDING SYSTEM VALUE impossivel);
--                UPDATE de tabela inteira nas tabelas mutaveis; SEM DELETE; tabelas INSERT-ONLY sem UPDATE; fechamentos_* e
--                plano_contas_tipos somente SELECT. usuarios: NENHUM INSERT e UPDATE apenas de nome, tentativas_login_falhas,
--                bloqueado_ate, ultimo_login_em, metadata (perfil/ativo/senha_hash/email NAO sao graváveis por erp_app).
--                usuarios_*_acesso: somente SELECT. sessoes_refresh: INSERT + UPDATE de revogado_em/motivo_revogacao/substituido_por.
--   erp_admin  : pool SEPARADO (admin e autenticacao): INSERT/UPDATE por coluna em usuarios (perfil, ativo, motivo_inativacao,
--                senha_hash, email, centro_custo_id, ...) e INSERT/DELETE em usuarios_*_acesso; SELECT em erp.
--   erp_job    : jobs: EXECUTE de audit.selar/verificar_selos/garantir_particoes/particao_default_com_linhas; unico com DELETE em sessoes_refresh.
--   erp_leitura: SELECT explicito por tabela (sem sessoes_refresh e sem usuarios.senha_hash); nenhum acesso a audit.
-- Governanca: PUBLIC nao tem acesso a nada (REVOKE em 0000/0001). Tabelas novas herdam SELECT de erp_app/erp_admin por ALTER DEFAULT
-- PRIVILEGES (erp_leitura NAO: concede-se por tabela); INSERT/UPDATE/DELETE de tabelas novas devem ser concedidos na migracao que as cria.
-- Sem USAGE em sequences: colunas identidade nao exigem; audit_logs_id_seq e usada apenas por funcoes SECURITY DEFINER.

DO $$
DECLARE
  r record;
  v_cols text;
  v_insert_only text[] := ARRAY['lancamentos_liquidacoes','transferencias','extratos_importacoes'];
  v_somente_leitura_app text[] := ARRAY['plano_contas_tipos','fechamentos_mensais','fechamentos_saldos_competencia','fechamentos_saldos_caixa'];
  v_link text[] := ARRAY['usuarios_unidades_acesso','usuarios_centros_custo_acesso'];
BEGIN
  FOR r IN SELECT c.oid, c.relname FROM pg_class c WHERE c.relnamespace = 'erp'::regnamespace AND c.relkind IN ('r','p') LOOP
    -- colunas insertaveis: todas exceto identidade (id GENERATED ALWAYS) e colunas geradas
    SELECT string_agg(quote_ident(a.attname), ', ' ORDER BY a.attnum) INTO v_cols FROM pg_attribute a
     WHERE a.attrelid = r.oid AND a.attnum > 0 AND NOT a.attisdropped AND a.attidentity = '' AND a.attgenerated = '';

    EXECUTE format('GRANT SELECT ON erp.%I TO erp_app, erp_admin', r.relname);
    IF r.relname = ANY (v_somente_leitura_app) THEN
      NULL;                                                                               -- somente SELECT
    ELSIF r.relname = 'usuarios' THEN
      EXECUTE 'GRANT UPDATE (nome, tentativas_login_falhas, bloqueado_ate, ultimo_login_em, metadata) ON erp.usuarios TO erp_app';
      EXECUTE 'GRANT INSERT (nome, email, senha_hash, perfil, centro_custo_id, ativo, metadata) ON erp.usuarios TO erp_admin';
      EXECUTE 'GRANT UPDATE (perfil, ativo, motivo_inativacao, senha_hash, email, centro_custo_id) ON erp.usuarios TO erp_admin';
    ELSIF r.relname = ANY (v_link) THEN
      EXECUTE format('GRANT INSERT (%s) ON erp.%I TO erp_admin', v_cols, r.relname);
      EXECUTE format('GRANT DELETE ON erp.%I TO erp_admin', r.relname);
    ELSIF r.relname = 'sessoes_refresh' THEN
      EXECUTE 'GRANT INSERT (' || v_cols || ') ON erp.sessoes_refresh TO erp_app';
      EXECUTE 'GRANT UPDATE (revogado_em, motivo_revogacao, substituido_por) ON erp.sessoes_refresh TO erp_app, erp_admin';
      EXECUTE 'GRANT SELECT, DELETE ON erp.sessoes_refresh TO erp_job';
    ELSIF r.relname = ANY (v_insert_only) THEN
      EXECUTE format('GRANT INSERT (%s) ON erp.%I TO erp_app', v_cols, r.relname);
    ELSE
      EXECUTE format('GRANT INSERT (%s) ON erp.%I TO erp_app', v_cols, r.relname);
      EXECUTE format('GRANT UPDATE ON erp.%I TO erp_app', r.relname);
    END IF;
    IF r.relname <> 'sessoes_refresh' AND r.relname <> 'usuarios' THEN
      EXECUTE format('GRANT SELECT ON erp.%I TO erp_leitura', r.relname);   -- explicito por tabela (nao ha default privilege para erp_leitura)
    END IF;
  END LOOP;
END $$;
-- (erp_admin le sessoes_refresh: revogar sessoes de usuario inativado.) erp_leitura nunca le o hash de senha:
GRANT SELECT (id, nome, email, perfil, centro_custo_id, ativo, motivo_inativacao, inativado_em, inativado_por,
              tentativas_login_falhas, bloqueado_ate, ultimo_login_em, senha_alterada_em, metadata,
              criado_em, criado_por, atualizado_em, atualizado_por, versao) ON erp.usuarios TO erp_leitura;

ALTER DEFAULT PRIVILEGES FOR ROLE erp_owner IN SCHEMA erp GRANT SELECT ON TABLES TO erp_app, erp_admin;

-- audit: leitura para a API (tela de trilha); escrita somente por funcoes SECURITY DEFINER
GRANT SELECT ON audit.audit_logs, audit.selos TO erp_app;
GRANT EXECUTE ON FUNCTION audit.registrar_evento(text,text,text,jsonb) TO erp_app, erp_admin, erp_job;     -- lista de eventos permitidos
-- manutencao (selos, particoes): SOMENTE erp_job. audit._registrar_evento: somente o dono (sem GRANT).
GRANT EXECUTE ON FUNCTION audit.selar(), audit.verificar_selos(), audit.garantir_particoes(int), audit.particao_default_com_linhas() TO erp_job;

-- funcoes: helper de migracao nao e para a aplicacao; fechar_mes so erp_app (nao erp_leitura); lock exclusivo so o dono
REVOKE EXECUTE ON FUNCTION erp.anexar_padrao(regclass,text,text,text,text,boolean) FROM erp_app, erp_admin, erp_job;
REVOKE EXECUTE ON FUNCTION erp.travar_periodo_exclusivo(bigint) FROM erp_app, erp_admin, erp_job;
REVOKE EXECUTE ON FUNCTION erp.fechar_mes(bigint,date,text) FROM erp_admin, erp_job;
DO $$
DECLARE f text;
BEGIN
  FOREACH f IN ARRAY ARRAY['erp.empresa_da_unidade(bigint)','erp.periodo_fechado(bigint,date)','erp.hoje()','erp.analisar_orcamento(bigint,bigint,bigint,date,numeric,bigint)'] LOOP
    IF to_regprocedure(f) IS NOT NULL THEN EXECUTE format('GRANT EXECUTE ON FUNCTION %s TO erp_leitura', f); END IF;
  END LOOP;
END $$;

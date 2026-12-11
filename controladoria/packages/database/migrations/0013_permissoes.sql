-- 0013_permissoes.sql  --  erp_owner  --  matriz de privilegios (ultima migracao do conjunto atual).
-- erp_app    : SELECT/INSERT/UPDATE nas tabelas erp, SEM DELETE (excecoes: usuarios_unidades_acesso, usuarios_centros_custo_acesso,
--              sessoes_refresh); tabelas INSERT-ONLY (liquidacoes, transferencias, extratos_importacoes) sem UPDATE;
--              fechamentos_* e plano_contas_tipos somente SELECT; audit somente SELECT (escrita so por funcoes SECURITY DEFINER).
-- erp_leitura: SELECT em erp (sem sessoes_refresh e sem usuarios.senha_hash); nenhum acesso a audit.
-- Governanca: PUBLIC nao tem acesso a nada (REVOKE em 0000/0001). Tabelas novas herdam SELECT por ALTER DEFAULT PRIVILEGES;
-- INSERT/UPDATE/DELETE de tabelas novas devem ser concedidos explicitamente na migracao que as cria.

DO $$
DECLARE
  r record;
  v_insert_only text[] := ARRAY['lancamentos_liquidacoes','transferencias','extratos_importacoes'];
  v_somente_leitura_app text[] := ARRAY['plano_contas_tipos','fechamentos_mensais','fechamentos_saldos_competencia','fechamentos_saldos_caixa'];
  v_link text[] := ARRAY['usuarios_unidades_acesso','usuarios_centros_custo_acesso'];
BEGIN
  FOR r IN SELECT c.relname FROM pg_class c WHERE c.relnamespace = 'erp'::regnamespace AND c.relkind IN ('r','p') LOOP
    IF r.relname = ANY (v_somente_leitura_app) THEN
      EXECUTE format('GRANT SELECT ON erp.%I TO erp_app', r.relname);
    ELSIF r.relname = ANY (v_insert_only) THEN
      EXECUTE format('GRANT SELECT, INSERT ON erp.%I TO erp_app', r.relname);
    ELSIF r.relname = ANY (v_link) THEN
      EXECUTE format('GRANT SELECT, INSERT, DELETE ON erp.%I TO erp_app', r.relname);
    ELSIF r.relname = 'sessoes_refresh' THEN
      EXECUTE format('GRANT SELECT, INSERT, UPDATE, DELETE ON erp.%I TO erp_app', r.relname);
    ELSE
      EXECUTE format('GRANT SELECT, INSERT, UPDATE ON erp.%I TO erp_app', r.relname);
    END IF;
    IF r.relname <> 'sessoes_refresh' AND r.relname <> 'usuarios' THEN
      EXECUTE format('GRANT SELECT ON erp.%I TO erp_leitura', r.relname);
    END IF;
  END LOOP;
END $$;
-- erp_leitura nunca le o hash de senha
GRANT SELECT (id, nome, email, perfil, centro_custo_id, ativo, motivo_inativacao, inativado_em, inativado_por,
              tentativas_login_falhas, bloqueado_ate, ultimo_login_em, senha_alterada_em, metadata,
              criado_em, criado_por, atualizado_em, atualizado_por, versao) ON erp.usuarios TO erp_leitura;

GRANT USAGE ON ALL SEQUENCES IN SCHEMA erp TO erp_app;
ALTER DEFAULT PRIVILEGES FOR ROLE erp_owner IN SCHEMA erp GRANT SELECT ON TABLES TO erp_app, erp_leitura;
ALTER DEFAULT PRIVILEGES FOR ROLE erp_owner IN SCHEMA erp GRANT USAGE ON SEQUENCES TO erp_app;

-- audit: leitura para a API (tela de trilha); escrita somente por funcoes SECURITY DEFINER
GRANT SELECT ON audit.audit_logs, audit.selos TO erp_app;
GRANT EXECUTE ON FUNCTION audit.registrar_evento(text,text,text,jsonb), audit.selar(), audit.verificar_selos(),
                          audit.garantir_particoes(int), audit.particao_default_com_linhas() TO erp_app;

-- funcoes: helper de migracao nao e para a aplicacao; fechar_mes so erp_app (nao erp_leitura)
REVOKE EXECUTE ON FUNCTION erp.anexar_padrao(regclass,text,text,text,text,boolean) FROM erp_app;
DO $$
DECLARE f text;
BEGIN
  FOREACH f IN ARRAY ARRAY['erp.empresa_da_unidade(bigint)','erp.periodo_fechado(bigint,date)','erp.analisar_orcamento(bigint,bigint,bigint,date,numeric,bigint)'] LOOP
    IF to_regprocedure(f) IS NOT NULL THEN EXECUTE format('GRANT EXECUTE ON FUNCTION %s TO erp_leitura', f); END IF;
  END LOOP;
END $$;

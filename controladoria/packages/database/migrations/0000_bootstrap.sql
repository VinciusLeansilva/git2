-- 0000_bootstrap.sql  --  EXECUTADO PELO ROLE "DBA" (CREATEROLE, NAO superusuario, dono do banco).
-- Provedores gerenciados nao fornecem superusuario: este arquivo usa apenas CREATEROLE + posse do banco.
-- Cria: roles de grupo, schema de extensoes, schemas erp/audit (dono erp_owner), defaults do banco.
-- Roles de LOGIN (migrador, API, leitura) sao criados fora das migracoes (ver docs/modelo-dados.md).

-- PG16: o criador de um role recebe ADMIN, mas SET/INHERIT somente com createrole_self_grant.
SET createrole_self_grant = 'set, inherit';

DO $$
BEGIN
  IF NOT EXISTS (SELECT 1 FROM pg_roles WHERE rolname = 'erp_owner')   THEN CREATE ROLE erp_owner   NOLOGIN NOSUPERUSER NOCREATEDB NOCREATEROLE; END IF;
  IF NOT EXISTS (SELECT 1 FROM pg_roles WHERE rolname = 'erp_app')     THEN CREATE ROLE erp_app     NOLOGIN NOSUPERUSER NOCREATEDB NOCREATEROLE; END IF;
  IF NOT EXISTS (SELECT 1 FROM pg_roles WHERE rolname = 'erp_leitura') THEN CREATE ROLE erp_leitura NOLOGIN NOSUPERUSER NOCREATEDB NOCREATEROLE; END IF;
  -- erp_job: jobs de manutencao (selos de auditoria, particoes, expurgo de sessoes). erp_admin: pool SEPARADO da API para
  -- administracao de usuarios/acessos (unico com INSERT/UPDATE de perfil, senha, ativo). Logins ficam em grupos distintos.
  IF NOT EXISTS (SELECT 1 FROM pg_roles WHERE rolname = 'erp_job')     THEN CREATE ROLE erp_job     NOLOGIN NOSUPERUSER NOCREATEDB NOCREATEROLE; END IF;
  IF NOT EXISTS (SELECT 1 FROM pg_roles WHERE rolname = 'erp_admin')   THEN CREATE ROLE erp_admin   NOLOGIN NOSUPERUSER NOCREATEDB NOCREATEROLE; END IF;
END $$;

-- Banco fechado para PUBLIC; somente os roles de grupo conectam.
DO $$ BEGIN EXECUTE format('REVOKE ALL ON DATABASE %I FROM PUBLIC', current_database()); END $$;
DO $$ BEGIN EXECUTE format('GRANT CONNECT, TEMPORARY ON DATABASE %I TO erp_owner, erp_app, erp_leitura, erp_job, erp_admin', current_database()); END $$;
-- Nenhum role alem do dono pode criar objetos em public (que fica apenas com schema_migrations).
REVOKE CREATE ON SCHEMA public FROM PUBLIC;
REVOKE USAGE  ON SCHEMA public FROM PUBLIC;
GRANT USAGE ON SCHEMA public TO erp_owner;

-- Extensoes (todas "trusted": o dono do banco pode cria-las). Ficam no schema "ext".
-- Decisao de search_path: as funcoes do ERP fixam "pg_catalog, ext, pg_temp" e qualificam erp.* / audit.*;
-- o banco todo usa "erp, ext" para que operadores de citext/ltree sejam encontrados (citext = citext
-- case-insensitive) em qualquer sessao da API.
CREATE SCHEMA IF NOT EXISTS ext;
CREATE EXTENSION IF NOT EXISTS citext   SCHEMA ext;
CREATE EXTENSION IF NOT EXISTS ltree    SCHEMA ext;
CREATE EXTENSION IF NOT EXISTS pgcrypto SCHEMA ext;
ALTER SCHEMA ext OWNER TO erp_owner;      -- apos instalar: somente erp_owner tem CREATE em ext
GRANT USAGE ON SCHEMA ext TO erp_owner, erp_app, erp_leitura, erp_job, erp_admin;

CREATE SCHEMA erp   AUTHORIZATION erp_owner;
CREATE SCHEMA audit AUTHORIZATION erp_owner;
COMMENT ON SCHEMA erp   IS 'Dados de negocio do ERP de Controladoria.';
COMMENT ON SCHEMA audit IS 'Trilha de auditoria append-only (particionada) e selos de integridade.';
COMMENT ON SCHEMA ext   IS 'Extensoes (citext, ltree, pgcrypto). Somente erp_owner pode criar objetos aqui.';

DO $$ BEGIN EXECUTE format('ALTER DATABASE %I SET search_path = erp, ext', current_database()); END $$;

-- S7: o dba (CREATEROLE) precisou de SET/INHERIT nos roles de grupo apenas para criar schemas/transferir donos acima.
-- Depois do bootstrap ele mantem somente ADMIN (criar logins e vincular membros); nao pode virar erp_owner nem herdar privilegios.
-- A credencial do migrador EQUIVALE a erp_owner (dono de todos os objetos): manter OFFLINE, usada apenas por migrate.sh.
DO $$
DECLARE r text;
BEGIN
  FOREACH r IN ARRAY ARRAY['erp_owner','erp_app','erp_leitura','erp_job','erp_admin'] LOOP
    EXECUTE format('REVOKE SET OPTION FOR %I FROM %I', r, current_user);
    EXECUTE format('REVOKE INHERIT OPTION FOR %I FROM %I', r, current_user);
  END LOOP;
END $$;

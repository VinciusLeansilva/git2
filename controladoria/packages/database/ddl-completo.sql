-- ============================================================================================================
-- Controladoria v2 -- DDL COMPLETO (PostgreSQL 16)
-- Gerado em: 2026-12-12T13:52:35Z por scripts/gerar-ddl-completo.sh (nao edite: edite migrations/ e regenere).
-- Para APLICAR use scripts/migrate.sh (registra checksum, uma transacao por arquivo, role correto por arquivo).
-- Quem executa cada parte:
--   0000_bootstrap.sql ........ role DBA (LOGIN CREATEROLE, NAO superusuario, dono do banco)
--   0001..NNNN ................ login membro de erp_owner, apos SET ROLE erp_owner (todo objeto fica com dono erp_owner)
--   seeds/*.sql ............... idem erp_owner; contexto de auditoria: app.usuario_id=1, app.origem='migracao'
--   Aplicacao em runtime ...... login membro de erp_app (e erp_admin p/ gestao de usuarios; erp_job p/ selar/particoes); leitura: erp_leitura; scripts/hardening-superusuario.sql e opcional (superusuario)
-- ============================================================================================================

-- ############################################################################################################
-- ## 0000_bootstrap.sql   [executa como: role DBA (CREATEROLE, sem superusuario)]
-- ############################################################################################################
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

-- ############################################################################################################
-- ## 0001_fundacao.sql   [executa como: erp_owner (SET ROLE erp_owner)]
-- ############################################################################################################
-- 0001_fundacao.sql  --  erp_owner  --  privilegios padrao, dominios, enums, erros CT, contexto, validadores,
-- funcoes de gatilho genericas (identidade, soft delete, inativacao).
--
-- Convencao de search_path: toda funcao plpgsql/SECURITY DEFINER fixa "pg_catalog, ext, pg_temp" e qualifica erp.*/audit.*.
-- (ext contem citext/ltree; nenhum role alem de erp_owner pode criar objetos em erp/audit/ext.)
--
-- ENUMs: somente conjuntos estaveis. Qualquer "ALTER TYPE ... ADD VALUE" futuro vai em migracao PROPRIA (um arquivo so
-- com o ALTER TYPE), pois o valor novo nao pode ser usado na mesma transacao em que e criado.

ALTER DEFAULT PRIVILEGES FOR ROLE erp_owner REVOKE EXECUTE ON FUNCTIONS FROM PUBLIC;
-- Funcoes novas em erp: executaveis por erp_app (invoker precisa de EXECUTE nas funcoes chamadas por gatilhos);
-- 0013_permissoes revoga o que for sensivel (ex.: erp.anexar_padrao). Em audit, EXECUTE e concedido explicitamente.
ALTER DEFAULT PRIVILEGES FOR ROLE erp_owner IN SCHEMA erp GRANT EXECUTE ON FUNCTIONS TO erp_app, erp_admin, erp_job;
REVOKE ALL ON SCHEMA erp, audit FROM PUBLIC;
GRANT USAGE ON SCHEMA erp, audit TO erp_app, erp_admin, erp_job;
GRANT USAGE ON SCHEMA erp TO erp_leitura;      -- erp_leitura NAO enxerga o schema audit (IP/dados pessoais)

-- ---------------------------------------------------------------- ENUMs
CREATE TYPE erp.perfil_usuario        AS ENUM ('ADMINISTRADOR','CONTROLLER','GESTOR_AREA','VISUALIZADOR');
CREATE TYPE erp.tipo_unidade          AS ENUM ('GRUPO','EMPRESA','FILIAL','UNIDADE_NEGOCIO');
CREATE TYPE erp.tipo_lancamento       AS ENUM ('PAGAR','RECEBER');
CREATE TYPE erp.status_lancamento     AS ENUM ('ABERTO','PARCIAL','LIQUIDADO','EFETIVADO','ESTORNADO','CANCELADO');
CREATE TYPE erp.origem_lancamento     AS ENUM ('MANUAL','SOLICITACAO','ESTORNO','JUROS','MULTA','DESCONTO','TARIFA_BANCARIA','IMPORTACAO','RECLASSIFICACAO');
CREATE TYPE erp.tipo_rateio           AS ENUM ('PERCENTUAL','VALOR');
CREATE TYPE erp.forma_liquidacao      AS ENUM ('BANCARIA','ABATIMENTO');
CREATE TYPE erp.tipo_conta_bancaria   AS ENUM ('CORRENTE','POUPANCA','APLICACAO','CAIXA');
CREATE TYPE erp.tipo_parceiro         AS ENUM ('CLIENTE','FORNECEDOR','AMBOS');
CREATE TYPE erp.tipo_orcamento        AS ENUM ('BUDGET','FORECAST');
CREATE TYPE erp.status_orcamento      AS ENUM ('RASCUNHO','EM_APROVACAO','APROVADO','SUBSTITUIDO','CANCELADO');
CREATE TYPE erp.status_aprovacao_cc   AS ENUM ('PENDENTE','APROVADO','REJEITADO');
CREATE TYPE erp.modo_controle         AS ENUM ('ALERTA','BLOQUEIO');
CREATE TYPE erp.base_apuracao         AS ENUM ('MENSAL','ACUMULADO_ANO');
CREATE TYPE erp.status_solicitacao    AS ENUM ('RASCUNHO','PENDENTE','APROVADA','REJEITADA','CANCELADA','EFETIVADA');
CREATE TYPE erp.formato_extrato       AS ENUM ('OFX','CSV');
CREATE TYPE erp.status_transacao_extrato AS ENUM ('PENDENTE','CONCILIADO','IGNORADO');
CREATE TYPE erp.grupo_dfc             AS ENUM ('OPERACIONAL','INVESTIMENTO','FINANCIAMENTO');
CREATE TYPE erp.natureza_conta        AS ENUM ('RECEITA','DESPESA');
CREATE TYPE erp.comportamento_custo   AS ENUM ('VARIAVEL','FIXO');

-- ---------------------------------------------------------------- funcoes de erro e contexto
-- Fuso de NEGOCIO: toda regra baseada em "hoje" usa America/Sao_Paulo (nao o fuso da sessao nem current_date do servidor).
CREATE FUNCTION erp.hoje() RETURNS date
LANGUAGE sql STABLE SET search_path = pg_catalog, pg_temp AS
$$ SELECT (now() AT TIME ZONE 'America/Sao_Paulo')::date $$;
COMMENT ON FUNCTION erp.hoje() IS 'Data corrente no fuso de negocio (America/Sao_Paulo). Usar no lugar de current_date em regras de periodo.';

CREATE FUNCTION erp.levantar(p_codigo text, p_mensagem text, p_detalhe jsonb DEFAULT '{}'::jsonb) RETURNS void
LANGUAGE plpgsql SET search_path = pg_catalog, ext, pg_temp AS $$
BEGIN
  RAISE EXCEPTION USING ERRCODE = p_codigo, MESSAGE = p_mensagem, DETAIL = p_detalhe::text;
END $$;
COMMENT ON FUNCTION erp.levantar(text,text,jsonb) IS
 'Levanta erro com SQLSTATE da classe CT (CT001 PERIODO_FECHADO, CT002 RATEIO_INVALIDO, CT003 IMUTAVEL, CT004 ORCAMENTO_BLOQUEADO, CT005 ESTADO_INVALIDO, CT006 FECHAMENTO_OCUPADO, CT007 HIERARQUIA_INVALIDA, CT008 CONCILIACAO_INVALIDA, CT009 CONTEXTO_AUSENTE); DETAIL = JSON legivel por maquina.';

CREATE FUNCTION erp.contexto_usuario_id() RETURNS bigint
LANGUAGE plpgsql STABLE SET search_path = pg_catalog, ext, pg_temp AS $$
BEGIN
  RETURN nullif(current_setting('app.usuario_id', true), '')::bigint;
EXCEPTION WHEN invalid_text_representation OR numeric_value_out_of_range THEN
  RETURN NULL;
END $$;
COMMENT ON FUNCTION erp.contexto_usuario_id() IS 'Usuario do contexto da transacao (set_config app.usuario_id); NULL se ausente/invalido.';

CREATE FUNCTION erp.contexto_exigir() RETURNS bigint
LANGUAGE plpgsql STABLE SET search_path = pg_catalog, ext, pg_temp AS $$
DECLARE v bigint := erp.contexto_usuario_id();
BEGIN
  IF v IS NULL THEN
    PERFORM erp.levantar('CT009', 'Contexto de auditoria ausente: app.usuario_id nao definido na transacao.',
                         jsonb_build_object('campo','app.usuario_id'));
  END IF;
  RETURN v;
END $$;

CREATE FUNCTION erp.motivo_valido(p_motivo text) RETURNS boolean
LANGUAGE sql IMMUTABLE SET search_path = pg_catalog, pg_temp AS
$$ SELECT p_motivo IS NOT NULL AND length(btrim(p_motivo)) >= 10 $$;
COMMENT ON FUNCTION erp.motivo_valido(text) IS 'Regra unica de justificativa: >= 10 caracteres apos btrim. Usada em todos os CHECKs de motivo.';

-- ---------------------------------------------------------------- validadores de documento
CREATE FUNCTION erp.cnpj_valido(p text) RETURNS boolean
LANGUAGE plpgsql IMMUTABLE STRICT SET search_path = pg_catalog, pg_temp AS $$
DECLARE
  w1 int[] := ARRAY[5,4,3,2,9,8,7,6,5,4,3,2];
  w2 int[] := ARRAY[6,5,4,3,2,9,8,7,6,5,4,3,2];
  s int; i int; d1 int; d2 int;
BEGIN
  IF p IS NULL OR p !~ '^\d{14}$' OR p ~ '^(\d)\1{13}$' THEN RETURN false; END IF;
  s := 0; FOR i IN 1..12 LOOP s := s + substr(p,i,1)::int * w1[i]; END LOOP;
  d1 := CASE WHEN s % 11 < 2 THEN 0 ELSE 11 - s % 11 END;
  s := 0; FOR i IN 1..13 LOOP s := s + substr(p,i,1)::int * w2[i]; END LOOP;
  d2 := CASE WHEN s % 11 < 2 THEN 0 ELSE 11 - s % 11 END;
  RETURN d1 = substr(p,13,1)::int AND d2 = substr(p,14,1)::int;
END $$;

CREATE FUNCTION erp.cpf_valido(p text) RETURNS boolean
LANGUAGE plpgsql IMMUTABLE STRICT SET search_path = pg_catalog, pg_temp AS $$
DECLARE s int; i int; d1 int; d2 int;
BEGIN
  IF p IS NULL OR p !~ '^\d{11}$' OR p ~ '^(\d)\1{10}$' THEN RETURN false; END IF;
  s := 0; FOR i IN 1..9 LOOP s := s + substr(p,i,1)::int * (11 - i); END LOOP;
  d1 := CASE WHEN s % 11 < 2 THEN 0 ELSE 11 - s % 11 END;
  s := 0; FOR i IN 1..10 LOOP s := s + substr(p,i,1)::int * (12 - i); END LOOP;
  d2 := CASE WHEN s % 11 < 2 THEN 0 ELSE 11 - s % 11 END;
  RETURN d1 = substr(p,10,1)::int AND d2 = substr(p,11,1)::int;
END $$;

-- ---------------------------------------------------------------- dominios
-- Dinheiro: numeric(15,2) (nunca float/money). numeric(15,2) ARREDONDA silenciosamente a 3a casa: a API valida <= 2 casas.
CREATE DOMAIN erp.dinheiro             AS numeric(15,2);
CREATE DOMAIN erp.dinheiro_positivo    AS numeric(15,2) CONSTRAINT ck_dinheiro_positivo    CHECK (VALUE > 0);
CREATE DOMAIN erp.dinheiro_nao_negativo AS numeric(15,2) CONSTRAINT ck_dinheiro_nao_negativo CHECK (VALUE >= 0);
CREATE DOMAIN erp.percentual           AS numeric(9,6)  CONSTRAINT ck_percentual CHECK (VALUE > 0 AND VALUE <= 100);
CREATE DOMAIN erp.competencia          AS date          CONSTRAINT ck_competencia_dia1 CHECK (EXTRACT(DAY FROM VALUE) = 1);
CREATE DOMAIN erp.cnpj                 AS char(14)      CONSTRAINT ck_cnpj CHECK (VALUE ~ '^\d{14}$' AND erp.cnpj_valido(VALUE));

-- ---------------------------------------------------------------- gatilhos genericos
-- Nomes fixos (ordem alfabetica define a ordem de disparo): a10 identidade INSERT, a11 mutavel INSERT, a15 inativacao,
-- a20 identidade UPDATE, a30 sem DELETE, a31 sem TRUNCATE, b*/c* especificos da tabela, z90 auditoria.
CREATE FUNCTION erp.tg_identidade_ins() RETURNS trigger
LANGUAGE plpgsql SET search_path = pg_catalog, ext, pg_temp AS $$
BEGIN  -- criado_em/criado_por NAO podem ser forjados: valores enviados sao ignorados
  NEW.criado_em  := now();
  NEW.criado_por := erp.contexto_exigir();
  RETURN NEW;
END $$;

CREATE FUNCTION erp.tg_mutavel_ins() RETURNS trigger
LANGUAGE plpgsql SET search_path = pg_catalog, ext, pg_temp AS $$
BEGIN
  NEW.atualizado_em := NULL; NEW.atualizado_por := NULL; NEW.versao := 1;
  RETURN NEW;
END $$;

CREATE FUNCTION erp.tg_identidade_upd() RETURNS trigger
LANGUAGE plpgsql SET search_path = pg_catalog, ext, pg_temp AS $$
BEGIN
  IF NEW.criado_em IS DISTINCT FROM OLD.criado_em OR NEW.criado_por IS DISTINCT FROM OLD.criado_por THEN
    PERFORM erp.levantar('CT003','criado_em/criado_por sao imutaveis.',
      jsonb_build_object('tabela',TG_TABLE_NAME));
  END IF;
  NEW.atualizado_em  := now();
  NEW.atualizado_por := erp.contexto_exigir();
  NEW.versao         := OLD.versao + 1;   -- bloqueio otimista: a API faz UPDATE ... WHERE id=$1 AND versao=$2
  RETURN NEW;
END $$;

CREATE FUNCTION erp.tg_sem_delete() RETURNS trigger
LANGUAGE plpgsql SET search_path = pg_catalog, ext, pg_temp AS $$
BEGIN
  PERFORM erp.levantar('CT003', format('Exclusao fisica proibida em %s: cancele/inative com justificativa.', TG_TABLE_NAME),
    jsonb_build_object('tabela',TG_TABLE_NAME,'operacao','DELETE'));
  RETURN NULL;
END $$;

CREATE FUNCTION erp.tg_sem_truncate() RETURNS trigger
LANGUAGE plpgsql SET search_path = pg_catalog, ext, pg_temp AS $$
BEGIN
  PERFORM erp.levantar('CT003', format('TRUNCATE proibido em %s.', TG_TABLE_NAME), jsonb_build_object('tabela',TG_TABLE_NAME));
  RETURN NULL;
END $$;

CREATE FUNCTION erp.tg_somente_insercao() RETURNS trigger
LANGUAGE plpgsql SET search_path = pg_catalog, ext, pg_temp AS $$
BEGIN
  PERFORM erp.levantar('CT003', format('%s e somente-insercao: UPDATE proibido (use um registro de estorno/reversao).', TG_TABLE_NAME),
    jsonb_build_object('tabela',TG_TABLE_NAME,'operacao','UPDATE'));
  RETURN NULL;
END $$;

-- Exclusao logica de cadastros: ativo <=> (motivo_inativacao, inativado_em, inativado_por) todos NULL.
CREATE FUNCTION erp.tg_inativacao() RETURNS trigger
LANGUAGE plpgsql SET search_path = pg_catalog, ext, pg_temp AS $$
BEGIN
  IF TG_OP = 'INSERT' THEN
    IF NOT NEW.ativo THEN
      PERFORM erp.levantar('CT005','Registro deve ser criado ativo; inative depois, com justificativa.',jsonb_build_object('tabela',TG_TABLE_NAME));
    END IF;
    NEW.motivo_inativacao := NULL; NEW.inativado_em := NULL; NEW.inativado_por := NULL;
  ELSIF OLD.ativo AND NOT NEW.ativo THEN
    IF NOT erp.motivo_valido(NEW.motivo_inativacao) THEN
      PERFORM erp.levantar('CT005','Inativacao exige justificativa de pelo menos 10 caracteres.',jsonb_build_object('tabela',TG_TABLE_NAME,'id',to_jsonb(OLD)->'id'));
    END IF;
    NEW.inativado_em := now(); NEW.inativado_por := erp.contexto_exigir();   -- nao forjavel
  ELSIF NOT OLD.ativo AND NEW.ativo THEN
    NEW.motivo_inativacao := NULL; NEW.inativado_em := NULL; NEW.inativado_por := NULL;  -- historico fica em audit_logs
  ELSIF NOT NEW.ativo THEN      -- continua inativo: campos congelados
    NEW.motivo_inativacao := OLD.motivo_inativacao; NEW.inativado_em := OLD.inativado_em; NEW.inativado_por := OLD.inativado_por;
  ELSE
    NEW.motivo_inativacao := NULL; NEW.inativado_em := NULL; NEW.inativado_por := NULL;
  END IF;
  RETURN NEW;
END $$;

-- ############################################################################################################
-- ## 0002_auditoria.sql   [executa como: erp_owner (SET ROLE erp_owner)]
-- ############################################################################################################
-- 0002_auditoria.sql  --  erp_owner  --  schema audit: trilha append-only particionada, eventos, selos por xid8, helper de gatilhos.
-- Escrita na auditoria ocorre SOMENTE via gatilho/funcoes SECURITY DEFINER (dono erp_owner); erp_app/erp_leitura nao tem
-- INSERT/UPDATE/DELETE/TRUNCATE. erp_leitura nao tem acesso algum ao schema audit (IP e dados pessoais).

CREATE TYPE audit.acao AS ENUM ('INSERT','UPDATE','DELETE','CANCELAMENTO','ESTORNO','INATIVACAO','REATIVACAO','EVENTO');

-- PG16 nao suporta IDENTITY em tabela particionada: sequence explicita no DEFAULT.
CREATE SEQUENCE audit.audit_logs_id_seq;

CREATE TABLE audit.audit_logs (
  id               bigint      NOT NULL DEFAULT nextval('audit.audit_logs_id_seq'),
  criado_em        timestamptz NOT NULL DEFAULT now(),
  tabela           text        NOT NULL,
  registro_id      text        NOT NULL,
  acao             audit.acao  NOT NULL,
  evento           varchar(60),
  dados_anteriores jsonb,
  dados_novos      jsonb,
  campos_alterados text[],
  usuario_id       bigint      NOT NULL,   -- sem FK de proposito: a trilha nao pode bloquear/ser bloqueada por cadastros
  ip               inet,
  user_agent       text,
  request_id       uuid,
  origem           text        NOT NULL,
  txid             xid8        NOT NULL DEFAULT pg_current_xact_id(),
  PRIMARY KEY (id, criado_em),
  CONSTRAINT ck_audit_origem CHECK (origem IN ('api','job','migracao')),
  CONSTRAINT ck_audit_evento CHECK ((acao = 'EVENTO') = (evento IS NOT NULL))
) PARTITION BY RANGE (criado_em);
ALTER SEQUENCE audit.audit_logs_id_seq OWNED BY audit.audit_logs.id;
COMMENT ON TABLE audit.audit_logs IS 'Trilha de auditoria append-only (usuario, data/hora, IP, antes/depois). Particionada por mes (UTC).';
COMMENT ON COLUMN audit.audit_logs.txid IS 'xid8 da transacao: base dos selos (audit.selar) que detectam adulteracao.';

CREATE TABLE audit.audit_logs_default PARTITION OF audit.audit_logs DEFAULT;

-- Indices no pai (propagam para particoes).
CREATE INDEX ix_audit_registro ON audit.audit_logs (tabela, registro_id, criado_em DESC);  -- historico de um registro
CREATE INDEX ix_audit_usuario  ON audit.audit_logs (usuario_id, criado_em DESC);           -- "o que o usuario X fez"
CREATE INDEX ix_audit_criado_brin ON audit.audit_logs USING brin (criado_em);              -- varredura por periodo, custo minimo (append-only)
CREATE INDEX ix_audit_txid     ON audit.audit_logs (txid, id);                              -- selagem/verificacao por faixa de xid8

CREATE TABLE audit.selos (
  id            bigint GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
  xid_de        xid8        NOT NULL,   -- inclusivo
  xid_ate       xid8        NOT NULL,   -- exclusivo
  quantidade    bigint      NOT NULL,
  hash_anterior bytea,
  hash          bytea       NOT NULL,
  criado_em     timestamptz NOT NULL DEFAULT now(),
  CONSTRAINT ck_selos_faixa CHECK (xid_ate > xid_de),
  CONSTRAINT uq_selos_xid_de UNIQUE (xid_de),                                  -- duas faixas nunca comecam no mesmo xid
  CONSTRAINT uq_selos_hash_anterior UNIQUE NULLS NOT DISTINCT (hash_anterior)  -- cadeia linear: um unico genesis e um sucessor por selo
);
COMMENT ON TABLE audit.selos IS 'Selos encadeados (sha256) sobre faixas de txid de audit_logs. Exportar hashes para armazenamento WORM FORA do banco (job da Etapa 2).';

-- Append-only (defesa em profundidade; o privilegio ja nao existe para erp_app/erp_leitura).
CREATE FUNCTION audit.fn_somente_anexar() RETURNS trigger
LANGUAGE plpgsql SET search_path = pg_catalog, ext, pg_temp AS $$
BEGIN
  PERFORM erp.levantar('CT003', format('%s.%s e append-only: %s proibido.', TG_TABLE_SCHEMA, TG_TABLE_NAME, TG_OP),
                       jsonb_build_object('tabela',TG_TABLE_NAME,'operacao',TG_OP));
  RETURN NULL;
END $$;
CREATE TRIGGER a20_somente_anexar BEFORE UPDATE OR DELETE ON audit.audit_logs FOR EACH ROW EXECUTE FUNCTION audit.fn_somente_anexar();
CREATE TRIGGER a21_sem_truncate   BEFORE TRUNCATE ON audit.audit_logs FOR EACH STATEMENT EXECUTE FUNCTION audit.fn_somente_anexar();
CREATE TRIGGER a20_somente_anexar BEFORE UPDATE OR DELETE ON audit.selos FOR EACH ROW EXECUTE FUNCTION audit.fn_somente_anexar();
CREATE TRIGGER a21_sem_truncate   BEFORE TRUNCATE ON audit.selos FOR EACH STATEMENT EXECUTE FUNCTION audit.fn_somente_anexar();
CREATE TRIGGER a21_sem_truncate   BEFORE TRUNCATE ON audit.audit_logs_default FOR EACH STATEMENT EXECUTE FUNCTION audit.fn_somente_anexar();

-- ---------------------------------------------------------------- particoes mensais
CREATE FUNCTION audit.garantir_particoes(p_meses_a_frente int DEFAULT 12) RETURNS int
LANGUAGE plpgsql SECURITY DEFINER SET search_path = pg_catalog, ext, pg_temp AS $$
DECLARE
  v_base timestamp := date_trunc('month', now() AT TIME ZONE 'UTC');
  v_ini timestamptz; v_fim timestamptz; v_nome text; v_criadas int := 0; i int;
BEGIN
  IF p_meses_a_frente IS NULL OR p_meses_a_frente < 0 OR p_meses_a_frente > 60 THEN
    PERFORM erp.levantar('CT005','p_meses_a_frente deve estar entre 0 e 60.');
  END IF;
  FOR i IN -1..p_meses_a_frente LOOP
    v_ini  := (v_base + make_interval(months => i)) AT TIME ZONE 'UTC';
    v_fim  := (v_base + make_interval(months => i + 1)) AT TIME ZONE 'UTC';
    v_nome := 'audit_logs_' || to_char(v_base + make_interval(months => i), 'YYYY_MM');
    IF to_regclass('audit.' || quote_ident(v_nome)) IS NULL THEN
      EXECUTE format('CREATE TABLE audit.%I PARTITION OF audit.audit_logs FOR VALUES FROM (%L) TO (%L)', v_nome, v_ini, v_fim);
      EXECUTE format('CREATE TRIGGER a21_sem_truncate BEFORE TRUNCATE ON audit.%I FOR EACH STATEMENT EXECUTE FUNCTION audit.fn_somente_anexar()', v_nome);
      v_criadas := v_criadas + 1;
    END IF;
  END LOOP;
  RETURN v_criadas;
END $$;
SELECT audit.garantir_particoes(12);   -- pre-cria -1..+12 meses (a particao DEFAULT e so rede de seguranca; ver runbook em docs/modelo-dados.md)

CREATE FUNCTION audit.particao_default_com_linhas() RETURNS bigint
LANGUAGE sql STABLE SECURITY DEFINER SET search_path = pg_catalog, ext, pg_temp AS
$$ SELECT count(*) FROM ONLY audit.audit_logs_default $$;
COMMENT ON FUNCTION audit.particao_default_com_linhas() IS 'Monitoramento: > 0 significa que faltou criar particao mensal (rodar audit.garantir_particoes).';

-- ---------------------------------------------------------------- contexto e registro
CREATE FUNCTION audit.fn_contexto(OUT usuario_id bigint, OUT ip inet, OUT user_agent text, OUT request_id uuid, OUT origem text)
LANGUAGE plpgsql STABLE SET search_path = pg_catalog, ext, pg_temp AS $$
-- A origem declarada deve ser coerente com QUEM esta conectado (session_user, nao o dono da funcao SECURITY DEFINER):
--   'migracao' somente membros de erp_owner (migrador); 'job' somente membros de erp_job; sessoes erp_app/erp_admin SEMPRE
--   informam o IP da requisicao (app.ip), qualquer que seja a origem declarada.
BEGIN
  usuario_id := erp.contexto_exigir();                                   -- CT009 se ausente
  origem := nullif(current_setting('app.origem', true), '');
  IF origem IS NULL OR origem NOT IN ('api','job','migracao') THEN
    PERFORM erp.levantar('CT009','Contexto de auditoria: app.origem deve ser api, job ou migracao.', jsonb_build_object('app.origem', origem));
  END IF;
  IF origem = 'migracao' AND NOT pg_has_role(session_user, 'erp_owner', 'USAGE') THEN
    PERFORM erp.levantar('CT009','Contexto de auditoria: origem migracao e reservada a membros de erp_owner.', jsonb_build_object('app.origem', origem));
  END IF;
  IF origem = 'job' AND NOT pg_has_role(session_user, 'erp_job', 'USAGE') THEN
    PERFORM erp.levantar('CT009','Contexto de auditoria: origem job e reservada a membros de erp_job.', jsonb_build_object('app.origem', origem));
  END IF;
  BEGIN ip := nullif(current_setting('app.ip', true), '')::inet;
  EXCEPTION WHEN invalid_text_representation THEN
    PERFORM erp.levantar('CT009','Contexto de auditoria: app.ip invalido.', jsonb_build_object('app.ip', current_setting('app.ip', true)));
  END;
  IF ip IS NULL AND (origem = 'api' OR pg_has_role(session_user, 'erp_app', 'USAGE') OR pg_has_role(session_user, 'erp_admin', 'USAGE')) THEN
    PERFORM erp.levantar('CT009','Contexto de auditoria: sessoes da API (erp_app/erp_admin) exigem app.ip.');
  END IF;
  BEGIN request_id := nullif(current_setting('app.request_id', true), '')::uuid;
  EXCEPTION WHEN invalid_text_representation THEN
    PERFORM erp.levantar('CT009','Contexto de auditoria: app.request_id invalido (uuid esperado).');
  END;
  user_agent := left(nullif(current_setting('app.user_agent', true), ''), 512);   -- teto de 512 caracteres
END $$;

CREATE FUNCTION audit.fn_registrar_alteracao() RETURNS trigger
LANGUAGE plpgsql SECURITY DEFINER SET search_path = pg_catalog, ext, pg_temp AS $$
-- TG_ARGV[0] = colunas da PK (separadas por virgula); [1] = colunas ignoradas no diff; [2] = colunas mascaradas ('***').
DECLARE
  v_pk   text[] := string_to_array(TG_ARGV[0], ',');
  v_ign  text[] := string_to_array(coalesce(TG_ARGV[1], ''), ',') || ARRAY['atualizado_em','atualizado_por','versao'];
  v_mask text[] := string_to_array(coalesce(TG_ARGV[2], ''), ',');
  jo jsonb; jn jsonb; v_old jsonb; v_new jsonb; v_ant jsonb; v_nov jsonb; v_campos text[];
  v_reg text; v_acao audit.acao; k text; c record;
BEGIN
  SELECT * INTO c FROM audit.fn_contexto();   -- CT009 se contexto ausente/invalido (qualquer escrita auditada)
  IF TG_OP = 'DELETE' THEN jo := to_jsonb(OLD); jn := NULL; ELSIF TG_OP = 'INSERT' THEN jo := NULL; jn := to_jsonb(NEW);
  ELSE jo := to_jsonb(OLD); jn := to_jsonb(NEW); END IF;
  v_reg := '';
  FOREACH k IN ARRAY v_pk LOOP
    v_reg := v_reg || CASE WHEN v_reg = '' THEN '' ELSE '|' END || coalesce((coalesce(jn, jo))->>k, '');
  END LOOP;
  v_old := jo - v_ign; v_new := jn - v_ign;

  IF TG_OP = 'INSERT' THEN
    v_acao := CASE WHEN jn->>'estorno_de_id' IS NOT NULL THEN 'ESTORNO' ELSE 'INSERT' END;
    v_ant := NULL; v_nov := v_new;
  ELSIF TG_OP = 'DELETE' THEN
    v_acao := 'DELETE'; v_ant := v_old; v_nov := NULL;
  ELSE
    SELECT array_agg(n.key ORDER BY n.key), jsonb_object_agg(n.key, o.value), jsonb_object_agg(n.key, n.value)
      INTO v_campos, v_ant, v_nov
      FROM jsonb_each(v_new) n LEFT JOIN jsonb_each(v_old) o ON o.key = n.key
     WHERE n.value IS DISTINCT FROM o.value;
    IF v_campos IS NULL THEN RETURN NULL; END IF;       -- nada relevante mudou: nao grava
    v_acao := 'UPDATE';
    IF jn ? 'motivo_inativacao' AND jo->>'ativo' <> jn->>'ativo' THEN
      v_acao := CASE WHEN (jn->>'ativo')::boolean THEN 'REATIVACAO' ELSE 'INATIVACAO' END;
    ELSIF jn->>'status' IN ('CANCELADO','CANCELADA') AND jo->>'status' IS DISTINCT FROM jn->>'status' THEN
      v_acao := 'CANCELAMENTO';
    END IF;
  END IF;

  FOREACH k IN ARRAY v_mask LOOP     -- mascara colunas sensiveis
    IF v_ant ? k THEN v_ant := jsonb_set(v_ant, ARRAY[k], '"***"'); END IF;
    IF v_nov ? k THEN v_nov := jsonb_set(v_nov, ARRAY[k], '"***"'); END IF;
  END LOOP;

  INSERT INTO audit.audit_logs (tabela, registro_id, acao, dados_anteriores, dados_novos, campos_alterados,
                                usuario_id, ip, user_agent, request_id, origem)
  VALUES (TG_TABLE_NAME, v_reg, v_acao, v_ant, v_nov, v_campos, c.usuario_id, c.ip, c.user_agent, c.request_id, c.origem);
  RETURN NULL;
END $$;

-- Interna (somente erp_owner; usada por fechar_mes etc.): sem lista de permitidos.
CREATE FUNCTION audit._registrar_evento(p_evento text, p_tabela text, p_registro_id text, p_dados jsonb DEFAULT '{}'::jsonb) RETURNS void
LANGUAGE plpgsql SECURITY DEFINER SET search_path = pg_catalog, ext, pg_temp AS $$
DECLARE c record;
BEGIN
  IF p_evento IS NULL OR p_evento !~ '^[A-Z0-9_]{3,60}$' THEN
    PERFORM erp.levantar('CT005','Nome de evento invalido (use MAIUSCULAS_COM_UNDERSCORE).', jsonb_build_object('evento', p_evento));
  END IF;
  IF p_tabela IS NULL OR length(p_tabela) > 63 OR p_registro_id IS NULL OR length(p_registro_id) > 200
     OR pg_column_size(coalesce(p_dados, '{}'::jsonb)) > 16384 THEN
    PERFORM erp.levantar('CT005','Evento excede os limites: tabela <= 63 caracteres, registro_id <= 200, dados <= 16 KB.',
                         jsonb_build_object('evento', p_evento));
  END IF;
  SELECT * INTO c FROM audit.fn_contexto();
  INSERT INTO audit.audit_logs (tabela, registro_id, acao, evento, dados_novos, usuario_id, ip, user_agent, request_id, origem)
  VALUES (p_tabela, p_registro_id, 'EVENTO', p_evento, coalesce(p_dados, '{}'::jsonb), c.usuario_id, c.ip, c.user_agent, c.request_id, c.origem);
END $$;
COMMENT ON FUNCTION audit._registrar_evento(text,text,text,jsonb) IS 'Interna: grava evento sem lista de permitidos (FECHAMENTO etc.). Sem EXECUTE para a aplicacao.';

-- Publica (API): somente eventos de aplicacao da lista; FECHAMENTO e reservado a erp.fechar_mes.
CREATE FUNCTION audit.registrar_evento(p_evento text, p_tabela text, p_registro_id text, p_dados jsonb DEFAULT '{}'::jsonb) RETURNS void
LANGUAGE plpgsql SECURITY DEFINER SET search_path = pg_catalog, ext, pg_temp AS $$
BEGIN
  IF p_evento IS NULL OR p_evento NOT IN ('LOGIN_SUCESSO','LOGIN_FALHA','LOGOUT','TOKEN_REUSO_DETECTADO','EXPORTACAO','RELATORIO_GERADO','SENHA_ALTERADA') THEN
    PERFORM erp.levantar('CT005','Evento nao permitido para a aplicacao (FECHAMENTO e reservado ao banco).', jsonb_build_object('evento', p_evento));
  END IF;
  PERFORM audit._registrar_evento(p_evento, p_tabela, p_registro_id, p_dados);
END $$;
COMMENT ON FUNCTION audit.registrar_evento(text,text,text,jsonb) IS 'Eventos de aplicacao permitidos: LOGIN_SUCESSO, LOGIN_FALHA, LOGOUT, TOKEN_REUSO_DETECTADO, EXPORTACAO, RELATORIO_GERADO, SENHA_ALTERADA. Limites: tabela <= 63, registro_id <= 200, dados <= 16 KB.';

-- ---------------------------------------------------------------- selos (deteccao de adulteracao sem contencao de escrita)
CREATE FUNCTION audit.fn_hash_faixa(p_de xid8, p_ate xid8, p_anterior bytea, OUT qtd bigint, OUT hash bytea)
LANGUAGE sql STABLE SET search_path = pg_catalog, ext, pg_temp AS $$
  SELECT count(*),
         sha256(convert_to(coalesce(encode(p_anterior, 'hex'), '') ||
                coalesce(string_agg(encode(sha256(convert_to(to_jsonb(l)::text, 'UTF8')), 'hex'), '' ORDER BY l.txid, l.id), ''), 'UTF8'))
    FROM audit.audit_logs l WHERE l.txid >= p_de AND l.txid < p_ate
$$;

CREATE FUNCTION audit.selar() RETURNS bigint
LANGUAGE plpgsql SECURITY DEFINER SET search_path = pg_catalog, ext, pg_temp AS $$
-- Sela todas as linhas com txid >= ultimo xid_ate e txid < xmin do snapshot (todas essas transacoes ja terminaram).
-- READ COMMITTED obrigatorio e o limite e calculado DEPOIS do lock: em RR/SERIALIZABLE o snapshot anterior ao lock
-- poderia selar uma faixa que ainda recebe transacoes concorrentes.
DECLARE v_de xid8; v_ant bytea; v_lim xid8; h record; v_id bigint;
BEGIN
  IF current_setting('transaction_isolation') <> 'read committed' THEN
    PERFORM erp.levantar('CT005','audit.selar exige isolamento READ COMMITTED.', jsonb_build_object('isolamento', current_setting('transaction_isolation')));
  END IF;
  PERFORM pg_advisory_xact_lock(hashtextextended('audit.selar', 0));
  v_lim := pg_snapshot_xmin(pg_current_snapshot());
  SELECT xid_ate, hash INTO v_de, v_ant FROM audit.selos ORDER BY id DESC LIMIT 1;
  v_de := coalesce(v_de, '0'::xid8);
  IF v_lim <= v_de THEN RETURN NULL; END IF;
  SELECT * INTO h FROM audit.fn_hash_faixa(v_de, v_lim, v_ant);
  IF h.qtd = 0 THEN RETURN NULL; END IF;
  INSERT INTO audit.selos (xid_de, xid_ate, quantidade, hash_anterior, hash) VALUES (v_de, v_lim, h.qtd, v_ant, h.hash) RETURNING id INTO v_id;
  RETURN v_id;
END $$;

CREATE FUNCTION audit.verificar_selos() RETURNS TABLE (selo_id bigint, motivo text)
LANGUAGE plpgsql SECURITY DEFINER SET search_path = pg_catalog, ext, pg_temp AS $$
-- Devolve o PRIMEIRO selo inconsistente (ou nenhuma linha). Linhas ainda nao seladas nao sao verificadas.
DECLARE s record; v_prev_hash bytea := NULL; v_prev_ate xid8 := '0'::xid8; h record;
BEGIN
  FOR s IN SELECT * FROM audit.selos ORDER BY id LOOP
    IF s.hash_anterior IS DISTINCT FROM v_prev_hash THEN selo_id := s.id; motivo := 'encadeamento: hash_anterior difere do hash do selo anterior'; RETURN NEXT; RETURN; END IF;
    IF s.xid_de <> v_prev_ate THEN selo_id := s.id; motivo := 'faixa de xid nao contigua com o selo anterior'; RETURN NEXT; RETURN; END IF;
    SELECT * INTO h FROM audit.fn_hash_faixa(s.xid_de, s.xid_ate, s.hash_anterior);
    IF h.qtd <> s.quantidade THEN selo_id := s.id; motivo := format('quantidade difere: selada %s, atual %s', s.quantidade, h.qtd); RETURN NEXT; RETURN; END IF;
    IF h.hash <> s.hash THEN selo_id := s.id; motivo := 'hash difere: conteudo de audit_logs foi alterado'; RETURN NEXT; RETURN; END IF;
    v_prev_hash := s.hash; v_prev_ate := s.xid_ate;
  END LOOP;
END $$;

-- ---------------------------------------------------------------- helper de migracao: anexa os gatilhos padrao a uma tabela
CREATE FUNCTION erp.anexar_padrao(p_tabela regclass, p_modo text, p_audit_ignorar text DEFAULT '', p_audit_mascarar text DEFAULT '',
                                  p_pk text DEFAULT 'id', p_auditar boolean DEFAULT true) RETURNS void
LANGUAGE plpgsql SET search_path = pg_catalog, ext, pg_temp AS $$
-- Modos: MUTAVEL | MUTAVEL_INATIVAVEL | INSERT_ONLY | LINK (insert/delete) | INSERT_ONLY_SEM_ATOR (sem criado_*).
DECLARE t text := p_tabela::text;
BEGIN
  IF p_modo NOT IN ('MUTAVEL','MUTAVEL_INATIVAVEL','INSERT_ONLY','LINK','INSERT_ONLY_SEM_ATOR') THEN RAISE EXCEPTION 'modo invalido %', p_modo; END IF;
  IF p_modo <> 'INSERT_ONLY_SEM_ATOR' THEN
    EXECUTE format('CREATE TRIGGER a10_identidade_ins BEFORE INSERT ON %s FOR EACH ROW EXECUTE FUNCTION erp.tg_identidade_ins()', t);
  END IF;
  IF p_modo IN ('MUTAVEL','MUTAVEL_INATIVAVEL') THEN
    EXECUTE format('CREATE TRIGGER a11_mutavel_ins BEFORE INSERT ON %s FOR EACH ROW EXECUTE FUNCTION erp.tg_mutavel_ins()', t);
    EXECUTE format('CREATE TRIGGER a20_identidade_upd BEFORE UPDATE ON %s FOR EACH ROW EXECUTE FUNCTION erp.tg_identidade_upd()', t);
  ELSE
    EXECUTE format('CREATE TRIGGER a20_somente_insercao BEFORE UPDATE ON %s FOR EACH ROW EXECUTE FUNCTION erp.tg_somente_insercao()', t);
  END IF;
  IF p_modo = 'MUTAVEL_INATIVAVEL' THEN
    EXECUTE format('CREATE TRIGGER a15_inativacao BEFORE INSERT OR UPDATE ON %s FOR EACH ROW EXECUTE FUNCTION erp.tg_inativacao()', t);
  END IF;
  IF p_modo <> 'LINK' THEN
    EXECUTE format('CREATE TRIGGER a30_sem_delete BEFORE DELETE ON %s FOR EACH ROW EXECUTE FUNCTION erp.tg_sem_delete()', t);
  END IF;
  EXECUTE format('CREATE TRIGGER a31_sem_truncate BEFORE TRUNCATE ON %s FOR EACH STATEMENT EXECUTE FUNCTION erp.tg_sem_truncate()', t);
  IF p_auditar THEN
    EXECUTE format('CREATE TRIGGER z90_auditoria AFTER INSERT OR UPDATE OR DELETE ON %s FOR EACH ROW EXECUTE FUNCTION audit.fn_registrar_alteracao(%L, %L, %L)',
                   t, p_pk, p_audit_ignorar, p_audit_mascarar);
  END IF;
END $$;

-- ############################################################################################################
-- ## 0003_organizacao_usuarios.sql   [executa como: erp_owner (SET ROLE erp_owner)]
-- ############################################################################################################
-- 0003_organizacao_usuarios.sql  --  erp_owner  --  usuarios, arvore organizacional (consolidacao), escopo de acesso, sessoes.

-- ---------------------------------------------------------------- usuarios
CREATE TABLE erp.usuarios (
  id                      bigint GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
  nome                    varchar(150) NOT NULL,
  email                   ext.citext   NOT NULL,
  senha_hash              text         NOT NULL,
  perfil                  erp.perfil_usuario NOT NULL,
  centro_custo_id         bigint,                    -- lotacao (FK criada em 0004; circular com centros_custo.gestor_id)
  ativo                   boolean      NOT NULL DEFAULT true,
  motivo_inativacao       text,
  inativado_em            timestamptz,
  inativado_por           bigint       REFERENCES erp.usuarios(id),
  tentativas_login_falhas integer      NOT NULL DEFAULT 0,
  bloqueado_ate           timestamptz,
  ultimo_login_em         timestamptz,
  senha_alterada_em       timestamptz  NOT NULL DEFAULT now(),
  metadata                jsonb        NOT NULL DEFAULT '{}'::jsonb,
  criado_em               timestamptz  NOT NULL DEFAULT now(),
  criado_por              bigint       NOT NULL DEFAULT erp.contexto_usuario_id() REFERENCES erp.usuarios(id),
  atualizado_em           timestamptz,
  atualizado_por          bigint       REFERENCES erp.usuarios(id),
  versao                  integer      NOT NULL DEFAULT 1,
  CONSTRAINT uq_usuarios_email UNIQUE (email),
  CONSTRAINT ck_usuarios_nome  CHECK (length(btrim(nome)) >= 2),
  CONSTRAINT ck_usuarios_email CHECK (email OPERATOR(ext.~) '^[^@[:space:]]+@[^@[:space:]]+\.[^@[:space:]]+$'),
  CONSTRAINT ck_usuarios_senha_argon2id CHECK (senha_hash LIKE '$argon2id$%'),
  CONSTRAINT ck_usuarios_falhas CHECK (tentativas_login_falhas >= 0),
  CONSTRAINT ck_usuarios_inativacao CHECK (
    (ativo AND motivo_inativacao IS NULL AND inativado_em IS NULL AND inativado_por IS NULL)
    OR (NOT ativo AND inativado_em IS NOT NULL AND inativado_por IS NOT NULL AND erp.motivo_valido(motivo_inativacao)))
);
COMMENT ON TABLE  erp.usuarios IS 'Usuarios do sistema (RBAC por perfil). Usuario 1 = Sistema (tecnico: migracoes, seeds, jobs).';
COMMENT ON COLUMN erp.usuarios.centro_custo_id IS 'Lotacao do usuario. NAO concede escopo: escopo = usuarios_unidades_acesso (+ CCs geridos/delegados).';
COMMENT ON COLUMN erp.usuarios.senha_hash IS 'Hash argon2id gerado pela API; mascarado na auditoria.';
SELECT erp.anexar_padrao('erp.usuarios', 'MUTAVEL_INATIVAVEL', 'ultimo_login_em', 'senha_hash');

-- Regras de seguranca de usuarios (S2). Os privilegios por coluna (0013) ja impedem erp_app de escrever perfil/ativo/senha_hash;
-- estas regras valem tambem para erp_admin e para o dono.
CREATE FUNCTION erp.tg_usuarios_regras() RETURNS trigger
LANGUAGE plpgsql SET search_path = pg_catalog, ext, pg_temp AS $$
BEGIN
  IF OLD.id = 1 AND (NEW.perfil <> OLD.perfil OR NEW.ativo <> OLD.ativo OR NEW.senha_hash <> OLD.senha_hash)
     AND NOT pg_has_role(session_user, 'erp_owner', 'USAGE') THEN
    PERFORM erp.levantar('CT003','O usuario Sistema (id 1) so e alterado (perfil, ativo, senha) por membros de erp_owner.',
                         jsonb_build_object('id', OLD.id));
  END IF;
  IF NEW.perfil <> OLD.perfil AND erp.contexto_usuario_id() = OLD.id THEN
    PERFORM erp.levantar('CT005','Um usuario nao pode alterar o proprio perfil.', jsonb_build_object('id', OLD.id));
  END IF;
  IF NEW.senha_hash <> OLD.senha_hash THEN NEW.senha_alterada_em := now(); ELSE NEW.senha_alterada_em := OLD.senha_alterada_em; END IF;
  RETURN NEW;
END $$;
CREATE TRIGGER b10_regras BEFORE UPDATE ON erp.usuarios FOR EACH ROW EXECUTE FUNCTION erp.tg_usuarios_regras();

-- ---------------------------------------------------------------- empresas_unidades
CREATE TABLE erp.empresas_unidades (
  id                bigint GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
  parent_id         bigint       REFERENCES erp.empresas_unidades(id),
  tipo              erp.tipo_unidade NOT NULL,
  codigo            varchar(20)  NOT NULL,
  nome              varchar(150) NOT NULL,
  razao_social      varchar(200),
  cnpj              erp.cnpj,
  caminho           ext.ltree    NOT NULL,
  ativo             boolean      NOT NULL DEFAULT true,
  motivo_inativacao text,
  inativado_em      timestamptz,
  inativado_por     bigint       REFERENCES erp.usuarios(id),
  metadata          jsonb        NOT NULL DEFAULT '{}'::jsonb,
  criado_em         timestamptz  NOT NULL DEFAULT now(),
  criado_por        bigint       NOT NULL DEFAULT erp.contexto_usuario_id() REFERENCES erp.usuarios(id),
  atualizado_em     timestamptz,
  atualizado_por    bigint       REFERENCES erp.usuarios(id),
  versao            integer      NOT NULL DEFAULT 1,
  CONSTRAINT uq_empresas_unidades_codigo UNIQUE (codigo),
  CONSTRAINT uq_empresas_unidades_cnpj   UNIQUE (cnpj),
  -- a chave entra em pg_advisory_xact_lock(int4, int4): o cast para int4 precisa ser seguro
  CONSTRAINT ck_eu_id_int4   CHECK (id < 2147483648),
  CONSTRAINT ck_eu_codigo    CHECK (codigo ~ '^[A-Z0-9_]+$'),
  CONSTRAINT ck_eu_grupo_raiz CHECK ((tipo = 'GRUPO') = (parent_id IS NULL)),
  CONSTRAINT ck_eu_cnpj       CHECK ((tipo IN ('EMPRESA','FILIAL')) = (cnpj IS NOT NULL)),
  CONSTRAINT ck_eu_inativacao CHECK (
    (ativo AND motivo_inativacao IS NULL AND inativado_em IS NULL AND inativado_por IS NULL)
    OR (NOT ativo AND inativado_em IS NOT NULL AND inativado_por IS NOT NULL AND erp.motivo_valido(motivo_inativacao)))
);
COMMENT ON TABLE erp.empresas_unidades IS 'Arvore GRUPO > EMPRESA > FILIAL > UNIDADE_NEGOCIO. Lancamentos/CCs/contas/fechamentos pertencem a um no EMPRESA; FILIAL/UNIDADE sao dimensoes de analise.';
CREATE INDEX ix_eu_caminho ON erp.empresas_unidades USING gist (caminho);   -- consultas de subarvore (<@) para escopo e consolidacao
CREATE INDEX ix_eu_parent  ON erp.empresas_unidades (parent_id);            -- filhos de um no (FK)

CREATE FUNCTION erp.tg_empresas_unidades_hierarquia() RETURNS trigger
LANGUAGE plpgsql SET search_path = pg_catalog, ext, pg_temp AS $$
DECLARE p record;
BEGIN
  IF TG_OP = 'INSERT' THEN
    IF NEW.parent_id IS NULL THEN
      NEW.caminho := text2ltree(NEW.id::text);       -- (CHECK ck_eu_grupo_raiz rejeita nao-GRUPO sem pai)
    ELSE
      SELECT tipo, caminho, ativo INTO p FROM erp.empresas_unidades WHERE id = NEW.parent_id FOR SHARE;
      IF NOT FOUND THEN
        NEW.caminho := text2ltree(NEW.id::text);     -- a FK rejeita
      ELSE
        IF NEW.tipo <> 'GRUPO' AND NOT (
             (NEW.tipo = 'EMPRESA' AND p.tipo = 'GRUPO') OR (NEW.tipo = 'FILIAL' AND p.tipo = 'EMPRESA')
             OR (NEW.tipo = 'UNIDADE_NEGOCIO' AND p.tipo IN ('EMPRESA','FILIAL','UNIDADE_NEGOCIO'))) THEN
          PERFORM erp.levantar('CT007', format('Hierarquia invalida: %s nao pode ser filho de %s.', NEW.tipo, p.tipo),
                               jsonb_build_object('tipo',NEW.tipo,'tipo_pai',p.tipo,'parent_id',NEW.parent_id));
        END IF;
        IF NOT p.ativo THEN
          PERFORM erp.levantar('CT007','Nao e possivel criar unidade sob um no inativo.', jsonb_build_object('parent_id',NEW.parent_id));
        END IF;
        NEW.caminho := p.caminho || text2ltree(NEW.id::text);
      END IF;
    END IF;
  ELSE
    IF NEW.parent_id IS DISTINCT FROM OLD.parent_id OR NEW.tipo <> OLD.tipo OR NEW.caminho <> OLD.caminho THEN
      PERFORM erp.levantar('CT003','parent_id, tipo e caminho sao imutaveis (sem mover subarvores).', jsonb_build_object('id',OLD.id));
    END IF;
    IF OLD.ativo AND NOT NEW.ativo AND EXISTS (SELECT 1 FROM erp.empresas_unidades f WHERE f.parent_id = OLD.id AND f.ativo) THEN
      PERFORM erp.levantar('CT007','Inative primeiro as unidades filhas ativas.', jsonb_build_object('id',OLD.id));
    END IF;
  END IF;
  RETURN NEW;
END $$;
CREATE TRIGGER b10_hierarquia BEFORE INSERT OR UPDATE ON erp.empresas_unidades FOR EACH ROW EXECUTE FUNCTION erp.tg_empresas_unidades_hierarquia();
SELECT erp.anexar_padrao('erp.empresas_unidades', 'MUTAVEL_INATIVAVEL');

CREATE FUNCTION erp.empresa_da_unidade(p_id bigint) RETURNS bigint
LANGUAGE sql STABLE SET search_path = pg_catalog, ext, pg_temp AS $$
  SELECT e.id FROM erp.empresas_unidades u
    JOIN erp.empresas_unidades e ON e.tipo = 'EMPRESA' AND u.caminho <@ e.caminho
   WHERE u.id = p_id LIMIT 1
$$;
COMMENT ON FUNCTION erp.empresa_da_unidade(bigint) IS 'EMPRESA ancestral-ou-propria de um no (NULL para GRUPO).';

CREATE FUNCTION erp.validar_empresa(p_id bigint, p_contexto text DEFAULT NULL) RETURNS void
LANGUAGE plpgsql STABLE SET search_path = pg_catalog, ext, pg_temp AS $$
BEGIN
  IF NOT EXISTS (SELECT 1 FROM erp.empresas_unidades WHERE id = p_id AND tipo = 'EMPRESA') THEN
    PERFORM erp.levantar('CT007', format('empresa_id deve referenciar um no do tipo EMPRESA%s.', coalesce(' ('||p_contexto||')','')),
                         jsonb_build_object('empresa_id', p_id));
  END IF;
END $$;

-- ---------------------------------------------------------------- escopo de acesso e sessoes
CREATE TABLE erp.usuarios_unidades_acesso (
  usuario_id bigint NOT NULL REFERENCES erp.usuarios(id),
  unidade_id bigint NOT NULL REFERENCES erp.empresas_unidades(id),
  criado_em  timestamptz NOT NULL DEFAULT now(),
  criado_por bigint NOT NULL DEFAULT erp.contexto_usuario_id() REFERENCES erp.usuarios(id),
  PRIMARY KEY (usuario_id, unidade_id)
);
COMMENT ON TABLE erp.usuarios_unidades_acesso IS 'Escopo de dados: o usuario enxerga a subarvore de cada no concedido (ADMINISTRADOR ignora na API). Delete fisico permitido e auditado.';
CREATE INDEX ix_uua_unidade ON erp.usuarios_unidades_acesso (unidade_id);   -- "quem tem acesso a este no" (FK)
SELECT erp.anexar_padrao('erp.usuarios_unidades_acesso', 'LINK', '', '', 'usuario_id,unidade_id');

CREATE TABLE erp.sessoes_refresh (
  id                uuid PRIMARY KEY DEFAULT gen_random_uuid(),
  usuario_id        bigint NOT NULL REFERENCES erp.usuarios(id),
  token_hash        bytea  NOT NULL,
  familia_id        uuid   NOT NULL,
  criado_em         timestamptz NOT NULL DEFAULT now(),
  expira_em         timestamptz NOT NULL,
  revogado_em       timestamptz,
  motivo_revogacao  text,
  substituido_por   uuid,
  ip                inet,
  user_agent        text,
  CONSTRAINT uq_sessoes_token UNIQUE (token_hash),
  CONSTRAINT ck_sessoes_token CHECK (length(token_hash) = 32),    -- sha256
  CONSTRAINT ck_sessoes_expira CHECK (expira_em > criado_em)
);
COMMENT ON TABLE erp.sessoes_refresh IS 'Refresh tokens rotativos (somente hash sha256, mascarado na auditoria). erp_app: INSERT e UPDATE apenas de revogado_em/motivo_revogacao/substituido_por; DELETE somente erp_job (expurgo de expirados).';
CREATE INDEX ix_sessoes_usuario_ativas ON erp.sessoes_refresh (usuario_id) WHERE revogado_em IS NULL;  -- sessoes vivas do usuario / revogacao
CREATE INDEX ix_sessoes_familia ON erp.sessoes_refresh (familia_id);                                   -- revogar familia inteira (reuso detectado)

CREATE FUNCTION erp.tg_sessoes_regras() RETURNS trigger
LANGUAGE plpgsql SET search_path = pg_catalog, ext, pg_temp AS $$
BEGIN
  IF NOT EXISTS (SELECT 1 FROM erp.usuarios u WHERE u.id = NEW.usuario_id AND u.ativo) THEN
    PERFORM erp.levantar('CT005','Sessao so pode ser criada para usuario ativo.', jsonb_build_object('usuario_id', NEW.usuario_id));
  END IF;
  RETURN NEW;
END $$;
CREATE TRIGGER b10_regras BEFORE INSERT ON erp.sessoes_refresh FOR EACH ROW EXECUTE FUNCTION erp.tg_sessoes_regras();
-- auditoria com token_hash mascarado; sem TRUNCATE; DELETE existe (somente erp_job tem o privilegio) e e auditado
CREATE TRIGGER a31_sem_truncate BEFORE TRUNCATE ON erp.sessoes_refresh FOR EACH STATEMENT EXECUTE FUNCTION erp.tg_sem_truncate();
CREATE TRIGGER z90_auditoria AFTER INSERT OR UPDATE OR DELETE ON erp.sessoes_refresh
  FOR EACH ROW EXECUTE FUNCTION audit.fn_registrar_alteracao('id', '', 'token_hash');

-- ############################################################################################################
-- ## 0004_cadastros.sql   [executa como: erp_owner (SET ROLE erp_owner)]
-- ############################################################################################################
-- 0004_cadastros.sql  --  erp_owner  --  plano de contas (tipos + hierarquia), centros de custo, parceiros, contas bancarias,
-- parametros por empresa, delegacao de CCs e validadores reutilizados por lancamentos/orcamento.

-- ---------------------------------------------------------------- plano_contas_tipos (lookup que dirige DRE/DFC/indicadores)
CREATE TABLE erp.plano_contas_tipos (
  codigo        varchar(40) PRIMARY KEY,
  descricao     varchar(200) NOT NULL,
  natureza      erp.natureza_conta NOT NULL,
  ordem_dre     smallint,                        -- NULL = fora da DRE (DFC de investimento/financiamento)
  grupo_dfc     erp.grupo_dfc NOT NULL,
  comportamento erp.comportamento_custo,
  criado_em     timestamptz NOT NULL DEFAULT now(),
  criado_por    bigint NOT NULL DEFAULT erp.contexto_usuario_id() REFERENCES erp.usuarios(id),
  atualizado_em timestamptz,
  atualizado_por bigint REFERENCES erp.usuarios(id),
  versao        integer NOT NULL DEFAULT 1,
  CONSTRAINT ck_tipos_codigo CHECK (codigo ~ '^[A-Z0-9_]+$')
);
COMMENT ON TABLE erp.plano_contas_tipos IS 'Tipos que classificam contas analiticas e dirigem DRE (ordem_dre), DFC (grupo_dfc), margem de contribuicao/ponto de equilibrio (comportamento). Subtotais: RL=10+20; MC=RL+30+40; EBITDA=MC+50; EBIT=EBITDA+60; LAIR=EBIT+70+71+80+81; LL=LAIR+90.';
SELECT erp.anexar_padrao('erp.plano_contas_tipos', 'MUTAVEL', '', '', 'codigo');

-- ---------------------------------------------------------------- plano_contas
CREATE TABLE erp.plano_contas (
  id                bigint GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
  codigo_estrutural varchar(30)  NOT NULL,
  nome              varchar(150) NOT NULL,
  tipo              varchar(40)  REFERENCES erp.plano_contas_tipos(codigo),
  conta_pai_id      bigint       REFERENCES erp.plano_contas(id),
  caminho           ext.ltree    GENERATED ALWAYS AS (ext.text2ltree(codigo_estrutural)) STORED,
  nivel             smallint     GENERATED ALWAYS AS (ext.nlevel(ext.text2ltree(codigo_estrutural))::smallint) STORED,
  analitica         boolean      NOT NULL DEFAULT true,
  descricao         text,
  ativo             boolean      NOT NULL DEFAULT true,
  motivo_inativacao text,
  inativado_em      timestamptz,
  inativado_por     bigint       REFERENCES erp.usuarios(id),
  metadata          jsonb        NOT NULL DEFAULT '{}'::jsonb,
  criado_em         timestamptz  NOT NULL DEFAULT now(),
  criado_por        bigint       NOT NULL DEFAULT erp.contexto_usuario_id() REFERENCES erp.usuarios(id),
  atualizado_em     timestamptz,
  atualizado_por    bigint       REFERENCES erp.usuarios(id),
  versao            integer      NOT NULL DEFAULT 1,
  CONSTRAINT uq_plano_contas_codigo UNIQUE (codigo_estrutural),
  CONSTRAINT ck_pc_codigo  CHECK (codigo_estrutural ~ '^[0-9]+(\.[0-9]+)*$'),
  CONSTRAINT ck_pc_analitica_tipada CHECK (NOT analitica OR tipo IS NOT NULL),
  CONSTRAINT ck_pc_nivel_pai CHECK ((nivel = 1) = (conta_pai_id IS NULL)),
  CONSTRAINT ck_pc_inativacao CHECK (
    (ativo AND motivo_inativacao IS NULL AND inativado_em IS NULL AND inativado_por IS NULL)
    OR (NOT ativo AND inativado_em IS NOT NULL AND inativado_por IS NOT NULL AND erp.motivo_valido(motivo_inativacao)))
);
COMMENT ON TABLE erp.plano_contas IS 'Plano de contas gerencial hierarquico, unico para o grupo (consolidacao). Somente contas ANALITICAS recebem lancamentos/orcamento.';
CREATE INDEX ix_pc_caminho ON erp.plano_contas USING gist (caminho);   -- subarvore (<@): DRE por grupo de contas
CREATE INDEX ix_pc_pai     ON erp.plano_contas (conta_pai_id);          -- filhos de uma conta (FK)
CREATE INDEX ix_pc_tipo    ON erp.plano_contas (tipo);                  -- DRE agrega por tipo (FK)

CREATE FUNCTION erp.conta_tem_movimento(p_id bigint) RETURNS boolean
LANGUAGE plpgsql STABLE SET search_path = pg_catalog, ext, pg_temp AS $$
BEGIN
  RETURN EXISTS (SELECT 1 FROM erp.lancamentos WHERE plano_conta_id = p_id)
      OR EXISTS (SELECT 1 FROM erp.orcamentos  WHERE plano_conta_id = p_id);
END $$;

CREATE FUNCTION erp.tg_plano_contas_regras() RETURNS trigger
LANGUAGE plpgsql SET search_path = pg_catalog, ext, pg_temp AS $$
DECLARE p record; v_cn ltree;
BEGIN
  IF TG_OP = 'INSERT' THEN
    IF NEW.conta_pai_id IS NOT NULL THEN
      SELECT codigo_estrutural, analitica, tipo, ativo INTO p FROM erp.plano_contas WHERE id = NEW.conta_pai_id FOR SHARE;
      IF FOUND THEN
        v_cn := text2ltree(NEW.codigo_estrutural);
        IF p.analitica THEN
          PERFORM erp.levantar('CT007','A conta pai deve ser sintetica (analitica = false).', jsonb_build_object('conta_pai_id',NEW.conta_pai_id));
        END IF;
        IF nlevel(v_cn) <> nlevel(text2ltree(p.codigo_estrutural)) + 1
           OR subpath(v_cn, 0, nlevel(v_cn) - 1) <> text2ltree(p.codigo_estrutural) THEN
          PERFORM erp.levantar('CT007', format('O codigo %s deve estender o codigo do pai %s em exatamente um nivel.', NEW.codigo_estrutural, p.codigo_estrutural),
                               jsonb_build_object('codigo',NEW.codigo_estrutural,'codigo_pai',p.codigo_estrutural));
        END IF;
        IF p.tipo IS NOT NULL AND NEW.tipo IS DISTINCT FROM p.tipo THEN
          PERFORM erp.levantar('CT007','O tipo da conta filha deve ser igual ao do pai tipado.', jsonb_build_object('tipo_pai',p.tipo,'tipo',NEW.tipo));
        END IF;
        IF NOT p.ativo THEN
          PERFORM erp.levantar('CT007','Nao e possivel criar conta sob pai inativo.', jsonb_build_object('conta_pai_id',NEW.conta_pai_id));
        END IF;
      END IF;
    END IF;
  ELSE
    IF NEW.codigo_estrutural <> OLD.codigo_estrutural OR NEW.conta_pai_id IS DISTINCT FROM OLD.conta_pai_id THEN
      PERFORM erp.levantar('CT003','codigo_estrutural e conta_pai_id sao imutaveis.', jsonb_build_object('id',OLD.id));
    END IF;
    IF NEW.tipo IS DISTINCT FROM OLD.tipo THEN
      IF erp.conta_tem_movimento(OLD.id) THEN
        PERFORM erp.levantar('CT005','O tipo nao pode mudar: a conta ja possui lancamentos/orcamentos (reclassifique por estorno + novo lancamento).', jsonb_build_object('id',OLD.id));
      END IF;
      IF EXISTS (SELECT 1 FROM erp.plano_contas f WHERE f.conta_pai_id = OLD.id) THEN
        PERFORM erp.levantar('CT007','O tipo nao pode mudar em conta com filhas.', jsonb_build_object('id',OLD.id));
      END IF;
    END IF;
    IF NEW.analitica <> OLD.analitica THEN
      IF NEW.analitica AND EXISTS (SELECT 1 FROM erp.plano_contas f WHERE f.conta_pai_id = OLD.id) THEN
        PERFORM erp.levantar('CT007','Conta com filhas nao pode virar analitica.', jsonb_build_object('id',OLD.id));
      END IF;
      IF NOT NEW.analitica AND erp.conta_tem_movimento(OLD.id) THEN
        PERFORM erp.levantar('CT005','Conta com movimento nao pode virar sintetica.', jsonb_build_object('id',OLD.id));
      END IF;
    END IF;
    IF OLD.ativo AND NOT NEW.ativo AND EXISTS (SELECT 1 FROM erp.plano_contas f WHERE f.conta_pai_id = OLD.id AND f.ativo) THEN
      PERFORM erp.levantar('CT007','Inative primeiro as contas filhas ativas.', jsonb_build_object('id',OLD.id));
    END IF;
  END IF;
  RETURN NEW;
END $$;
CREATE TRIGGER b10_regras BEFORE INSERT OR UPDATE ON erp.plano_contas FOR EACH ROW EXECUTE FUNCTION erp.tg_plano_contas_regras();
SELECT erp.anexar_padrao('erp.plano_contas', 'MUTAVEL_INATIVAVEL', 'caminho,nivel');

-- ---------------------------------------------------------------- centros_custo
CREATE TABLE erp.centros_custo (
  id                bigint GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
  codigo            varchar(20)  NOT NULL,
  nome              varchar(150) NOT NULL,
  empresa_id        bigint       NOT NULL REFERENCES erp.empresas_unidades(id),
  parent_id         bigint       REFERENCES erp.centros_custo(id),
  caminho           ext.ltree    NOT NULL,
  unidade_id        bigint       REFERENCES erp.empresas_unidades(id),   -- unidade padrao do CC; NULL = CC compartilhado/corporativo
  gestor_id         bigint       REFERENCES erp.usuarios(id),
  analitico         boolean      NOT NULL DEFAULT true,
  ativo             boolean      NOT NULL DEFAULT true,
  motivo_inativacao text,
  inativado_em      timestamptz,
  inativado_por     bigint       REFERENCES erp.usuarios(id),
  metadata          jsonb        NOT NULL DEFAULT '{}'::jsonb,
  criado_em         timestamptz  NOT NULL DEFAULT now(),
  criado_por        bigint       NOT NULL DEFAULT erp.contexto_usuario_id() REFERENCES erp.usuarios(id),
  atualizado_em     timestamptz,
  atualizado_por    bigint       REFERENCES erp.usuarios(id),
  versao            integer      NOT NULL DEFAULT 1,
  CONSTRAINT uq_centros_custo_codigo UNIQUE (codigo),
  CONSTRAINT ck_cc_codigo CHECK (codigo ~ '^[A-Z0-9_]+$'),
  CONSTRAINT ck_cc_inativacao CHECK (
    (ativo AND motivo_inativacao IS NULL AND inativado_em IS NULL AND inativado_por IS NULL)
    OR (NOT ativo AND inativado_em IS NOT NULL AND inativado_por IS NOT NULL AND erp.motivo_valido(motivo_inativacao)))
);
COMMENT ON TABLE erp.centros_custo IS 'Centros de custo hierarquicos por EMPRESA. Somente CCs analiticos recebem rateio/orcamento.';
CREATE INDEX ix_cc_caminho ON erp.centros_custo USING gist (caminho);   -- subarvore de CCs (escopo do gestor)
CREATE INDEX ix_cc_empresa ON erp.centros_custo (empresa_id);           -- CCs da empresa (FK)
CREATE INDEX ix_cc_parent  ON erp.centros_custo (parent_id);            -- filhos (FK)
CREATE INDEX ix_cc_gestor  ON erp.centros_custo (gestor_id);            -- CCs geridos por um usuario (escopo do gestor)
CREATE INDEX ix_cc_unidade ON erp.centros_custo (unidade_id) WHERE unidade_id IS NOT NULL;  -- FK

ALTER TABLE erp.usuarios ADD CONSTRAINT fk_usuarios_centro_custo FOREIGN KEY (centro_custo_id) REFERENCES erp.centros_custo(id);
CREATE INDEX ix_usuarios_cc ON erp.usuarios (centro_custo_id) WHERE centro_custo_id IS NOT NULL;   -- lotacao (FK)

CREATE FUNCTION erp.tg_centros_custo_regras() RETURNS trigger
LANGUAGE plpgsql SET search_path = pg_catalog, ext, pg_temp AS $$
DECLARE p record; e record; u record;
BEGIN
  IF TG_OP = 'INSERT' THEN
    PERFORM erp.validar_empresa(NEW.empresa_id, 'centro de custo');
    IF NEW.parent_id IS NULL THEN
      NEW.caminho := text2ltree(NEW.id::text);
    ELSE
      SELECT empresa_id, analitico, caminho, ativo INTO p FROM erp.centros_custo WHERE id = NEW.parent_id FOR SHARE;
      IF NOT FOUND THEN
        NEW.caminho := text2ltree(NEW.id::text);
      ELSE
        IF p.empresa_id <> NEW.empresa_id THEN
          PERFORM erp.levantar('CT007','O CC pai deve pertencer a mesma empresa.', jsonb_build_object('parent_id',NEW.parent_id));
        END IF;
        IF p.analitico THEN
          PERFORM erp.levantar('CT007','O CC pai deve ser sintetico (analitico = false).', jsonb_build_object('parent_id',NEW.parent_id));
        END IF;
        IF NOT p.ativo THEN
          PERFORM erp.levantar('CT007','Nao e possivel criar CC sob pai inativo.', jsonb_build_object('parent_id',NEW.parent_id));
        END IF;
        NEW.caminho := p.caminho || text2ltree(NEW.id::text);
      END IF;
    END IF;
  ELSE
    IF NEW.parent_id IS DISTINCT FROM OLD.parent_id OR NEW.empresa_id <> OLD.empresa_id OR NEW.caminho <> OLD.caminho THEN
      PERFORM erp.levantar('CT003','parent_id, empresa_id e caminho do CC sao imutaveis.', jsonb_build_object('id',OLD.id));
    END IF;
    IF NEW.analitico <> OLD.analitico THEN
      IF NEW.analitico AND EXISTS (SELECT 1 FROM erp.centros_custo f WHERE f.parent_id = OLD.id) THEN
        PERFORM erp.levantar('CT007','CC com filhos nao pode virar analitico.', jsonb_build_object('id',OLD.id));
      END IF;
      IF NOT NEW.analitico AND (EXISTS (SELECT 1 FROM erp.lancamentos_rateio WHERE centro_custo_id = OLD.id)
                              OR EXISTS (SELECT 1 FROM erp.orcamentos WHERE centro_custo_id = OLD.id)) THEN
        PERFORM erp.levantar('CT005','CC com movimento nao pode virar sintetico.', jsonb_build_object('id',OLD.id));
      END IF;
    END IF;
    IF OLD.ativo AND NOT NEW.ativo AND EXISTS (SELECT 1 FROM erp.centros_custo f WHERE f.parent_id = OLD.id AND f.ativo) THEN
      PERFORM erp.levantar('CT007','Inative primeiro os CCs filhos ativos.', jsonb_build_object('id',OLD.id));
    END IF;
  END IF;
  IF NEW.unidade_id IS NOT NULL AND (TG_OP = 'INSERT' OR NEW.unidade_id IS DISTINCT FROM OLD.unidade_id) THEN
    SELECT caminho INTO e FROM erp.empresas_unidades WHERE id = NEW.empresa_id;
    SELECT caminho INTO u FROM erp.empresas_unidades WHERE id = NEW.unidade_id;
    IF u.caminho IS NULL OR NOT (u.caminho <@ e.caminho) THEN
      PERFORM erp.levantar('CT007','A unidade padrao do CC deve estar dentro da subarvore da empresa do CC.',
                           jsonb_build_object('empresa_id',NEW.empresa_id,'unidade_id',NEW.unidade_id));
    END IF;
  END IF;
  RETURN NEW;
END $$;
CREATE TRIGGER b10_regras BEFORE INSERT OR UPDATE ON erp.centros_custo FOR EACH ROW EXECUTE FUNCTION erp.tg_centros_custo_regras();
SELECT erp.anexar_padrao('erp.centros_custo', 'MUTAVEL_INATIVAVEL');

CREATE TABLE erp.usuarios_centros_custo_acesso (
  usuario_id      bigint NOT NULL REFERENCES erp.usuarios(id),
  centro_custo_id bigint NOT NULL REFERENCES erp.centros_custo(id),
  criado_em       timestamptz NOT NULL DEFAULT now(),
  criado_por      bigint NOT NULL DEFAULT erp.contexto_usuario_id() REFERENCES erp.usuarios(id),
  PRIMARY KEY (usuario_id, centro_custo_id)
);
COMMENT ON TABLE erp.usuarios_centros_custo_acesso IS 'Delegacoes: escopo do GESTOR_AREA = subarvores dos CCs que gere (centros_custo.gestor_id) + estas delegacoes (aplicado na API). Delete fisico permitido e auditado.';
CREATE INDEX ix_ucca_cc ON erp.usuarios_centros_custo_acesso (centro_custo_id);   -- "quem pode ver este CC" (FK)
SELECT erp.anexar_padrao('erp.usuarios_centros_custo_acesso', 'LINK', '', '', 'usuario_id,centro_custo_id');

-- ---------------------------------------------------------------- parceiros
CREATE TABLE erp.parceiros (
  id                bigint GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
  tipo              erp.tipo_parceiro NOT NULL,
  nome              varchar(200) NOT NULL,
  documento         varchar(14),
  email             ext.citext,
  telefone          varchar(30),
  empresa_grupo_id  bigint REFERENCES erp.empresas_unidades(id),   -- o parceiro E uma empresa do grupo (intercompany)
  ativo             boolean NOT NULL DEFAULT true,
  motivo_inativacao text,
  inativado_em      timestamptz,
  inativado_por     bigint REFERENCES erp.usuarios(id),
  metadata          jsonb NOT NULL DEFAULT '{}'::jsonb,
  criado_em         timestamptz NOT NULL DEFAULT now(),
  criado_por        bigint NOT NULL DEFAULT erp.contexto_usuario_id() REFERENCES erp.usuarios(id),
  atualizado_em     timestamptz,
  atualizado_por    bigint REFERENCES erp.usuarios(id),
  versao            integer NOT NULL DEFAULT 1,
  CONSTRAINT uq_parceiros_documento UNIQUE (documento),
  CONSTRAINT ck_parceiros_documento CHECK (documento IS NULL
      OR (length(documento) = 11 AND erp.cpf_valido(documento)) OR (length(documento) = 14 AND erp.cnpj_valido(documento))),
  CONSTRAINT ck_parceiros_email CHECK (email IS NULL OR email OPERATOR(ext.~) '^[^@[:space:]]+@[^@[:space:]]+\.[^@[:space:]]+$'),
  CONSTRAINT ck_parceiros_inativacao CHECK (
    (ativo AND motivo_inativacao IS NULL AND inativado_em IS NULL AND inativado_por IS NULL)
    OR (NOT ativo AND inativado_em IS NOT NULL AND inativado_por IS NOT NULL AND erp.motivo_valido(motivo_inativacao)))
);
COMMENT ON TABLE erp.parceiros IS 'Clientes/fornecedores. empresa_grupo_id marca parceiro que e empresa do grupo (eliminacao intercompany na consolidacao).';
CREATE INDEX ix_parceiros_empresa_grupo ON erp.parceiros (empresa_grupo_id) WHERE empresa_grupo_id IS NOT NULL;  -- FK

CREATE FUNCTION erp.tg_parceiros_regras() RETURNS trigger
LANGUAGE plpgsql SET search_path = pg_catalog, ext, pg_temp AS $$
BEGIN
  IF NEW.empresa_grupo_id IS NOT NULL AND (TG_OP = 'INSERT' OR NEW.empresa_grupo_id IS DISTINCT FROM OLD.empresa_grupo_id) THEN
    PERFORM erp.validar_empresa(NEW.empresa_grupo_id, 'parceiro intercompany');
  END IF;
  RETURN NEW;
END $$;
CREATE TRIGGER b10_regras BEFORE INSERT OR UPDATE ON erp.parceiros FOR EACH ROW EXECUTE FUNCTION erp.tg_parceiros_regras();
SELECT erp.anexar_padrao('erp.parceiros', 'MUTAVEL_INATIVAVEL');

-- ---------------------------------------------------------------- contas_bancarias
CREATE TABLE erp.contas_bancarias (
  id                 bigint GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
  empresa_id         bigint NOT NULL REFERENCES erp.empresas_unidades(id),
  descricao          varchar(150) NOT NULL,
  tipo               erp.tipo_conta_bancaria NOT NULL,
  banco_codigo       char(3),
  agencia            varchar(20),
  numero             varchar(30),
  saldo_inicial      erp.dinheiro NOT NULL DEFAULT 0,
  data_saldo_inicial date NOT NULL,
  ativo              boolean NOT NULL DEFAULT true,
  motivo_inativacao  text,
  inativado_em       timestamptz,
  inativado_por      bigint REFERENCES erp.usuarios(id),
  metadata           jsonb NOT NULL DEFAULT '{}'::jsonb,
  criado_em          timestamptz NOT NULL DEFAULT now(),
  criado_por         bigint NOT NULL DEFAULT erp.contexto_usuario_id() REFERENCES erp.usuarios(id),
  atualizado_em      timestamptz,
  atualizado_por     bigint REFERENCES erp.usuarios(id),
  versao             integer NOT NULL DEFAULT 1,
  CONSTRAINT ck_cb_banco CHECK (banco_codigo IS NULL OR banco_codigo ~ '^\d{3}$'),
  CONSTRAINT ck_cb_dados CHECK (tipo = 'CAIXA' OR (banco_codigo IS NOT NULL AND agencia IS NOT NULL AND numero IS NOT NULL)),
  CONSTRAINT ck_cb_inativacao CHECK (
    (ativo AND motivo_inativacao IS NULL AND inativado_em IS NULL AND inativado_por IS NULL)
    OR (NOT ativo AND inativado_em IS NOT NULL AND inativado_por IS NOT NULL AND erp.motivo_valido(motivo_inativacao)))
);
COMMENT ON TABLE erp.contas_bancarias IS 'Contas bancarias/caixas da EMPRESA. saldo_inicial/data_saldo_inicial imutaveis apos qualquer movimento.';
CREATE UNIQUE INDEX uq_cb_banco_agencia_numero ON erp.contas_bancarias (empresa_id, banco_codigo, agencia, numero) WHERE banco_codigo IS NOT NULL;  -- evita duplicidade e serve a FK empresa_id

CREATE FUNCTION erp.conta_bancaria_tem_movimento(p_id bigint) RETURNS boolean
LANGUAGE plpgsql STABLE SET search_path = pg_catalog, ext, pg_temp AS $$
BEGIN
  RETURN EXISTS (SELECT 1 FROM erp.lancamentos_liquidacoes WHERE conta_bancaria_id = p_id)
      OR EXISTS (SELECT 1 FROM erp.transferencias WHERE conta_origem_id = p_id OR conta_destino_id = p_id)
      OR EXISTS (SELECT 1 FROM erp.extratos_importacoes WHERE conta_bancaria_id = p_id);
END $$;

CREATE FUNCTION erp.tg_contas_bancarias_regras() RETURNS trigger
LANGUAGE plpgsql SET search_path = pg_catalog, ext, pg_temp AS $$
BEGIN
  IF TG_OP = 'INSERT' THEN
    PERFORM erp.validar_empresa(NEW.empresa_id, 'conta bancaria');
  ELSE
    IF NEW.empresa_id <> OLD.empresa_id THEN
      PERFORM erp.levantar('CT003','empresa_id da conta bancaria e imutavel.', jsonb_build_object('id',OLD.id));
    END IF;
    IF (NEW.saldo_inicial <> OLD.saldo_inicial OR NEW.data_saldo_inicial <> OLD.data_saldo_inicial)
       AND erp.conta_bancaria_tem_movimento(OLD.id) THEN
      PERFORM erp.levantar('CT003','saldo_inicial/data_saldo_inicial sao imutaveis: a conta ja tem movimento.', jsonb_build_object('id',OLD.id));
    END IF;
  END IF;
  RETURN NEW;
END $$;
CREATE TRIGGER b10_regras BEFORE INSERT OR UPDATE ON erp.contas_bancarias FOR EACH ROW EXECUTE FUNCTION erp.tg_contas_bancarias_regras();
SELECT erp.anexar_padrao('erp.contas_bancarias', 'MUTAVEL_INATIVAVEL');

-- ---------------------------------------------------------------- validadores reutilizados (lancamentos, rateio, orcamento, parametros)
CREATE FUNCTION erp.validar_conta_analitica(p_id bigint, p_exigir_ativa boolean DEFAULT true) RETURNS void
LANGUAGE plpgsql STABLE SET search_path = pg_catalog, ext, pg_temp AS $$
DECLARE c record;
BEGIN
  SELECT analitica, ativo, tipo INTO c FROM erp.plano_contas WHERE id = p_id;
  IF NOT FOUND THEN PERFORM erp.levantar('CT007','Conta do plano de contas inexistente.', jsonb_build_object('plano_conta_id',p_id)); END IF;
  IF NOT c.analitica OR c.tipo IS NULL THEN
    PERFORM erp.levantar('CT007','Somente contas analiticas (com tipo) recebem lancamentos/orcamento.', jsonb_build_object('plano_conta_id',p_id));
  END IF;
  IF p_exigir_ativa AND NOT c.ativo THEN
    PERFORM erp.levantar('CT007','Conta do plano de contas inativa.', jsonb_build_object('plano_conta_id',p_id));
  END IF;
END $$;

CREATE FUNCTION erp.validar_cc_analitico(p_id bigint, p_empresa_id bigint, p_exigir_ativo boolean DEFAULT true) RETURNS void
LANGUAGE plpgsql STABLE SET search_path = pg_catalog, ext, pg_temp AS $$
DECLARE c record;
BEGIN
  SELECT empresa_id, analitico, ativo INTO c FROM erp.centros_custo WHERE id = p_id;
  IF NOT FOUND THEN PERFORM erp.levantar('CT007','Centro de custo inexistente.', jsonb_build_object('centro_custo_id',p_id)); END IF;
  IF c.empresa_id <> p_empresa_id THEN
    PERFORM erp.levantar('CT007','O centro de custo pertence a outra empresa.', jsonb_build_object('centro_custo_id',p_id,'empresa_id',p_empresa_id));
  END IF;
  IF NOT c.analitico THEN
    PERFORM erp.levantar('CT007','Somente centros de custo analiticos recebem rateio/orcamento.', jsonb_build_object('centro_custo_id',p_id));
  END IF;
  IF p_exigir_ativo AND NOT c.ativo THEN
    PERFORM erp.levantar('CT007','Centro de custo inativo.', jsonb_build_object('centro_custo_id',p_id));
  END IF;
END $$;

CREATE FUNCTION erp.validar_unidade(p_unidade_id bigint, p_empresa_id bigint, p_centro_custo_id bigint, p_exigir_ativa boolean DEFAULT true) RETURNS void
LANGUAGE plpgsql STABLE SET search_path = pg_catalog, ext, pg_temp AS $$
DECLARE u record; e ltree; v_cc_unidade bigint;
BEGIN
  SELECT caminho INTO e FROM erp.empresas_unidades WHERE id = p_empresa_id;
  SELECT caminho, ativo INTO u FROM erp.empresas_unidades WHERE id = p_unidade_id;
  IF u.caminho IS NULL OR e IS NULL OR NOT (u.caminho <@ e) THEN
    PERFORM erp.levantar('CT007','A unidade deve ser a propria empresa ou descendente dela.', jsonb_build_object('unidade_id',p_unidade_id,'empresa_id',p_empresa_id));
  END IF;
  IF p_exigir_ativa AND NOT u.ativo THEN
    PERFORM erp.levantar('CT007','Unidade inativa.', jsonb_build_object('unidade_id',p_unidade_id));
  END IF;
  SELECT unidade_id INTO v_cc_unidade FROM erp.centros_custo WHERE id = p_centro_custo_id;
  IF v_cc_unidade IS NOT NULL AND v_cc_unidade <> p_unidade_id THEN
    PERFORM erp.levantar('CT007','O centro de custo tem unidade padrao diferente da unidade informada.',
                         jsonb_build_object('centro_custo_id',p_centro_custo_id,'unidade_cc',v_cc_unidade,'unidade_id',p_unidade_id));
  END IF;
END $$;

-- ---------------------------------------------------------------- parametros_empresa
CREATE TABLE erp.parametros_empresa (
  empresa_id                    bigint PRIMARY KEY REFERENCES erp.empresas_unidades(id),
  centro_custo_padrao_id        bigint REFERENCES erp.centros_custo(id),
  conta_juros_pagos_id          bigint REFERENCES erp.plano_contas(id),
  conta_juros_recebidos_id      bigint REFERENCES erp.plano_contas(id),
  conta_multas_pagas_id         bigint REFERENCES erp.plano_contas(id),
  conta_multas_recebidas_id     bigint REFERENCES erp.plano_contas(id),
  conta_descontos_obtidos_id    bigint REFERENCES erp.plano_contas(id),
  conta_descontos_concedidos_id bigint REFERENCES erp.plano_contas(id),
  conta_tarifas_bancarias_id    bigint REFERENCES erp.plano_contas(id),
  dias_tolerancia_conciliacao   smallint NOT NULL DEFAULT 3,
  metadata                      jsonb NOT NULL DEFAULT '{}'::jsonb,
  criado_em                     timestamptz NOT NULL DEFAULT now(),
  criado_por                    bigint NOT NULL DEFAULT erp.contexto_usuario_id() REFERENCES erp.usuarios(id),
  atualizado_em                 timestamptz,
  atualizado_por                bigint REFERENCES erp.usuarios(id),
  versao                        integer NOT NULL DEFAULT 1,
  CONSTRAINT ck_pe_tolerancia CHECK (dias_tolerancia_conciliacao BETWEEN 0 AND 30)
);
COMMENT ON TABLE erp.parametros_empresa IS 'Contas/CC padrao usados pelo motor financeiro (juros, multas, descontos, tarifas) por empresa.';
CREATE INDEX ix_pe_cc ON erp.parametros_empresa (centro_custo_padrao_id) WHERE centro_custo_padrao_id IS NOT NULL;  -- FK

CREATE FUNCTION erp.tg_parametros_empresa_regras() RETURNS trigger
LANGUAGE plpgsql SET search_path = pg_catalog, ext, pg_temp AS $$
DECLARE c bigint;
BEGIN
  PERFORM erp.validar_empresa(NEW.empresa_id, 'parametros');
  IF NEW.centro_custo_padrao_id IS NOT NULL THEN PERFORM erp.validar_cc_analitico(NEW.centro_custo_padrao_id, NEW.empresa_id); END IF;
  FOREACH c IN ARRAY ARRAY[NEW.conta_juros_pagos_id, NEW.conta_juros_recebidos_id, NEW.conta_multas_pagas_id, NEW.conta_multas_recebidas_id,
                           NEW.conta_descontos_obtidos_id, NEW.conta_descontos_concedidos_id, NEW.conta_tarifas_bancarias_id] LOOP
    IF c IS NOT NULL THEN PERFORM erp.validar_conta_analitica(c); END IF;
  END LOOP;
  RETURN NEW;
END $$;
CREATE TRIGGER b10_regras BEFORE INSERT OR UPDATE ON erp.parametros_empresa FOR EACH ROW EXECUTE FUNCTION erp.tg_parametros_empresa_regras();
SELECT erp.anexar_padrao('erp.parametros_empresa', 'MUTAVEL', '', '', 'empresa_id');

-- ############################################################################################################
-- ## 0005_fechamento_base.sql   [executa como: erp_owner (SET ROLE erp_owner)]
-- ############################################################################################################
-- 0005_fechamento_base.sql  --  erp_owner  --  fechamento mensal: tabelas imutaveis, marca d'agua (periodo_fechado) e travar_periodo.
-- A funcao de fechamento (erp.fechar_mes) vem em 0009, depois das tabelas de lancamentos/liquidacoes que ela agrega.
--
-- ORDEM DE LOCKS (documentada tambem em docs/modelo-dados.md), sempre nesta sequencia para evitar deadlock:
--   1) advisory lock do periodo da empresa (pg_advisory_xact_lock[_shared](classe, empresa_id))   [travar_periodo / travar_periodo_exclusivo]
--   2) linha do lancamento pai (FOR UPDATE / FOR NO KEY UPDATE)
--   3) linhas filhas (rateio, liquidacoes) e demais tabelas (solicitacao, conciliacao...)
--   4) advisory de orcamento (erp.travar_orcamento: hashtextextended('orc:...')) somente em solicitacoes_despesa, antes de ler o realizado
-- As funcoes de lock sao SECURITY DEFINER: erp_app NAO tem EXECUTE nas funcoes pg_advisory_* (hardening; ver scripts/hardening-superusuario.sql),
-- logo nao consegue tomar a chave de fechamento diretamente.

CREATE FUNCTION erp.classe_lock_periodo() RETURNS int
LANGUAGE sql IMMUTABLE SET search_path = pg_catalog, pg_temp AS $$ SELECT 7301 $$;
COMMENT ON FUNCTION erp.classe_lock_periodo() IS 'Constante int4 (classid) do advisory lock de periodo: chave = (classe, empresa_id::int4).';

CREATE TABLE erp.fechamentos_mensais (
  id             bigint GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
  empresa_id     bigint NOT NULL REFERENCES erp.empresas_unidades(id),
  competencia    erp.competencia NOT NULL,
  fechado_em     timestamptz NOT NULL DEFAULT now(),
  fechado_por    bigint NOT NULL DEFAULT erp.contexto_usuario_id() REFERENCES erp.usuarios(id),
  observacao     text,
  total_receitas erp.dinheiro NOT NULL,
  total_despesas erp.dinheiro NOT NULL,
  resultado      erp.dinheiro NOT NULL,
  hash_saldos    bytea NOT NULL,       -- sha256 dos snapshots (job da Etapa 2 reagrega o mes ao vivo e compara)
  CONSTRAINT uq_fechamentos_empresa_competencia UNIQUE (empresa_id, competencia),
  CONSTRAINT ck_fechamentos_resultado CHECK (resultado = total_receitas - total_despesas),
  CONSTRAINT ck_fechamentos_hash CHECK (length(hash_saldos) = 32)
);
COMMENT ON TABLE erp.fechamentos_mensais IS 'Fechamento mensal por EMPRESA (imutavel, sem reabertura). Fechar mes M congela M e TODOS os meses anteriores (marca d''agua = max(competencia)+1 mes).';

CREATE TABLE erp.fechamentos_saldos_competencia (
  fechamento_id          bigint NOT NULL REFERENCES erp.fechamentos_mensais(id),
  empresa_id             bigint NOT NULL REFERENCES erp.empresas_unidades(id),
  competencia            erp.competencia NOT NULL,
  plano_conta_id         bigint NOT NULL REFERENCES erp.plano_contas(id),
  centro_custo_id        bigint NOT NULL REFERENCES erp.centros_custo(id),
  unidade_id             bigint NOT NULL REFERENCES erp.empresas_unidades(id),
  contraparte_empresa_id bigint REFERENCES erp.empresas_unidades(id),     -- intercompany (eliminacao na consolidacao)
  valor                  numeric(15,2) NOT NULL,                           -- soma de rateio.valor_assinado vigente (RECEBER +, PAGAR -)
  CONSTRAINT uq_fsc_grao UNIQUE NULLS NOT DISTINCT (fechamento_id, plano_conta_id, centro_custo_id, unidade_id, contraparte_empresa_id)
);
COMMENT ON TABLE erp.fechamentos_saldos_competencia IS 'Snapshot (regime de competencia) do mes fechado: leitura barata da DRE de meses fechados.';
CREATE INDEX ix_fsc_plano ON erp.fechamentos_saldos_competencia (plano_conta_id);       -- FK
CREATE INDEX ix_fsc_cc ON erp.fechamentos_saldos_competencia (centro_custo_id);         -- FK
CREATE INDEX ix_fsc_unidade ON erp.fechamentos_saldos_competencia (unidade_id);         -- FK
CREATE INDEX ix_fsc_contraparte ON erp.fechamentos_saldos_competencia (contraparte_empresa_id) WHERE contraparte_empresa_id IS NOT NULL;  -- FK

CREATE TABLE erp.fechamentos_saldos_caixa (
  fechamento_id          bigint NOT NULL REFERENCES erp.fechamentos_mensais(id),
  empresa_id             bigint NOT NULL REFERENCES erp.empresas_unidades(id),
  competencia            erp.competencia NOT NULL,
  conta_bancaria_id      bigint NOT NULL REFERENCES erp.contas_bancarias(id),
  plano_conta_id         bigint REFERENCES erp.plano_contas(id),             -- NULL = transferencias entre contas
  contraparte_empresa_id bigint REFERENCES erp.empresas_unidades(id),
  entradas               erp.dinheiro_nao_negativo NOT NULL,
  saidas                 erp.dinheiro_nao_negativo NOT NULL,
  CONSTRAINT uq_fscx_grao UNIQUE NULLS NOT DISTINCT (fechamento_id, conta_bancaria_id, plano_conta_id, contraparte_empresa_id)
);
COMMENT ON TABLE erp.fechamentos_saldos_caixa IS 'Snapshot (regime de caixa, DFC) do mes fechado: liquidacoes BANCARIAS e transferencias por conta.';
CREATE INDEX ix_fscx_conta ON erp.fechamentos_saldos_caixa (conta_bancaria_id);   -- FK
CREATE INDEX ix_fscx_plano ON erp.fechamentos_saldos_caixa (plano_conta_id) WHERE plano_conta_id IS NOT NULL;  -- FK
CREATE INDEX ix_fscx_contraparte ON erp.fechamentos_saldos_caixa (contraparte_empresa_id) WHERE contraparte_empresa_id IS NOT NULL;  -- FK
CREATE INDEX ix_fscx_empresa_comp ON erp.fechamentos_saldos_caixa (empresa_id, competencia);  -- DFC por periodo (FK empresa_id)

-- Marca d'agua: fechado <=> data < (ultima competencia fechada da empresa) + 1 mes. Usa o indice UNIQUE (empresa_id, competencia) de tras para frente.
CREATE FUNCTION erp.periodo_fechado(p_empresa_id bigint, p_data date) RETURNS boolean
LANGUAGE sql STABLE SET search_path = pg_catalog, pg_temp AS $$
  SELECT coalesce(p_data < (SELECT (f.competencia + interval '1 month')::date
                              FROM erp.fechamentos_mensais f WHERE f.empresa_id = p_empresa_id
                             ORDER BY f.competencia DESC LIMIT 1), false)
$$;
COMMENT ON FUNCTION erp.periodo_fechado(bigint,date) IS 'Marca d''agua do fechamento: o primeiro fechamento tambem congela os meses anteriores.';

-- Ponto unico de serializacao entre escritas dependentes de periodo (compartilhado) e fechar_mes (exclusivo).
-- SECURITY DEFINER: o dono (erp_owner) detem o EXECUTE explicito de pg_advisory_*; a aplicacao nao chama pg_advisory_* diretamente.
CREATE FUNCTION erp.travar_periodo(p_empresa_id bigint) RETURNS void
LANGUAGE plpgsql SECURITY DEFINER SET search_path = pg_catalog, pg_temp AS $$
BEGIN
  -- Em REPEATABLE READ/SERIALIZABLE o snapshot e anterior a espera pelo lock: o fechamento concorrente passaria despercebido.
  IF current_setting('transaction_isolation') <> 'read committed' THEN
    PERFORM erp.levantar('CT005','Operacao dependente de periodo exige isolamento READ COMMITTED.',
                         jsonb_build_object('isolamento', current_setting('transaction_isolation')));
  END IF;
  PERFORM pg_advisory_xact_lock_shared(erp.classe_lock_periodo(), p_empresa_id::int4);
END $$;
COMMENT ON FUNCTION erp.travar_periodo(bigint) IS 'Lock COMPARTILHADO do periodo da empresa (escritores). Exige READ COMMITTED (CT005).';

-- Exclusivo: somente erp_owner (chamado por fechar_mes / gatilho de fechamentos). erp_app nao tem EXECUTE (0013).
CREATE FUNCTION erp.travar_periodo_exclusivo(p_empresa_id bigint) RETURNS void
LANGUAGE plpgsql SECURITY DEFINER SET search_path = pg_catalog, pg_temp AS $$
BEGIN
  IF current_setting('transaction_isolation') <> 'read committed' THEN
    PERFORM erp.levantar('CT005','Operacao dependente de periodo exige isolamento READ COMMITTED.',
                         jsonb_build_object('isolamento', current_setting('transaction_isolation')));
  END IF;
  PERFORM pg_advisory_xact_lock(erp.classe_lock_periodo(), p_empresa_id::int4);
END $$;
REVOKE EXECUTE ON FUNCTION erp.travar_periodo_exclusivo(bigint) FROM PUBLIC, erp_app, erp_admin, erp_job;

-- Lock de orcamento (solicitacoes): serializa analises concorrentes sobre (empresa, conta, CC). Ultimo na ordem de locks.
CREATE FUNCTION erp.travar_orcamento(p_empresa_id bigint, p_plano_conta_id bigint, p_centro_custo_id bigint) RETURNS void
LANGUAGE plpgsql SECURITY DEFINER SET search_path = pg_catalog, pg_temp AS $$
BEGIN
  PERFORM pg_advisory_xact_lock(hashtextextended('orc:' || p_empresa_id || ':' || p_plano_conta_id || ':' || p_centro_custo_id, 0));
END $$;

CREATE FUNCTION erp.tg_fechamentos_regras() RETURNS trigger
LANGUAGE plpgsql SET search_path = pg_catalog, ext, pg_temp AS $$
DECLARE v_ultima date; v_primeira date;
BEGIN
  PERFORM erp.validar_empresa(NEW.empresa_id, 'fechamento');
  PERFORM erp.travar_periodo_exclusivo(NEW.empresa_id);
  IF (NEW.competencia + interval '1 month')::date > erp.hoje() THEN
    PERFORM erp.levantar('CT005','So e possivel fechar meses ja encerrados.', jsonb_build_object('competencia',NEW.competencia));
  END IF;
  SELECT max(competencia) INTO v_ultima FROM erp.fechamentos_mensais WHERE empresa_id = NEW.empresa_id;
  IF v_ultima IS NULL THEN
    -- Primeiro fechamento: so pode ser o mes mais antigo COM movimento (lancamentos, liquidacoes, transferencias); sem dados, qualquer mes.
    -- A marca d'agua congela tudo antes dele: assim todo mes congelado com movimento tem fechamento + snapshots proprios.
    SELECT least(
             (SELECT date_trunc('month', min(l.data_competencia))::date FROM erp.lancamentos l WHERE l.empresa_id = NEW.empresa_id AND l.status <> 'CANCELADO'),
             (SELECT min(q.competencia) FROM erp.lancamentos_liquidacoes q WHERE q.empresa_id = NEW.empresa_id),
             (SELECT date_trunc('month', min(t.data_transferencia))::date FROM erp.transferencias t WHERE t.empresa_id = NEW.empresa_id))
      INTO v_primeira;
    IF v_primeira IS NOT NULL AND NEW.competencia <> v_primeira THEN
      PERFORM erp.levantar('CT005','O primeiro fechamento deve ser o mes mais antigo com movimento: '||to_char(v_primeira,'YYYY-MM')||'.',
                           jsonb_build_object('competencia',NEW.competencia,'primeira_competencia_com_movimento',v_primeira));
    END IF;
  END IF;
  IF v_ultima IS NOT NULL AND NEW.competencia <> (v_ultima + interval '1 month')::date THEN
    PERFORM erp.levantar('CT005','O fechamento e sequencial: a proxima competencia e '||to_char((v_ultima + interval '1 month')::date,'YYYY-MM')||'.',
                         jsonb_build_object('competencia',NEW.competencia,'ultima_fechada',v_ultima));
  END IF;
  NEW.fechado_em  := now();
  NEW.fechado_por := erp.contexto_exigir();
  RETURN NEW;
END $$;
CREATE TRIGGER b10_regras BEFORE INSERT ON erp.fechamentos_mensais FOR EACH ROW EXECUTE FUNCTION erp.tg_fechamentos_regras();
SELECT erp.anexar_padrao('erp.fechamentos_mensais', 'INSERT_ONLY_SEM_ATOR');
-- snapshots: cobertos pelo evento FECHAMENTO (nao auditados linha a linha)
SELECT erp.anexar_padrao('erp.fechamentos_saldos_competencia', 'INSERT_ONLY_SEM_ATOR', p_auditar => false);
SELECT erp.anexar_padrao('erp.fechamentos_saldos_caixa', 'INSERT_ONLY_SEM_ATOR', p_auditar => false);

-- hash dos snapshots GRAVADOS (deterministico); conferido contra erp.hash_saldos_apurado (reagregacao viva) em 0009
CREATE FUNCTION erp.hash_saldos_fechamento(p_fechamento_id bigint) RETURNS bytea
LANGUAGE sql STABLE SET search_path = pg_catalog, pg_temp AS $$
  SELECT sha256(convert_to(
    coalesce((SELECT string_agg(format('C|%s|%s|%s|%s|%s', plano_conta_id, centro_custo_id, unidade_id, coalesce(contraparte_empresa_id::text,''), valor),
                                E'\n' ORDER BY plano_conta_id, centro_custo_id, unidade_id, contraparte_empresa_id NULLS FIRST)
                FROM erp.fechamentos_saldos_competencia WHERE fechamento_id = p_fechamento_id), '') || E'\n' ||
    coalesce((SELECT string_agg(format('X|%s|%s|%s|%s|%s', conta_bancaria_id, coalesce(plano_conta_id::text,''), coalesce(contraparte_empresa_id::text,''), entradas, saidas),
                                E'\n' ORDER BY conta_bancaria_id, plano_conta_id NULLS FIRST, contraparte_empresa_id NULLS FIRST)
                FROM erp.fechamentos_saldos_caixa WHERE fechamento_id = p_fechamento_id), ''), 'UTF8'))
$$;

-- ############################################################################################################
-- ## 0006_orcamento.sql   [executa como: erp_owner (SET ROLE erp_owner)]
-- ############################################################################################################
-- 0006_orcamento.sql  --  erp_owner  --  versoes de orcamento (BUDGET/FORECAST), linhas (spec: orcamentos), aprovacao por CC,
-- politicas de controle e solicitacoes de despesa (tabela; regras de controle em 0011).
-- Sinais: orcamentos.valor_assinado = +valor_previsto (RECEITA) / -valor_previsto (DESPESA). variacao = realizado - orcado; favoravel <=> variacao > 0.

CREATE TABLE erp.orcamentos_versoes (
  id                 bigint GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
  empresa_id         bigint NOT NULL REFERENCES erp.empresas_unidades(id),
  ano                smallint NOT NULL,
  nome               varchar(150) NOT NULL,
  tipo               erp.tipo_orcamento NOT NULL,
  status             erp.status_orcamento NOT NULL DEFAULT 'RASCUNHO',
  versao_base_id     bigint REFERENCES erp.orcamentos_versoes(id),
  aprovado_em        timestamptz,
  aprovado_por       bigint REFERENCES erp.usuarios(id),
  cancelado_em       timestamptz,
  cancelado_por      bigint REFERENCES erp.usuarios(id),
  motivo_cancelamento text,
  observacao         text,
  metadata           jsonb NOT NULL DEFAULT '{}'::jsonb,
  criado_em          timestamptz NOT NULL DEFAULT now(),
  criado_por         bigint NOT NULL DEFAULT erp.contexto_usuario_id() REFERENCES erp.usuarios(id),
  atualizado_em      timestamptz,
  atualizado_por     bigint REFERENCES erp.usuarios(id),
  versao             integer NOT NULL DEFAULT 1,
  CONSTRAINT ck_ov_ano CHECK (ano BETWEEN 2000 AND 2100),
  CONSTRAINT ck_ov_aprovacao CHECK ((status IN ('APROVADO','SUBSTITUIDO')) = (aprovado_em IS NOT NULL AND aprovado_por IS NOT NULL)),
  CONSTRAINT ck_ov_cancelamento CHECK ((status = 'CANCELADO') = (cancelado_em IS NOT NULL AND cancelado_por IS NOT NULL AND motivo_cancelamento IS NOT NULL)),
  CONSTRAINT ck_ov_motivo CHECK (status <> 'CANCELADO' OR erp.motivo_valido(motivo_cancelamento))
);
COMMENT ON TABLE erp.orcamentos_versoes IS 'Versao de orcamento por EMPRESA/ano. Congelada fora de RASCUNHO. Cancelamento exige motivo (>= 10 caracteres).';
CREATE UNIQUE INDEX uq_ov_aprovado ON erp.orcamentos_versoes (empresa_id, ano, tipo) WHERE status = 'APROVADO';   -- uma versao vigente por (empresa, ano, tipo)
CREATE INDEX ix_ov_base ON erp.orcamentos_versoes (versao_base_id) WHERE versao_base_id IS NOT NULL;               -- FK

CREATE TABLE erp.orcamentos (
  id               bigint GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
  versao_id        bigint NOT NULL REFERENCES erp.orcamentos_versoes(id),
  empresa_id       bigint NOT NULL REFERENCES erp.empresas_unidades(id),    -- denormalizado da versao (gatilho)
  ano              smallint NOT NULL,
  mes              smallint NOT NULL,
  competencia      date GENERATED ALWAYS AS (CASE WHEN mes BETWEEN 1 AND 12 THEN make_date(ano::int, mes::int, 1) END) STORED,
  plano_conta_id   bigint NOT NULL REFERENCES erp.plano_contas(id),
  centro_custo_id  bigint NOT NULL REFERENCES erp.centros_custo(id),
  unidade_id       bigint REFERENCES erp.empresas_unidades(id),             -- opcional: o grao da spec e conta x CC
  valor_previsto   erp.dinheiro_nao_negativo NOT NULL,                      -- sempre positivo; o sinal vem da natureza da conta
  valor_assinado   numeric(15,2) NOT NULL DEFAULT 0,                        -- mantido por gatilho: +RECEITA / -DESPESA
  observacao       text,
  metadata         jsonb NOT NULL DEFAULT '{}'::jsonb,
  criado_em        timestamptz NOT NULL DEFAULT now(),
  criado_por       bigint NOT NULL DEFAULT erp.contexto_usuario_id() REFERENCES erp.usuarios(id),
  atualizado_em    timestamptz,
  atualizado_por   bigint REFERENCES erp.usuarios(id),
  versao           integer NOT NULL DEFAULT 1,
  CONSTRAINT ck_orc_ano CHECK (ano BETWEEN 2000 AND 2100),
  CONSTRAINT ck_orc_mes CHECK (mes BETWEEN 1 AND 12),
  CONSTRAINT uq_orc_grao UNIQUE NULLS NOT DISTINCT (versao_id, ano, mes, plano_conta_id, centro_custo_id, unidade_id)
);
COMMENT ON TABLE erp.orcamentos IS 'Metas mensais por conta analitica x centro de custo (x unidade opcional). Sem DELETE: zerar valor_previsto enquanto a versao e RASCUNHO.';

CREATE TABLE erp.orcamentos_aprovacoes_cc (
  id              bigint GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
  versao_id       bigint NOT NULL REFERENCES erp.orcamentos_versoes(id),
  centro_custo_id bigint NOT NULL REFERENCES erp.centros_custo(id),
  status          erp.status_aprovacao_cc NOT NULL DEFAULT 'PENDENTE',
  decidido_por    bigint REFERENCES erp.usuarios(id),
  decidido_em     timestamptz,
  motivo          text,
  criado_em       timestamptz NOT NULL DEFAULT now(),
  criado_por      bigint NOT NULL DEFAULT erp.contexto_usuario_id() REFERENCES erp.usuarios(id),
  atualizado_em   timestamptz,
  atualizado_por  bigint REFERENCES erp.usuarios(id),
  versao          integer NOT NULL DEFAULT 1,
  CONSTRAINT uq_oacc UNIQUE (versao_id, centro_custo_id),
  CONSTRAINT ck_oacc_decisao CHECK ((status = 'PENDENTE') = (decidido_por IS NULL AND decidido_em IS NULL)),
  CONSTRAINT ck_oacc_rejeicao CHECK (status <> 'REJEITADO' OR erp.motivo_valido(motivo))
);
COMMENT ON TABLE erp.orcamentos_aprovacoes_cc IS 'Aprovacao do orcamento por centro de custo (gestor, delegado ou CONTROLLER). A versao so e APROVADA com todos os CCs com linhas aprovados.';
CREATE INDEX ix_oacc_cc ON erp.orcamentos_aprovacoes_cc (centro_custo_id);   -- FK / pendencias do gestor

CREATE TABLE erp.orcamento_politicas (
  id                    bigint GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
  empresa_id            bigint NOT NULL REFERENCES erp.empresas_unidades(id),
  plano_conta_id        bigint REFERENCES erp.plano_contas(id),
  centro_custo_id       bigint REFERENCES erp.centros_custo(id),
  modo                  erp.modo_controle NOT NULL,
  tolerancia_percentual numeric(5,2) NOT NULL DEFAULT 0,
  base_apuracao         erp.base_apuracao NOT NULL DEFAULT 'MENSAL',
  ativo                 boolean NOT NULL DEFAULT true,
  motivo_inativacao     text,
  inativado_em          timestamptz,
  inativado_por         bigint REFERENCES erp.usuarios(id),
  metadata              jsonb NOT NULL DEFAULT '{}'::jsonb,
  criado_em             timestamptz NOT NULL DEFAULT now(),
  criado_por            bigint NOT NULL DEFAULT erp.contexto_usuario_id() REFERENCES erp.usuarios(id),
  atualizado_em         timestamptz,
  atualizado_por        bigint REFERENCES erp.usuarios(id),
  versao                integer NOT NULL DEFAULT 1,
  CONSTRAINT uq_op_escopo UNIQUE NULLS NOT DISTINCT (empresa_id, plano_conta_id, centro_custo_id),
  CONSTRAINT ck_op_tolerancia CHECK (tolerancia_percentual BETWEEN 0 AND 100),
  CONSTRAINT ck_op_inativacao CHECK (
    (ativo AND motivo_inativacao IS NULL AND inativado_em IS NULL AND inativado_por IS NULL)
    OR (NOT ativo AND inativado_em IS NOT NULL AND inativado_por IS NOT NULL AND erp.motivo_valido(motivo_inativacao)))
);
COMMENT ON TABLE erp.orcamento_politicas IS 'Politica de controle de SOLICITACOES de despesa (nao de lancamentos realizados). Mais especifica vence: CC+conta > conta > CC > padrao da empresa.';
CREATE INDEX ix_op_conta ON erp.orcamento_politicas (plano_conta_id) WHERE plano_conta_id IS NOT NULL;   -- FK
CREATE INDEX ix_op_cc ON erp.orcamento_politicas (centro_custo_id) WHERE centro_custo_id IS NOT NULL;    -- FK

CREATE TABLE erp.solicitacoes_despesa (
  id                   bigint GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
  empresa_id           bigint NOT NULL REFERENCES erp.empresas_unidades(id),
  solicitante_id       bigint NOT NULL REFERENCES erp.usuarios(id),
  centro_custo_id      bigint NOT NULL REFERENCES erp.centros_custo(id),
  unidade_id           bigint REFERENCES erp.empresas_unidades(id),
  plano_conta_id       bigint NOT NULL REFERENCES erp.plano_contas(id),
  versao_orcamento_id  bigint REFERENCES erp.orcamentos_versoes(id),       -- versao controladora no momento da analise (gatilho)
  descricao            varchar(255) NOT NULL,
  valor                erp.dinheiro_positivo NOT NULL,
  competencia_prevista erp.competencia NOT NULL,
  status               erp.status_solicitacao NOT NULL DEFAULT 'RASCUNHO',
  -- snapshot da analise de orcamento: SEMPRE sobrescrito pelo gatilho (valores enviados pela API sao ignorados)
  orcado               numeric(15,2),
  realizado            numeric(15,2),
  comprometido         numeric(15,2),
  saldo_disponivel     numeric(15,2),
  excede_orcamento     boolean NOT NULL DEFAULT false,
  modo_controle        erp.modo_controle,
  justificativa_excesso text,
  aprovador_id         bigint REFERENCES erp.usuarios(id),
  decidido_em          timestamptz,
  motivo_decisao       text,
  cancelado_em         timestamptz,
  cancelado_por        bigint REFERENCES erp.usuarios(id),
  motivo_cancelamento  text,
  metadata             jsonb NOT NULL DEFAULT '{}'::jsonb,
  criado_em            timestamptz NOT NULL DEFAULT now(),
  criado_por           bigint NOT NULL DEFAULT erp.contexto_usuario_id() REFERENCES erp.usuarios(id),
  atualizado_em        timestamptz,
  atualizado_por       bigint REFERENCES erp.usuarios(id),
  versao               integer NOT NULL DEFAULT 1,
  CONSTRAINT ck_sol_decisao CHECK (status NOT IN ('APROVADA','REJEITADA','EFETIVADA') OR (aprovador_id IS NOT NULL AND decidido_em IS NOT NULL)),
  CONSTRAINT ck_sol_rejeicao CHECK (status <> 'REJEITADA' OR erp.motivo_valido(motivo_decisao)),
  CONSTRAINT ck_sol_cancelamento CHECK ((status = 'CANCELADA') = (cancelado_em IS NOT NULL AND cancelado_por IS NOT NULL AND motivo_cancelamento IS NOT NULL)),
  CONSTRAINT ck_sol_motivo_cancel CHECK (status <> 'CANCELADA' OR erp.motivo_valido(motivo_cancelamento)),
  CONSTRAINT ck_sol_aprovador_diferente CHECK (aprovador_id IS NULL OR aprovador_id <> solicitante_id),
  CONSTRAINT ck_sol_bloqueio CHECK (NOT (excede_orcamento AND modo_controle = 'BLOQUEIO' AND status IN ('APROVADA','EFETIVADA'))),
  CONSTRAINT ck_sol_alerta CHECK (NOT (excede_orcamento AND modo_controle = 'ALERTA' AND status IN ('APROVADA','EFETIVADA')) OR erp.motivo_valido(justificativa_excesso))
);
COMMENT ON TABLE erp.solicitacoes_despesa IS 'Solicitacao de despesa com controle orcamentario DB-enforced (CT004). Lancamentos realizados nunca sao bloqueados pelo orcamento.';
CREATE INDEX ix_sol_empresa_status ON erp.solicitacoes_despesa (empresa_id, status);                          -- fila de aprovacao / FK empresa
CREATE INDEX ix_sol_comprometido ON erp.solicitacoes_despesa (empresa_id, plano_conta_id, centro_custo_id, competencia_prevista) WHERE status = 'APROVADA';  -- "comprometido" em analisar_orcamento
CREATE INDEX ix_sol_solicitante ON erp.solicitacoes_despesa (solicitante_id);                                  -- minhas solicitacoes (FK)
CREATE INDEX ix_sol_cc ON erp.solicitacoes_despesa (centro_custo_id);                                          -- FK
CREATE INDEX ix_sol_conta ON erp.solicitacoes_despesa (plano_conta_id);                                        -- FK
CREATE INDEX ix_sol_unidade ON erp.solicitacoes_despesa (unidade_id) WHERE unidade_id IS NOT NULL;             -- FK
CREATE INDEX ix_sol_versao ON erp.solicitacoes_despesa (versao_orcamento_id) WHERE versao_orcamento_id IS NOT NULL;  -- FK
CREATE INDEX ix_sol_aprovador ON erp.solicitacoes_despesa (aprovador_id) WHERE aprovador_id IS NOT NULL;       -- FK

-- ------------------------------------------------------------- gatilhos: versoes
CREATE FUNCTION erp.usuario_e_controller_ativo(p_id bigint) RETURNS boolean
LANGUAGE sql STABLE SET search_path = pg_catalog, pg_temp AS
$$ SELECT EXISTS (SELECT 1 FROM erp.usuarios u WHERE u.id = p_id AND u.ativo AND u.perfil = 'CONTROLLER') $$;

CREATE FUNCTION erp.tg_orcamentos_versoes_regras() RETURNS trigger
LANGUAGE plpgsql SET search_path = pg_catalog, ext, pg_temp AS $$
DECLARE v_ator bigint; v_outros boolean;
BEGIN
  IF TG_OP = 'INSERT' THEN
    PERFORM erp.validar_empresa(NEW.empresa_id, 'versao de orcamento');
    IF NEW.status <> 'RASCUNHO' THEN
      PERFORM erp.levantar('CT005','A versao de orcamento nasce em RASCUNHO.', jsonb_build_object('status',NEW.status));
    END IF;
    NEW.aprovado_em := NULL; NEW.aprovado_por := NULL; NEW.cancelado_em := NULL; NEW.cancelado_por := NULL; NEW.motivo_cancelamento := NULL;
    RETURN NEW;
  END IF;

  v_ator := erp.contexto_exigir();
  IF NEW.empresa_id <> OLD.empresa_id OR NEW.ano <> OLD.ano OR NEW.tipo <> OLD.tipo THEN
    PERFORM erp.levantar('CT003','empresa_id, ano e tipo da versao sao imutaveis.', jsonb_build_object('id',OLD.id));
  END IF;
  -- aprovado_* so mudam na transicao para APROVADO e cancelado_* so na transicao para CANCELADO: valores forjados sao descartados
  IF NOT (NEW.status = 'APROVADO' AND OLD.status <> 'APROVADO') THEN NEW.aprovado_em := OLD.aprovado_em; NEW.aprovado_por := OLD.aprovado_por; END IF;
  IF NOT (NEW.status = 'CANCELADO' AND OLD.status <> 'CANCELADO') THEN
    NEW.cancelado_em := OLD.cancelado_em; NEW.cancelado_por := OLD.cancelado_por; NEW.motivo_cancelamento := OLD.motivo_cancelamento;
  END IF;

  IF NEW.status = OLD.status THEN
    IF OLD.status <> 'RASCUNHO' AND (to_jsonb(NEW) - 'atualizado_em' - 'atualizado_por' - 'versao') IS DISTINCT FROM (to_jsonb(OLD) - 'atualizado_em' - 'atualizado_por' - 'versao') THEN
      PERFORM erp.levantar('CT003', format('Versao %s e imutavel.', OLD.status), jsonb_build_object('id',OLD.id,'status',OLD.status));
    END IF;
    RETURN NEW;
  END IF;

  IF NOT ((OLD.status = 'RASCUNHO' AND NEW.status IN ('EM_APROVACAO','CANCELADO'))
       OR (OLD.status = 'EM_APROVACAO' AND NEW.status IN ('RASCUNHO','APROVADO','CANCELADO'))
       OR (OLD.status = 'APROVADO' AND NEW.status = 'SUBSTITUIDO')) THEN
    PERFORM erp.levantar('CT005', format('Transicao de status invalida: %s -> %s.', OLD.status, NEW.status),
                         jsonb_build_object('de',OLD.status,'para',NEW.status));
  END IF;

  IF NEW.status = 'EM_APROVACAO' AND NOT EXISTS (SELECT 1 FROM erp.orcamentos WHERE versao_id = OLD.id) THEN
    PERFORM erp.levantar('CT005','A versao nao tem linhas de orcamento.', jsonb_build_object('id',OLD.id));
  ELSIF NEW.status = 'CANCELADO' THEN
    IF NOT erp.motivo_valido(NEW.motivo_cancelamento) THEN
      PERFORM erp.levantar('CT005','Cancelamento exige justificativa de pelo menos 10 caracteres.', jsonb_build_object('id',OLD.id));
    END IF;
    NEW.cancelado_em := now(); NEW.cancelado_por := v_ator;
  ELSIF NEW.status = 'APROVADO' THEN
    IF NOT erp.usuario_e_controller_ativo(v_ator) THEN
      PERFORM erp.levantar('CT005','A aprovacao final do orcamento e exclusiva de um CONTROLLER ativo.', jsonb_build_object('usuario_id',v_ator));
    END IF;
    IF EXISTS (SELECT 1 FROM erp.orcamentos o WHERE o.versao_id = OLD.id AND NOT EXISTS
                 (SELECT 1 FROM erp.orcamentos_aprovacoes_cc a WHERE a.versao_id = o.versao_id AND a.centro_custo_id = o.centro_custo_id AND a.status = 'APROVADO')) THEN
      PERFORM erp.levantar('CT005','Todos os centros de custo com linhas precisam estar APROVADOS.', jsonb_build_object('id',OLD.id));
    END IF;
    NEW.aprovado_em := now(); NEW.aprovado_por := v_ator;
    IF NEW.tipo = 'FORECAST' THEN     -- o novo FORECAST aprovado substitui o anterior
      UPDATE erp.orcamentos_versoes SET status = 'SUBSTITUIDO'
       WHERE empresa_id = NEW.empresa_id AND ano = NEW.ano AND tipo = 'FORECAST' AND status = 'APROVADO' AND id <> NEW.id;
    END IF;
  ELSIF NEW.status = 'SUBSTITUIDO' THEN
    IF NOT erp.usuario_e_controller_ativo(v_ator) THEN
      PERFORM erp.levantar('CT005','Somente um CONTROLLER ativo substitui uma versao aprovada.', jsonb_build_object('usuario_id',v_ator));
    END IF;
  END IF;
  RETURN NEW;
END $$;
CREATE TRIGGER b10_regras BEFORE INSERT OR UPDATE ON erp.orcamentos_versoes FOR EACH ROW EXECUTE FUNCTION erp.tg_orcamentos_versoes_regras();

CREATE FUNCTION erp.tg_orcamentos_versoes_pos() RETURNS trigger
LANGUAGE plpgsql SET search_path = pg_catalog, ext, pg_temp AS $$
BEGIN
  IF NEW.status = 'EM_APROVACAO' THEN   -- 1 pendencia por CC com linhas; reenvio reinicia as decisoes
    INSERT INTO erp.orcamentos_aprovacoes_cc (versao_id, centro_custo_id)
    SELECT DISTINCT o.versao_id, o.centro_custo_id FROM erp.orcamentos o WHERE o.versao_id = NEW.id
    ON CONFLICT (versao_id, centro_custo_id) DO UPDATE SET status = 'PENDENTE';
  END IF;
  RETURN NULL;
END $$;
CREATE TRIGGER c10_pos AFTER UPDATE OF status ON erp.orcamentos_versoes FOR EACH ROW WHEN (OLD.status IS DISTINCT FROM NEW.status) EXECUTE FUNCTION erp.tg_orcamentos_versoes_pos();
SELECT erp.anexar_padrao('erp.orcamentos_versoes', 'MUTAVEL');

-- ------------------------------------------------------------- gatilhos: linhas
CREATE FUNCTION erp.tg_orcamentos_regras() RETURNS trigger
LANGUAGE plpgsql SET search_path = pg_catalog, ext, pg_temp AS $$
DECLARE v record; v_nat erp.natureza_conta; v_pre record;
BEGIN
  IF TG_OP = 'UPDATE' AND NEW.versao_id <> OLD.versao_id THEN
    PERFORM erp.levantar('CT003','versao_id da linha e imutavel.', jsonb_build_object('id',OLD.id));
  END IF;
  -- FORECAST: linhas de competencia FECHADA sao imutaveis (CT001). O lock de periodo vem ANTES das linhas (ordem de locks).
  SELECT empresa_id, tipo INTO v_pre FROM erp.orcamentos_versoes WHERE id = NEW.versao_id;
  IF FOUND AND v_pre.tipo = 'FORECAST' THEN PERFORM erp.travar_periodo(v_pre.empresa_id); END IF;
  SELECT id, empresa_id, ano, status, tipo INTO v FROM erp.orcamentos_versoes WHERE id = NEW.versao_id FOR SHARE;
  IF NOT FOUND THEN RETURN NEW; END IF;      -- a FK rejeita
  IF v.status <> 'RASCUNHO' THEN
    PERFORM erp.levantar('CT003', format('Linhas de orcamento so mudam com a versao em RASCUNHO (atual: %s).', v.status),
                         jsonb_build_object('versao_id',v.id,'status',v.status));
  END IF;
  IF v.tipo = 'FORECAST' THEN
    IF NEW.mes BETWEEN 1 AND 12 AND erp.periodo_fechado(v.empresa_id, make_date(NEW.ano::int, NEW.mes::int, 1))
       OR (TG_OP = 'UPDATE' AND OLD.mes BETWEEN 1 AND 12 AND erp.periodo_fechado(v.empresa_id, make_date(OLD.ano::int, OLD.mes::int, 1))) THEN
      PERFORM erp.levantar('CT001','Periodo fechado: linhas de FORECAST de competencia fechada nao podem ser criadas nem alteradas.',
                           jsonb_build_object('versao_id',v.id,'ano',NEW.ano,'mes',NEW.mes));
    END IF;
  END IF;
  NEW.empresa_id := v.empresa_id;
  IF NEW.ano <> v.ano THEN
    PERFORM erp.levantar('CT007','O ano da linha deve ser o ano da versao.', jsonb_build_object('ano',NEW.ano,'ano_versao',v.ano));
  END IF;
  PERFORM erp.validar_conta_analitica(NEW.plano_conta_id);
  PERFORM erp.validar_cc_analitico(NEW.centro_custo_id, NEW.empresa_id);
  IF NEW.unidade_id IS NOT NULL THEN PERFORM erp.validar_unidade(NEW.unidade_id, NEW.empresa_id, NEW.centro_custo_id); END IF;
  SELECT t.natureza INTO v_nat FROM erp.plano_contas p JOIN erp.plano_contas_tipos t ON t.codigo = p.tipo WHERE p.id = NEW.plano_conta_id;
  NEW.valor_assinado := CASE WHEN v_nat = 'RECEITA' THEN NEW.valor_previsto ELSE -NEW.valor_previsto END;
  RETURN NEW;
END $$;
CREATE TRIGGER b10_regras BEFORE INSERT OR UPDATE ON erp.orcamentos FOR EACH ROW EXECUTE FUNCTION erp.tg_orcamentos_regras();
SELECT erp.anexar_padrao('erp.orcamentos', 'MUTAVEL', 'competencia,valor_assinado,empresa_id');

-- ------------------------------------------------------------- gatilhos: aprovacao por CC
CREATE FUNCTION erp.tg_oacc_regras() RETURNS trigger
LANGUAGE plpgsql SET search_path = pg_catalog, ext, pg_temp AS $$
DECLARE v_status erp.status_orcamento; v_ator bigint; v_gestor bigint; v_ok boolean;
BEGIN
  SELECT status INTO v_status FROM erp.orcamentos_versoes WHERE id = NEW.versao_id;
  IF TG_OP = 'INSERT' THEN
    NEW.status := 'PENDENTE'; NEW.decidido_por := NULL; NEW.decidido_em := NULL; NEW.motivo := NULL;
    RETURN NEW;
  END IF;
  IF v_status IS DISTINCT FROM 'EM_APROVACAO' THEN
    PERFORM erp.levantar('CT003','Aprovacoes por CC so mudam com a versao EM_APROVACAO.', jsonb_build_object('versao_id',NEW.versao_id,'status',v_status));
  END IF;
  IF NEW.versao_id <> OLD.versao_id OR NEW.centro_custo_id <> OLD.centro_custo_id THEN
    PERFORM erp.levantar('CT003','versao_id e centro_custo_id sao imutaveis.', jsonb_build_object('id',OLD.id));
  END IF;
  IF NEW.status = 'PENDENTE' THEN
    NEW.decidido_por := NULL; NEW.decidido_em := NULL; NEW.motivo := NULL;
  ELSE
    IF NEW.status = OLD.status THEN
      PERFORM erp.levantar('CT003','A decisao ja foi registrada; reenvie a versao para reabrir.', jsonb_build_object('id',OLD.id));
    END IF;
    v_ator := erp.contexto_exigir();
    SELECT gestor_id INTO v_gestor FROM erp.centros_custo WHERE id = NEW.centro_custo_id;
    v_ok := erp.usuario_e_controller_ativo(v_ator)
         OR (EXISTS (SELECT 1 FROM erp.usuarios u WHERE u.id = v_ator AND u.ativo)
             AND (v_gestor = v_ator OR EXISTS (SELECT 1 FROM erp.usuarios_centros_custo_acesso d WHERE d.usuario_id = v_ator AND d.centro_custo_id = NEW.centro_custo_id)));
    IF NOT v_ok THEN
      PERFORM erp.levantar('CT005','Somente o gestor do CC, um delegado ou um CONTROLLER decide a aprovacao do CC.',
                           jsonb_build_object('centro_custo_id',NEW.centro_custo_id,'usuario_id',v_ator));
    END IF;
    IF NEW.status = 'REJEITADO' AND NOT erp.motivo_valido(NEW.motivo) THEN
      PERFORM erp.levantar('CT005','Rejeicao exige motivo de pelo menos 10 caracteres.', jsonb_build_object('id',OLD.id));
    END IF;
    NEW.decidido_por := v_ator; NEW.decidido_em := now();
  END IF;
  RETURN NEW;
END $$;
CREATE TRIGGER b10_regras BEFORE INSERT OR UPDATE ON erp.orcamentos_aprovacoes_cc FOR EACH ROW EXECUTE FUNCTION erp.tg_oacc_regras();
SELECT erp.anexar_padrao('erp.orcamentos_aprovacoes_cc', 'MUTAVEL');

-- ------------------------------------------------------------- gatilhos: politicas
CREATE FUNCTION erp.tg_orcamento_politicas_regras() RETURNS trigger
LANGUAGE plpgsql SET search_path = pg_catalog, ext, pg_temp AS $$
BEGIN
  PERFORM erp.validar_empresa(NEW.empresa_id, 'politica de orcamento');
  IF NEW.plano_conta_id IS NOT NULL THEN PERFORM erp.validar_conta_analitica(NEW.plano_conta_id, false); END IF;
  IF NEW.centro_custo_id IS NOT NULL THEN PERFORM erp.validar_cc_analitico(NEW.centro_custo_id, NEW.empresa_id, false); END IF;
  RETURN NEW;
END $$;
CREATE TRIGGER b10_regras BEFORE INSERT OR UPDATE ON erp.orcamento_politicas FOR EACH ROW EXECUTE FUNCTION erp.tg_orcamento_politicas_regras();
SELECT erp.anexar_padrao('erp.orcamento_politicas', 'MUTAVEL_INATIVAVEL');

-- ############################################################################################################
-- ## 0007_lancamentos.sql   [executa como: erp_owner (SET ROLE erp_owner)]
-- ############################################################################################################
-- 0007_lancamentos.sql  --  erp_owner  --  lancamentos (titulos, regime de competencia) e lancamentos_rateio (fato da DRE).
-- Regras: trava de periodo (marca d'agua), soft delete com justificativa, estorno somente com periodo FECHADO, rateio fechado a cada commit.
-- Erros: CT001 periodo fechado | CT002 rateio invalido | CT003 imutavel | CT005 estado invalido | CT007 referencia/hierarquia invalida.

CREATE TABLE erp.lancamentos (
  id                         bigint GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
  empresa_id                 bigint NOT NULL REFERENCES erp.empresas_unidades(id),
  tipo                       erp.tipo_lancamento NOT NULL,
  origem                     erp.origem_lancamento NOT NULL DEFAULT 'MANUAL',
  descricao                  varchar(255) NOT NULL,
  documento                  varchar(60),
  parceiro_id                bigint REFERENCES erp.parceiros(id),
  contraparte_empresa_id     bigint REFERENCES erp.empresas_unidades(id),    -- intercompany: denormalizado do parceiro (gatilho, imutavel)
  plano_conta_id             bigint NOT NULL REFERENCES erp.plano_contas(id),
  conta_bancaria_id          bigint REFERENCES erp.contas_bancarias(id),     -- conta esperada (a liquidacao informa a efetiva)
  valor_total                erp.dinheiro_positivo NOT NULL,
  valor_pago                 erp.dinheiro_nao_negativo NOT NULL DEFAULT 0,    -- mantido a partir das liquidacoes (validado por gatilho)
  data_competencia           date NOT NULL,                                   -- fato gerador: DRE e trava de periodo
  data_vencimento            date NOT NULL,
  data_pagamento             date,                                            -- data da ultima liquidacao quando LIQUIDADO
  status                     erp.status_lancamento NOT NULL DEFAULT 'ABERTO',
  movimenta_caixa            boolean NOT NULL DEFAULT true,
  estorno_de_id              bigint REFERENCES erp.lancamentos(id),
  lancamento_relacionado_id  bigint REFERENCES erp.lancamentos(id),
  solicitacao_id             bigint REFERENCES erp.solicitacoes_despesa(id),
  parcela_numero             smallint,
  parcela_total              smallint,
  grupo_parcelamento         uuid,
  sinal                      smallint GENERATED ALWAYS AS (((CASE WHEN tipo = 'RECEBER' THEN 1 ELSE -1 END) * (CASE WHEN estorno_de_id IS NULL THEN 1 ELSE -1 END))::smallint) STORED,
  valor_assinado             numeric(15,2) GENERATED ALWAYS AS (valor_total * ((CASE WHEN tipo = 'RECEBER' THEN 1 ELSE -1 END) * (CASE WHEN estorno_de_id IS NULL THEN 1 ELSE -1 END))) STORED,
  cancelado_em               timestamptz,
  cancelado_por              bigint REFERENCES erp.usuarios(id),
  motivo_cancelamento        text,
  motivo_estorno             text,                                            -- obrigatorio (>= 10 caracteres) no lancamento de estorno
  observacoes                text,
  metadata                   jsonb NOT NULL DEFAULT '{}'::jsonb,
  criado_em                  timestamptz NOT NULL DEFAULT now(),
  criado_por                 bigint NOT NULL DEFAULT erp.contexto_usuario_id() REFERENCES erp.usuarios(id),
  atualizado_em              timestamptz,
  atualizado_por             bigint REFERENCES erp.usuarios(id),
  versao                     integer NOT NULL DEFAULT 1,
  CONSTRAINT ck_lanc_cancelamento CHECK ((status = 'CANCELADO') = (cancelado_em IS NOT NULL AND cancelado_por IS NOT NULL AND motivo_cancelamento IS NOT NULL)),
  CONSTRAINT ck_lanc_motivo CHECK (status <> 'CANCELADO' OR erp.motivo_valido(motivo_cancelamento)),
  CONSTRAINT ck_lanc_efetivado_sem_caixa CHECK (status <> 'EFETIVADO' OR NOT movimenta_caixa),
  CONSTRAINT ck_lanc_sem_caixa_status CHECK (movimenta_caixa OR status IN ('EFETIVADO','CANCELADO')),
  CONSTRAINT ck_lanc_estorno CHECK ((origem = 'ESTORNO') = (estorno_de_id IS NOT NULL)),
  CONSTRAINT ck_lanc_motivo_estorno CHECK ((estorno_de_id IS NULL AND motivo_estorno IS NULL) OR (estorno_de_id IS NOT NULL AND erp.motivo_valido(motivo_estorno))),
  CONSTRAINT ck_lanc_estorno_sem_caixa CHECK (origem <> 'ESTORNO' OR NOT movimenta_caixa),
  CONSTRAINT ck_lanc_relacionado CHECK (origem NOT IN ('JUROS','MULTA','DESCONTO','RECLASSIFICACAO') OR lancamento_relacionado_id IS NOT NULL),
  CONSTRAINT ck_lanc_reclassificacao CHECK (origem <> 'RECLASSIFICACAO' OR NOT movimenta_caixa),
  CONSTRAINT ck_lanc_auto_ref CHECK (estorno_de_id IS DISTINCT FROM id AND lancamento_relacionado_id IS DISTINCT FROM id),
  CONSTRAINT ck_lanc_pago CHECK (valor_pago <= valor_total),
  CONSTRAINT ck_lanc_status_pago CHECK (CASE status
        WHEN 'ABERTO'    THEN valor_pago = 0
        WHEN 'PARCIAL'   THEN valor_pago > 0 AND valor_pago < valor_total
        WHEN 'LIQUIDADO' THEN valor_pago = valor_total
        WHEN 'ESTORNADO' THEN valor_pago < valor_total
        WHEN 'EFETIVADO' THEN valor_pago = 0
        ELSE valor_pago = 0 END),
  CONSTRAINT ck_lanc_data_pagamento CHECK ((status = 'LIQUIDADO') = (data_pagamento IS NOT NULL)),
  CONSTRAINT ck_lanc_parcela CHECK ((parcela_numero IS NULL) = (parcela_total IS NULL) AND (parcela_numero IS NULL) = (grupo_parcelamento IS NULL)
                                    AND (parcela_numero IS NULL OR (parcela_numero >= 1 AND parcela_numero <= parcela_total)))
);
COMMENT ON TABLE erp.lancamentos IS 'Titulos a pagar/receber (modelo gerencial de lancamento unico). Nunca excluidos: cancelamento com justificativa; periodos fechados so se corrigem por estorno em periodo aberto.';
COMMENT ON COLUMN erp.lancamentos.sinal IS 'RECEBER +1 / PAGAR -1, invertido quando e estorno.';
COMMENT ON COLUMN erp.lancamentos.valor_assinado IS 'valor_total * sinal (efeito no resultado).';
-- um lancamento ativo por solicitacao; cancelar o lancamento libera a solicitacao (volta a APROVADA) para um novo
CREATE UNIQUE INDEX uq_lanc_solicitacao ON erp.lancamentos (solicitacao_id) WHERE status <> 'CANCELADO';
CREATE UNIQUE INDEX uq_lanc_estorno_ativo ON erp.lancamentos (estorno_de_id) WHERE status <> 'CANCELADO';   -- um estorno ativo por original

CREATE TABLE erp.lancamentos_rateio (
  id                     bigint GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
  lancamento_id          bigint NOT NULL REFERENCES erp.lancamentos(id),
  centro_custo_id        bigint NOT NULL REFERENCES erp.centros_custo(id),
  unidade_id             bigint NOT NULL REFERENCES erp.empresas_unidades(id),
  tipo_rateio            erp.tipo_rateio NOT NULL,
  percentual             erp.percentual,
  valor                  erp.dinheiro_positivo NOT NULL,                -- sempre materializado (a API calcula pelo maior resto)
  ativo                  boolean NOT NULL DEFAULT true,
  inativado_em           timestamptz,
  inativado_por          bigint REFERENCES erp.usuarios(id),
  -- colunas de fato denormalizadas: SEMPRE sobrescritas pelo gatilho a partir do lancamento pai
  empresa_id             bigint NOT NULL REFERENCES erp.empresas_unidades(id),
  data_competencia       date NOT NULL,
  competencia            date NOT NULL,
  plano_conta_id         bigint NOT NULL REFERENCES erp.plano_contas(id),
  contraparte_empresa_id bigint REFERENCES erp.empresas_unidades(id),
  valor_assinado         numeric(15,2) NOT NULL,
  vigente                boolean NOT NULL,
  criado_em              timestamptz NOT NULL DEFAULT now(),
  criado_por             bigint NOT NULL DEFAULT erp.contexto_usuario_id() REFERENCES erp.usuarios(id),
  atualizado_em          timestamptz,
  atualizado_por         bigint REFERENCES erp.usuarios(id),
  versao                 integer NOT NULL DEFAULT 1,
  CONSTRAINT ck_rateio_percentual CHECK ((tipo_rateio = 'PERCENTUAL') = (percentual IS NOT NULL)),
  CONSTRAINT ck_rateio_inativacao CHECK (ativo = (inativado_em IS NULL AND inativado_por IS NULL))
);
COMMENT ON TABLE erp.lancamentos_rateio IS 'Linhas de rateio por CC/unidade = tabela de fatos da DRE. Editar rateio de lancamento aberto = inativar linhas + inserir novas (sem DELETE). Colunas denormalizadas nao sao graváveis pela aplicacao.';
CREATE UNIQUE INDEX uq_rateio_ativo ON erp.lancamentos_rateio (lancamento_id, centro_custo_id, unidade_id) WHERE ativo;   -- sem linha ativa duplicada

-- ------------------------------------------------------------- lancamentos: INSERT
CREATE FUNCTION erp.tg_lancamentos_ins() RETURNS trigger
LANGUAGE plpgsql SET search_path = pg_catalog, ext, pg_temp AS $$
DECLARE o record; c record; v_emp_parceiro bigint;
BEGIN
  PERFORM erp.validar_empresa(NEW.empresa_id, 'lancamento');
  PERFORM erp.travar_periodo(NEW.empresa_id);                              -- (1) advisory do periodo
  IF erp.periodo_fechado(NEW.empresa_id, NEW.data_competencia) THEN
    PERFORM erp.levantar('CT001','Periodo fechado: a competencia informada nao aceita novos lancamentos.',
      jsonb_build_object('empresa_id',NEW.empresa_id,'data_competencia',NEW.data_competencia));
  END IF;
  NEW.valor_pago := 0; NEW.data_pagamento := NULL;
  NEW.cancelado_em := NULL; NEW.cancelado_por := NULL; NEW.motivo_cancelamento := NULL;

  IF NEW.estorno_de_id IS NOT NULL THEN
    IF NOT erp.motivo_valido(NEW.motivo_estorno) THEN
      PERFORM erp.levantar('CT005','Estorno exige justificativa (motivo_estorno) de pelo menos 10 caracteres.',jsonb_build_object('estorno_de_id',NEW.estorno_de_id));
    END IF;
    SELECT * INTO o FROM erp.lancamentos WHERE id = NEW.estorno_de_id FOR UPDATE;           -- (2) linha do original
    IF NOT FOUND THEN PERFORM erp.levantar('CT005','Lancamento original do estorno inexistente.',jsonb_build_object('estorno_de_id',NEW.estorno_de_id)); END IF;
    IF NOT erp.periodo_fechado(o.empresa_id, o.data_competencia) THEN
      PERFORM erp.levantar('CT005','Estorno so e permitido quando o periodo do lancamento original esta FECHADO; em periodo aberto edite ou cancele.',
        jsonb_build_object('estorno_de_id',o.id,'data_competencia',o.data_competencia));
    END IF;
    IF o.status = 'CANCELADO' OR o.origem = 'ESTORNO' THEN
      PERFORM erp.levantar('CT005','Nao se estorna lancamento cancelado nem outro estorno.',jsonb_build_object('estorno_de_id',o.id,'status',o.status,'origem',o.origem));
    END IF;
    IF EXISTS (SELECT 1 FROM erp.lancamentos e WHERE e.estorno_de_id = o.id AND e.status <> 'CANCELADO') THEN
      PERFORM erp.levantar('CT005','O lancamento original ja possui estorno ativo.',jsonb_build_object('estorno_de_id',o.id));
    END IF;
    IF NEW.empresa_id <> o.empresa_id OR NEW.tipo <> o.tipo OR NEW.plano_conta_id <> o.plano_conta_id OR NEW.valor_total <> o.valor_total THEN
      PERFORM erp.levantar('CT005','O estorno deve ter a mesma empresa, tipo, conta e valor do original.',jsonb_build_object('estorno_de_id',o.id));
    END IF;
    NEW.status := 'EFETIVADO'; NEW.movimenta_caixa := false;
    NEW.parceiro_id := o.parceiro_id; NEW.contraparte_empresa_id := o.contraparte_empresa_id;
  ELSE
    NEW.motivo_estorno := NULL;
    IF NEW.status NOT IN ('ABERTO','EFETIVADO') THEN
      PERFORM erp.levantar('CT005','Status inicial invalido: use ABERTO (ou EFETIVADO para lancamento sem caixa).',jsonb_build_object('status',NEW.status));
    END IF;
    IF NEW.parceiro_id IS NULL THEN NEW.contraparte_empresa_id := NULL;
    ELSE SELECT empresa_grupo_id INTO NEW.contraparte_empresa_id FROM erp.parceiros WHERE id = NEW.parceiro_id; END IF;
  END IF;

  PERFORM erp.validar_conta_analitica(NEW.plano_conta_id, NEW.estorno_de_id IS NULL);
  IF NEW.conta_bancaria_id IS NOT NULL THEN
    SELECT empresa_id, ativo INTO c FROM erp.contas_bancarias WHERE id = NEW.conta_bancaria_id;
    IF c.empresa_id IS DISTINCT FROM NEW.empresa_id THEN
      PERFORM erp.levantar('CT007','A conta bancaria pertence a outra empresa.',jsonb_build_object('conta_bancaria_id',NEW.conta_bancaria_id));
    END IF;
    IF NOT c.ativo AND NEW.estorno_de_id IS NULL THEN
      PERFORM erp.levantar('CT007','Conta bancaria inativa.',jsonb_build_object('conta_bancaria_id',NEW.conta_bancaria_id));
    END IF;
  END IF;
  IF NEW.lancamento_relacionado_id IS NOT NULL AND NOT EXISTS
     (SELECT 1 FROM erp.lancamentos r WHERE r.id = NEW.lancamento_relacionado_id AND r.empresa_id = NEW.empresa_id) THEN
    PERFORM erp.levantar('CT007','O lancamento relacionado deve existir e ser da mesma empresa.',jsonb_build_object('lancamento_relacionado_id',NEW.lancamento_relacionado_id));
  END IF;
  RETURN NEW;
END $$;
CREATE TRIGGER b10_insercao BEFORE INSERT ON erp.lancamentos FOR EACH ROW EXECUTE FUNCTION erp.tg_lancamentos_ins();

-- ------------------------------------------------------------- lancamentos: UPDATE
CREATE FUNCTION erp.tg_lancamentos_upd() RETURNS trigger
LANGUAGE plpgsql SET search_path = pg_catalog, ext, pg_temp AS $$
DECLARE
  v_ign text[] := ARRAY['status','valor_pago','data_pagamento','versao','atualizado_em','atualizado_por','sinal','valor_assinado'];
  v_derivado numeric; v_ult date; v_estorno_ativo boolean; c record;
BEGIN
  IF NEW.empresa_id <> OLD.empresa_id OR NEW.tipo <> OLD.tipo OR NEW.origem <> OLD.origem
     OR NEW.estorno_de_id IS DISTINCT FROM OLD.estorno_de_id OR NEW.parceiro_id IS DISTINCT FROM OLD.parceiro_id
     OR NEW.contraparte_empresa_id IS DISTINCT FROM OLD.contraparte_empresa_id OR NEW.solicitacao_id IS DISTINCT FROM OLD.solicitacao_id
     OR NEW.lancamento_relacionado_id IS DISTINCT FROM OLD.lancamento_relacionado_id THEN
    PERFORM erp.levantar('CT003','empresa_id, tipo, origem, parceiro_id, estorno_de_id, solicitacao_id e lancamento_relacionado_id sao imutaveis.',jsonb_build_object('id',OLD.id));
  END IF;
  -- estorno salvo e imutavel (so se cancela, com motivo, enquanto o periodo esta aberto)
  IF NEW.motivo_estorno IS DISTINCT FROM OLD.motivo_estorno
     OR (OLD.estorno_de_id IS NOT NULL AND (NEW.valor_total <> OLD.valor_total OR NEW.plano_conta_id <> OLD.plano_conta_id
         OR NEW.data_competencia <> OLD.data_competencia OR NEW.descricao IS DISTINCT FROM OLD.descricao)) THEN
    PERFORM erp.levantar('CT003','Lancamento de estorno e imutavel: valor, conta, competencia, descricao e motivo nao mudam (apenas cancelamento com motivo).',jsonb_build_object('id',OLD.id));
  END IF;
  -- lancamento nascido de solicitacao aprovada: valor e conta imutaveis (o centro de custo e fixado no rateio, ver tg_rateio_regras)
  IF OLD.solicitacao_id IS NOT NULL AND (NEW.valor_total <> OLD.valor_total OR NEW.plano_conta_id <> OLD.plano_conta_id) THEN
    PERFORM erp.levantar('CT003','Lancamento de solicitacao: valor_total e plano_conta_id sao imutaveis (cancele para reabrir a solicitacao).',jsonb_build_object('id',OLD.id,'solicitacao_id',OLD.solicitacao_id));
  END IF;
  PERFORM erp.travar_periodo(OLD.empresa_id);

  IF erp.periodo_fechado(OLD.empresa_id, OLD.data_competencia) THEN
    -- periodo fechado: so o fluxo de pagamento/estorno (status, valor_pago, data_pagamento) pode mudar
    IF (to_jsonb(NEW) - v_ign) IS DISTINCT FROM (to_jsonb(OLD) - v_ign) THEN
      PERFORM erp.levantar('CT001','Periodo fechado: o lancamento nao pode ser alterado; corrija por estorno em periodo aberto.',
        jsonb_build_object('id',OLD.id,'data_competencia',OLD.data_competencia));
    END IF;
    IF NEW.status IS DISTINCT FROM OLD.status AND NOT (OLD.status IN ('ABERTO','PARCIAL','LIQUIDADO','ESTORNADO') AND NEW.status IN ('ABERTO','PARCIAL','LIQUIDADO','ESTORNADO')) THEN
      PERFORM erp.levantar('CT001','Periodo fechado: transicao de status nao permitida.',jsonb_build_object('id',OLD.id,'de',OLD.status,'para',NEW.status));
    END IF;
  ELSE
    IF NEW.data_competencia <> OLD.data_competencia AND erp.periodo_fechado(NEW.empresa_id, NEW.data_competencia) THEN
      PERFORM erp.levantar('CT001','Periodo fechado: nao e possivel mover o lancamento para uma competencia fechada.',
        jsonb_build_object('id',OLD.id,'data_competencia',NEW.data_competencia));
    END IF;
  END IF;

  IF OLD.status = 'CANCELADO' THEN
    PERFORM erp.levantar('CT003','Lancamento cancelado e imutavel.',jsonb_build_object('id',OLD.id));
  END IF;

  -- DESCONTO abatido por liquidacao ABATIMENTO nao revertida: nao se cancela nem muda valor/conta
  IF OLD.origem = 'DESCONTO' AND (NEW.status = 'CANCELADO' OR NEW.valor_total <> OLD.valor_total OR NEW.plano_conta_id <> OLD.plano_conta_id)
     AND EXISTS (SELECT 1 FROM erp.lancamentos_liquidacoes q WHERE q.lancamento_abatimento_id = OLD.id AND q.estorno_de_id IS NULL
                   AND NOT EXISTS (SELECT 1 FROM erp.lancamentos_liquidacoes r WHERE r.estorno_de_id = q.id)) THEN
    PERFORM erp.levantar('CT005','Desconto utilizado em abatimento: reverta a liquidacao ABATIMENTO antes de cancelar ou alterar valor/conta.',jsonb_build_object('id',OLD.id));
  END IF;

  -- cancelamento (soft delete)
  IF NEW.status = 'CANCELADO' THEN
    IF OLD.status NOT IN ('ABERTO','EFETIVADO') OR OLD.valor_pago > 0 THEN
      PERFORM erp.levantar('CT005','Somente lancamento ABERTO/EFETIVADO sem pagamentos pode ser cancelado (use liquidacao-reversa/estorno).',
        jsonb_build_object('id',OLD.id,'status',OLD.status,'valor_pago',OLD.valor_pago));
    END IF;
    IF NOT erp.motivo_valido(NEW.motivo_cancelamento) THEN
      PERFORM erp.levantar('CT005','Cancelamento exige justificativa de pelo menos 10 caracteres.',jsonb_build_object('id',OLD.id));
    END IF;
    IF EXISTS (SELECT 1 FROM erp.lancamentos e WHERE e.estorno_de_id = OLD.id AND e.status <> 'CANCELADO') THEN
      PERFORM erp.levantar('CT005','Lancamento com estorno ativo nao pode ser cancelado.',jsonb_build_object('id',OLD.id));
    END IF;
    NEW.cancelado_em := now(); NEW.cancelado_por := erp.contexto_exigir();
  ELSE
    NEW.cancelado_em := OLD.cancelado_em; NEW.cancelado_por := OLD.cancelado_por; NEW.motivo_cancelamento := OLD.motivo_cancelamento;
  END IF;

  -- pagamento/estorno: valor_pago, data_pagamento e status so mudam coerentemente com as liquidacoes e estornos reais
  IF NEW.valor_pago IS DISTINCT FROM OLD.valor_pago OR NEW.data_pagamento IS DISTINCT FROM OLD.data_pagamento
     OR (NEW.status IS DISTINCT FROM OLD.status AND NEW.status <> 'CANCELADO') THEN
    SELECT pago, ultima INTO v_derivado, v_ult FROM erp.pagamento_derivado(OLD.id);
    IF NEW.valor_pago <> v_derivado THEN
      PERFORM erp.levantar('CT005','valor_pago so muda por liquidacao: difere da soma das liquidacoes.',
        jsonb_build_object('id',OLD.id,'valor_pago',NEW.valor_pago,'soma_liquidacoes',v_derivado));
    END IF;
    IF NEW.data_pagamento IS DISTINCT FROM (CASE WHEN NEW.status = 'LIQUIDADO' THEN v_ult ELSE NULL END) THEN
      PERFORM erp.levantar('CT005','data_pagamento deve ser a data da ultima liquidacao (somente quando LIQUIDADO).',jsonb_build_object('id',OLD.id));
    END IF;
    IF NEW.status IS DISTINCT FROM OLD.status THEN
      v_estorno_ativo := EXISTS (SELECT 1 FROM erp.lancamentos e WHERE e.estorno_de_id = OLD.id AND e.status <> 'CANCELADO');
      IF NEW.status = 'ESTORNADO' AND NOT (OLD.status IN ('ABERTO','PARCIAL','LIQUIDADO') AND v_estorno_ativo) THEN
        PERFORM erp.levantar('CT005','ESTORNADO so e atribuido por um estorno ativo (titulo ABERTO/PARCIAL, ou LIQUIDADO apos reversao de liquidacao).',jsonb_build_object('id',OLD.id));
      ELSIF OLD.status = 'ESTORNADO' AND v_estorno_ativo THEN
        PERFORM erp.levantar('CT005','Titulo ESTORNADO so reabre quando o estorno for cancelado.',jsonb_build_object('id',OLD.id));
      ELSIF OLD.status = 'EFETIVADO' OR NEW.status = 'EFETIVADO' THEN
        PERFORM erp.levantar('CT005','Transicao de status invalida.',jsonb_build_object('id',OLD.id,'de',OLD.status,'para',NEW.status));
      END IF;
    END IF;
  END IF;

  IF NOT erp.periodo_fechado(OLD.empresa_id, OLD.data_competencia) THEN
    IF NEW.valor_total <> OLD.valor_total AND OLD.valor_pago > 0 THEN
      PERFORM erp.levantar('CT005','valor_total nao pode mudar em titulo com pagamentos.',jsonb_build_object('id',OLD.id));
    END IF;
    IF NEW.plano_conta_id <> OLD.plano_conta_id THEN PERFORM erp.validar_conta_analitica(NEW.plano_conta_id); END IF;
    IF NEW.conta_bancaria_id IS DISTINCT FROM OLD.conta_bancaria_id AND NEW.conta_bancaria_id IS NOT NULL THEN
      SELECT empresa_id, ativo INTO c FROM erp.contas_bancarias WHERE id = NEW.conta_bancaria_id;
      IF c.empresa_id IS DISTINCT FROM NEW.empresa_id OR NOT c.ativo THEN
        PERFORM erp.levantar('CT007','Conta bancaria invalida (outra empresa ou inativa).',jsonb_build_object('conta_bancaria_id',NEW.conta_bancaria_id));
      END IF;
    END IF;
  END IF;
  RETURN NEW;
END $$;
CREATE TRIGGER b20_atualizacao BEFORE UPDATE ON erp.lancamentos FOR EACH ROW EXECUTE FUNCTION erp.tg_lancamentos_upd();

-- ------------------------------------------------------------- lancamentos: AFTER (estorno espelha rateio; propagacao; reabertura)
CREATE FUNCTION erp.tg_lancamentos_pos_ins() RETURNS trigger
LANGUAGE plpgsql SET search_path = pg_catalog, ext, pg_temp AS $$
BEGIN
  IF NEW.estorno_de_id IS NOT NULL THEN
    INSERT INTO erp.lancamentos_rateio (lancamento_id, centro_custo_id, unidade_id, tipo_rateio, percentual, valor)
    SELECT NEW.id, centro_custo_id, unidade_id, tipo_rateio, percentual, valor
      FROM erp.lancamentos_rateio WHERE lancamento_id = NEW.estorno_de_id AND ativo ORDER BY id;
    UPDATE erp.lancamentos SET status = 'ESTORNADO' WHERE id = NEW.estorno_de_id AND status IN ('ABERTO','PARCIAL');
  END IF;
  RETURN NULL;
END $$;
CREATE TRIGGER c10_pos_insercao AFTER INSERT ON erp.lancamentos FOR EACH ROW EXECUTE FUNCTION erp.tg_lancamentos_pos_ins();

CREATE FUNCTION erp.tg_lancamentos_pos_upd() RETURNS trigger
LANGUAGE plpgsql SET search_path = pg_catalog, ext, pg_temp AS $$
BEGIN
  IF OLD.data_competencia IS DISTINCT FROM NEW.data_competencia OR OLD.plano_conta_id <> NEW.plano_conta_id
     OR (OLD.status = 'CANCELADO') <> (NEW.status = 'CANCELADO') THEN
    UPDATE erp.lancamentos_rateio SET ativo = ativo WHERE lancamento_id = NEW.id;     -- gatilho do rateio recalcula as colunas denormalizadas
  END IF;
  IF NEW.status = 'CANCELADO' AND OLD.status <> 'CANCELADO' AND NEW.solicitacao_id IS NOT NULL THEN
    -- unico caminho EFETIVADA -> APROVADA (tg_solicitacoes_regras so aceita a partir de gatilho aninhado, com o lancamento cancelado)
    UPDATE erp.solicitacoes_despesa SET status = 'APROVADA' WHERE id = NEW.solicitacao_id AND status = 'EFETIVADA';
  END IF;
  IF NEW.status = 'CANCELADO' AND OLD.status <> 'CANCELADO' AND NEW.estorno_de_id IS NOT NULL THEN
    UPDATE erp.lancamentos SET status = (CASE WHEN valor_pago = 0 THEN 'ABERTO' ELSE 'PARCIAL' END)::erp.status_lancamento
     WHERE id = NEW.estorno_de_id AND status = 'ESTORNADO';                            -- cancelar o estorno reabre o original
  END IF;
  RETURN NULL;
END $$;
CREATE TRIGGER c20_pos_atualizacao AFTER UPDATE ON erp.lancamentos FOR EACH ROW EXECUTE FUNCTION erp.tg_lancamentos_pos_upd();
SELECT erp.anexar_padrao('erp.lancamentos', 'MUTAVEL', 'sinal,valor_assinado');

-- ------------------------------------------------------------- rateio
CREATE FUNCTION erp.tg_rateio_regras() RETURNS trigger
LANGUAGE plpgsql SET search_path = pg_catalog, ext, pg_temp AS $$
DECLARE p record; v_cc_sol bigint;
BEGIN
  SELECT l.empresa_id, l.data_competencia, l.plano_conta_id, l.sinal, l.status, l.estorno_de_id, l.contraparte_empresa_id, l.solicitacao_id
    INTO p FROM erp.lancamentos l WHERE l.id = NEW.lancamento_id FOR NO KEY UPDATE;    -- (2) linha do pai antes das filhas
  IF NOT FOUND THEN RETURN NEW; END IF;                                               -- a FK rejeita
  PERFORM erp.travar_periodo(p.empresa_id);
  -- rateio de ESTORNO so nasce do espelho (AFTER INSERT do estorno / propagacao): escrita direta (gatilho em nivel 1) e proibida
  IF p.estorno_de_id IS NOT NULL AND pg_trigger_depth() <= 1 THEN
    PERFORM erp.levantar('CT003','O rateio de um estorno e espelhado do original: insercao/alteracao direta e proibida.',
                         jsonb_build_object('lancamento_id',NEW.lancamento_id));
  END IF;
  IF erp.periodo_fechado(p.empresa_id, p.data_competencia) THEN
    PERFORM erp.levantar('CT001','Periodo fechado: o rateio nao pode ser alterado.',
      jsonb_build_object('lancamento_id',NEW.lancamento_id,'data_competencia',p.data_competencia));
  END IF;

  IF TG_OP = 'INSERT' THEN
    IF p.status = 'CANCELADO' THEN
      PERFORM erp.levantar('CT003','Lancamento cancelado: rateio imutavel.',jsonb_build_object('lancamento_id',NEW.lancamento_id));
    END IF;
    IF NOT NEW.ativo THEN PERFORM erp.levantar('CT005','Linha de rateio nasce ativa.',jsonb_build_object('lancamento_id',NEW.lancamento_id)); END IF;
    NEW.inativado_em := NULL; NEW.inativado_por := NULL;
    IF p.solicitacao_id IS NOT NULL THEN       -- lancamento de solicitacao: o CC e o da solicitacao aprovada (imutavel)
      SELECT centro_custo_id INTO v_cc_sol FROM erp.solicitacoes_despesa WHERE id = p.solicitacao_id;
      IF NEW.centro_custo_id IS DISTINCT FROM v_cc_sol THEN
        PERFORM erp.levantar('CT003','Lancamento de solicitacao: o centro de custo do rateio deve ser o da solicitacao aprovada.',
                             jsonb_build_object('lancamento_id',NEW.lancamento_id,'centro_custo_solicitacao',v_cc_sol));
      END IF;
    END IF;
    PERFORM erp.validar_cc_analitico(NEW.centro_custo_id, p.empresa_id, p.estorno_de_id IS NULL);
    PERFORM erp.validar_unidade(NEW.unidade_id, p.empresa_id, NEW.centro_custo_id, p.estorno_de_id IS NULL);
  ELSE
    IF NEW.lancamento_id <> OLD.lancamento_id OR NEW.centro_custo_id <> OLD.centro_custo_id OR NEW.unidade_id <> OLD.unidade_id
       OR NEW.tipo_rateio <> OLD.tipo_rateio OR NEW.percentual IS DISTINCT FROM OLD.percentual OR NEW.valor <> OLD.valor THEN
      PERFORM erp.levantar('CT003','Linha de rateio e imutavel: inative-a e insira uma nova.',jsonb_build_object('id',OLD.id));
    END IF;
    IF NEW.ativo <> OLD.ativo THEN
      IF NEW.ativo THEN PERFORM erp.levantar('CT003','Linha inativada nao volta a ficar ativa.',jsonb_build_object('id',OLD.id)); END IF;
      IF p.status = 'CANCELADO' THEN PERFORM erp.levantar('CT003','Lancamento cancelado: rateio imutavel.',jsonb_build_object('id',OLD.id)); END IF;
      NEW.inativado_em := now(); NEW.inativado_por := erp.contexto_exigir();
    ELSE
      NEW.inativado_em := OLD.inativado_em; NEW.inativado_por := OLD.inativado_por;
    END IF;
  END IF;
  NEW.empresa_id := p.empresa_id;
  NEW.data_competencia := p.data_competencia;
  NEW.competencia := date_trunc('month', p.data_competencia)::date;
  NEW.plano_conta_id := p.plano_conta_id;
  NEW.contraparte_empresa_id := p.contraparte_empresa_id;
  NEW.valor_assinado := NEW.valor * p.sinal;
  NEW.vigente := NEW.ativo AND p.status <> 'CANCELADO';
  RETURN NEW;
END $$;
CREATE TRIGGER b10_regras BEFORE INSERT OR UPDATE ON erp.lancamentos_rateio FOR EACH ROW EXECUTE FUNCTION erp.tg_rateio_regras();
SELECT erp.anexar_padrao('erp.lancamentos_rateio', 'MUTAVEL', 'empresa_id,data_competencia,competencia,plano_conta_id,contraparte_empresa_id,valor_assinado,vigente');

-- verificacao diferida (no COMMIT), restrita ao lancamento afetado: O(linhas do lancamento) via indice (lancamento_id)
CREATE FUNCTION erp.verificar_rateio(p_lancamento_id bigint) RETURNS void
LANGUAGE plpgsql SET search_path = pg_catalog, ext, pg_temp AS $$
DECLARE l record; n int; soma numeric; fixo numeric; soma_pct numeric; n_pct int;
BEGIN
  SELECT valor_total, status, estorno_de_id INTO l FROM erp.lancamentos WHERE id = p_lancamento_id;
  IF NOT FOUND OR l.status = 'CANCELADO' THEN RETURN; END IF;
  SELECT count(*), coalesce(sum(valor),0), coalesce(sum(valor) FILTER (WHERE tipo_rateio = 'VALOR'),0),
         coalesce(sum(percentual) FILTER (WHERE tipo_rateio = 'PERCENTUAL'),0), count(*) FILTER (WHERE tipo_rateio = 'PERCENTUAL')
    INTO n, soma, fixo, soma_pct, n_pct
    FROM erp.lancamentos_rateio WHERE lancamento_id = p_lancamento_id AND ativo;
  IF n = 0 THEN
    PERFORM erp.levantar('CT002','O lancamento precisa de ao menos uma linha de rateio ativa.',jsonb_build_object('lancamento_id',p_lancamento_id));
  END IF;
  IF soma <> l.valor_total THEN
    PERFORM erp.levantar('CT002','A soma do rateio difere do valor total do lancamento.',
      jsonb_build_object('lancamento_id',p_lancamento_id,'valor_total',l.valor_total,'soma_rateio',soma));
  END IF;
  IF n_pct > 0 THEN
    IF abs(soma_pct - 100) >= 0.0001 THEN
      PERFORM erp.levantar('CT002','Os percentuais do rateio devem somar 100%.',jsonb_build_object('lancamento_id',p_lancamento_id,'soma_percentual',soma_pct));
    END IF;
    IF EXISTS (SELECT 1 FROM erp.lancamentos_rateio r WHERE r.lancamento_id = p_lancamento_id AND r.ativo AND r.tipo_rateio = 'PERCENTUAL'
                  AND abs(r.valor - round((l.valor_total - fixo) * r.percentual / 100, 2)) > 0.01) THEN
      PERFORM erp.levantar('CT002','Valor de linha PERCENTUAL diverge de (total - linhas fixas) x percentual (tolerancia 0,01).',jsonb_build_object('lancamento_id',p_lancamento_id));
    END IF;
  END IF;
  -- estorno: o rateio ativo e IDENTICO ao do original por (centro de custo, unidade, valor)
  IF l.estorno_de_id IS NOT NULL AND EXISTS (
       (SELECT centro_custo_id, unidade_id, valor FROM erp.lancamentos_rateio WHERE lancamento_id = p_lancamento_id AND ativo
        EXCEPT ALL SELECT centro_custo_id, unidade_id, valor FROM erp.lancamentos_rateio WHERE lancamento_id = l.estorno_de_id AND ativo)
       UNION ALL
       (SELECT centro_custo_id, unidade_id, valor FROM erp.lancamentos_rateio WHERE lancamento_id = l.estorno_de_id AND ativo
        EXCEPT ALL SELECT centro_custo_id, unidade_id, valor FROM erp.lancamentos_rateio WHERE lancamento_id = p_lancamento_id AND ativo)) THEN
    PERFORM erp.levantar('CT002','O rateio do estorno deve ser identico ao do original (centro de custo, unidade e valor).',
                         jsonb_build_object('lancamento_id',p_lancamento_id,'estorno_de_id',l.estorno_de_id));
  END IF;
END $$;

CREATE FUNCTION erp.tg_verificar_rateio_pai() RETURNS trigger
LANGUAGE plpgsql SET search_path = pg_catalog, ext, pg_temp AS $$
BEGIN PERFORM erp.verificar_rateio(NEW.id); RETURN NULL; END $$;
CREATE FUNCTION erp.tg_verificar_rateio_filha() RETURNS trigger
LANGUAGE plpgsql SET search_path = pg_catalog, ext, pg_temp AS $$
BEGIN PERFORM erp.verificar_rateio(NEW.lancamento_id); RETURN NULL; END $$;
CREATE CONSTRAINT TRIGGER ct_rateio_lancamento_ins AFTER INSERT ON erp.lancamentos
  DEFERRABLE INITIALLY DEFERRED FOR EACH ROW EXECUTE FUNCTION erp.tg_verificar_rateio_pai();
CREATE CONSTRAINT TRIGGER ct_rateio_lancamento_upd AFTER UPDATE OF valor_total ON erp.lancamentos
  DEFERRABLE INITIALLY DEFERRED FOR EACH ROW WHEN (OLD.valor_total IS DISTINCT FROM NEW.valor_total) EXECUTE FUNCTION erp.tg_verificar_rateio_pai();
CREATE CONSTRAINT TRIGGER ct_rateio_linha AFTER INSERT OR UPDATE ON erp.lancamentos_rateio
  DEFERRABLE INITIALLY DEFERRED FOR EACH ROW EXECUTE FUNCTION erp.tg_verificar_rateio_filha();

-- ############################################################################################################
-- ## 0008_liquidacoes_transferencias.sql   [executa como: erp_owner (SET ROLE erp_owner)]
-- ############################################################################################################
-- 0008_liquidacoes_transferencias.sql  --  erp_owner  --  regime de caixa: liquidacoes (INSERT-ONLY), abatimento e transferencias entre contas.
-- Juros/multa/desconto/tarifa NAO sao colunas: o motor financeiro cria lancamentos companheiros (origem JUROS/MULTA/DESCONTO/TARIFA_BANCARIA).
-- Exemplo: titulo PAGAR 100 pago com desconto de 5 => liquidacao BANCARIA 95 + liquidacao ABATIMENTO 5 ligada a um lancamento
-- origem DESCONTO (RECEBER 5, EFETIVADO, sem caixa) => DRE -95 e DFC -95.

CREATE TABLE erp.lancamentos_liquidacoes (
  id                        bigint GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
  lancamento_id             bigint NOT NULL REFERENCES erp.lancamentos(id),
  forma                     erp.forma_liquidacao NOT NULL,
  conta_bancaria_id         bigint REFERENCES erp.contas_bancarias(id),
  lancamento_abatimento_id  bigint REFERENCES erp.lancamentos(id),
  data_pagamento            date NOT NULL,
  valor                     erp.dinheiro_positivo NOT NULL,
  estorno_de_id             bigint REFERENCES erp.lancamentos_liquidacoes(id),
  motivo_estorno            text,                  -- obrigatorio (>= 10 caracteres) na linha de reversao
  lote_id                   uuid,
  observacao                text,
  -- denormalizadas (gatilho; nao forjaveis)
  empresa_id                bigint NOT NULL REFERENCES erp.empresas_unidades(id),
  plano_conta_id            bigint NOT NULL REFERENCES erp.plano_contas(id),
  contraparte_empresa_id    bigint REFERENCES erp.empresas_unidades(id),
  competencia               date NOT NULL,       -- mes de data_pagamento (DFC)
  valor_assinado            numeric(15,2) NOT NULL,   -- valor x (RECEBER +1 / PAGAR -1) x (reversao -1)
  criado_em                 timestamptz NOT NULL DEFAULT now(),
  criado_por                bigint NOT NULL DEFAULT erp.contexto_usuario_id() REFERENCES erp.usuarios(id),
  CONSTRAINT uq_liq_estorno UNIQUE (estorno_de_id),
  CONSTRAINT ck_liq_motivo_estorno CHECK ((estorno_de_id IS NULL AND motivo_estorno IS NULL) OR (estorno_de_id IS NOT NULL AND erp.motivo_valido(motivo_estorno))),
  CONSTRAINT ck_liq_forma CHECK ((forma = 'BANCARIA'   AND conta_bancaria_id IS NOT NULL AND lancamento_abatimento_id IS NULL)
                              OR (forma = 'ABATIMENTO' AND conta_bancaria_id IS NULL AND lancamento_abatimento_id IS NOT NULL))
);
COMMENT ON TABLE erp.lancamentos_liquidacoes IS 'Liquidacoes (caixa). INSERT-ONLY: erro e corrigido com linha de reversao (estorno_de_id), nunca com UPDATE.';
CREATE UNIQUE INDEX uq_liq_abatimento ON erp.lancamentos_liquidacoes (lancamento_abatimento_id) WHERE estorno_de_id IS NULL;   -- um desconto abate uma unica vez

-- soma liquida (liquidacoes - reversoes) e data da ultima liquidacao nao revertida
CREATE FUNCTION erp.pagamento_derivado(p_lancamento_id bigint, OUT pago numeric, OUT ultima date)
LANGUAGE sql STABLE SET search_path = pg_catalog, pg_temp AS $$
  SELECT coalesce(sum(CASE WHEN l.estorno_de_id IS NULL THEN l.valor ELSE -l.valor END), 0),
         max(l.data_pagamento) FILTER (WHERE l.estorno_de_id IS NULL AND NOT EXISTS (SELECT 1 FROM erp.lancamentos_liquidacoes r WHERE r.estorno_de_id = l.id))
    FROM erp.lancamentos_liquidacoes l WHERE l.lancamento_id = p_lancamento_id
$$;

CREATE FUNCTION erp.tg_liquidacoes_ins() RETURNS trigger
LANGUAGE plpgsql SET search_path = pg_catalog, ext, pg_temp AS $$
DECLARE v_emp bigint; p record; c record; d record; o record; v_liquido numeric; v_novo numeric;
BEGIN
  SELECT empresa_id INTO v_emp FROM erp.lancamentos WHERE id = NEW.lancamento_id;
  IF NOT FOUND THEN RETURN NEW; END IF;                                           -- a FK rejeita
  PERFORM erp.travar_periodo(v_emp);                                              -- (1) advisory
  SELECT empresa_id, plano_conta_id, tipo, status, movimenta_caixa, valor_total, contraparte_empresa_id
    INTO p FROM erp.lancamentos WHERE id = NEW.lancamento_id FOR UPDATE;          -- (2) linha do pai
  NEW.empresa_id := p.empresa_id; NEW.plano_conta_id := p.plano_conta_id; NEW.contraparte_empresa_id := p.contraparte_empresa_id;
  NEW.competencia := date_trunc('month', NEW.data_pagamento)::date;
  NEW.valor_assinado := NEW.valor * CASE WHEN p.tipo = 'RECEBER' THEN 1 ELSE -1 END * CASE WHEN NEW.estorno_de_id IS NULL THEN 1 ELSE -1 END;
  IF NOT ((NEW.forma = 'BANCARIA' AND NEW.conta_bancaria_id IS NOT NULL AND NEW.lancamento_abatimento_id IS NULL)
       OR (NEW.forma = 'ABATIMENTO' AND NEW.conta_bancaria_id IS NULL AND NEW.lancamento_abatimento_id IS NOT NULL)) THEN
    RETURN NEW;                                                                  -- o CHECK ck_liq_forma rejeita
  END IF;
  IF erp.periodo_fechado(p.empresa_id, NEW.data_pagamento) THEN
    PERFORM erp.levantar('CT001','Periodo fechado: a data de pagamento cai em mes ja fechado.',
      jsonb_build_object('empresa_id',p.empresa_id,'data_pagamento',NEW.data_pagamento));
  END IF;
  IF NEW.estorno_de_id IS NULL THEN NEW.motivo_estorno := NULL;
  ELSIF NOT erp.motivo_valido(NEW.motivo_estorno) THEN
    PERFORM erp.levantar('CT005','Reversao de liquidacao exige justificativa (motivo_estorno) de pelo menos 10 caracteres.',jsonb_build_object('estorno_de_id',NEW.estorno_de_id));
  END IF;
  -- titulo com estorno ativo nao recebe NOVAS liquidacoes (as reversoes continuam permitidas, mesmo ESTORNADO)
  IF NEW.estorno_de_id IS NULL AND EXISTS (SELECT 1 FROM erp.lancamentos e WHERE e.estorno_de_id = NEW.lancamento_id AND e.status <> 'CANCELADO') THEN
    PERFORM erp.levantar('CT005','Titulo com estorno ativo nao aceita novas liquidacoes (apenas reversoes).',jsonb_build_object('lancamento_id',NEW.lancamento_id));
  END IF;
  IF NOT p.movimenta_caixa OR p.status IN ('CANCELADO','EFETIVADO') OR (p.status = 'ESTORNADO' AND NEW.estorno_de_id IS NULL) THEN
    PERFORM erp.levantar('CT005', format('Lancamento %s nao aceita liquidacao.', p.status),
      jsonb_build_object('lancamento_id',NEW.lancamento_id,'status',p.status,'movimenta_caixa',p.movimenta_caixa));
  END IF;

  IF NEW.estorno_de_id IS NOT NULL THEN
    SELECT * INTO o FROM erp.lancamentos_liquidacoes WHERE id = NEW.estorno_de_id;
    IF NOT FOUND OR o.estorno_de_id IS NOT NULL OR o.lancamento_id <> NEW.lancamento_id OR o.forma <> NEW.forma
       OR o.conta_bancaria_id IS DISTINCT FROM NEW.conta_bancaria_id OR o.lancamento_abatimento_id IS DISTINCT FROM NEW.lancamento_abatimento_id
       OR o.valor <> NEW.valor OR EXISTS (SELECT 1 FROM erp.lancamentos_liquidacoes x WHERE x.estorno_de_id = NEW.estorno_de_id) THEN
      PERFORM erp.levantar('CT005','Reversao invalida: deve espelhar uma liquidacao original (mesmo lancamento, forma, conta e valor), que nao seja reversao e ainda nao revertida.',
        jsonb_build_object('estorno_de_id',NEW.estorno_de_id));
    END IF;
  END IF;

  IF NEW.forma = 'BANCARIA' THEN
    SELECT empresa_id, ativo INTO c FROM erp.contas_bancarias WHERE id = NEW.conta_bancaria_id;
    IF c.empresa_id IS DISTINCT FROM p.empresa_id THEN
      PERFORM erp.levantar('CT007','A conta bancaria pertence a outra empresa.',jsonb_build_object('conta_bancaria_id',NEW.conta_bancaria_id));
    END IF;
    IF NOT c.ativo AND NEW.estorno_de_id IS NULL THEN
      PERFORM erp.levantar('CT007','Conta bancaria inativa.',jsonb_build_object('conta_bancaria_id',NEW.conta_bancaria_id));
    END IF;
  ELSIF NEW.estorno_de_id IS NULL THEN        -- a reversao do abatimento nao revalida status/valor do desconto (apenas espelha o original)
    SELECT empresa_id, origem, status, tipo, valor_total, lancamento_relacionado_id INTO d FROM erp.lancamentos WHERE id = NEW.lancamento_abatimento_id;
    IF NOT FOUND OR d.origem <> 'DESCONTO' OR d.status <> 'EFETIVADO' OR d.empresa_id <> p.empresa_id OR d.tipo = p.tipo
       OR d.valor_total <> NEW.valor OR d.lancamento_relacionado_id IS DISTINCT FROM NEW.lancamento_id THEN
      PERFORM erp.levantar('CT005','Abatimento exige lancamento origem DESCONTO, EFETIVADO, da mesma empresa, de tipo oposto, relacionado ao titulo e com valor_total igual ao abatido.',
        jsonb_build_object('lancamento_abatimento_id',NEW.lancamento_abatimento_id));
    END IF;
  END IF;

  SELECT pago INTO v_liquido FROM erp.pagamento_derivado(NEW.lancamento_id);
  v_novo := v_liquido + CASE WHEN NEW.estorno_de_id IS NULL THEN NEW.valor ELSE -NEW.valor END;
  IF v_novo > p.valor_total OR v_novo < 0 THEN
    PERFORM erp.levantar('CT005','O total liquidado nao pode exceder o valor do titulo nem ficar negativo.',
      jsonb_build_object('lancamento_id',NEW.lancamento_id,'valor_total',p.valor_total,'liquidado_apos',v_novo));
  END IF;

  RETURN NEW;
END $$;
CREATE TRIGGER b10_regras BEFORE INSERT ON erp.lancamentos_liquidacoes FOR EACH ROW EXECUTE FUNCTION erp.tg_liquidacoes_ins();

CREATE FUNCTION erp.tg_liquidacoes_pos() RETURNS trigger
LANGUAGE plpgsql SET search_path = pg_catalog, ext, pg_temp AS $$
DECLARE d record; v_total numeric; v_estorno boolean;
BEGIN
  SELECT pago, ultima INTO d FROM erp.pagamento_derivado(NEW.lancamento_id);
  SELECT valor_total INTO v_total FROM erp.lancamentos WHERE id = NEW.lancamento_id;
  v_estorno := EXISTS (SELECT 1 FROM erp.lancamentos e WHERE e.estorno_de_id = NEW.lancamento_id AND e.status <> 'CANCELADO');
  -- estorno ativo: pago < total => ESTORNADO (mesmo com pago = 0); pago = total => LIQUIDADO. Sem estorno ativo: derivado dos pagamentos.
  UPDATE erp.lancamentos
     SET valor_pago = d.pago,
         status = (CASE WHEN v_estorno AND d.pago < v_total THEN 'ESTORNADO' WHEN d.pago = 0 THEN 'ABERTO'
                        WHEN d.pago < v_total THEN 'PARCIAL' ELSE 'LIQUIDADO' END)::erp.status_lancamento,
         data_pagamento = CASE WHEN d.pago = v_total THEN d.ultima ELSE NULL END
   WHERE id = NEW.lancamento_id;
  RETURN NULL;
END $$;
CREATE TRIGGER c10_pos AFTER INSERT ON erp.lancamentos_liquidacoes FOR EACH ROW EXECUTE FUNCTION erp.tg_liquidacoes_pos();
SELECT erp.anexar_padrao('erp.lancamentos_liquidacoes', 'INSERT_ONLY', 'empresa_id,plano_conta_id,contraparte_empresa_id,competencia,valor_assinado');

-- ------------------------------------------------------------- transferencias
CREATE TABLE erp.transferencias (
  id                 bigint GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
  empresa_id         bigint NOT NULL REFERENCES erp.empresas_unidades(id),
  conta_origem_id    bigint NOT NULL REFERENCES erp.contas_bancarias(id),
  conta_destino_id   bigint NOT NULL REFERENCES erp.contas_bancarias(id),
  data_transferencia date NOT NULL,
  valor              erp.dinheiro_positivo NOT NULL,
  descricao          varchar(255) NOT NULL,
  estorno_de_id      bigint REFERENCES erp.transferencias(id),
  motivo_estorno     text,                 -- obrigatorio (>= 10 caracteres) na linha de reversao
  criado_em          timestamptz NOT NULL DEFAULT now(),
  criado_por         bigint NOT NULL DEFAULT erp.contexto_usuario_id() REFERENCES erp.usuarios(id),
  CONSTRAINT uq_transf_estorno UNIQUE (estorno_de_id),
  CONSTRAINT ck_transf_motivo_estorno CHECK ((estorno_de_id IS NULL AND motivo_estorno IS NULL) OR (estorno_de_id IS NOT NULL AND erp.motivo_valido(motivo_estorno))),
  CONSTRAINT ck_transf_contas CHECK (conta_origem_id <> conta_destino_id)
);
COMMENT ON TABLE erp.transferencias IS 'Transferencia entre contas da MESMA empresa (sem efeito na DRE). INSERT-ONLY; reversao = nova linha com estorno_de_id (mesmas contas/valor; o efeito nas contas e invertido).';

CREATE FUNCTION erp.tg_transferencias_ins() RETURNS trigger
LANGUAGE plpgsql SET search_path = pg_catalog, ext, pg_temp AS $$
DECLARE co record; cd record; o record;
BEGIN
  PERFORM erp.validar_empresa(NEW.empresa_id, 'transferencia');
  PERFORM erp.travar_periodo(NEW.empresa_id);
  IF NEW.estorno_de_id IS NULL THEN NEW.motivo_estorno := NULL;
  ELSIF NOT erp.motivo_valido(NEW.motivo_estorno) THEN
    PERFORM erp.levantar('CT005','Reversao de transferencia exige justificativa (motivo_estorno) de pelo menos 10 caracteres.',jsonb_build_object('estorno_de_id',NEW.estorno_de_id));
  END IF;
  IF erp.periodo_fechado(NEW.empresa_id, NEW.data_transferencia) THEN
    PERFORM erp.levantar('CT001','Periodo fechado: a data da transferencia cai em mes ja fechado.',
      jsonb_build_object('empresa_id',NEW.empresa_id,'data_transferencia',NEW.data_transferencia));
  END IF;
  SELECT empresa_id, ativo INTO co FROM erp.contas_bancarias WHERE id = NEW.conta_origem_id;
  SELECT empresa_id, ativo INTO cd FROM erp.contas_bancarias WHERE id = NEW.conta_destino_id;
  IF co.empresa_id IS DISTINCT FROM NEW.empresa_id OR cd.empresa_id IS DISTINCT FROM NEW.empresa_id THEN
    PERFORM erp.levantar('CT007','As duas contas devem pertencer a empresa da transferencia.',jsonb_build_object('empresa_id',NEW.empresa_id));
  END IF;
  IF NEW.estorno_de_id IS NULL AND NOT (co.ativo AND cd.ativo) THEN
    PERFORM erp.levantar('CT007','Conta bancaria inativa.',jsonb_build_object('origem',NEW.conta_origem_id,'destino',NEW.conta_destino_id));
  END IF;
  IF NEW.estorno_de_id IS NOT NULL THEN
    SELECT * INTO o FROM erp.transferencias WHERE id = NEW.estorno_de_id;
    IF NOT FOUND OR o.estorno_de_id IS NOT NULL OR o.empresa_id <> NEW.empresa_id OR o.conta_origem_id <> NEW.conta_origem_id
       OR o.conta_destino_id <> NEW.conta_destino_id OR o.valor <> NEW.valor THEN
      PERFORM erp.levantar('CT005','Reversao invalida: deve espelhar uma transferencia original (mesmas contas e valor) que nao seja reversao.',
        jsonb_build_object('estorno_de_id',NEW.estorno_de_id));
    END IF;
  END IF;
  RETURN NEW;
END $$;
CREATE TRIGGER b10_regras BEFORE INSERT ON erp.transferencias FOR EACH ROW EXECUTE FUNCTION erp.tg_transferencias_ins();
SELECT erp.anexar_padrao('erp.transferencias', 'INSERT_ONLY');

-- ############################################################################################################
-- ## 0009_fechar_mes.sql   [executa como: erp_owner (SET ROLE erp_owner)]
-- ############################################################################################################
-- 0009_fechar_mes.sql  --  erp_owner  --  agregacoes do mes e erp.fechar_mes (SECURITY DEFINER, unica via de escrita em fechamentos_*).
-- Concorrencia: fechar_mes toma o advisory EXCLUSIVO do periodo (espera escritores em andamento, que seguram o compartilhado);
-- escritores que chegam depois enxergam o periodo fechado (CT001). lock_timeout = 5s => CT006 (FECHAMENTO_OCUPADO, repetivel).

CREATE FUNCTION erp.apurar_saldos_competencia(p_empresa_id bigint, p_competencia date)
RETURNS TABLE (plano_conta_id bigint, centro_custo_id bigint, unidade_id bigint, contraparte_empresa_id bigint, valor numeric(15,2))
LANGUAGE sql STABLE SET search_path = pg_catalog, pg_temp AS $$
  SELECT r.plano_conta_id, r.centro_custo_id, r.unidade_id, r.contraparte_empresa_id, sum(r.valor_assinado)::numeric(15,2)
    FROM erp.lancamentos_rateio r
   WHERE r.empresa_id = p_empresa_id AND r.competencia = p_competencia AND r.vigente
   GROUP BY 1, 2, 3, 4
$$;
COMMENT ON FUNCTION erp.apurar_saldos_competencia(bigint,date) IS 'Agregacao VIVA do mes (grao do snapshot). Usada por fechar_mes e pelo job de verificacao.';

CREATE FUNCTION erp.apurar_saldos_caixa(p_empresa_id bigint, p_competencia date)
RETURNS TABLE (conta_bancaria_id bigint, plano_conta_id bigint, contraparte_empresa_id bigint, entradas numeric(15,2), saidas numeric(15,2))
LANGUAGE sql STABLE SET search_path = pg_catalog, pg_temp AS $$
  SELECT x.conta, x.plano, x.contra, sum(x.ent)::numeric(15,2), sum(x.sai)::numeric(15,2)
    FROM (
      SELECT l.conta_bancaria_id AS conta, l.plano_conta_id AS plano, l.contraparte_empresa_id AS contra,
             greatest(l.valor_assinado, 0) AS ent, greatest(-l.valor_assinado, 0) AS sai
        FROM erp.lancamentos_liquidacoes l
       WHERE l.empresa_id = p_empresa_id AND l.competencia = p_competencia AND l.forma = 'BANCARIA'
      UNION ALL      -- perna de origem: sai (reversao: entra)
      SELECT t.conta_origem_id, NULL::bigint, NULL::bigint,
             CASE WHEN t.estorno_de_id IS NULL THEN 0 ELSE t.valor END::numeric, CASE WHEN t.estorno_de_id IS NULL THEN t.valor ELSE 0 END::numeric
        FROM erp.transferencias t
       WHERE t.empresa_id = p_empresa_id AND t.data_transferencia >= p_competencia AND t.data_transferencia < (p_competencia + interval '1 month')::date
      UNION ALL      -- perna de destino: entra (reversao: sai)
      SELECT t.conta_destino_id, NULL::bigint, NULL::bigint,
             CASE WHEN t.estorno_de_id IS NULL THEN t.valor ELSE 0 END::numeric, CASE WHEN t.estorno_de_id IS NULL THEN 0 ELSE t.valor END::numeric
        FROM erp.transferencias t
       WHERE t.empresa_id = p_empresa_id AND t.data_transferencia >= p_competencia AND t.data_transferencia < (p_competencia + interval '1 month')::date
    ) x
   GROUP BY x.conta, x.plano, x.contra
$$;

-- hash da reagregacao viva: mesmo formato de erp.hash_saldos_fechamento (job de verificacao compara com fechamentos_mensais.hash_saldos)
CREATE FUNCTION erp.hash_saldos_apurado(p_empresa_id bigint, p_competencia date) RETURNS bytea
LANGUAGE sql STABLE SET search_path = pg_catalog, pg_temp AS $$
  SELECT sha256(convert_to(
    coalesce((SELECT string_agg(format('C|%s|%s|%s|%s|%s', s.plano_conta_id, s.centro_custo_id, s.unidade_id, coalesce(s.contraparte_empresa_id::text,''), s.valor),
                                E'\n' ORDER BY s.plano_conta_id, s.centro_custo_id, s.unidade_id, s.contraparte_empresa_id NULLS FIRST)
                FROM erp.apurar_saldos_competencia(p_empresa_id, p_competencia) s), '') || E'\n' ||
    coalesce((SELECT string_agg(format('X|%s|%s|%s|%s|%s', c.conta_bancaria_id, coalesce(c.plano_conta_id::text,''), coalesce(c.contraparte_empresa_id::text,''), c.entradas, c.saidas),
                                E'\n' ORDER BY c.conta_bancaria_id, c.plano_conta_id NULLS FIRST, c.contraparte_empresa_id NULLS FIRST)
                FROM erp.apurar_saldos_caixa(p_empresa_id, p_competencia) c), ''), 'UTF8'))
$$;

CREATE FUNCTION erp.fechar_mes(p_empresa_id bigint, p_competencia date, p_observacao text DEFAULT NULL) RETURNS bigint
LANGUAGE plpgsql SECURITY DEFINER SET search_path = pg_catalog, ext, pg_temp SET lock_timeout = '5s' AS $$
DECLARE v_ator bigint; v_rec numeric; v_desp numeric; v_id bigint; v_n_comp int; v_n_caixa int;
BEGIN
  v_ator := erp.contexto_exigir();
  IF NOT erp.usuario_e_controller_ativo(v_ator) THEN       -- segregacao de funcoes: somente CONTROLLER ativo fecha
    PERFORM erp.levantar('CT005','Somente um usuario CONTROLLER ativo pode fechar o mes.', jsonb_build_object('usuario_id', v_ator));
  END IF;
  IF p_competencia IS NULL OR EXTRACT(DAY FROM p_competencia) <> 1 THEN
    PERFORM erp.levantar('CT005','A competencia deve ser o primeiro dia do mes.', jsonb_build_object('competencia', p_competencia));
  END IF;
  PERFORM erp.validar_empresa(p_empresa_id, 'fechamento');
  PERFORM erp.travar_periodo_exclusivo(p_empresa_id);       -- espera escritores em andamento; novos escritores veem o periodo fechado

  SELECT coalesce(sum(s.valor) FILTER (WHERE t.natureza = 'RECEITA'), 0), coalesce(-sum(s.valor) FILTER (WHERE t.natureza = 'DESPESA'), 0)
    INTO v_rec, v_desp
    FROM erp.apurar_saldos_competencia(p_empresa_id, p_competencia) s
    JOIN erp.plano_contas p ON p.id = s.plano_conta_id
    JOIN erp.plano_contas_tipos t ON t.codigo = p.tipo;

  INSERT INTO erp.fechamentos_mensais (empresa_id, competencia, observacao, total_receitas, total_despesas, resultado, hash_saldos)
  VALUES (p_empresa_id, p_competencia, p_observacao, v_rec, v_desp, v_rec - v_desp, erp.hash_saldos_apurado(p_empresa_id, p_competencia))
  RETURNING id INTO v_id;                                   -- gatilho valida: mes encerrado e sequencial

  INSERT INTO erp.fechamentos_saldos_competencia (fechamento_id, empresa_id, competencia, plano_conta_id, centro_custo_id, unidade_id, contraparte_empresa_id, valor)
  SELECT v_id, p_empresa_id, p_competencia, s.plano_conta_id, s.centro_custo_id, s.unidade_id, s.contraparte_empresa_id, s.valor
    FROM erp.apurar_saldos_competencia(p_empresa_id, p_competencia) s;
  GET DIAGNOSTICS v_n_comp = ROW_COUNT;
  INSERT INTO erp.fechamentos_saldos_caixa (fechamento_id, empresa_id, competencia, conta_bancaria_id, plano_conta_id, contraparte_empresa_id, entradas, saidas)
  SELECT v_id, p_empresa_id, p_competencia, c.conta_bancaria_id, c.plano_conta_id, c.contraparte_empresa_id, c.entradas, c.saidas
    FROM erp.apurar_saldos_caixa(p_empresa_id, p_competencia) c;
  GET DIAGNOSTICS v_n_caixa = ROW_COUNT;

  PERFORM audit._registrar_evento('FECHAMENTO', 'fechamentos_mensais', v_id::text,
    jsonb_build_object('empresa_id', p_empresa_id, 'competencia', p_competencia, 'total_receitas', v_rec, 'total_despesas', v_desp,
                       'linhas_competencia', v_n_comp, 'linhas_caixa', v_n_caixa));
  RETURN v_id;
EXCEPTION WHEN lock_not_available THEN
  PERFORM erp.levantar('CT006','Fechamento ocupado: ha operacoes em andamento no periodo; tente novamente.', jsonb_build_object('empresa_id', p_empresa_id));
  RETURN NULL;
END $$;
COMMENT ON FUNCTION erp.fechar_mes(bigint,date,text) IS 'Fecha o mes (sequencial, somente CONTROLLER ativo). Cria fechamento + snapshots de competencia e caixa + hash. Unica via de escrita em fechamentos_*.';
REVOKE ALL ON FUNCTION erp.fechar_mes(bigint,date,text) FROM PUBLIC;
GRANT EXECUTE ON FUNCTION erp.fechar_mes(bigint,date,text) TO erp_app;

-- ############################################################################################################
-- ## 0010_conciliacao.sql   [executa como: erp_owner (SET ROLE erp_owner)]
-- ############################################################################################################
-- 0010_conciliacao.sql  --  erp_owner  --  conciliacao bancaria (OFX/CSV): importacoes INSERT-ONLY, transacoes, conciliacoes M:N (lote).
-- Regra: transacao CONCILIADO <=> soma das conciliacoes ativas = valor da transacao (exato); senao PENDENTE (exceto IGNORADO).
-- CSV: o importador monta fitid = hash(data, valor, descricao, documento) || ':' || ordinal da ocorrencia no arquivo.
-- Erro: CT008 CONCILIACAO_INVALIDA.

CREATE TABLE erp.extratos_importacoes (
  id                  bigint GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
  conta_bancaria_id   bigint NOT NULL REFERENCES erp.contas_bancarias(id),
  formato             erp.formato_extrato NOT NULL,
  arquivo_nome        varchar(255) NOT NULL,
  arquivo_sha256      bytea NOT NULL,
  data_inicio         date NOT NULL,
  data_fim            date NOT NULL,
  saldo_final_extrato erp.dinheiro,
  qtd_transacoes      integer NOT NULL,
  criado_em           timestamptz NOT NULL DEFAULT now(),
  criado_por          bigint NOT NULL DEFAULT erp.contexto_usuario_id() REFERENCES erp.usuarios(id),
  CONSTRAINT uq_ei_arquivo UNIQUE (conta_bancaria_id, arquivo_sha256),   -- o mesmo arquivo nao entra duas vezes
  CONSTRAINT ck_ei_sha CHECK (length(arquivo_sha256) = 32),
  CONSTRAINT ck_ei_periodo CHECK (data_fim >= data_inicio),
  CONSTRAINT ck_ei_qtd CHECK (qtd_transacoes >= 0)
);
COMMENT ON TABLE erp.extratos_importacoes IS 'Arquivos de extrato importados (OFX/CSV). INSERT-ONLY.';
SELECT erp.anexar_padrao('erp.extratos_importacoes', 'INSERT_ONLY');

CREATE TABLE erp.extratos_transacoes (
  id                bigint GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
  importacao_id     bigint NOT NULL REFERENCES erp.extratos_importacoes(id),
  conta_bancaria_id bigint NOT NULL REFERENCES erp.contas_bancarias(id),   -- denormalizado da importacao (gatilho)
  fitid             varchar(255) NOT NULL,
  data_movimento    date NOT NULL,
  valor             erp.dinheiro NOT NULL,                                  -- com sinal: + credito / - debito
  descricao         varchar(500),
  documento         varchar(100),
  status            erp.status_transacao_extrato NOT NULL DEFAULT 'PENDENTE',
  ignorado_motivo   text,
  metadata          jsonb NOT NULL DEFAULT '{}'::jsonb,
  criado_em         timestamptz NOT NULL DEFAULT now(),
  criado_por        bigint NOT NULL DEFAULT erp.contexto_usuario_id() REFERENCES erp.usuarios(id),
  atualizado_em     timestamptz,
  atualizado_por    bigint REFERENCES erp.usuarios(id),
  versao            integer NOT NULL DEFAULT 1,
  -- alguns bancos repetem o FITID: o grao inclui data e valor
  CONSTRAINT uq_et_dedupe UNIQUE (conta_bancaria_id, fitid, data_movimento, valor),
  CONSTRAINT ck_et_valor CHECK (valor <> 0),
  CONSTRAINT ck_et_ignorado CHECK ((status = 'IGNORADO') = (ignorado_motivo IS NOT NULL)),
  CONSTRAINT ck_et_ignorado_motivo CHECK (status <> 'IGNORADO' OR erp.motivo_valido(ignorado_motivo))
);
COMMENT ON TABLE erp.extratos_transacoes IS 'Linhas do extrato. status derivado das conciliacoes (exceto IGNORADO, que exige motivo).';

CREATE TABLE erp.conciliacoes (
  id                   bigint GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
  extrato_transacao_id bigint NOT NULL REFERENCES erp.extratos_transacoes(id),
  conta_bancaria_id    bigint NOT NULL REFERENCES erp.contas_bancarias(id),   -- denormalizado da transacao (gatilho)
  liquidacao_id        bigint REFERENCES erp.lancamentos_liquidacoes(id),
  transferencia_id     bigint REFERENCES erp.transferencias(id),
  valor                erp.dinheiro NOT NULL,                                  -- = liquidacao.valor_assinado ou perna da transferencia nesta conta
  ativo                boolean NOT NULL DEFAULT true,
  desfeita_em          timestamptz,
  desfeita_por         bigint REFERENCES erp.usuarios(id),
  desfeita_motivo      text,
  criado_em            timestamptz NOT NULL DEFAULT now(),
  criado_por           bigint NOT NULL DEFAULT erp.contexto_usuario_id() REFERENCES erp.usuarios(id),
  atualizado_em        timestamptz,
  atualizado_por       bigint REFERENCES erp.usuarios(id),
  versao               integer NOT NULL DEFAULT 1,
  CONSTRAINT ck_conc_alvo CHECK (num_nonnulls(liquidacao_id, transferencia_id) = 1),
  CONSTRAINT ck_conc_desfeita CHECK (ativo = (desfeita_em IS NULL AND desfeita_por IS NULL AND desfeita_motivo IS NULL)),
  CONSTRAINT ck_conc_motivo CHECK (ativo OR erp.motivo_valido(desfeita_motivo))
);
COMMENT ON TABLE erp.conciliacoes IS 'Vinculos M:N extrato x (liquidacao | transferencia). Desfazer = ativo true->false com motivo; nunca DELETE.';
CREATE UNIQUE INDEX uq_conc_liquidacao ON erp.conciliacoes (liquidacao_id) WHERE ativo;                          -- liquidacao concilia uma vez
CREATE UNIQUE INDEX uq_conc_transferencia ON erp.conciliacoes (transferencia_id, conta_bancaria_id) WHERE ativo;  -- cada perna da transferencia uma vez

CREATE FUNCTION erp.status_derivado_transacao(p_id bigint) RETURNS erp.status_transacao_extrato
LANGUAGE sql STABLE SET search_path = pg_catalog, pg_temp AS $$
  SELECT (CASE WHEN (SELECT coalesce(sum(c.valor), 0) FROM erp.conciliacoes c WHERE c.extrato_transacao_id = t.id AND c.ativo) = t.valor
               THEN 'CONCILIADO' ELSE 'PENDENTE' END)::erp.status_transacao_extrato
    FROM erp.extratos_transacoes t WHERE t.id = p_id
$$;

CREATE FUNCTION erp.tg_extratos_importacoes_ins() RETURNS trigger
LANGUAGE plpgsql SET search_path = pg_catalog, ext, pg_temp AS $$
BEGIN
  IF NOT EXISTS (SELECT 1 FROM erp.contas_bancarias WHERE id = NEW.conta_bancaria_id AND ativo) THEN
    PERFORM erp.levantar('CT007','Conta bancaria inexistente ou inativa.', jsonb_build_object('conta_bancaria_id', NEW.conta_bancaria_id));
  END IF;
  RETURN NEW;
END $$;
CREATE TRIGGER b10_regras BEFORE INSERT ON erp.extratos_importacoes FOR EACH ROW EXECUTE FUNCTION erp.tg_extratos_importacoes_ins();

CREATE FUNCTION erp.tg_extratos_transacoes_regras() RETURNS trigger
LANGUAGE plpgsql SET search_path = pg_catalog, ext, pg_temp AS $$
DECLARE v_conta bigint;
BEGIN
  IF TG_OP = 'INSERT' THEN
    SELECT conta_bancaria_id INTO v_conta FROM erp.extratos_importacoes WHERE id = NEW.importacao_id;
    NEW.conta_bancaria_id := coalesce(v_conta, NEW.conta_bancaria_id);
    NEW.status := 'PENDENTE'; NEW.ignorado_motivo := NULL;
    RETURN NEW;
  END IF;
  IF NEW.importacao_id <> OLD.importacao_id OR NEW.conta_bancaria_id <> OLD.conta_bancaria_id OR NEW.fitid <> OLD.fitid
     OR NEW.data_movimento <> OLD.data_movimento OR NEW.valor <> OLD.valor
     OR NEW.descricao IS DISTINCT FROM OLD.descricao OR NEW.documento IS DISTINCT FROM OLD.documento THEN
    PERFORM erp.levantar('CT003','Os dados do extrato importado sao imutaveis.', jsonb_build_object('id', OLD.id));
  END IF;
  IF NEW.status = 'IGNORADO' THEN
    IF OLD.status <> 'IGNORADO' THEN
      IF NOT erp.motivo_valido(NEW.ignorado_motivo) THEN
        PERFORM erp.levantar('CT005','Ignorar transacao exige justificativa de pelo menos 10 caracteres.', jsonb_build_object('id', OLD.id));
      END IF;
      IF EXISTS (SELECT 1 FROM erp.conciliacoes WHERE extrato_transacao_id = OLD.id AND ativo) THEN
        PERFORM erp.levantar('CT008','Transacao com conciliacao ativa nao pode ser ignorada: desfaca a conciliacao antes.', jsonb_build_object('id', OLD.id));
      END IF;
    ELSE
      NEW.ignorado_motivo := OLD.ignorado_motivo;
    END IF;
  ELSE
    NEW.ignorado_motivo := NULL;
    IF NEW.status IS DISTINCT FROM erp.status_derivado_transacao(OLD.id) THEN
      PERFORM erp.levantar('CT008','O status da transacao e derivado das conciliacoes (CONCILIADO somente com soma exata).',
        jsonb_build_object('id', OLD.id, 'status_pedido', NEW.status));
    END IF;
  END IF;
  RETURN NEW;
END $$;
CREATE TRIGGER b10_regras BEFORE INSERT OR UPDATE ON erp.extratos_transacoes FOR EACH ROW EXECUTE FUNCTION erp.tg_extratos_transacoes_regras();

CREATE FUNCTION erp.tg_conciliacoes_regras() RETURNS trigger
LANGUAGE plpgsql SET search_path = pg_catalog, ext, pg_temp AS $$
DECLARE t record; l record; tr record; v_perna numeric;
BEGIN
  IF TG_OP = 'UPDATE' THEN
    -- trava a linha da transacao ANTES de qualquer validacao/recalculo de status: serializa desfazer x conciliar na mesma transacao
    PERFORM 1 FROM erp.extratos_transacoes WHERE id = OLD.extrato_transacao_id FOR UPDATE;
    IF NEW.extrato_transacao_id <> OLD.extrato_transacao_id OR NEW.conta_bancaria_id <> OLD.conta_bancaria_id
       OR NEW.liquidacao_id IS DISTINCT FROM OLD.liquidacao_id OR NEW.transferencia_id IS DISTINCT FROM OLD.transferencia_id OR NEW.valor <> OLD.valor THEN
      PERFORM erp.levantar('CT003','Conciliacao e imutavel; desfaca e refaca.', jsonb_build_object('id', OLD.id));
    END IF;
    IF NEW.ativo <> OLD.ativo THEN
      IF NEW.ativo THEN PERFORM erp.levantar('CT003','Conciliacao desfeita nao volta a ficar ativa; crie outra.', jsonb_build_object('id', OLD.id)); END IF;
      IF NOT erp.motivo_valido(NEW.desfeita_motivo) THEN
        PERFORM erp.levantar('CT005','Desfazer conciliacao exige justificativa de pelo menos 10 caracteres.', jsonb_build_object('id', OLD.id));
      END IF;
      NEW.desfeita_em := now(); NEW.desfeita_por := erp.contexto_exigir();
    ELSE
      NEW.desfeita_em := OLD.desfeita_em; NEW.desfeita_por := OLD.desfeita_por; NEW.desfeita_motivo := OLD.desfeita_motivo;
    END IF;
    RETURN NEW;
  END IF;

  SELECT conta_bancaria_id, status, valor INTO t FROM erp.extratos_transacoes WHERE id = NEW.extrato_transacao_id FOR UPDATE;   -- lock ANTES das validacoes
  IF NOT FOUND THEN RETURN NEW; END IF;                                  -- a FK rejeita
  NEW.conta_bancaria_id := t.conta_bancaria_id;
  NEW.ativo := true; NEW.desfeita_em := NULL; NEW.desfeita_por := NULL; NEW.desfeita_motivo := NULL;
  IF t.status = 'IGNORADO' THEN
    PERFORM erp.levantar('CT008','Transacao IGNORADA nao pode ser conciliada.', jsonb_build_object('extrato_transacao_id', NEW.extrato_transacao_id));
  END IF;
  IF num_nonnulls(NEW.liquidacao_id, NEW.transferencia_id) <> 1 THEN RETURN NEW; END IF;   -- o CHECK rejeita

  IF NEW.liquidacao_id IS NOT NULL THEN
    SELECT forma, conta_bancaria_id, valor_assinado INTO l FROM erp.lancamentos_liquidacoes WHERE id = NEW.liquidacao_id;
    IF NOT FOUND THEN RETURN NEW; END IF;
    IF l.forma <> 'BANCARIA' OR l.conta_bancaria_id <> t.conta_bancaria_id THEN
      PERFORM erp.levantar('CT008','A liquidacao deve ser BANCARIA e da mesma conta do extrato.', jsonb_build_object('liquidacao_id', NEW.liquidacao_id));
    END IF;
    IF NEW.valor <> l.valor_assinado THEN
      PERFORM erp.levantar('CT008','O valor da conciliacao deve ser igual ao valor assinado da liquidacao.',
        jsonb_build_object('liquidacao_id', NEW.liquidacao_id, 'valor', NEW.valor, 'valor_liquidacao', l.valor_assinado));
    END IF;
  ELSE
    SELECT conta_origem_id, conta_destino_id, valor, estorno_de_id INTO tr FROM erp.transferencias WHERE id = NEW.transferencia_id;
    IF NOT FOUND THEN RETURN NEW; END IF;
    IF t.conta_bancaria_id NOT IN (tr.conta_origem_id, tr.conta_destino_id) THEN
      PERFORM erp.levantar('CT008','A transferencia nao envolve a conta do extrato.', jsonb_build_object('transferencia_id', NEW.transferencia_id));
    END IF;
    v_perna := CASE WHEN t.conta_bancaria_id = tr.conta_origem_id THEN -tr.valor ELSE tr.valor END * CASE WHEN tr.estorno_de_id IS NULL THEN 1 ELSE -1 END;
    IF NEW.valor <> v_perna THEN
      PERFORM erp.levantar('CT008','O valor da conciliacao deve ser o da perna da transferencia nesta conta (origem negativa, destino positiva).',
        jsonb_build_object('transferencia_id', NEW.transferencia_id, 'valor', NEW.valor, 'valor_perna', v_perna));
    END IF;
  END IF;
  RETURN NEW;
END $$;
CREATE TRIGGER b10_regras BEFORE INSERT OR UPDATE ON erp.conciliacoes FOR EACH ROW EXECUTE FUNCTION erp.tg_conciliacoes_regras();

CREATE FUNCTION erp.tg_conciliacoes_pos() RETURNS trigger
LANGUAGE plpgsql SET search_path = pg_catalog, ext, pg_temp AS $$
DECLARE v erp.status_transacao_extrato;
BEGIN
  PERFORM 1 FROM erp.extratos_transacoes WHERE id = NEW.extrato_transacao_id FOR UPDATE;   -- ja travada acima; garante o lock antes do recalculo
  v := erp.status_derivado_transacao(NEW.extrato_transacao_id);
  UPDATE erp.extratos_transacoes SET status = v WHERE id = NEW.extrato_transacao_id AND status <> 'IGNORADO' AND status <> v;
  RETURN NULL;
END $$;
CREATE TRIGGER c10_pos AFTER INSERT OR UPDATE ON erp.conciliacoes FOR EACH ROW EXECUTE FUNCTION erp.tg_conciliacoes_pos();

SELECT erp.anexar_padrao('erp.extratos_transacoes', 'MUTAVEL');
SELECT erp.anexar_padrao('erp.conciliacoes', 'MUTAVEL');

-- ############################################################################################################
-- ## 0011_orcamento_controle.sql   [executa como: erp_owner (SET ROLE erp_owner)]
-- ############################################################################################################
-- 0011_orcamento_controle.sql  --  erp_owner  --  controle orcamentario DB-enforced SOMENTE para solicitacoes de despesa.
-- Lancamentos realizados (fatos contabeis) NUNCA sao bloqueados pelo orcamento: a API mostra alerta nao bloqueante via erp.analisar_orcamento.
-- Erros: CT004 ORCAMENTO_BLOQUEADO (BLOQUEIO + excede) | CT005 (justificativa/aprovador/estado) | CT003 (solicitacao final).

CREATE FUNCTION erp.analisar_orcamento(p_empresa_id bigint, p_plano_conta_id bigint, p_centro_custo_id bigint, p_competencia date,
                                       p_valor_adicional numeric DEFAULT 0, p_excluir_solicitacao_id bigint DEFAULT NULL)
RETURNS TABLE (orcado numeric(15,2), realizado numeric(15,2), comprometido numeric(15,2), saldo_disponivel numeric(15,2),
               excede boolean, modo erp.modo_controle, tolerancia_percentual numeric(5,2), versao_id bigint)
LANGUAGE plpgsql STABLE SET search_path = pg_catalog, ext, pg_temp AS $$
DECLARE
  v_versao bigint; pol record; v_ini date; v_fim date := (date_trunc('month', p_competencia) + interval '1 month')::date;
  v_orc numeric; v_real numeric; v_comp numeric;
BEGIN
  PERFORM erp.validar_empresa(p_empresa_id, 'analise de orcamento');
  p_competencia := date_trunc('month', p_competencia)::date;
  -- versao controladora: FORECAST aprovado do ano, senao BUDGET aprovado
  SELECT v.id INTO v_versao FROM erp.orcamentos_versoes v
   WHERE v.empresa_id = p_empresa_id AND v.ano = EXTRACT(YEAR FROM p_competencia)::int AND v.status = 'APROVADO'
   ORDER BY (v.tipo = 'FORECAST') DESC LIMIT 1;
  -- politica mais especifica: CC+conta > conta > CC > padrao da empresa; sem politica: ALERTA, tolerancia 0, base MENSAL
  SELECT o.modo, o.tolerancia_percentual, o.base_apuracao INTO pol FROM erp.orcamento_politicas o
   WHERE o.empresa_id = p_empresa_id AND o.ativo
     AND (o.plano_conta_id IS NULL OR o.plano_conta_id = p_plano_conta_id) AND (o.centro_custo_id IS NULL OR o.centro_custo_id = p_centro_custo_id)
   ORDER BY (o.plano_conta_id IS NOT NULL AND o.centro_custo_id IS NOT NULL) DESC, (o.plano_conta_id IS NOT NULL) DESC, (o.centro_custo_id IS NOT NULL) DESC
   LIMIT 1;
  IF NOT FOUND THEN pol.modo := 'ALERTA'; pol.tolerancia_percentual := 0; pol.base_apuracao := 'MENSAL'; END IF;
  v_ini := CASE WHEN pol.base_apuracao = 'ACUMULADO_ANO' THEN date_trunc('year', p_competencia)::date ELSE p_competencia END;

  SELECT coalesce(sum(o.valor_previsto), 0) INTO v_orc FROM erp.orcamentos o
   WHERE o.versao_id = v_versao AND o.plano_conta_id = p_plano_conta_id AND o.centro_custo_id = p_centro_custo_id
     AND o.competencia >= v_ini AND o.competencia <= p_competencia;
  SELECT coalesce(-sum(r.valor_assinado), 0) INTO v_real FROM erp.lancamentos_rateio r
   WHERE r.empresa_id = p_empresa_id AND r.plano_conta_id = p_plano_conta_id AND r.centro_custo_id = p_centro_custo_id
     AND r.vigente AND r.competencia >= v_ini AND r.competencia <= p_competencia;
  SELECT coalesce(sum(s.valor), 0) INTO v_comp FROM erp.solicitacoes_despesa s
   WHERE s.empresa_id = p_empresa_id AND s.plano_conta_id = p_plano_conta_id AND s.centro_custo_id = p_centro_custo_id
     AND s.status = 'APROVADA' AND s.competencia_prevista >= v_ini AND s.competencia_prevista <= p_competencia
     AND (p_excluir_solicitacao_id IS NULL OR s.id <> p_excluir_solicitacao_id);

  orcado := v_orc::numeric(15,2); realizado := v_real::numeric(15,2); comprometido := v_comp::numeric(15,2); saldo_disponivel := (v_orc - v_real - v_comp)::numeric(15,2);
  excede := v_real + v_comp + coalesce(p_valor_adicional, 0) > v_orc * (1 + pol.tolerancia_percentual / 100);
  modo := pol.modo; tolerancia_percentual := pol.tolerancia_percentual; versao_id := v_versao;
  RETURN NEXT;
END $$;
COMMENT ON FUNCTION erp.analisar_orcamento(bigint,bigint,bigint,date,numeric,bigint) IS
 'Orcado x realizado x comprometido de (conta, CC, competencia). Versao: FORECAST aprovado, senao BUDGET aprovado. excede = realizado + comprometido + adicional > orcado*(1+tolerancia/100). Sinal: variacao = realizado - orcado (favoravel > 0 para receita; para despesa a API inverte na exibicao).';

CREATE FUNCTION erp.tg_solicitacoes_regras() RETURNS trigger
LANGUAGE plpgsql SET search_path = pg_catalog, ext, pg_temp AS $$
DECLARE v_ator bigint := erp.contexto_exigir(); a record; v_recalcula boolean; v_transicao boolean;
BEGIN
  IF TG_OP = 'INSERT' THEN
    PERFORM erp.validar_empresa(NEW.empresa_id, 'solicitacao');
    IF NEW.status NOT IN ('RASCUNHO','PENDENTE') THEN
      PERFORM erp.levantar('CT005','A solicitacao nasce em RASCUNHO ou PENDENTE.', jsonb_build_object('status', NEW.status));
    END IF;
    NEW.solicitante_id := v_ator;                       -- nao forjavel
    NEW.aprovador_id := NULL; NEW.decidido_em := NULL; NEW.motivo_decisao := NULL;
    NEW.cancelado_em := NULL; NEW.cancelado_por := NULL; NEW.motivo_cancelamento := NULL;
    v_recalcula := NEW.status = 'PENDENTE'; v_transicao := false;
  ELSE
    IF OLD.status = 'EFETIVADA' AND NEW.status = 'APROVADA' AND pg_trigger_depth() > 1 AND NOT EXISTS
         (SELECT 1 FROM erp.lancamentos l WHERE l.solicitacao_id = OLD.id AND l.status <> 'CANCELADO') THEN
      -- reabertura: unico caminho EFETIVADA -> APROVADA, disparado pelo cancelamento do lancamento (gatilho aninhado); nada mais muda
      RETURN NEW;
    END IF;
    IF OLD.status IN ('REJEITADA','CANCELADA','EFETIVADA') THEN
      PERFORM erp.levantar('CT003', format('Solicitacao %s e final.', OLD.status), jsonb_build_object('id', OLD.id));
    END IF;
    IF NEW.empresa_id <> OLD.empresa_id OR NEW.solicitante_id <> OLD.solicitante_id THEN
      PERFORM erp.levantar('CT003','empresa_id e solicitante_id sao imutaveis.', jsonb_build_object('id', OLD.id));
    END IF;
    v_transicao := NEW.status <> OLD.status;
    IF v_transicao AND NOT ((OLD.status = 'RASCUNHO' AND NEW.status IN ('PENDENTE','CANCELADA'))
         OR (OLD.status = 'PENDENTE' AND NEW.status IN ('APROVADA','REJEITADA','CANCELADA','RASCUNHO'))
         OR (OLD.status = 'APROVADA' AND NEW.status IN ('EFETIVADA','CANCELADA'))) THEN
      PERFORM erp.levantar('CT005', format('Transicao invalida: %s -> %s.', OLD.status, NEW.status), jsonb_build_object('de', OLD.status, 'para', NEW.status));
    END IF;
    IF NEW.status NOT IN ('RASCUNHO','PENDENTE') AND NOT v_transicao
       AND (NEW.valor <> OLD.valor OR NEW.plano_conta_id <> OLD.plano_conta_id OR NEW.centro_custo_id <> OLD.centro_custo_id OR NEW.competencia_prevista <> OLD.competencia_prevista) THEN
      PERFORM erp.levantar('CT003','Solicitacao aprovada: valor, conta, CC e competencia sao imutaveis.', jsonb_build_object('id', OLD.id));
    END IF;
    -- decisao/cancelamento: campos de ator nao sao forjaveis
    NEW.aprovador_id := OLD.aprovador_id; NEW.decidido_em := OLD.decidido_em;
    NEW.cancelado_em := OLD.cancelado_em; NEW.cancelado_por := OLD.cancelado_por;
    IF NOT (v_transicao AND NEW.status = 'REJEITADA') THEN NEW.motivo_decisao := OLD.motivo_decisao; END IF;
    IF NOT (v_transicao AND NEW.status = 'CANCELADA') THEN NEW.motivo_cancelamento := OLD.motivo_cancelamento; END IF;
    v_recalcula := NEW.status IN ('PENDENTE','APROVADA') AND (v_transicao OR OLD.status = 'PENDENTE');
  END IF;

  IF NEW.status NOT IN ('CANCELADA') AND (TG_OP = 'INSERT' OR NEW.plano_conta_id <> OLD.plano_conta_id OR NEW.centro_custo_id <> OLD.centro_custo_id) THEN
    PERFORM erp.validar_conta_analitica(NEW.plano_conta_id);
    PERFORM erp.validar_cc_analitico(NEW.centro_custo_id, NEW.empresa_id);
    IF NEW.unidade_id IS NOT NULL THEN PERFORM erp.validar_unidade(NEW.unidade_id, NEW.empresa_id, NEW.centro_custo_id); END IF;
  END IF;

  IF v_recalcula THEN
    -- serializa analises concorrentes sobre o mesmo (empresa, conta, CC) ANTES de ler realizado/comprometido
    PERFORM erp.travar_orcamento(NEW.empresa_id, NEW.plano_conta_id, NEW.centro_custo_id);
    SELECT * INTO a FROM erp.analisar_orcamento(NEW.empresa_id, NEW.plano_conta_id, NEW.centro_custo_id, NEW.competencia_prevista, NEW.valor, NEW.id);
    NEW.orcado := a.orcado; NEW.realizado := a.realizado; NEW.comprometido := a.comprometido; NEW.saldo_disponivel := a.saldo_disponivel;
    NEW.excede_orcamento := a.excede; NEW.modo_controle := a.modo; NEW.versao_orcamento_id := a.versao_id;
  ELSIF TG_OP = 'INSERT' THEN
    NEW.orcado := NULL; NEW.realizado := NULL; NEW.comprometido := NULL; NEW.saldo_disponivel := NULL;
    NEW.excede_orcamento := false; NEW.modo_controle := NULL; NEW.versao_orcamento_id := NULL;
  ELSE   -- sem nova analise: o snapshot historico nao pode ser reescrito pela API
    NEW.orcado := OLD.orcado; NEW.realizado := OLD.realizado; NEW.comprometido := OLD.comprometido; NEW.saldo_disponivel := OLD.saldo_disponivel;
    NEW.excede_orcamento := OLD.excede_orcamento; NEW.modo_controle := OLD.modo_controle; NEW.versao_orcamento_id := OLD.versao_orcamento_id;
  END IF;

  IF TG_OP = 'UPDATE' AND v_transicao THEN
    IF NEW.status IN ('APROVADA','REJEITADA') THEN
      IF v_ator = NEW.solicitante_id THEN
        PERFORM erp.levantar('CT005','O aprovador deve ser diferente do solicitante.', jsonb_build_object('id', OLD.id));
      END IF;
      IF NOT EXISTS (SELECT 1 FROM erp.usuarios u WHERE u.id = v_ator AND u.ativo) THEN
        PERFORM erp.levantar('CT005','Aprovador inativo.', jsonb_build_object('usuario_id', v_ator));
      END IF;
      NEW.aprovador_id := v_ator; NEW.decidido_em := now();
    END IF;
    IF NEW.status = 'APROVADA' AND NEW.excede_orcamento THEN
      IF NEW.modo_controle = 'BLOQUEIO' THEN
        PERFORM erp.levantar('CT004','Orcamento excedido em conta/CC com controle de BLOQUEIO: a solicitacao nao pode ser aprovada.',
          jsonb_build_object('id', OLD.id, 'orcado', NEW.orcado, 'realizado', NEW.realizado, 'comprometido', NEW.comprometido, 'valor', NEW.valor));
      END IF;
      IF NOT erp.motivo_valido(NEW.justificativa_excesso) THEN
        PERFORM erp.levantar('CT005','Excesso de orcamento (ALERTA): a aprovacao exige justificativa de pelo menos 10 caracteres.', jsonb_build_object('id', OLD.id));
      END IF;
      IF NOT erp.usuario_e_controller_ativo(v_ator) THEN
        PERFORM erp.levantar('CT005','Excesso de orcamento (ALERTA): somente um CONTROLLER aprova.', jsonb_build_object('id', OLD.id, 'usuario_id', v_ator));
      END IF;
    END IF;
    IF NEW.status = 'REJEITADA' AND NOT erp.motivo_valido(NEW.motivo_decisao) THEN
      PERFORM erp.levantar('CT005','Rejeicao exige motivo de pelo menos 10 caracteres.', jsonb_build_object('id', OLD.id));
    END IF;
    IF NEW.status = 'CANCELADA' THEN
      IF NOT erp.motivo_valido(NEW.motivo_cancelamento) THEN
        PERFORM erp.levantar('CT005','Cancelamento exige motivo de pelo menos 10 caracteres.', jsonb_build_object('id', OLD.id));
      END IF;
      NEW.cancelado_em := now(); NEW.cancelado_por := v_ator;
    END IF;
    IF NEW.status = 'EFETIVADA' AND NOT EXISTS (SELECT 1 FROM erp.lancamentos l WHERE l.solicitacao_id = OLD.id) THEN
      PERFORM erp.levantar('CT005','EFETIVADA so e atribuida pela criacao do lancamento da solicitacao.', jsonb_build_object('id', OLD.id));
    END IF;
  END IF;
  RETURN NEW;
END $$;
CREATE TRIGGER b10_regras BEFORE INSERT OR UPDATE ON erp.solicitacoes_despesa FOR EACH ROW EXECUTE FUNCTION erp.tg_solicitacoes_regras();
SELECT erp.anexar_padrao('erp.solicitacoes_despesa', 'MUTAVEL');

-- lancamento com solicitacao_id: exige solicitacao APROVADA coerente; efetiva a solicitacao na mesma transacao
ALTER TABLE erp.lancamentos ADD CONSTRAINT ck_lanc_solicitacao CHECK ((origem = 'SOLICITACAO') = (solicitacao_id IS NOT NULL));

CREATE FUNCTION erp.tg_lancamentos_solicitacao() RETURNS trigger
LANGUAGE plpgsql SET search_path = pg_catalog, ext, pg_temp AS $$
DECLARE s record;
BEGIN
  IF NEW.solicitacao_id IS NULL THEN RETURN NEW; END IF;
  SELECT status, empresa_id, plano_conta_id, valor INTO s FROM erp.solicitacoes_despesa WHERE id = NEW.solicitacao_id FOR UPDATE;   -- (3) apos periodo e (se houver) pai
  IF NOT FOUND THEN RETURN NEW; END IF;                                                                                         -- a FK rejeita
  IF s.status <> 'APROVADA' OR s.empresa_id <> NEW.empresa_id OR s.plano_conta_id <> NEW.plano_conta_id OR s.valor <> NEW.valor_total OR NEW.tipo <> 'PAGAR' THEN
    PERFORM erp.levantar('CT005','O lancamento deve corresponder a uma solicitacao APROVADA (mesma empresa, conta e valor; tipo PAGAR).',
      jsonb_build_object('solicitacao_id', NEW.solicitacao_id, 'status', s.status));
  END IF;
  RETURN NEW;
END $$;
CREATE TRIGGER b20_solicitacao BEFORE INSERT ON erp.lancamentos FOR EACH ROW EXECUTE FUNCTION erp.tg_lancamentos_solicitacao();

CREATE FUNCTION erp.tg_lancamentos_efetiva_solicitacao() RETURNS trigger
LANGUAGE plpgsql SET search_path = pg_catalog, ext, pg_temp AS $$
BEGIN
  IF NEW.solicitacao_id IS NOT NULL THEN
    UPDATE erp.solicitacoes_despesa SET status = 'EFETIVADA' WHERE id = NEW.solicitacao_id AND status = 'APROVADA';
  END IF;
  RETURN NULL;
END $$;
CREATE TRIGGER c05_efetiva_solicitacao AFTER INSERT ON erp.lancamentos FOR EACH ROW EXECUTE FUNCTION erp.tg_lancamentos_efetiva_solicitacao();

-- ############################################################################################################
-- ## 0012_indices.sql   [executa como: erp_owner (SET ROLE erp_owner)]
-- ############################################################################################################
-- 0012_indices.sql  --  erp_owner  --  indices de desempenho (DRE/DFC/aging) e indices de FK. Cada indice tem justificativa.
-- (FKs de colunas de ator criado_por/atualizado_por/cancelado_por/... NAO sao indexadas: usuarios nunca sao excluidos nem tem chave alterada,
--  portanto nenhuma verificacao de FK varre essas colunas; o teste t13 documenta a excecao.)

-- ============================================================ lancamentos_rateio (tabela de fatos da DRE)
-- DRE por tipo x mes: varredura somente-indice (index only scan) sem tocar o heap; 'vigente' parcial elimina inativas/canceladas.
CREATE INDEX ix_rateio_dre ON erp.lancamentos_rateio (empresa_id, competencia)
  INCLUDE (plano_conta_id, centro_custo_id, unidade_id, contraparte_empresa_id, valor_assinado) WHERE vigente;
-- DRE/orcado x realizado por centro de custo (FK centro_custo_id) e analisar_orcamento (realizado de conta+CC).
CREATE INDEX ix_rateio_cc ON erp.lancamentos_rateio (centro_custo_id, competencia) INCLUDE (plano_conta_id, valor_assinado) WHERE vigente;
-- todas as linhas de um lancamento (ativas e inativas): verificacao diferida, propagacao pai->filhas, espelho de estorno (FK lancamento_id).
CREATE INDEX ix_rateio_lancamento ON erp.lancamentos_rateio (lancamento_id);
-- NAO ha indices de rateio por unidade_id, plano_conta_id nem contraparte_empresa_id (medidos com 0 scans no perf): a DRE por conta/unidade e
-- a eliminacao intercompany leem ix_rateio_dre (index-only, empresa+competencia, INCLUDE dessas colunas) e os snapshots ix_fsc_dre. Os
-- registros referenciados (plano_contas, empresas_unidades) nunca sao excluidos nem mudam de chave, entao a verificacao de FK nunca varre
-- essas colunas (excecao documentada em t12 e docs/modelo-dados.md). Reintroduzir um indice somente com a consulta que o usa.
-- facts: manter o mapa de visibilidade fresco para index-only scans e autovacuum proativo em tabelas append-heavy
ALTER TABLE erp.lancamentos_rateio SET (autovacuum_vacuum_scale_factor = 0.02, autovacuum_vacuum_insert_scale_factor = 0.02);

-- ============================================================ lancamentos
-- aging / contas a pagar e receber: so titulos em aberto (parcial), por vencimento.
CREATE INDEX ix_lanc_aging ON erp.lancamentos (empresa_id, tipo, data_vencimento) INCLUDE (valor_total, valor_pago, movimenta_caixa) WHERE status IN ('ABERTO','PARCIAL');
-- listagem por competencia / trava de periodo (FK empresa_id).
CREATE INDEX ix_lanc_competencia ON erp.lancamentos (empresa_id, data_competencia);
CREATE INDEX ix_lanc_parceiro ON erp.lancamentos (parceiro_id) WHERE parceiro_id IS NOT NULL;                           -- extrato por cliente/fornecedor (FK)
CREATE INDEX ix_lanc_conta ON erp.lancamentos (plano_conta_id);                                                          -- FK; conta_tem_movimento
CREATE INDEX ix_lanc_relacionado ON erp.lancamentos (lancamento_relacionado_id) WHERE lancamento_relacionado_id IS NOT NULL;  -- juros/multa/desconto do titulo (FK)
CREATE INDEX ix_lanc_parcelas ON erp.lancamentos (grupo_parcelamento) WHERE grupo_parcelamento IS NOT NULL;              -- parcelas de um parcelamento
CREATE INDEX ix_lanc_conta_bancaria ON erp.lancamentos (conta_bancaria_id) WHERE conta_bancaria_id IS NOT NULL;          -- FK
CREATE INDEX ix_lanc_contraparte ON erp.lancamentos (contraparte_empresa_id) WHERE contraparte_empresa_id IS NOT NULL;  -- intercompany (FK)
ALTER TABLE erp.lancamentos SET (autovacuum_vacuum_scale_factor = 0.02, autovacuum_vacuum_insert_scale_factor = 0.02);

-- ============================================================ liquidacoes e transferencias (DFC)
CREATE INDEX ix_liq_conta_data ON erp.lancamentos_liquidacoes (conta_bancaria_id, data_pagamento) INCLUDE (valor_assinado) WHERE conta_bancaria_id IS NOT NULL;  -- extrato/saldo por conta (FK)
CREATE INDEX ix_liq_lancamento ON erp.lancamentos_liquidacoes (lancamento_id);                                                          -- liquidacoes de um titulo (FK; pagamento_derivado)
-- DFC por competencia de caixa: somente liquidacoes BANCARIAS, index-only.
CREATE INDEX ix_liq_dfc ON erp.lancamentos_liquidacoes (empresa_id, competencia)
  INCLUDE (conta_bancaria_id, plano_conta_id, contraparte_empresa_id, valor_assinado) WHERE forma = 'BANCARIA';
CREATE INDEX ix_liq_lote ON erp.lancamentos_liquidacoes (lote_id) WHERE lote_id IS NOT NULL;                                            -- baixa em lote
CREATE INDEX ix_liq_plano ON erp.lancamentos_liquidacoes (plano_conta_id);                                                              -- FK
CREATE INDEX ix_liq_contraparte ON erp.lancamentos_liquidacoes (contraparte_empresa_id) WHERE contraparte_empresa_id IS NOT NULL;      -- FK
ALTER TABLE erp.lancamentos_liquidacoes SET (autovacuum_vacuum_scale_factor = 0.02, autovacuum_vacuum_insert_scale_factor = 0.02);
CREATE INDEX ix_transf_empresa_data ON erp.transferencias (empresa_id, data_transferencia);   -- snapshot de caixa do mes (FK empresa_id)
CREATE INDEX ix_transf_origem ON erp.transferencias (conta_origem_id, data_transferencia);    -- extrato da conta (FK)
CREATE INDEX ix_transf_destino ON erp.transferencias (conta_destino_id, data_transferencia);  -- extrato da conta (FK)

-- ============================================================ conciliacao
CREATE INDEX ix_et_pendentes ON erp.extratos_transacoes (conta_bancaria_id, data_movimento) WHERE status = 'PENDENTE';  -- fila de conciliacao (FK conta)
CREATE INDEX ix_et_importacao ON erp.extratos_transacoes (importacao_id);                                              -- transacoes de um arquivo (FK)
CREATE INDEX ix_conc_transacao ON erp.conciliacoes (extrato_transacao_id);                                             -- soma/derivacao do status (FK)
CREATE INDEX ix_conc_conta ON erp.conciliacoes (conta_bancaria_id);                                                    -- FK
CREATE INDEX ix_conc_transferencia ON erp.conciliacoes (transferencia_id) WHERE transferencia_id IS NOT NULL;          -- FK

-- ============================================================ orcamento
-- orcado x realizado: junta por (empresa, competencia) com plano/CC/unidade; index-only.
CREATE INDEX ix_orc_empresa_comp ON erp.orcamentos (empresa_id, competencia)
  INCLUDE (versao_id, plano_conta_id, centro_custo_id, unidade_id, valor_previsto, valor_assinado);
CREATE INDEX ix_orc_conta ON erp.orcamentos (plano_conta_id, competencia);          -- FK; analisar_orcamento
CREATE INDEX ix_orc_cc ON erp.orcamentos (centro_custo_id, competencia);            -- FK; analisar_orcamento
CREATE INDEX ix_orc_unidade ON erp.orcamentos (unidade_id) WHERE unidade_id IS NOT NULL;   -- FK

-- ============================================================ fechamentos: leitura rapida dos meses fechados
-- DRE hibrida: meses fechados vem do snapshot (poucas linhas), somente os abertos sao agregados ao vivo.
CREATE INDEX ix_fsc_dre ON erp.fechamentos_saldos_competencia (empresa_id, competencia)
  INCLUDE (plano_conta_id, centro_custo_id, unidade_id, contraparte_empresa_id, valor);

-- ############################################################################################################
-- ## 0013_permissoes.sql   [executa como: erp_owner (SET ROLE erp_owner)]
-- ############################################################################################################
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


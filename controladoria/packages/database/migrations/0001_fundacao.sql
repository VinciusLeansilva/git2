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

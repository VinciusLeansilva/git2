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

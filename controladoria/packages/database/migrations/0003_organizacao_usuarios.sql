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

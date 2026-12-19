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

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

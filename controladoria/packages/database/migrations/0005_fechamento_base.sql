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

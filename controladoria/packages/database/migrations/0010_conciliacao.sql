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

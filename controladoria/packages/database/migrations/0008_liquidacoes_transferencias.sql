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

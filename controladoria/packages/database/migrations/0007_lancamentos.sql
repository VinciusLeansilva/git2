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

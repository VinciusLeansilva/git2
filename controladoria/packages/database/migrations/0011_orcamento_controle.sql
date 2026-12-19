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

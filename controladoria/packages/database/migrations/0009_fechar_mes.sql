-- 0009_fechar_mes.sql  --  erp_owner  --  agregacoes do mes e erp.fechar_mes (SECURITY DEFINER, unica via de escrita em fechamentos_*).
-- Concorrencia: fechar_mes toma o advisory EXCLUSIVO do periodo (espera escritores em andamento, que seguram o compartilhado);
-- escritores que chegam depois enxergam o periodo fechado (CT001). lock_timeout = 5s => CT006 (FECHAMENTO_OCUPADO, repetivel).

CREATE FUNCTION erp.apurar_saldos_competencia(p_empresa_id bigint, p_competencia date)
RETURNS TABLE (plano_conta_id bigint, centro_custo_id bigint, unidade_id bigint, contraparte_empresa_id bigint, valor numeric(15,2))
LANGUAGE sql STABLE SET search_path = pg_catalog, pg_temp AS $$
  SELECT r.plano_conta_id, r.centro_custo_id, r.unidade_id, r.contraparte_empresa_id, sum(r.valor_assinado)::numeric(15,2)
    FROM erp.lancamentos_rateio r
   WHERE r.empresa_id = p_empresa_id AND r.competencia = p_competencia AND r.vigente
   GROUP BY 1, 2, 3, 4
$$;
COMMENT ON FUNCTION erp.apurar_saldos_competencia(bigint,date) IS 'Agregacao VIVA do mes (grao do snapshot). Usada por fechar_mes e pelo job de verificacao.';

CREATE FUNCTION erp.apurar_saldos_caixa(p_empresa_id bigint, p_competencia date)
RETURNS TABLE (conta_bancaria_id bigint, plano_conta_id bigint, contraparte_empresa_id bigint, entradas numeric(15,2), saidas numeric(15,2))
LANGUAGE sql STABLE SET search_path = pg_catalog, pg_temp AS $$
  SELECT x.conta, x.plano, x.contra, sum(x.ent)::numeric(15,2), sum(x.sai)::numeric(15,2)
    FROM (
      SELECT l.conta_bancaria_id AS conta, l.plano_conta_id AS plano, l.contraparte_empresa_id AS contra,
             greatest(l.valor_assinado, 0) AS ent, greatest(-l.valor_assinado, 0) AS sai
        FROM erp.lancamentos_liquidacoes l
       WHERE l.empresa_id = p_empresa_id AND l.competencia = p_competencia AND l.forma = 'BANCARIA'
      UNION ALL      -- perna de origem: sai (reversao: entra)
      SELECT t.conta_origem_id, NULL::bigint, NULL::bigint,
             CASE WHEN t.estorno_de_id IS NULL THEN 0 ELSE t.valor END::numeric, CASE WHEN t.estorno_de_id IS NULL THEN t.valor ELSE 0 END::numeric
        FROM erp.transferencias t
       WHERE t.empresa_id = p_empresa_id AND t.data_transferencia >= p_competencia AND t.data_transferencia < (p_competencia + interval '1 month')::date
      UNION ALL      -- perna de destino: entra (reversao: sai)
      SELECT t.conta_destino_id, NULL::bigint, NULL::bigint,
             CASE WHEN t.estorno_de_id IS NULL THEN t.valor ELSE 0 END::numeric, CASE WHEN t.estorno_de_id IS NULL THEN 0 ELSE t.valor END::numeric
        FROM erp.transferencias t
       WHERE t.empresa_id = p_empresa_id AND t.data_transferencia >= p_competencia AND t.data_transferencia < (p_competencia + interval '1 month')::date
    ) x
   GROUP BY x.conta, x.plano, x.contra
$$;

-- hash da reagregacao viva: mesmo formato de erp.hash_saldos_fechamento (job de verificacao compara com fechamentos_mensais.hash_saldos)
CREATE FUNCTION erp.hash_saldos_apurado(p_empresa_id bigint, p_competencia date) RETURNS bytea
LANGUAGE sql STABLE SET search_path = pg_catalog, pg_temp AS $$
  SELECT sha256(convert_to(
    coalesce((SELECT string_agg(format('C|%s|%s|%s|%s|%s', s.plano_conta_id, s.centro_custo_id, s.unidade_id, coalesce(s.contraparte_empresa_id::text,''), s.valor),
                                E'\n' ORDER BY s.plano_conta_id, s.centro_custo_id, s.unidade_id, s.contraparte_empresa_id NULLS FIRST)
                FROM erp.apurar_saldos_competencia(p_empresa_id, p_competencia) s), '') || E'\n' ||
    coalesce((SELECT string_agg(format('X|%s|%s|%s|%s|%s', c.conta_bancaria_id, coalesce(c.plano_conta_id::text,''), coalesce(c.contraparte_empresa_id::text,''), c.entradas, c.saidas),
                                E'\n' ORDER BY c.conta_bancaria_id, c.plano_conta_id NULLS FIRST, c.contraparte_empresa_id NULLS FIRST)
                FROM erp.apurar_saldos_caixa(p_empresa_id, p_competencia) c), ''), 'UTF8'))
$$;

CREATE FUNCTION erp.fechar_mes(p_empresa_id bigint, p_competencia date, p_observacao text DEFAULT NULL) RETURNS bigint
LANGUAGE plpgsql SECURITY DEFINER SET search_path = pg_catalog, ext, pg_temp SET lock_timeout = '5s' AS $$
DECLARE v_ator bigint; v_rec numeric; v_desp numeric; v_id bigint; v_n_comp int; v_n_caixa int;
BEGIN
  v_ator := erp.contexto_exigir();
  IF NOT erp.usuario_e_controller_ativo(v_ator) THEN       -- segregacao de funcoes: somente CONTROLLER ativo fecha
    PERFORM erp.levantar('CT005','Somente um usuario CONTROLLER ativo pode fechar o mes.', jsonb_build_object('usuario_id', v_ator));
  END IF;
  IF p_competencia IS NULL OR EXTRACT(DAY FROM p_competencia) <> 1 THEN
    PERFORM erp.levantar('CT005','A competencia deve ser o primeiro dia do mes.', jsonb_build_object('competencia', p_competencia));
  END IF;
  PERFORM erp.validar_empresa(p_empresa_id, 'fechamento');
  PERFORM erp.travar_periodo_exclusivo(p_empresa_id);       -- espera escritores em andamento; novos escritores veem o periodo fechado

  SELECT coalesce(sum(s.valor) FILTER (WHERE t.natureza = 'RECEITA'), 0), coalesce(-sum(s.valor) FILTER (WHERE t.natureza = 'DESPESA'), 0)
    INTO v_rec, v_desp
    FROM erp.apurar_saldos_competencia(p_empresa_id, p_competencia) s
    JOIN erp.plano_contas p ON p.id = s.plano_conta_id
    JOIN erp.plano_contas_tipos t ON t.codigo = p.tipo;

  INSERT INTO erp.fechamentos_mensais (empresa_id, competencia, observacao, total_receitas, total_despesas, resultado, hash_saldos)
  VALUES (p_empresa_id, p_competencia, p_observacao, v_rec, v_desp, v_rec - v_desp, erp.hash_saldos_apurado(p_empresa_id, p_competencia))
  RETURNING id INTO v_id;                                   -- gatilho valida: mes encerrado e sequencial

  INSERT INTO erp.fechamentos_saldos_competencia (fechamento_id, empresa_id, competencia, plano_conta_id, centro_custo_id, unidade_id, contraparte_empresa_id, valor)
  SELECT v_id, p_empresa_id, p_competencia, s.plano_conta_id, s.centro_custo_id, s.unidade_id, s.contraparte_empresa_id, s.valor
    FROM erp.apurar_saldos_competencia(p_empresa_id, p_competencia) s;
  GET DIAGNOSTICS v_n_comp = ROW_COUNT;
  INSERT INTO erp.fechamentos_saldos_caixa (fechamento_id, empresa_id, competencia, conta_bancaria_id, plano_conta_id, contraparte_empresa_id, entradas, saidas)
  SELECT v_id, p_empresa_id, p_competencia, c.conta_bancaria_id, c.plano_conta_id, c.contraparte_empresa_id, c.entradas, c.saidas
    FROM erp.apurar_saldos_caixa(p_empresa_id, p_competencia) c;
  GET DIAGNOSTICS v_n_caixa = ROW_COUNT;

  PERFORM audit._registrar_evento('FECHAMENTO', 'fechamentos_mensais', v_id::text,
    jsonb_build_object('empresa_id', p_empresa_id, 'competencia', p_competencia, 'total_receitas', v_rec, 'total_despesas', v_desp,
                       'linhas_competencia', v_n_comp, 'linhas_caixa', v_n_caixa));
  RETURN v_id;
EXCEPTION WHEN lock_not_available THEN
  PERFORM erp.levantar('CT006','Fechamento ocupado: ha operacoes em andamento no periodo; tente novamente.', jsonb_build_object('empresa_id', p_empresa_id));
  RETURN NULL;
END $$;
COMMENT ON FUNCTION erp.fechar_mes(bigint,date,text) IS 'Fecha o mes (sequencial, somente CONTROLLER ativo). Cria fechamento + snapshots de competencia e caixa + hash. Unica via de escrita em fechamentos_*.';
REVOKE ALL ON FUNCTION erp.fechar_mes(bigint,date,text) FROM PUBLIC;
GRANT EXECUTE ON FUNCTION erp.fechar_mes(bigint,date,text) TO erp_app;

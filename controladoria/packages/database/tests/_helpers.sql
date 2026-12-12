-- Helpers de teste (funcoes TEMPORARIAS). Requer _ctx.sql e _fixture.sql.
-- pg_temp.m(n): primeiro dia do mes de (mes corrente - n).
CREATE FUNCTION pg_temp.m(n int) RETURNS date LANGUAGE sql STABLE AS $$ SELECT (date_trunc('month', erp.hoje()) - n * interval '1 month')::date $$;

-- cria lancamento + 1 linha de rateio (VALOR) no CC informado; devolve o id do lancamento
CREATE FUNCTION pg_temp.novo_lanc(p_tipo erp.tipo_lancamento, p_conta text, p_valor numeric, p_data date,
                                  p_emp text DEFAULT 'EA', p_cc text DEFAULT 'CC1', p_parceiro text DEFAULT NULL) RETURNS bigint
LANGUAGE plpgsql AS $$
DECLARE v_id bigint; v_un bigint;
BEGIN
  INSERT INTO erp.lancamentos(empresa_id,tipo,descricao,plano_conta_id,valor_total,data_competencia,data_vencimento,parceiro_id)
  VALUES (pg_temp.id(p_emp), p_tipo, 'lancamento de teste', pg_temp.id(p_conta), p_valor, p_data, p_data + 10,
          CASE WHEN p_parceiro IS NULL THEN NULL ELSE pg_temp.id(p_parceiro) END) RETURNING id INTO v_id;
  SELECT coalesce(c.unidade_id, pg_temp.id(p_emp)) INTO v_un FROM erp.centros_custo c WHERE c.id = pg_temp.id(p_cc);
  INSERT INTO erp.lancamentos_rateio(lancamento_id,centro_custo_id,unidade_id,tipo_rateio,valor) VALUES (v_id, pg_temp.id(p_cc), v_un, 'VALOR', p_valor);
  RETURN v_id;
END $$;

-- estorno de um lancamento (so permitido com o periodo da competencia do original FECHADO)
CREATE FUNCTION pg_temp.estornar(p_orig bigint, p_data date) RETURNS bigint LANGUAGE plpgsql AS $$
DECLARE v_id bigint;
BEGIN
  INSERT INTO erp.lancamentos(empresa_id,tipo,origem,descricao,plano_conta_id,valor_total,data_competencia,data_vencimento,status,movimenta_caixa,estorno_de_id,motivo_estorno)
  SELECT empresa_id,tipo,'ESTORNO','Estorno de '||id,plano_conta_id,valor_total,p_data,p_data,'EFETIVADO',false,id,'estorno de teste de integracao' FROM erp.lancamentos WHERE id=p_orig
  RETURNING id INTO v_id;
  RETURN v_id;
END $$;

-- fecha o mes (offset n) da empresa como CONTROLLER e devolve ao contexto anterior
CREATE FUNCTION pg_temp.fechar(p_emp text, n int) RETURNS bigint LANGUAGE plpgsql AS $$
DECLARE v_antes text := current_setting('app.usuario_id', true); v_id bigint;
BEGIN
  PERFORM set_config('app.usuario_id', pg_temp.id('CTRL')::text, true);
  v_id := erp.fechar_mes(pg_temp.id(p_emp), pg_temp.m(n), 'fechamento de teste');
  PERFORM set_config('app.usuario_id', v_antes, true);
  RETURN v_id;
END $$;

-- liquidacao bancaria simples
CREATE FUNCTION pg_temp.pagar(p_lanc bigint, p_valor numeric, p_data date, p_conta text DEFAULT 'BA') RETURNS bigint LANGUAGE plpgsql AS $$
DECLARE v_id bigint;
BEGIN
  INSERT INTO erp.lancamentos_liquidacoes(lancamento_id,forma,conta_bancaria_id,data_pagamento,valor)
  VALUES (p_lanc,'BANCARIA',pg_temp.id(p_conta),p_data,p_valor) RETURNING id INTO v_id;
  RETURN v_id;
END $$;

-- seeds/0002_demo_plano_contas_gerencial.sql  --  DEMONSTRACAO (opcional; SEEDS_DEMO=0 omite).
-- Plano de contas gerencial orientado a DRE (cobre todos os tipos), 1 GRUPO, 1 EMPRESA (CNPJ de exemplo valido), 1 UNIDADE_NEGOCIO,
-- 3 centros de custo, 1 conta bancaria e parametros da empresa. NAO cria usuarios nem senhas: o administrador e criado por CLI (Etapa 2).
-- Contexto: usuario 1 (Sistema), origem 'migracao'.
DO $$
DECLARE
  v_grupo bigint; v_emp bigint; v_un bigint; v_cc bigint; r record; v_pai bigint; v_pai_cod text;
  v_conta jsonb := '{}'::jsonb; v_ids jsonb := '{}'::jsonb;
BEGIN
  INSERT INTO erp.empresas_unidades (tipo, codigo, nome) VALUES ('GRUPO', 'DEMO_GRUPO', 'Grupo Demo') RETURNING id INTO v_grupo;
  INSERT INTO erp.empresas_unidades (tipo, parent_id, codigo, nome, razao_social, cnpj)
  VALUES ('EMPRESA', v_grupo, 'DEMO_MATRIZ', 'Matriz Demo', 'Matriz Demo Comercio Ltda', '11222333000181') RETURNING id INTO v_emp;
  INSERT INTO erp.empresas_unidades (tipo, parent_id, codigo, nome) VALUES ('UNIDADE_NEGOCIO', v_emp, 'DEMO_UN_SP', 'Unidade Sao Paulo') RETURNING id INTO v_un;

  -- (codigo, nome, tipo): tipo NULL = conta sintetica; o pai e deduzido pelo prefixo do codigo
  FOR r IN SELECT * FROM (VALUES
    ('1','RECEITAS',NULL),('1.1','Receita bruta',NULL),('1.1.01','Venda de produtos','RECEITA_BRUTA'),('1.1.02','Prestacao de servicos','RECEITA_BRUTA'),
    ('1.2','Deducoes da receita',NULL),('1.2.01','Impostos sobre vendas','DEDUCAO_RECEITA'),('1.2.02','Devolucoes e abatimentos','DEDUCAO_RECEITA'),
    ('2','CUSTOS',NULL),('2.1','Custos variaveis',NULL),('2.1.01','Custo das mercadorias vendidas','CUSTO_VARIAVEL'),('2.1.02','Materia-prima','CUSTO_VARIAVEL'),
    ('3','DESPESAS VARIAVEIS',NULL),('3.1','Despesas comerciais variaveis',NULL),('3.1.01','Comissoes de vendas','DESPESA_VARIAVEL'),('3.1.02','Fretes sobre vendas','DESPESA_VARIAVEL'),
    ('4','DESPESAS FIXAS',NULL),('4.1','Despesas operacionais fixas',NULL),('4.1.01','Aluguel','DESPESA_FIXA'),('4.1.02','Salarios e encargos','DESPESA_FIXA'),
    ('4.1.03','Energia, agua e telefone','DESPESA_FIXA'),('4.1.04','Servicos de terceiros','DESPESA_FIXA'),
    ('4.2','Depreciacao e amortizacao',NULL),('4.2.01','Depreciacao de imobilizado','DEPRECIACAO_AMORTIZACAO'),
    ('5','RESULTADO FINANCEIRO',NULL),('5.1','Receitas financeiras',NULL),('5.1.01','Rendimentos de aplicacoes','RECEITA_FINANCEIRA'),
    ('5.1.02','Juros recebidos','RECEITA_FINANCEIRA'),('5.1.03','Descontos obtidos','RECEITA_FINANCEIRA'),('5.1.04','Multas recebidas','RECEITA_FINANCEIRA'),
    ('5.2','Despesas financeiras',NULL),('5.2.01','Juros pagos','DESPESA_FINANCEIRA'),('5.2.02','Tarifas bancarias','DESPESA_FINANCEIRA'),
    ('5.2.03','Multas pagas','DESPESA_FINANCEIRA'),('5.2.04','Descontos concedidos','DESPESA_FINANCEIRA'),
    ('6','NAO OPERACIONAL',NULL),('6.1','Receitas nao operacionais',NULL),('6.1.01','Ganho na venda de imobilizado','RECEITA_NAO_OPERACIONAL'),
    ('6.2','Despesas nao operacionais',NULL),('6.2.01','Perdas eventuais','DESPESA_NAO_OPERACIONAL'),
    ('7','IMPOSTO SOBRE O LUCRO',NULL),('7.1','IRPJ e CSLL',NULL),('7.1.01','Provisao de IRPJ/CSLL','IMPOSTO_SOBRE_LUCRO'),
    ('8','INVESTIMENTOS E FINANCIAMENTOS',NULL),('8.1','Investimentos',NULL),('8.1.01','Aquisicao de imobilizado','INVESTIMENTO_SAIDA'),
    ('8.1.02','Venda de ativos','INVESTIMENTO_ENTRADA'),('8.2','Financiamentos',NULL),('8.2.01','Captacao de emprestimos','FINANCIAMENTO_ENTRADA'),
    ('8.2.02','Amortizacao de emprestimos','FINANCIAMENTO_SAIDA')
  ) AS t(codigo, nome, tipo) ORDER BY length(t.codigo), t.codigo LOOP
    v_pai_cod := CASE WHEN position('.' IN r.codigo) > 0 THEN regexp_replace(r.codigo, '\.[0-9]+$', '') END;
    v_pai := CASE WHEN v_pai_cod IS NULL THEN NULL ELSE (v_ids ->> v_pai_cod)::bigint END;
    INSERT INTO erp.plano_contas (codigo_estrutural, nome, tipo, conta_pai_id, analitica)
    VALUES (r.codigo, r.nome, r.tipo, v_pai, r.tipo IS NOT NULL) RETURNING id INTO v_cc;
    v_ids := v_ids || jsonb_build_object(r.codigo, v_cc);
  END LOOP;

  INSERT INTO erp.centros_custo (codigo, nome, empresa_id) VALUES ('DEMO_ADM', 'Administrativo', v_emp) RETURNING id INTO v_cc;
  INSERT INTO erp.centros_custo (codigo, nome, empresa_id) VALUES ('DEMO_COM', 'Comercial', v_emp), ('DEMO_OPS', 'Operacoes', v_emp);
  INSERT INTO erp.contas_bancarias (empresa_id, descricao, tipo, banco_codigo, agencia, numero, saldo_inicial, data_saldo_inicial)
  VALUES (v_emp, 'Conta corrente demo', 'CORRENTE', '341', '0001', '12345-6', 0, '2026-01-01');
  INSERT INTO erp.parametros_empresa (empresa_id, centro_custo_padrao_id, conta_juros_pagos_id, conta_juros_recebidos_id, conta_multas_pagas_id,
      conta_multas_recebidas_id, conta_descontos_obtidos_id, conta_descontos_concedidos_id, conta_tarifas_bancarias_id)
  VALUES (v_emp, v_cc, (v_ids->>'5.2.01')::bigint, (v_ids->>'5.1.02')::bigint, (v_ids->>'5.2.03')::bigint, (v_ids->>'5.1.04')::bigint,
          (v_ids->>'5.1.03')::bigint, (v_ids->>'5.2.04')::bigint, (v_ids->>'5.2.02')::bigint);
END $$;

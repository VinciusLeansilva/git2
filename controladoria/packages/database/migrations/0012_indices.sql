-- 0012_indices.sql  --  erp_owner  --  indices de desempenho (DRE/DFC/aging) e indices de FK. Cada indice tem justificativa.
-- (FKs de colunas de ator criado_por/atualizado_por/cancelado_por/... NAO sao indexadas: usuarios nunca sao excluidos nem tem chave alterada,
--  portanto nenhuma verificacao de FK varre essas colunas; o teste t13 documenta a excecao.)

-- ============================================================ lancamentos_rateio (tabela de fatos da DRE)
-- DRE por tipo x mes: varredura somente-indice (index only scan) sem tocar o heap; 'vigente' parcial elimina inativas/canceladas.
CREATE INDEX ix_rateio_dre ON erp.lancamentos_rateio (empresa_id, competencia)
  INCLUDE (plano_conta_id, centro_custo_id, unidade_id, contraparte_empresa_id, valor_assinado) WHERE vigente;
-- DRE/orcado x realizado por centro de custo (FK centro_custo_id) e analisar_orcamento (realizado de conta+CC).
CREATE INDEX ix_rateio_cc ON erp.lancamentos_rateio (centro_custo_id, competencia) INCLUDE (plano_conta_id, valor_assinado) WHERE vigente;
-- todas as linhas de um lancamento (ativas e inativas): verificacao diferida, propagacao pai->filhas, espelho de estorno (FK lancamento_id).
CREATE INDEX ix_rateio_lancamento ON erp.lancamentos_rateio (lancamento_id);
-- NAO ha indices de rateio por unidade_id, plano_conta_id nem contraparte_empresa_id (medidos com 0 scans no perf): a DRE por conta/unidade e
-- a eliminacao intercompany leem ix_rateio_dre (index-only, empresa+competencia, INCLUDE dessas colunas) e os snapshots ix_fsc_dre. Os
-- registros referenciados (plano_contas, empresas_unidades) nunca sao excluidos nem mudam de chave, entao a verificacao de FK nunca varre
-- essas colunas (excecao documentada em t12 e docs/modelo-dados.md). Reintroduzir um indice somente com a consulta que o usa.
-- facts: manter o mapa de visibilidade fresco para index-only scans e autovacuum proativo em tabelas append-heavy
ALTER TABLE erp.lancamentos_rateio SET (autovacuum_vacuum_scale_factor = 0.02, autovacuum_vacuum_insert_scale_factor = 0.02);

-- ============================================================ lancamentos
-- aging / contas a pagar e receber: so titulos em aberto (parcial), por vencimento.
CREATE INDEX ix_lanc_aging ON erp.lancamentos (empresa_id, tipo, data_vencimento) INCLUDE (valor_total, valor_pago, movimenta_caixa) WHERE status IN ('ABERTO','PARCIAL');
-- listagem por competencia / trava de periodo (FK empresa_id).
CREATE INDEX ix_lanc_competencia ON erp.lancamentos (empresa_id, data_competencia);
CREATE INDEX ix_lanc_parceiro ON erp.lancamentos (parceiro_id) WHERE parceiro_id IS NOT NULL;                           -- extrato por cliente/fornecedor (FK)
CREATE INDEX ix_lanc_conta ON erp.lancamentos (plano_conta_id);                                                          -- FK; conta_tem_movimento
CREATE INDEX ix_lanc_relacionado ON erp.lancamentos (lancamento_relacionado_id) WHERE lancamento_relacionado_id IS NOT NULL;  -- juros/multa/desconto do titulo (FK)
CREATE INDEX ix_lanc_parcelas ON erp.lancamentos (grupo_parcelamento) WHERE grupo_parcelamento IS NOT NULL;              -- parcelas de um parcelamento
CREATE INDEX ix_lanc_conta_bancaria ON erp.lancamentos (conta_bancaria_id) WHERE conta_bancaria_id IS NOT NULL;          -- FK
CREATE INDEX ix_lanc_contraparte ON erp.lancamentos (contraparte_empresa_id) WHERE contraparte_empresa_id IS NOT NULL;  -- intercompany (FK)
ALTER TABLE erp.lancamentos SET (autovacuum_vacuum_scale_factor = 0.02, autovacuum_vacuum_insert_scale_factor = 0.02);

-- ============================================================ liquidacoes e transferencias (DFC)
CREATE INDEX ix_liq_conta_data ON erp.lancamentos_liquidacoes (conta_bancaria_id, data_pagamento) INCLUDE (valor_assinado) WHERE conta_bancaria_id IS NOT NULL;  -- extrato/saldo por conta (FK)
CREATE INDEX ix_liq_lancamento ON erp.lancamentos_liquidacoes (lancamento_id);                                                          -- liquidacoes de um titulo (FK; pagamento_derivado)
-- DFC por competencia de caixa: somente liquidacoes BANCARIAS, index-only.
CREATE INDEX ix_liq_dfc ON erp.lancamentos_liquidacoes (empresa_id, competencia)
  INCLUDE (conta_bancaria_id, plano_conta_id, contraparte_empresa_id, valor_assinado) WHERE forma = 'BANCARIA';
CREATE INDEX ix_liq_lote ON erp.lancamentos_liquidacoes (lote_id) WHERE lote_id IS NOT NULL;                                            -- baixa em lote
CREATE INDEX ix_liq_plano ON erp.lancamentos_liquidacoes (plano_conta_id);                                                              -- FK
CREATE INDEX ix_liq_contraparte ON erp.lancamentos_liquidacoes (contraparte_empresa_id) WHERE contraparte_empresa_id IS NOT NULL;      -- FK
ALTER TABLE erp.lancamentos_liquidacoes SET (autovacuum_vacuum_scale_factor = 0.02, autovacuum_vacuum_insert_scale_factor = 0.02);
CREATE INDEX ix_transf_empresa_data ON erp.transferencias (empresa_id, data_transferencia);   -- snapshot de caixa do mes (FK empresa_id)
CREATE INDEX ix_transf_origem ON erp.transferencias (conta_origem_id, data_transferencia);    -- extrato da conta (FK)
CREATE INDEX ix_transf_destino ON erp.transferencias (conta_destino_id, data_transferencia);  -- extrato da conta (FK)

-- ============================================================ conciliacao
CREATE INDEX ix_et_pendentes ON erp.extratos_transacoes (conta_bancaria_id, data_movimento) WHERE status = 'PENDENTE';  -- fila de conciliacao (FK conta)
CREATE INDEX ix_et_importacao ON erp.extratos_transacoes (importacao_id);                                              -- transacoes de um arquivo (FK)
CREATE INDEX ix_conc_transacao ON erp.conciliacoes (extrato_transacao_id);                                             -- soma/derivacao do status (FK)
CREATE INDEX ix_conc_conta ON erp.conciliacoes (conta_bancaria_id);                                                    -- FK
CREATE INDEX ix_conc_transferencia ON erp.conciliacoes (transferencia_id) WHERE transferencia_id IS NOT NULL;          -- FK

-- ============================================================ orcamento
-- orcado x realizado: junta por (empresa, competencia) com plano/CC/unidade; index-only.
CREATE INDEX ix_orc_empresa_comp ON erp.orcamentos (empresa_id, competencia)
  INCLUDE (versao_id, plano_conta_id, centro_custo_id, unidade_id, valor_previsto, valor_assinado);
CREATE INDEX ix_orc_conta ON erp.orcamentos (plano_conta_id, competencia);          -- FK; analisar_orcamento
CREATE INDEX ix_orc_cc ON erp.orcamentos (centro_custo_id, competencia);            -- FK; analisar_orcamento
CREATE INDEX ix_orc_unidade ON erp.orcamentos (unidade_id) WHERE unidade_id IS NOT NULL;   -- FK

-- ============================================================ fechamentos: leitura rapida dos meses fechados
-- DRE hibrida: meses fechados vem do snapshot (poucas linhas), somente os abertos sao agregados ao vivo.
CREATE INDEX ix_fsc_dre ON erp.fechamentos_saldos_competencia (empresa_id, competencia)
  INCLUDE (plano_conta_id, centro_custo_id, unidade_id, contraparte_empresa_id, valor);

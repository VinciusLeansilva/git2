-- CRM e patrimônio para ferramentaria (TechMold's).
-- Oportunidade guarda os dados da RFQ (pedido de cotação com desenho/3D) e a categoria do motivo de perda
-- (para o relatório de perdas), além da data em que entrou na etapa atual (dias parado no funil).
-- Bens ganham a categoria INSTRUMENTO (metrologia: paquímetros, micrômetros, relógios comparadores...).
-- Idempotente: só acrescenta o que ainda não existe.

ALTER TABLE oportunidades
  ADD COLUMN IF NOT EXISTS rfq_referencia VARCHAR(60) NULL COMMENT 'Nº da RFQ / cotação do cliente' AFTER origem,
  ADD COLUMN IF NOT EXISTS rfq_peca VARCHAR(160) NULL COMMENT 'Peça ou produto do cliente' AFTER rfq_referencia,
  ADD COLUMN IF NOT EXISTS rfq_material VARCHAR(80) NULL COMMENT 'Material da peça (ex.: PP, ABS, aço SAE 1020)' AFTER rfq_peca,
  ADD COLUMN IF NOT EXISTS rfq_cavidades SMALLINT UNSIGNED NULL COMMENT 'Número de cavidades do molde' AFTER rfq_material,
  ADD COLUMN IF NOT EXISTS rfq_volume_anual INT UNSIGNED NULL COMMENT 'Volume anual estimado de peças' AFTER rfq_cavidades,
  ADD COLUMN IF NOT EXISTS rfq_prazo_desejado DATE NULL COMMENT 'Prazo desejado pelo cliente para a entrega' AFTER rfq_volume_anual,
  ADD COLUMN IF NOT EXISTS motivo_perda_tipo VARCHAR(60) NULL COMMENT 'Categoria do motivo de perda (lista fixa)' AFTER motivo_perda,
  ADD COLUMN IF NOT EXISTS etapa_desde DATETIME NULL COMMENT 'Quando entrou na etapa atual' AFTER etapa_id;

UPDATE oportunidades SET etapa_desde = COALESCE(atualizado_em, criado_em) WHERE etapa_desde IS NULL;

ALTER TABLE bens MODIFY categoria ENUM('FERRAMENTA','INSTRUMENTO','EQUIPAMENTO','VEICULO','MOVEL','INFORMATICA','IMOVEL','OUTRO') NOT NULL DEFAULT 'FERRAMENTA';

ALTER TABLE atividades ADD KEY IF NOT EXISTS idx_at_pendentes (oportunidade_id, concluida_em, vencimento);

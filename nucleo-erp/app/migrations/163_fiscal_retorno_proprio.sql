-- Fiscal: retorno referenciando remessa própria (NF-e de entrada 1902/2902, 1916/2916) baixa o saldo da remessa por item.
ALTER TABLE nfes_itens
  ADD COLUMN IF NOT EXISTS remessa_item_id BIGINT UNSIGNED NULL COMMENT 'Item da remessa própria que este retorno baixa' AFTER produto_id,
  ADD INDEX IF NOT EXISTS idx_nfes_itens_remessa_item (remessa_item_id);

ALTER TABLE nfes_retornos
  ADD COLUMN IF NOT EXISTS retorno_nfe_id BIGINT UNSIGNED NULL COMMENT 'NF-e própria de retorno (entrada) que gerou a baixa' AFTER nfe_item_id,
  ADD INDEX IF NOT EXISTS idx_nfes_retornos_retorno_nfe (retorno_nfe_id);

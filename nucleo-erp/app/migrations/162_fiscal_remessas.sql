-- Fiscal: NF-e de remessa/retorno (tratamento térmico, conserto) vinculada à OP ou ao bem, com controle do saldo a retornar.
ALTER TABLE nfes
  ADD COLUMN IF NOT EXISTS operacao ENUM('VENDA','REMESSA_INDUSTRIALIZACAO','REMESSA_CONSERTO','RETORNO_INDUSTRIALIZACAO','RETORNO_CONSERTO') NOT NULL DEFAULT 'VENDA' AFTER venda_id,
  ADD COLUMN IF NOT EXISTS ordem_id INT UNSIGNED NULL AFTER operacao,
  ADD COLUMN IF NOT EXISTS bem_id INT UNSIGNED NULL AFTER ordem_id,
  ADD COLUMN IF NOT EXISTS retorno_previsto DATE NULL AFTER bem_id,
  ADD COLUMN IF NOT EXISTS chave_referenciada CHAR(44) NULL AFTER retorno_previsto,
  ADD INDEX IF NOT EXISTS idx_nfes_operacao (empresa_id, operacao, status),
  ADD INDEX IF NOT EXISTS idx_nfes_ordem (ordem_id),
  ADD INDEX IF NOT EXISTS idx_nfes_bem (bem_id);

CREATE TABLE IF NOT EXISTS nfes_retornos (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  empresa_id INT UNSIGNED NOT NULL,
  nfe_id BIGINT UNSIGNED NOT NULL COMMENT 'NF-e de remessa emitida por nós',
  nfe_item_id BIGINT UNSIGNED NOT NULL,
  data_retorno DATE NOT NULL,
  quantidade DECIMAL(15,3) NOT NULL,
  chave_nfe_retorno CHAR(44) NULL COMMENT 'NF-e de retorno emitida pelo terceiro (5902/5916)',
  numero_nfe_retorno VARCHAR(20) NULL,
  observacao VARCHAR(500) NULL,
  criado_em DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  criado_por INT UNSIGNED NULL,
  KEY idx_ret_nfe (nfe_id),
  CONSTRAINT fk_ret_nfe FOREIGN KEY (nfe_id) REFERENCES nfes(id),
  CONSTRAINT fk_ret_item FOREIGN KEY (nfe_item_id) REFERENCES nfes_itens(id),
  CONSTRAINT ck_ret_qtd CHECK (quantidade > 0)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Fiscal: eventos (cancelamento, carta de correção) com retorno da SEFAZ e inutilização de faixas de numeração.
ALTER TABLE nfes MODIFY status ENUM('RASCUNHO','ASSINADA','ENVIADA','AUTORIZADA','REJEITADA','CANCELADA','DENEGADA','INUTILIZADA') NOT NULL DEFAULT 'RASCUNHO';

ALTER TABLE nfes_eventos
  ADD COLUMN IF NOT EXISTS empresa_id INT UNSIGNED NULL AFTER id,
  ADD COLUMN IF NOT EXISTS ambiente TINYINT UNSIGNED NULL AFTER tipo,
  ADD COLUMN IF NOT EXISTS cstat SMALLINT UNSIGNED NULL AFTER protocolo,
  ADD COLUMN IF NOT EXISTS motivo VARCHAR(500) NULL AFTER cstat,
  ADD COLUMN IF NOT EXISTS registrado_em DATETIME NULL AFTER motivo,
  ADD COLUMN IF NOT EXISTS transporte ENUM('real','simulado') NULL AFTER registrado_em;

CREATE TABLE IF NOT EXISTS nfes_inutilizacoes (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  empresa_id INT UNSIGNED NOT NULL,
  ambiente TINYINT UNSIGNED NOT NULL,
  modelo TINYINT UNSIGNED NOT NULL DEFAULT 55,
  serie SMALLINT UNSIGNED NOT NULL,
  numero_inicial INT UNSIGNED NOT NULL,
  numero_final INT UNSIGNED NOT NULL,
  ano CHAR(2) NOT NULL,
  justificativa VARCHAR(255) NOT NULL,
  status ENUM('HOMOLOGADA','REJEITADA') NOT NULL,
  cstat SMALLINT UNSIGNED NULL,
  motivo VARCHAR(500) NULL,
  protocolo VARCHAR(20) NULL,
  xml_arquivo VARCHAR(120) NULL,
  transporte ENUM('real','simulado') NOT NULL,
  criado_em DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  criado_por INT UNSIGNED NULL,
  KEY idx_inut_faixa (empresa_id, modelo, serie, ambiente, numero_inicial, numero_final),
  CONSTRAINT ck_inut_faixa CHECK (numero_final >= numero_inicial AND numero_inicial >= 1)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Cadastros: unidade tributável da NF-e (uTrib/qTrib). NULL = igual à unidade comercial, fator 1.
ALTER TABLE produtos
  ADD COLUMN IF NOT EXISTS unidade_tributavel VARCHAR(10) NULL COMMENT 'Unidade tributável da NF-e (NULL = mesma da unidade comercial)' AFTER fracionavel,
  ADD COLUMN IF NOT EXISTS fator_tributavel DECIMAL(15,6) NULL COMMENT 'qTrib = quantidade comercial x fator (NULL = 1)' AFTER unidade_tributavel;

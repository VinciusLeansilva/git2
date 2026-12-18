-- Cadastros (frente cadastros): campos do cadastro completo de produto e prazo de entrega por fornecedor.
-- fracionavel NULL = segue a unidade de medida (unidades_medida.fracionavel); 0/1 = definido no produto.

ALTER TABLE produtos
  ADD COLUMN IF NOT EXISTS fracionavel TINYINT(1) NULL DEFAULT NULL COMMENT 'Aceita quantidade fracionada (NULL = segue a unidade)' AFTER unidade,
  ADD COLUMN IF NOT EXISTS observacoes TEXT NULL COMMENT 'Observações internas' AFTER descricao,
  ADD COLUMN IF NOT EXISTS comprimento_mm DECIMAL(15,3) NULL AFTER peso_liquido_kg,
  ADD COLUMN IF NOT EXISTS largura_mm DECIMAL(15,3) NULL AFTER comprimento_mm,
  ADD COLUMN IF NOT EXISTS altura_mm DECIMAL(15,3) NULL AFTER largura_mm;

ALTER TABLE produtos_fornecedores
  ADD COLUMN IF NOT EXISTS prazo_entrega_dias SMALLINT UNSIGNED NULL COMMENT 'Prazo de entrega do fornecedor, em dias' AFTER ultima_compra_em,
  MODIFY codigo_fornecedor VARCHAR(60) NULL COMMENT 'Código do item na nota do fornecedor (vazio quando ainda não se sabe)';

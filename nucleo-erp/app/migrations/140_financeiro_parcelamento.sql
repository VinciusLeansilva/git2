-- Financeiro: agrupa as parcelas criadas juntas (parcelamento manual, marcos de recebimento B2B:
-- pedido / try-out / entrega técnica). Títulos de vendas e compras continuam agrupados por origem.
-- Idempotente: pode rodar de novo sem erro.

ALTER TABLE lancamentos
  ADD COLUMN IF NOT EXISTS parcelamento_id CHAR(36) NULL COMMENT 'Parcelas lançadas juntas (Titulos::parcelar)' AFTER parcelas;

ALTER TABLE lancamentos
  ADD INDEX IF NOT EXISTS idx_lanc_parcelamento (parcelamento_id);

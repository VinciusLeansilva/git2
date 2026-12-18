-- Vendas para ferramentaria (TechMold's): proposta técnica com especificação longa e prazo em dias úteis
-- por item, referência da RFQ / pedido de compra do cliente, data de aprovação do pedido (base do prazo)
-- e cronograma de pagamento por marcos (no pedido, no try-out, na entrega ou em data definida).
-- Idempotente: só acrescenta colunas que ainda não existem.

ALTER TABLE vendas
  ADD COLUMN IF NOT EXISTS referencia_cliente VARCHAR(60) NULL COMMENT 'Nº da RFQ ou do pedido de compra do cliente' AFTER cliente_documento,
  ADD COLUMN IF NOT EXISTS prazo_dias_uteis SMALLINT UNSIGNED NULL COMMENT 'Maior prazo de fabricação dos itens, em dias úteis' AFTER previsao_entrega,
  ADD COLUMN IF NOT EXISTS aprovado_em DATETIME NULL COMMENT 'Aprovação do pedido (base do prazo em dias úteis)' AFTER aprovado_cliente_ip;

ALTER TABLE vendas_itens
  ADD COLUMN IF NOT EXISTS especificacao TEXT NULL COMMENT 'Descrição técnica: peça, aço, cavidades, tratamento, garantia, try-out' AFTER descricao,
  ADD COLUMN IF NOT EXISTS prazo_dias_uteis SMALLINT UNSIGNED NULL COMMENT 'Prazo de fabricação do item em dias úteis' AFTER especificacao;

ALTER TABLE vendas_parcelas
  ADD COLUMN IF NOT EXISTS descricao VARCHAR(120) NULL COMMENT 'Rótulo do marco (ex.: Sinal na aprovação do projeto)' AFTER numero,
  ADD COLUMN IF NOT EXISTS gatilho ENUM('PEDIDO','TRY_OUT','ENTREGA','DATA') NULL COMMENT 'Evento que libera a cobrança' AFTER descricao,
  ADD COLUMN IF NOT EXISTS percentual DECIMAL(9,4) NULL COMMENT 'Percentual do total da venda' AFTER gatilho;

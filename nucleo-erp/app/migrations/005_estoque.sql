-- Estoque: saldo por produto/depósito com custo médio ponderado e kardex imutável.

CREATE TABLE estoque_saldos (
  produto_id INT UNSIGNED NOT NULL,
  deposito_id INT UNSIGNED NOT NULL,
  quantidade DECIMAL(15,3) NOT NULL DEFAULT 0,
  reservado DECIMAL(15,3) NOT NULL DEFAULT 0,
  custo_medio DECIMAL(15,4) NOT NULL DEFAULT 0,
  ultima_entrada_em DATETIME NULL,
  ultima_saida_em DATETIME NULL,
  atualizado_em DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (produto_id, deposito_id),
  KEY idx_es_deposito (deposito_id),
  CONSTRAINT fk_es_produto FOREIGN KEY (produto_id) REFERENCES produtos(id),
  CONSTRAINT fk_es_deposito FOREIGN KEY (deposito_id) REFERENCES depositos(id),
  CONSTRAINT ck_es_valores CHECK (reservado >= 0 AND custo_medio >= 0)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE estoque_movimentos (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  empresa_id INT UNSIGNED NOT NULL,
  produto_id INT UNSIGNED NOT NULL,
  deposito_id INT UNSIGNED NOT NULL,
  data DATETIME NOT NULL,
  tipo ENUM('ENTRADA','SAIDA','AJUSTE_ENTRADA','AJUSTE_SAIDA','TRANSFERENCIA_ENTRADA','TRANSFERENCIA_SAIDA',
            'INVENTARIO','DEVOLUCAO_VENDA','DEVOLUCAO_COMPRA','ESTORNO') NOT NULL,
  quantidade DECIMAL(15,3) NOT NULL COMMENT 'Positiva = entrada, negativa = saída',
  custo_unitario DECIMAL(15,4) NOT NULL DEFAULT 0,
  custo_total DECIMAL(15,2) NOT NULL DEFAULT 0,
  saldo_quantidade DECIMAL(15,3) NOT NULL COMMENT 'Saldo após o movimento',
  custo_medio DECIMAL(15,4) NOT NULL COMMENT 'Custo médio após o movimento',
  origem VARCHAR(20) NOT NULL DEFAULT 'MANUAL',
  origem_id BIGINT UNSIGNED NULL,
  documento VARCHAR(60) NULL,
  observacao VARCHAR(255) NULL,
  estorno_de_id BIGINT UNSIGNED NULL,
  criado_em DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  criado_por INT UNSIGNED NULL,
  KEY idx_em_produto (produto_id, deposito_id, id),
  KEY idx_em_data (empresa_id, data),
  KEY idx_em_origem (origem, origem_id),
  CONSTRAINT fk_em_empresa FOREIGN KEY (empresa_id) REFERENCES empresas_unidades(id),
  CONSTRAINT fk_em_produto FOREIGN KEY (produto_id) REFERENCES produtos(id),
  CONSTRAINT fk_em_deposito FOREIGN KEY (deposito_id) REFERENCES depositos(id),
  CONSTRAINT fk_em_estorno FOREIGN KEY (estorno_de_id) REFERENCES estoque_movimentos(id),
  CONSTRAINT ck_em_qtd CHECK (quantidade <> 0 AND custo_unitario >= 0 AND custo_medio >= 0)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE inventarios (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  empresa_id INT UNSIGNED NOT NULL,
  deposito_id INT UNSIGNED NOT NULL,
  descricao VARCHAR(120) NOT NULL,
  status ENUM('ABERTO','CONCLUIDO','CANCELADO') NOT NULL DEFAULT 'ABERTO',
  concluido_em DATETIME NULL,
  concluido_por INT UNSIGNED NULL,
  criado_em DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  criado_por INT UNSIGNED NULL,
  CONSTRAINT fk_inv_empresa FOREIGN KEY (empresa_id) REFERENCES empresas_unidades(id),
  CONSTRAINT fk_inv_deposito FOREIGN KEY (deposito_id) REFERENCES depositos(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE inventarios_itens (
  inventario_id INT UNSIGNED NOT NULL,
  produto_id INT UNSIGNED NOT NULL,
  quantidade_sistema DECIMAL(15,3) NOT NULL DEFAULT 0,
  quantidade_contada DECIMAL(15,3) NULL,
  custo_medio DECIMAL(15,4) NOT NULL DEFAULT 0,
  contado_em DATETIME NULL,
  contado_por INT UNSIGNED NULL,
  PRIMARY KEY (inventario_id, produto_id),
  CONSTRAINT fk_ii_inventario FOREIGN KEY (inventario_id) REFERENCES inventarios(id) ON DELETE CASCADE,
  CONSTRAINT fk_ii_produto FOREIGN KEY (produto_id) REFERENCES produtos(id),
  CONSTRAINT ck_ii_qtd CHECK (quantidade_contada IS NULL OR quantidade_contada >= 0)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

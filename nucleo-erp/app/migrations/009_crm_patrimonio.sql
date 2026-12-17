-- CRM (funil de oportunidades e atividades) e patrimônio (bens, ferramentas, empréstimos, manutenção, depreciação).

CREATE TABLE crm_etapas (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  nome VARCHAR(60) NOT NULL,
  ordem SMALLINT NOT NULL DEFAULT 0,
  probabilidade TINYINT UNSIGNED NOT NULL DEFAULT 10,
  cor CHAR(7) NOT NULL DEFAULT '#64748b',
  ativo TINYINT(1) NOT NULL DEFAULT 1,
  CONSTRAINT ck_ce_prob CHECK (probabilidade BETWEEN 0 AND 100)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE oportunidades (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  empresa_id INT UNSIGNED NOT NULL,
  titulo VARCHAR(160) NOT NULL,
  parceiro_id INT UNSIGNED NULL,
  contato_nome VARCHAR(120) NULL,
  contato_telefone VARCHAR(20) NULL,
  contato_email VARCHAR(190) NULL,
  responsavel_id INT UNSIGNED NULL,
  etapa_id INT UNSIGNED NOT NULL,
  valor_estimado DECIMAL(15,2) NOT NULL DEFAULT 0,
  previsao_fechamento DATE NULL,
  origem VARCHAR(40) NULL,
  status ENUM('ABERTA','GANHA','PERDIDA') NOT NULL DEFAULT 'ABERTA',
  motivo_perda VARCHAR(255) NULL,
  venda_id BIGINT UNSIGNED NULL,
  ordem INT NOT NULL DEFAULT 0,
  observacoes TEXT NULL,
  fechada_em DATETIME NULL,
  demo TINYINT(1) NOT NULL DEFAULT 0,
  criado_em DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  criado_por INT UNSIGNED NULL,
  atualizado_em DATETIME NULL,
  atualizado_por INT UNSIGNED NULL,
  versao INT UNSIGNED NOT NULL DEFAULT 1,
  KEY idx_opo_funil (empresa_id, status, etapa_id, ordem),
  KEY idx_opo_resp (responsavel_id),
  CONSTRAINT fk_opo_empresa FOREIGN KEY (empresa_id) REFERENCES empresas_unidades(id),
  CONSTRAINT fk_opo_parceiro FOREIGN KEY (parceiro_id) REFERENCES parceiros(id),
  CONSTRAINT fk_opo_resp FOREIGN KEY (responsavel_id) REFERENCES usuarios(id),
  CONSTRAINT fk_opo_etapa FOREIGN KEY (etapa_id) REFERENCES crm_etapas(id),
  CONSTRAINT fk_opo_venda FOREIGN KEY (venda_id) REFERENCES vendas(id),
  CONSTRAINT ck_opo_valor CHECK (valor_estimado >= 0)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

ALTER TABLE vendas ADD CONSTRAINT fk_vendas_oportunidade FOREIGN KEY (oportunidade_id) REFERENCES oportunidades(id);

CREATE TABLE atividades (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  empresa_id INT UNSIGNED NOT NULL,
  oportunidade_id INT UNSIGNED NULL,
  parceiro_id INT UNSIGNED NULL,
  tipo ENUM('LIGACAO','WHATSAPP','EMAIL','REUNIAO','VISITA','TAREFA','NOTA') NOT NULL DEFAULT 'TAREFA',
  titulo VARCHAR(160) NOT NULL,
  descricao TEXT NULL,
  vencimento DATETIME NULL,
  concluida_em DATETIME NULL,
  responsavel_id INT UNSIGNED NULL,
  criado_em DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  criado_por INT UNSIGNED NULL,
  KEY idx_at_resp (responsavel_id, concluida_em, vencimento),
  KEY idx_at_op (oportunidade_id),
  KEY idx_at_parceiro (parceiro_id),
  CONSTRAINT fk_at_empresa FOREIGN KEY (empresa_id) REFERENCES empresas_unidades(id),
  CONSTRAINT fk_at_op FOREIGN KEY (oportunidade_id) REFERENCES oportunidades(id),
  CONSTRAINT fk_at_parceiro FOREIGN KEY (parceiro_id) REFERENCES parceiros(id),
  CONSTRAINT fk_at_resp FOREIGN KEY (responsavel_id) REFERENCES usuarios(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE colaboradores (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  empresa_id INT UNSIGNED NOT NULL,
  nome VARCHAR(120) NOT NULL,
  documento VARCHAR(14) NULL,
  cargo VARCHAR(80) NULL,
  setor VARCHAR(80) NULL,
  centro_custo_id INT UNSIGNED NULL,
  telefone VARCHAR(20) NULL,
  email VARCHAR(190) NULL,
  ativo TINYINT(1) NOT NULL DEFAULT 1,
  motivo_inativacao VARCHAR(500) NULL,
  inativado_em DATETIME NULL,
  inativado_por INT UNSIGNED NULL,
  criado_em DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  criado_por INT UNSIGNED NULL,
  atualizado_em DATETIME NULL,
  atualizado_por INT UNSIGNED NULL,
  versao INT UNSIGNED NOT NULL DEFAULT 1,
  CONSTRAINT fk_col_empresa FOREIGN KEY (empresa_id) REFERENCES empresas_unidades(id),
  CONSTRAINT fk_col_cc FOREIGN KEY (centro_custo_id) REFERENCES centros_custo(id),
  CONSTRAINT ck_col_inativacao CHECK ((ativo = 1 AND motivo_inativacao IS NULL) OR (ativo = 0 AND CHAR_LENGTH(TRIM(motivo_inativacao)) >= 10))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE bens (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  empresa_id INT UNSIGNED NOT NULL,
  codigo VARCHAR(40) NOT NULL COMMENT 'Plaqueta / número de patrimônio',
  nome VARCHAR(160) NOT NULL,
  categoria ENUM('FERRAMENTA','EQUIPAMENTO','VEICULO','MOVEL','INFORMATICA','IMOVEL','OUTRO') NOT NULL DEFAULT 'FERRAMENTA',
  marca VARCHAR(60) NULL,
  modelo VARCHAR(60) NULL,
  numero_serie VARCHAR(80) NULL,
  localizacao VARCHAR(80) NULL,
  centro_custo_id INT UNSIGNED NULL,
  fornecedor_id INT UNSIGNED NULL,
  data_aquisicao DATE NULL,
  valor_aquisicao DECIMAL(15,2) NOT NULL DEFAULT 0,
  valor_residual DECIMAL(15,2) NOT NULL DEFAULT 0,
  vida_util_meses SMALLINT UNSIGNED NOT NULL DEFAULT 0,
  depreciacao_acumulada DECIMAL(15,2) NOT NULL DEFAULT 0,
  status ENUM('DISPONIVEL','EMPRESTADO','EM_MANUTENCAO','BAIXADO') NOT NULL DEFAULT 'DISPONIVEL',
  condicao ENUM('NOVO','BOM','REGULAR','RUIM') NOT NULL DEFAULT 'BOM',
  observacoes TEXT NULL,
  baixado_em DATE NULL,
  motivo_baixa VARCHAR(500) NULL,
  criado_em DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  criado_por INT UNSIGNED NULL,
  atualizado_em DATETIME NULL,
  atualizado_por INT UNSIGNED NULL,
  versao INT UNSIGNED NOT NULL DEFAULT 1,
  UNIQUE KEY uq_bens_codigo (empresa_id, codigo),
  KEY idx_bens_status (empresa_id, status),
  CONSTRAINT fk_bens_empresa FOREIGN KEY (empresa_id) REFERENCES empresas_unidades(id),
  CONSTRAINT fk_bens_cc FOREIGN KEY (centro_custo_id) REFERENCES centros_custo(id),
  CONSTRAINT fk_bens_fornecedor FOREIGN KEY (fornecedor_id) REFERENCES parceiros(id),
  CONSTRAINT ck_bens_valores CHECK (valor_aquisicao >= 0 AND valor_residual >= 0 AND valor_residual <= valor_aquisicao
    AND depreciacao_acumulada >= 0 AND depreciacao_acumulada <= valor_aquisicao - valor_residual),
  CONSTRAINT ck_bens_baixa CHECK (status <> 'BAIXADO' OR CHAR_LENGTH(TRIM(motivo_baixa)) >= 10)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE emprestimos (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  bem_id INT UNSIGNED NOT NULL,
  colaborador_id INT UNSIGNED NOT NULL,
  retirada_em DATETIME NOT NULL,
  previsao_devolucao DATETIME NULL,
  devolvido_em DATETIME NULL,
  condicao_retirada ENUM('NOVO','BOM','REGULAR','RUIM') NOT NULL,
  condicao_devolucao ENUM('NOVO','BOM','REGULAR','RUIM') NULL,
  observacao VARCHAR(500) NULL,
  criado_por INT UNSIGNED NULL,
  recebido_por INT UNSIGNED NULL,
  KEY idx_emp_bem (bem_id, devolvido_em),
  KEY idx_emp_col (colaborador_id),
  CONSTRAINT fk_emp_bem FOREIGN KEY (bem_id) REFERENCES bens(id),
  CONSTRAINT fk_emp_col FOREIGN KEY (colaborador_id) REFERENCES colaboradores(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE manutencoes (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  bem_id INT UNSIGNED NOT NULL,
  tipo ENUM('PREVENTIVA','CORRETIVA') NOT NULL,
  descricao VARCHAR(500) NOT NULL,
  fornecedor_id INT UNSIGNED NULL,
  data_inicio DATE NOT NULL,
  data_fim DATE NULL,
  custo DECIMAL(15,2) NOT NULL DEFAULT 0,
  lancamento_id BIGINT UNSIGNED NULL,
  proxima_preventiva DATE NULL,
  status ENUM('ABERTA','CONCLUIDA') NOT NULL DEFAULT 'ABERTA',
  criado_em DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  criado_por INT UNSIGNED NULL,
  KEY idx_man_bem (bem_id),
  CONSTRAINT fk_man_bem FOREIGN KEY (bem_id) REFERENCES bens(id),
  CONSTRAINT fk_man_fornecedor FOREIGN KEY (fornecedor_id) REFERENCES parceiros(id),
  CONSTRAINT fk_man_lanc FOREIGN KEY (lancamento_id) REFERENCES lancamentos(id),
  CONSTRAINT ck_man_custo CHECK (custo >= 0)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE depreciacoes (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  bem_id INT UNSIGNED NOT NULL,
  ano SMALLINT UNSIGNED NOT NULL,
  mes TINYINT UNSIGNED NOT NULL,
  valor DECIMAL(15,2) NOT NULL,
  lancamento_id BIGINT UNSIGNED NULL,
  criado_em DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  UNIQUE KEY uq_dep (bem_id, ano, mes),
  CONSTRAINT fk_dep_bem FOREIGN KEY (bem_id) REFERENCES bens(id),
  CONSTRAINT fk_dep_lanc FOREIGN KEY (lancamento_id) REFERENCES lancamentos(id),
  CONSTRAINT ck_dep CHECK (valor > 0 AND mes BETWEEN 1 AND 12)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Controladoria: orçamento (versões), políticas de controle, aprovação de despesas e fechamento mensal.

CREATE TABLE orcamentos_versoes (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  empresa_id INT UNSIGNED NOT NULL COMMENT 'Matriz',
  ano SMALLINT UNSIGNED NOT NULL,
  nome VARCHAR(80) NOT NULL,
  status ENUM('RASCUNHO','APROVADO','ENCERRADO') NOT NULL DEFAULT 'RASCUNHO',
  vigente TINYINT(1) NOT NULL DEFAULT 0 COMMENT 'Versão usada para alertas e bloqueios',
  observacoes VARCHAR(500) NULL,
  aprovado_por INT UNSIGNED NULL,
  aprovado_em DATETIME NULL,
  criado_em DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  criado_por INT UNSIGNED NULL,
  atualizado_em DATETIME NULL,
  atualizado_por INT UNSIGNED NULL,
  versao INT UNSIGNED NOT NULL DEFAULT 1,
  UNIQUE KEY uq_ov_nome (empresa_id, ano, nome),
  CONSTRAINT fk_ov_empresa FOREIGN KEY (empresa_id) REFERENCES empresas_unidades(id),
  CONSTRAINT ck_ov_ano CHECK (ano BETWEEN 2000 AND 2100)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE orcamentos (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  versao_id INT UNSIGNED NOT NULL,
  ano SMALLINT UNSIGNED NOT NULL,
  mes TINYINT UNSIGNED NOT NULL,
  plano_conta_id INT UNSIGNED NOT NULL,
  centro_custo_id INT UNSIGNED NOT NULL,
  valor_previsto DECIMAL(15,2) NOT NULL DEFAULT 0,
  observacao VARCHAR(255) NULL,
  atualizado_em DATETIME NULL,
  atualizado_por INT UNSIGNED NULL,
  UNIQUE KEY uq_orc (versao_id, mes, plano_conta_id, centro_custo_id),
  KEY idx_orc_conta (plano_conta_id, ano, mes),
  KEY idx_orc_cc (centro_custo_id, ano, mes),
  CONSTRAINT fk_orc_versao FOREIGN KEY (versao_id) REFERENCES orcamentos_versoes(id) ON DELETE CASCADE,
  CONSTRAINT fk_orc_plano FOREIGN KEY (plano_conta_id) REFERENCES plano_contas(id),
  CONSTRAINT fk_orc_cc FOREIGN KEY (centro_custo_id) REFERENCES centros_custo(id),
  CONSTRAINT ck_orc_mes CHECK (mes BETWEEN 1 AND 12),
  CONSTRAINT ck_orc_valor CHECK (valor_previsto >= 0)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE orcamento_politicas (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  empresa_id INT UNSIGNED NOT NULL,
  plano_conta_id INT UNSIGNED NULL COMMENT 'NULL = todas as contas',
  centro_custo_id INT UNSIGNED NULL COMMENT 'NULL = todos os centros',
  politica ENUM('ALERTA','BLOQUEIO') NOT NULL DEFAULT 'ALERTA',
  tolerancia_percentual DECIMAL(9,4) NOT NULL DEFAULT 0,
  criado_em DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  criado_por INT UNSIGNED NULL,
  UNIQUE KEY uq_op (empresa_id, plano_conta_id, centro_custo_id),
  CONSTRAINT fk_op_empresa FOREIGN KEY (empresa_id) REFERENCES empresas_unidades(id),
  CONSTRAINT fk_op_plano FOREIGN KEY (plano_conta_id) REFERENCES plano_contas(id),
  CONSTRAINT fk_op_cc FOREIGN KEY (centro_custo_id) REFERENCES centros_custo(id),
  CONSTRAINT ck_op_tol CHECK (tolerancia_percentual BETWEEN 0 AND 1000)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE solicitacoes_despesa (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  empresa_id INT UNSIGNED NOT NULL,
  solicitante_id INT UNSIGNED NOT NULL,
  descricao VARCHAR(255) NOT NULL,
  valor_total DECIMAL(15,2) NOT NULL,
  excedente DECIMAL(15,2) NOT NULL DEFAULT 0,
  plano_conta_id INT UNSIGNED NOT NULL,
  centro_custo_id INT UNSIGNED NULL,
  payload LONGTEXT NOT NULL COMMENT 'Dados do título a criar quando aprovado (JSON)',
  justificativa VARCHAR(500) NOT NULL,
  status ENUM('PENDENTE','APROVADA','REJEITADA') NOT NULL DEFAULT 'PENDENTE',
  decidido_por INT UNSIGNED NULL,
  decidido_em DATETIME NULL,
  parecer VARCHAR(500) NULL,
  lancamento_id BIGINT UNSIGNED NULL,
  criado_em DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  KEY idx_sd_status (empresa_id, status),
  CONSTRAINT fk_sd_empresa FOREIGN KEY (empresa_id) REFERENCES empresas_unidades(id),
  CONSTRAINT fk_sd_solicitante FOREIGN KEY (solicitante_id) REFERENCES usuarios(id),
  CONSTRAINT fk_sd_plano FOREIGN KEY (plano_conta_id) REFERENCES plano_contas(id),
  CONSTRAINT fk_sd_lanc FOREIGN KEY (lancamento_id) REFERENCES lancamentos(id),
  CONSTRAINT ck_sd_json CHECK (JSON_VALID(payload)),
  CONSTRAINT ck_sd_valor CHECK (valor_total > 0)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE fechamentos_mensais (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  empresa_id INT UNSIGNED NOT NULL COMMENT 'Matriz',
  ano SMALLINT UNSIGNED NOT NULL,
  mes TINYINT UNSIGNED NOT NULL,
  fechado_em DATETIME NOT NULL,
  fechado_por INT UNSIGNED NOT NULL,
  snapshot LONGTEXT NOT NULL COMMENT 'DRE e saldos no momento do fechamento (JSON)',
  hash CHAR(64) NOT NULL COMMENT 'HMAC do snapshot',
  audit_hash CHAR(64) NOT NULL COMMENT 'Último elo da trilha de auditoria no fechamento',
  observacao VARCHAR(500) NULL,
  UNIQUE KEY uq_fm (empresa_id, ano, mes),
  CONSTRAINT fk_fm_empresa FOREIGN KEY (empresa_id) REFERENCES empresas_unidades(id),
  CONSTRAINT fk_fm_usuario FOREIGN KEY (fechado_por) REFERENCES usuarios(id),
  CONSTRAINT ck_fm_json CHECK (JSON_VALID(snapshot)),
  CONSTRAINT ck_fm_mes CHECK (mes BETWEEN 1 AND 12)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

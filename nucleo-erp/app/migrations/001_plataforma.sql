-- Núcleo ERP · Plataforma: configurações, empresas/unidades, perfis, usuários, auditoria encadeada,
-- numeração, notificações, anexos, fila de e-mail e tarefas agendadas.
-- Convenções: dinheiro DECIMAL(15,2); nada financeiro é apagado fisicamente (cancelamento/inativação com motivo ≥ 10 caracteres).

CREATE TABLE configuracoes (
  chave VARCHAR(80) NOT NULL PRIMARY KEY,
  valor MEDIUMTEXT NULL,
  atualizado_em DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE empresas_unidades (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  tipo ENUM('EMPRESA','FILIAL','UNIDADE_NEGOCIO') NOT NULL DEFAULT 'EMPRESA',
  parent_id INT UNSIGNED NULL,
  nome VARCHAR(120) NOT NULL,
  razao_social VARCHAR(160) NULL,
  cnpj CHAR(14) NULL,
  ie VARCHAR(20) NULL,
  im VARCHAR(20) NULL,
  crt TINYINT UNSIGNED NULL COMMENT '1 Simples Nacional, 2 Simples excesso sublimite, 3 Regime normal, 4 MEI',
  cnae VARCHAR(10) NULL,
  cep CHAR(8) NULL,
  logradouro VARCHAR(160) NULL,
  numero VARCHAR(20) NULL,
  complemento VARCHAR(80) NULL,
  bairro VARCHAR(80) NULL,
  cidade VARCHAR(80) NULL,
  uf CHAR(2) NULL,
  codigo_municipio CHAR(7) NULL,
  telefone VARCHAR(20) NULL,
  email VARCHAR(190) NULL,
  centro_custo_padrao_id INT UNSIGNED NULL,
  fechado_ate DATE NULL COMMENT 'Último dia de período fechado (imutável)',
  ativo TINYINT(1) NOT NULL DEFAULT 1,
  motivo_inativacao VARCHAR(500) NULL,
  inativado_em DATETIME NULL,
  inativado_por INT UNSIGNED NULL,
  criado_em DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  criado_por INT UNSIGNED NULL,
  atualizado_em DATETIME NULL,
  atualizado_por INT UNSIGNED NULL,
  versao INT UNSIGNED NOT NULL DEFAULT 1,
  UNIQUE KEY uq_eu_cnpj (cnpj),
  KEY idx_eu_parent (parent_id),
  CONSTRAINT fk_eu_parent FOREIGN KEY (parent_id) REFERENCES empresas_unidades(id),
  CONSTRAINT ck_eu_cnpj CHECK (cnpj IS NULL OR cnpj REGEXP '^[0-9]{14}$'),
  CONSTRAINT ck_eu_crt CHECK (crt IS NULL OR crt BETWEEN 1 AND 4),
  CONSTRAINT ck_eu_inativacao CHECK ((ativo = 1 AND motivo_inativacao IS NULL) OR (ativo = 0 AND CHAR_LENGTH(TRIM(motivo_inativacao)) >= 10)),
  CONSTRAINT ck_eu_hierarquia CHECK ((tipo = 'EMPRESA' AND parent_id IS NULL) OR (tipo <> 'EMPRESA' AND parent_id IS NOT NULL))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE perfis (
  codigo VARCHAR(40) NOT NULL PRIMARY KEY,
  nome VARCHAR(80) NOT NULL,
  descricao VARCHAR(255) NULL,
  permissoes MEDIUMTEXT NOT NULL,
  sistema TINYINT(1) NOT NULL DEFAULT 0,
  criado_em DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  criado_por INT UNSIGNED NULL,
  atualizado_em DATETIME NULL,
  atualizado_por INT UNSIGNED NULL,
  versao INT UNSIGNED NOT NULL DEFAULT 1,
  CONSTRAINT ck_perfis_json CHECK (JSON_VALID(permissoes)),
  CONSTRAINT ck_perfis_codigo CHECK (codigo REGEXP '^[A-Z][A-Z0-9_]{1,39}$')
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE usuarios (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  nome VARCHAR(120) NOT NULL,
  email VARCHAR(190) NOT NULL,
  senha_hash VARCHAR(255) NOT NULL,
  perfil VARCHAR(40) NOT NULL,
  centro_custo_id INT UNSIGNED NULL,
  todas_empresas TINYINT(1) NOT NULL DEFAULT 0,
  comissao_percentual DECIMAL(7,4) NOT NULL DEFAULT 0.0000,
  desconto_max_percentual DECIMAL(7,4) NULL,
  telefone VARCHAR(20) NULL,
  totp_secret VARCHAR(255) NULL,
  falhas_login SMALLINT UNSIGNED NOT NULL DEFAULT 0,
  bloqueado_ate DATETIME NULL,
  ultimo_login_em DATETIME NULL,
  ultimo_login_ip VARCHAR(45) NULL,
  senha_alterada_em DATETIME NULL,
  deve_trocar_senha TINYINT(1) NOT NULL DEFAULT 0,
  preferencias MEDIUMTEXT NULL,
  ativo TINYINT(1) NOT NULL DEFAULT 1,
  motivo_inativacao VARCHAR(500) NULL,
  inativado_em DATETIME NULL,
  inativado_por INT UNSIGNED NULL,
  criado_em DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  criado_por INT UNSIGNED NULL,
  atualizado_em DATETIME NULL,
  atualizado_por INT UNSIGNED NULL,
  versao INT UNSIGNED NOT NULL DEFAULT 1,
  UNIQUE KEY uq_usuarios_email (email),
  KEY idx_usuarios_perfil (perfil),
  CONSTRAINT fk_usuarios_perfil FOREIGN KEY (perfil) REFERENCES perfis(codigo) ON UPDATE CASCADE,
  CONSTRAINT ck_usuarios_comissao CHECK (comissao_percentual BETWEEN 0 AND 100),
  CONSTRAINT ck_usuarios_desconto CHECK (desconto_max_percentual IS NULL OR desconto_max_percentual BETWEEN 0 AND 100),
  CONSTRAINT ck_usuarios_inativacao CHECK ((ativo = 1 AND motivo_inativacao IS NULL) OR (ativo = 0 AND CHAR_LENGTH(TRIM(motivo_inativacao)) >= 10)),
  CONSTRAINT ck_usuarios_pref CHECK (preferencias IS NULL OR JSON_VALID(preferencias))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE usuarios_empresas (
  usuario_id INT UNSIGNED NOT NULL,
  empresa_id INT UNSIGNED NOT NULL,
  PRIMARY KEY (usuario_id, empresa_id),
  KEY idx_ue_empresa (empresa_id),
  CONSTRAINT fk_ue_usuario FOREIGN KEY (usuario_id) REFERENCES usuarios(id) ON DELETE CASCADE,
  CONSTRAINT fk_ue_empresa FOREIGN KEY (empresa_id) REFERENCES empresas_unidades(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Trilha de auditoria à prova de adulteração: cada registro guarda o hash do anterior.
CREATE TABLE audit_logs (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  empresa_id INT UNSIGNED NULL,
  tabela VARCHAR(64) NOT NULL,
  registro_id VARCHAR(64) NULL,
  acao VARCHAR(30) NOT NULL,
  dados_anteriores LONGTEXT NULL,
  dados_novos LONGTEXT NULL,
  motivo VARCHAR(500) NULL,
  usuario_id INT UNSIGNED NULL,
  usuario_nome VARCHAR(120) NULL,
  ip VARCHAR(45) NULL,
  user_agent VARCHAR(255) NULL,
  criado_em DATETIME(6) NOT NULL,
  hash_anterior CHAR(64) NOT NULL,
  hash CHAR(64) NOT NULL,
  KEY idx_audit_registro (tabela, registro_id),
  KEY idx_audit_criado (criado_em),
  KEY idx_audit_usuario (usuario_id, criado_em),
  KEY idx_audit_empresa (empresa_id, criado_em),
  CONSTRAINT ck_audit_ant CHECK (dados_anteriores IS NULL OR JSON_VALID(dados_anteriores)),
  CONSTRAINT ck_audit_novo CHECK (dados_novos IS NULL OR JSON_VALID(dados_novos))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE audit_estado (
  id TINYINT UNSIGNED NOT NULL PRIMARY KEY,
  ultimo_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
  ultimo_hash CHAR(64) NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT INTO audit_estado (id, ultimo_id, ultimo_hash) VALUES (1, 0, REPEAT('0', 64));

CREATE TABLE sequencias (
  empresa_id INT UNSIGNED NOT NULL,
  tipo VARCHAR(30) NOT NULL,
  proximo BIGINT UNSIGNED NOT NULL DEFAULT 1,
  PRIMARY KEY (empresa_id, tipo)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE notificacoes (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  usuario_id INT UNSIGNED NOT NULL,
  empresa_id INT UNSIGNED NULL,
  tipo VARCHAR(40) NOT NULL,
  titulo VARCHAR(200) NOT NULL,
  mensagem VARCHAR(500) NULL,
  link VARCHAR(255) NULL,
  chave VARCHAR(120) NULL COMMENT 'Evita notificações duplicadas do mesmo evento',
  lida_em DATETIME NULL,
  criado_em DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  KEY idx_notif_usuario (usuario_id, lida_em, criado_em),
  UNIQUE KEY uq_notif_chave (usuario_id, chave),
  CONSTRAINT fk_notif_usuario FOREIGN KEY (usuario_id) REFERENCES usuarios(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE anexos (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  empresa_id INT UNSIGNED NULL,
  entidade VARCHAR(40) NOT NULL,
  entidade_id BIGINT UNSIGNED NOT NULL,
  nome_original VARCHAR(255) NOT NULL,
  arquivo VARCHAR(100) NOT NULL,
  mime VARCHAR(100) NOT NULL,
  tamanho INT UNSIGNED NOT NULL,
  sha256 CHAR(64) NOT NULL,
  criado_em DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  criado_por INT UNSIGNED NULL,
  removido_em DATETIME NULL,
  removido_por INT UNSIGNED NULL,
  KEY idx_anexos_entidade (entidade, entidade_id),
  UNIQUE KEY uq_anexos_arquivo (arquivo)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE email_queue (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  to_email VARCHAR(190) NOT NULL,
  to_name VARCHAR(120) NULL,
  subject VARCHAR(255) NOT NULL,
  html MEDIUMTEXT NOT NULL,
  text_body MEDIUMTEXT NULL,
  kind VARCHAR(40) NULL,
  status ENUM('queued','sent','failed') NOT NULL DEFAULT 'queued',
  attempts TINYINT UNSIGNED NOT NULL DEFAULT 0,
  last_error VARCHAR(500) NULL,
  send_after DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  sent_at DATETIME NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  KEY idx_email_queue (status, send_after)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE rate_limits (
  bucket VARCHAR(190) NOT NULL PRIMARY KEY,
  hits INT UNSIGNED NOT NULL DEFAULT 0,
  reset_at DATETIME NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE job_runs (
  name VARCHAR(60) NOT NULL PRIMARY KEY,
  last_run_at DATETIME NULL,
  last_status VARCHAR(255) NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

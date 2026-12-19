-- Administração: links de "definir senha" de uso único (o token só existe em hash; validade de 48 h).
CREATE TABLE IF NOT EXISTS usuarios_tokens_senha (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  usuario_id INT UNSIGNED NOT NULL,
  token_hash CHAR(64) NOT NULL,
  expira_em DATETIME NOT NULL,
  usado_em DATETIME NULL,
  invalidado_em DATETIME NULL,
  criado_em DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  criado_por INT UNSIGNED NULL,
  UNIQUE KEY uq_uts_hash (token_hash),
  KEY idx_uts_usuario (usuario_id, usado_em),
  CONSTRAINT fk_uts_usuario FOREIGN KEY (usuario_id) REFERENCES usuarios(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

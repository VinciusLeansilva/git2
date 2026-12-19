-- Fiscal (NF-e modelo 55): situação ENVIADA (sem resposta da SEFAZ), código numérico da chave, retorno da SEFAZ,
-- XML autorizado (procNFe), numeração separada por ambiente (homologação × produção), dados da emissão
-- (consumidor final, frete, serviços que ficaram fora da nota) e o registro de cada transmissão à SEFAZ.

ALTER TABLE nfes MODIFY status ENUM('RASCUNHO','ASSINADA','ENVIADA','AUTORIZADA','REJEITADA','CANCELADA','DENEGADA') NOT NULL DEFAULT 'RASCUNHO';

ALTER TABLE nfes
  ADD COLUMN IF NOT EXISTS codigo_numerico CHAR(8) NULL COMMENT 'cNF: parte aleatória da chave de acesso' AFTER chave,
  ADD COLUMN IF NOT EXISTS cstat SMALLINT UNSIGNED NULL COMMENT 'Último código de situação devolvido pela SEFAZ' AFTER protocolo,
  ADD COLUMN IF NOT EXISTS transporte ENUM('real','simulado') NULL COMMENT 'simulado = SEFAZ simulada (sem validade fiscal)' AFTER cstat,
  ADD COLUMN IF NOT EXISTS xml_autorizado VARCHAR(120) NULL COMMENT 'procNFe (NF-e + protocolo) em storage/private' AFTER xml_arquivo,
  ADD COLUMN IF NOT EXISTS tentativas SMALLINT UNSIGNED NOT NULL DEFAULT 0 AFTER xml_autorizado,
  ADD COLUMN IF NOT EXISTS transmitida_em DATETIME NULL AFTER tentativas,
  ADD COLUMN IF NOT EXISTS consumidor_final TINYINT(1) NOT NULL DEFAULT 0 AFTER natureza_operacao,
  ADD COLUMN IF NOT EXISTS modalidade_frete TINYINT UNSIGNED NOT NULL DEFAULT 9 COMMENT '0 emitente, 1 destinatário, 2 terceiros, 3/4 próprio, 9 sem frete' AFTER consumidor_final,
  ADD COLUMN IF NOT EXISTS transportadora_id INT UNSIGNED NULL AFTER modalidade_frete,
  ADD COLUMN IF NOT EXISTS valor_servicos_fora DECIMAL(15,2) NOT NULL DEFAULT 0 COMMENT 'Serviços da venda fora da NF-e (NFS-e municipal)' AFTER valor_total,
  ADD COLUMN IF NOT EXISTS email_enviado_em DATETIME NULL AFTER cancelada_em,
  ADD COLUMN IF NOT EXISTS email_enviado_para VARCHAR(190) NULL AFTER email_enviado_em;

-- Homologação e produção têm numerações independentes (a SEFAZ mantém bases separadas por ambiente).
ALTER TABLE nfes DROP INDEX IF EXISTS uq_nfe_numero, ADD UNIQUE KEY uq_nfe_numero (empresa_id, modelo, serie, numero, ambiente);

ALTER TABLE nfes_itens
  ADD COLUMN IF NOT EXISTS valor_outros DECIMAL(15,2) NOT NULL DEFAULT 0 AFTER valor_frete;

CREATE TABLE IF NOT EXISTS nfes_transmissoes (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  empresa_id INT UNSIGNED NOT NULL,
  nfe_id BIGINT UNSIGNED NULL,
  servico ENUM('AUTORIZACAO','CONSULTA','CANCELAMENTO','CARTA_CORRECAO','INUTILIZACAO','STATUS') NOT NULL,
  ambiente TINYINT UNSIGNED NOT NULL,
  transporte ENUM('real','simulado') NOT NULL,
  chave CHAR(44) NULL,
  sucesso TINYINT(1) NOT NULL DEFAULT 0,
  cstat SMALLINT UNSIGNED NULL,
  motivo VARCHAR(500) NULL,
  protocolo VARCHAR(20) NULL,
  duracao_ms INT UNSIGNED NULL,
  criado_em DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  criado_por INT UNSIGNED NULL,
  KEY idx_nt_nfe (nfe_id, id),
  KEY idx_nt_empresa (empresa_id, criado_em),
  CONSTRAINT fk_nt_nfe FOREIGN KEY (nfe_id) REFERENCES nfes(id) ON DELETE CASCADE,
  CONSTRAINT fk_nt_empresa FOREIGN KEY (empresa_id) REFERENCES empresas_unidades(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

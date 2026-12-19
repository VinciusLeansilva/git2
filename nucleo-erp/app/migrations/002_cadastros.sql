-- Cadastros: unidades, categorias, grupos tributários, parceiros (clientes/fornecedores/transportadoras),
-- produtos, tabelas de preço, formas de pagamento e depósitos.

CREATE TABLE unidades_medida (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  sigla VARCHAR(6) NOT NULL,
  descricao VARCHAR(60) NOT NULL,
  fracionavel TINYINT(1) NOT NULL DEFAULT 0,
  ativo TINYINT(1) NOT NULL DEFAULT 1,
  UNIQUE KEY uq_um_sigla (sigla)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE categorias_produto (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  parent_id INT UNSIGNED NULL,
  nome VARCHAR(80) NOT NULL,
  ativo TINYINT(1) NOT NULL DEFAULT 1,
  criado_em DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  KEY idx_cat_parent (parent_id),
  CONSTRAINT fk_cat_parent FOREIGN KEY (parent_id) REFERENCES categorias_produto(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE grupos_tributarios (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  nome VARCHAR(80) NOT NULL,
  icms_cst VARCHAR(3) NOT NULL DEFAULT '102' COMMENT 'CSOSN (Simples) ou CST (regime normal)',
  icms_aliquota DECIMAL(9,4) NOT NULL DEFAULT 0,
  icms_reducao_bc DECIMAL(9,4) NOT NULL DEFAULT 0,
  pis_cst CHAR(2) NOT NULL DEFAULT '49',
  pis_aliquota DECIMAL(9,4) NOT NULL DEFAULT 0,
  cofins_cst CHAR(2) NOT NULL DEFAULT '49',
  cofins_aliquota DECIMAL(9,4) NOT NULL DEFAULT 0,
  ipi_cst CHAR(2) NULL,
  ipi_enquadramento CHAR(3) NOT NULL DEFAULT '999',
  ipi_aliquota DECIMAL(9,4) NOT NULL DEFAULT 0,
  cfop_interno CHAR(4) NOT NULL DEFAULT '5102',
  cfop_interestadual CHAR(4) NOT NULL DEFAULT '6102',
  informacoes VARCHAR(500) NULL,
  ativo TINYINT(1) NOT NULL DEFAULT 1,
  criado_em DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  versao INT UNSIGNED NOT NULL DEFAULT 1,
  CONSTRAINT ck_gt_cfop CHECK (cfop_interno REGEXP '^[0-9]{4}$' AND cfop_interestadual REGEXP '^[0-9]{4}$')
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE parceiros (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  tipo_pessoa ENUM('F','J','E') NOT NULL DEFAULT 'J' COMMENT 'F física, J jurídica, E estrangeiro',
  nome VARCHAR(160) NOT NULL COMMENT 'Nome ou razão social',
  fantasia VARCHAR(120) NULL,
  documento VARCHAR(14) NULL COMMENT 'CPF ou CNPJ (só dígitos)',
  ie VARCHAR(20) NULL,
  ie_indicador TINYINT UNSIGNED NOT NULL DEFAULT 9 COMMENT '1 contribuinte, 2 isento, 9 não contribuinte',
  im VARCHAR(20) NULL,
  email VARCHAR(190) NULL,
  email_nfe VARCHAR(190) NULL,
  telefone VARCHAR(20) NULL,
  celular VARCHAR(20) NULL,
  cep CHAR(8) NULL,
  logradouro VARCHAR(160) NULL,
  numero VARCHAR(20) NULL,
  complemento VARCHAR(80) NULL,
  bairro VARCHAR(80) NULL,
  cidade VARCHAR(80) NULL,
  uf CHAR(2) NULL,
  codigo_municipio CHAR(7) NULL,
  cliente TINYINT(1) NOT NULL DEFAULT 0,
  fornecedor TINYINT(1) NOT NULL DEFAULT 0,
  transportadora TINYINT(1) NOT NULL DEFAULT 0,
  vendedor_id INT UNSIGNED NULL,
  tabela_preco_id INT UNSIGNED NULL,
  forma_pagamento_id INT UNSIGNED NULL,
  prazo_padrao_dias SMALLINT UNSIGNED NULL,
  limite_credito DECIMAL(15,2) NULL,
  nascimento DATE NULL,
  origem VARCHAR(40) NULL COMMENT 'Como conheceu: indicação, Instagram...',
  tags VARCHAR(255) NULL,
  observacoes TEXT NULL,
  demo TINYINT(1) NOT NULL DEFAULT 0,
  ativo TINYINT(1) NOT NULL DEFAULT 1,
  motivo_inativacao VARCHAR(500) NULL,
  inativado_em DATETIME NULL,
  inativado_por INT UNSIGNED NULL,
  criado_em DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  criado_por INT UNSIGNED NULL,
  atualizado_em DATETIME NULL,
  atualizado_por INT UNSIGNED NULL,
  versao INT UNSIGNED NOT NULL DEFAULT 1,
  UNIQUE KEY uq_parceiros_documento (documento),
  KEY idx_parceiros_nome (nome),
  KEY idx_parceiros_papel (cliente, fornecedor, ativo),
  KEY idx_parceiros_vendedor (vendedor_id),
  CONSTRAINT fk_parceiros_vendedor FOREIGN KEY (vendedor_id) REFERENCES usuarios(id),
  CONSTRAINT ck_parceiros_doc CHECK (documento IS NULL OR documento REGEXP '^([0-9]{11}|[0-9]{14})$'),
  CONSTRAINT ck_parceiros_ie CHECK (ie_indicador IN (1, 2, 9)),
  CONSTRAINT ck_parceiros_limite CHECK (limite_credito IS NULL OR limite_credito >= 0),
  CONSTRAINT ck_parceiros_inativacao CHECK ((ativo = 1 AND motivo_inativacao IS NULL) OR (ativo = 0 AND CHAR_LENGTH(TRIM(motivo_inativacao)) >= 10))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE parceiros_contatos (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  parceiro_id INT UNSIGNED NOT NULL,
  nome VARCHAR(120) NOT NULL,
  cargo VARCHAR(80) NULL,
  email VARCHAR(190) NULL,
  telefone VARCHAR(20) NULL,
  principal TINYINT(1) NOT NULL DEFAULT 0,
  KEY idx_pc_parceiro (parceiro_id),
  CONSTRAINT fk_pc_parceiro FOREIGN KEY (parceiro_id) REFERENCES parceiros(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE tabelas_preco (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  nome VARCHAR(80) NOT NULL,
  ajuste_percentual DECIMAL(9,4) NOT NULL DEFAULT 0 COMMENT 'Sobre o preço de venda (ex.: -10 = atacado 10% menor)',
  ativo TINYINT(1) NOT NULL DEFAULT 1,
  criado_em DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  CONSTRAINT ck_tp_ajuste CHECK (ajuste_percentual BETWEEN -100 AND 1000)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE produtos (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  tipo ENUM('PRODUTO','SERVICO') NOT NULL DEFAULT 'PRODUTO',
  codigo VARCHAR(40) NOT NULL COMMENT 'SKU / código interno',
  gtin VARCHAR(14) NULL COMMENT 'Código de barras EAN/GTIN',
  nome VARCHAR(160) NOT NULL,
  descricao TEXT NULL,
  categoria_id INT UNSIGNED NULL,
  marca VARCHAR(60) NULL,
  unidade VARCHAR(6) NOT NULL DEFAULT 'UN',
  ncm CHAR(8) NULL,
  cest CHAR(7) NULL,
  origem TINYINT UNSIGNED NOT NULL DEFAULT 0 COMMENT 'Origem da mercadoria (0 a 8)',
  grupo_tributario_id INT UNSIGNED NULL,
  preco_venda DECIMAL(15,2) NOT NULL DEFAULT 0,
  preco_promocional DECIMAL(15,2) NULL,
  promocao_inicio DATE NULL,
  promocao_fim DATE NULL,
  custo_referencia DECIMAL(15,4) NOT NULL DEFAULT 0 COMMENT 'Último custo de compra (o custo médio fica no saldo)',
  margem_alvo_percentual DECIMAL(9,4) NULL,
  comissao_percentual DECIMAL(9,4) NULL COMMENT 'Sobrepõe a comissão do vendedor',
  controla_estoque TINYINT(1) NOT NULL DEFAULT 1,
  estoque_minimo DECIMAL(15,3) NOT NULL DEFAULT 0,
  estoque_maximo DECIMAL(15,3) NULL,
  localizacao VARCHAR(40) NULL,
  peso_bruto_kg DECIMAL(15,3) NULL,
  peso_liquido_kg DECIMAL(15,3) NULL,
  imagem VARCHAR(120) NULL,
  demo TINYINT(1) NOT NULL DEFAULT 0,
  ativo TINYINT(1) NOT NULL DEFAULT 1,
  motivo_inativacao VARCHAR(500) NULL,
  inativado_em DATETIME NULL,
  inativado_por INT UNSIGNED NULL,
  criado_em DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  criado_por INT UNSIGNED NULL,
  atualizado_em DATETIME NULL,
  atualizado_por INT UNSIGNED NULL,
  versao INT UNSIGNED NOT NULL DEFAULT 1,
  UNIQUE KEY uq_produtos_codigo (codigo),
  KEY idx_produtos_gtin (gtin),
  KEY idx_produtos_nome (nome),
  KEY idx_produtos_categoria (categoria_id),
  CONSTRAINT fk_produtos_categoria FOREIGN KEY (categoria_id) REFERENCES categorias_produto(id),
  CONSTRAINT fk_produtos_gt FOREIGN KEY (grupo_tributario_id) REFERENCES grupos_tributarios(id),
  CONSTRAINT ck_produtos_preco CHECK (preco_venda >= 0 AND (preco_promocional IS NULL OR preco_promocional >= 0) AND custo_referencia >= 0),
  CONSTRAINT ck_produtos_ncm CHECK (ncm IS NULL OR ncm REGEXP '^[0-9]{8}$'),
  CONSTRAINT ck_produtos_gtin CHECK (gtin IS NULL OR gtin REGEXP '^[0-9]{8,14}$'),
  CONSTRAINT ck_produtos_origem CHECK (origem BETWEEN 0 AND 8),
  CONSTRAINT ck_produtos_estoque CHECK (estoque_minimo >= 0 AND (estoque_maximo IS NULL OR estoque_maximo >= 0)),
  CONSTRAINT ck_produtos_inativacao CHECK ((ativo = 1 AND motivo_inativacao IS NULL) OR (ativo = 0 AND CHAR_LENGTH(TRIM(motivo_inativacao)) >= 10))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE tabelas_preco_itens (
  tabela_id INT UNSIGNED NOT NULL,
  produto_id INT UNSIGNED NOT NULL,
  preco DECIMAL(15,2) NOT NULL,
  PRIMARY KEY (tabela_id, produto_id),
  CONSTRAINT fk_tpi_tabela FOREIGN KEY (tabela_id) REFERENCES tabelas_preco(id) ON DELETE CASCADE,
  CONSTRAINT fk_tpi_produto FOREIGN KEY (produto_id) REFERENCES produtos(id) ON DELETE CASCADE,
  CONSTRAINT ck_tpi_preco CHECK (preco >= 0)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE produtos_fornecedores (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  produto_id INT UNSIGNED NOT NULL,
  parceiro_id INT UNSIGNED NOT NULL,
  codigo_fornecedor VARCHAR(60) NOT NULL,
  unidade_fornecedor VARCHAR(6) NULL,
  fator_conversao DECIMAL(15,4) NOT NULL DEFAULT 1 COMMENT 'Unidades de estoque por unidade do fornecedor',
  ultimo_custo DECIMAL(15,4) NULL,
  ultima_compra_em DATE NULL,
  UNIQUE KEY uq_pf_codigo (parceiro_id, codigo_fornecedor),
  KEY idx_pf_produto (produto_id),
  CONSTRAINT fk_pf_produto FOREIGN KEY (produto_id) REFERENCES produtos(id) ON DELETE CASCADE,
  CONSTRAINT fk_pf_parceiro FOREIGN KEY (parceiro_id) REFERENCES parceiros(id) ON DELETE CASCADE,
  CONSTRAINT ck_pf_fator CHECK (fator_conversao > 0)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE depositos (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  empresa_id INT UNSIGNED NOT NULL,
  nome VARCHAR(80) NOT NULL,
  padrao TINYINT(1) NOT NULL DEFAULT 0,
  ativo TINYINT(1) NOT NULL DEFAULT 1,
  criado_em DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  KEY idx_dep_empresa (empresa_id),
  CONSTRAINT fk_dep_empresa FOREIGN KEY (empresa_id) REFERENCES empresas_unidades(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

/*M!999999\- enable the sandbox mode */ 

/*!40101 SET @OLD_CHARACTER_SET_CLIENT=@@CHARACTER_SET_CLIENT */;
/*!40101 SET @OLD_CHARACTER_SET_RESULTS=@@CHARACTER_SET_RESULTS */;
/*!40101 SET @OLD_COLLATION_CONNECTION=@@COLLATION_CONNECTION */;
/*!40101 SET NAMES utf8mb4 */;
/*!40103 SET @OLD_TIME_ZONE=@@TIME_ZONE */;
/*!40103 SET TIME_ZONE='+00:00' */;
/*!40014 SET @OLD_UNIQUE_CHECKS=@@UNIQUE_CHECKS, UNIQUE_CHECKS=0 */;
/*!40014 SET @OLD_FOREIGN_KEY_CHECKS=@@FOREIGN_KEY_CHECKS, FOREIGN_KEY_CHECKS=0 */;
/*!40101 SET @OLD_SQL_MODE=@@SQL_MODE, SQL_MODE='NO_AUTO_VALUE_ON_ZERO' */;
/*!40111 SET @OLD_SQL_NOTES=@@SQL_NOTES, SQL_NOTES=0 */;
DROP TABLE IF EXISTS `anexos`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8mb4 */;
CREATE TABLE `anexos` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `empresa_id` int(10) unsigned DEFAULT NULL,
  `entidade` varchar(40) NOT NULL,
  `entidade_id` bigint(20) unsigned NOT NULL,
  `nome_original` varchar(255) NOT NULL,
  `arquivo` varchar(100) NOT NULL,
  `mime` varchar(100) NOT NULL,
  `tamanho` int(10) unsigned NOT NULL,
  `sha256` char(64) NOT NULL,
  `criado_em` datetime NOT NULL DEFAULT current_timestamp(),
  `criado_por` int(10) unsigned DEFAULT NULL,
  `removido_em` datetime DEFAULT NULL,
  `removido_por` int(10) unsigned DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_anexos_arquivo` (`arquivo`),
  KEY `idx_anexos_entidade` (`entidade`,`entidade_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
DROP TABLE IF EXISTS `atividades`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8mb4 */;
CREATE TABLE `atividades` (
  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `empresa_id` int(10) unsigned NOT NULL,
  `oportunidade_id` int(10) unsigned DEFAULT NULL,
  `parceiro_id` int(10) unsigned DEFAULT NULL,
  `tipo` enum('LIGACAO','WHATSAPP','EMAIL','REUNIAO','VISITA','TAREFA','NOTA') NOT NULL DEFAULT 'TAREFA',
  `titulo` varchar(160) NOT NULL,
  `descricao` text DEFAULT NULL,
  `vencimento` datetime DEFAULT NULL,
  `concluida_em` datetime DEFAULT NULL,
  `responsavel_id` int(10) unsigned DEFAULT NULL,
  `criado_em` datetime NOT NULL DEFAULT current_timestamp(),
  `criado_por` int(10) unsigned DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `idx_at_resp` (`responsavel_id`,`concluida_em`,`vencimento`),
  KEY `idx_at_op` (`oportunidade_id`),
  KEY `idx_at_parceiro` (`parceiro_id`),
  KEY `fk_at_empresa` (`empresa_id`),
  KEY `idx_at_pendentes` (`oportunidade_id`,`concluida_em`,`vencimento`),
  CONSTRAINT `fk_at_empresa` FOREIGN KEY (`empresa_id`) REFERENCES `empresas_unidades` (`id`),
  CONSTRAINT `fk_at_op` FOREIGN KEY (`oportunidade_id`) REFERENCES `oportunidades` (`id`),
  CONSTRAINT `fk_at_parceiro` FOREIGN KEY (`parceiro_id`) REFERENCES `parceiros` (`id`),
  CONSTRAINT `fk_at_resp` FOREIGN KEY (`responsavel_id`) REFERENCES `usuarios` (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
DROP TABLE IF EXISTS `audit_estado`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8mb4 */;
CREATE TABLE `audit_estado` (
  `id` tinyint(3) unsigned NOT NULL,
  `ultimo_id` bigint(20) unsigned NOT NULL DEFAULT 0,
  `ultimo_hash` char(64) NOT NULL,
  PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
DROP TABLE IF EXISTS `audit_logs`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8mb4 */;
CREATE TABLE `audit_logs` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `empresa_id` int(10) unsigned DEFAULT NULL,
  `tabela` varchar(64) NOT NULL,
  `registro_id` varchar(64) DEFAULT NULL,
  `acao` varchar(30) NOT NULL,
  `dados_anteriores` longtext DEFAULT NULL,
  `dados_novos` longtext DEFAULT NULL,
  `motivo` varchar(500) DEFAULT NULL,
  `usuario_id` int(10) unsigned DEFAULT NULL,
  `usuario_nome` varchar(120) DEFAULT NULL,
  `ip` varchar(45) DEFAULT NULL,
  `user_agent` varchar(255) DEFAULT NULL,
  `criado_em` datetime(6) NOT NULL,
  `hash_anterior` char(64) NOT NULL,
  `hash` char(64) NOT NULL,
  PRIMARY KEY (`id`),
  KEY `idx_audit_registro` (`tabela`,`registro_id`),
  KEY `idx_audit_criado` (`criado_em`),
  KEY `idx_audit_usuario` (`usuario_id`,`criado_em`),
  KEY `idx_audit_empresa` (`empresa_id`,`criado_em`),
  CONSTRAINT `ck_audit_ant` CHECK (`dados_anteriores` is null or json_valid(`dados_anteriores`)),
  CONSTRAINT `ck_audit_novo` CHECK (`dados_novos` is null or json_valid(`dados_novos`))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
DROP TABLE IF EXISTS `bens`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8mb4 */;
CREATE TABLE `bens` (
  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `empresa_id` int(10) unsigned NOT NULL,
  `codigo` varchar(40) NOT NULL COMMENT 'Plaqueta / número de patrimônio',
  `nome` varchar(160) NOT NULL,
  `categoria` enum('FERRAMENTA','INSTRUMENTO','EQUIPAMENTO','VEICULO','MOVEL','INFORMATICA','IMOVEL','OUTRO') NOT NULL DEFAULT 'FERRAMENTA',
  `marca` varchar(60) DEFAULT NULL,
  `modelo` varchar(60) DEFAULT NULL,
  `numero_serie` varchar(80) DEFAULT NULL,
  `localizacao` varchar(80) DEFAULT NULL,
  `centro_custo_id` int(10) unsigned DEFAULT NULL,
  `fornecedor_id` int(10) unsigned DEFAULT NULL,
  `data_aquisicao` date DEFAULT NULL,
  `valor_aquisicao` decimal(15,2) NOT NULL DEFAULT 0.00,
  `valor_residual` decimal(15,2) NOT NULL DEFAULT 0.00,
  `vida_util_meses` smallint(5) unsigned NOT NULL DEFAULT 0,
  `depreciacao_acumulada` decimal(15,2) NOT NULL DEFAULT 0.00,
  `status` enum('DISPONIVEL','EMPRESTADO','EM_MANUTENCAO','BAIXADO') NOT NULL DEFAULT 'DISPONIVEL',
  `condicao` enum('NOVO','BOM','REGULAR','RUIM') NOT NULL DEFAULT 'BOM',
  `observacoes` text DEFAULT NULL,
  `baixado_em` date DEFAULT NULL,
  `motivo_baixa` varchar(500) DEFAULT NULL,
  `demo` tinyint(1) NOT NULL DEFAULT 0,
  `criado_em` datetime NOT NULL DEFAULT current_timestamp(),
  `criado_por` int(10) unsigned DEFAULT NULL,
  `atualizado_em` datetime DEFAULT NULL,
  `atualizado_por` int(10) unsigned DEFAULT NULL,
  `versao` int(10) unsigned NOT NULL DEFAULT 1,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_bens_codigo` (`empresa_id`,`codigo`),
  KEY `idx_bens_status` (`empresa_id`,`status`),
  KEY `fk_bens_cc` (`centro_custo_id`),
  KEY `fk_bens_fornecedor` (`fornecedor_id`),
  CONSTRAINT `fk_bens_cc` FOREIGN KEY (`centro_custo_id`) REFERENCES `centros_custo` (`id`),
  CONSTRAINT `fk_bens_empresa` FOREIGN KEY (`empresa_id`) REFERENCES `empresas_unidades` (`id`),
  CONSTRAINT `fk_bens_fornecedor` FOREIGN KEY (`fornecedor_id`) REFERENCES `parceiros` (`id`),
  CONSTRAINT `ck_bens_valores` CHECK (`valor_aquisicao` >= 0 and `valor_residual` >= 0 and `valor_residual` <= `valor_aquisicao` and `depreciacao_acumulada` >= 0 and `depreciacao_acumulada` <= `valor_aquisicao` - `valor_residual`),
  CONSTRAINT `ck_bens_baixa` CHECK (`status` <> 'BAIXADO' or char_length(trim(`motivo_baixa`)) >= 10)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
DROP TABLE IF EXISTS `caixas`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8mb4 */;
CREATE TABLE `caixas` (
  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `empresa_id` int(10) unsigned NOT NULL,
  `conta_financeira_id` int(10) unsigned NOT NULL COMMENT 'Conta do tipo CAIXA',
  `operador_id` int(10) unsigned NOT NULL,
  `aberto_em` datetime NOT NULL,
  `valor_abertura` decimal(15,2) NOT NULL DEFAULT 0.00,
  `fechado_em` datetime DEFAULT NULL,
  `valor_sistema` decimal(15,2) DEFAULT NULL COMMENT 'Dinheiro esperado no fechamento',
  `valor_informado` decimal(15,2) DEFAULT NULL COMMENT 'Dinheiro contado pelo operador',
  `diferenca` decimal(15,2) DEFAULT NULL,
  `status` enum('ABERTO','FECHADO') NOT NULL DEFAULT 'ABERTO',
  `observacao` varchar(500) DEFAULT NULL,
  `fechado_por` int(10) unsigned DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `idx_caixa_status` (`empresa_id`,`status`),
  KEY `idx_caixa_operador` (`operador_id`,`status`),
  KEY `fk_caixa_conta` (`conta_financeira_id`),
  CONSTRAINT `fk_caixa_conta` FOREIGN KEY (`conta_financeira_id`) REFERENCES `contas_financeiras` (`id`),
  CONSTRAINT `fk_caixa_empresa` FOREIGN KEY (`empresa_id`) REFERENCES `empresas_unidades` (`id`),
  CONSTRAINT `fk_caixa_operador` FOREIGN KEY (`operador_id`) REFERENCES `usuarios` (`id`),
  CONSTRAINT `ck_caixa_abertura` CHECK (`valor_abertura` >= 0)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
DROP TABLE IF EXISTS `caixas_movimentos`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8mb4 */;
CREATE TABLE `caixas_movimentos` (
  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `caixa_id` int(10) unsigned NOT NULL,
  `tipo` enum('SUPRIMENTO','SANGRIA') NOT NULL,
  `valor` decimal(15,2) NOT NULL,
  `motivo` varchar(255) NOT NULL,
  `transferencia_id` bigint(20) unsigned DEFAULT NULL,
  `criado_em` datetime NOT NULL DEFAULT current_timestamp(),
  `criado_por` int(10) unsigned DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `idx_cm_caixa` (`caixa_id`),
  KEY `fk_cm_transf` (`transferencia_id`),
  CONSTRAINT `fk_cm_caixa` FOREIGN KEY (`caixa_id`) REFERENCES `caixas` (`id`),
  CONSTRAINT `fk_cm_transf` FOREIGN KEY (`transferencia_id`) REFERENCES `transferencias` (`id`),
  CONSTRAINT `ck_cm_valor` CHECK (`valor` > 0)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
DROP TABLE IF EXISTS `categorias_produto`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8mb4 */;
CREATE TABLE `categorias_produto` (
  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `parent_id` int(10) unsigned DEFAULT NULL,
  `nome` varchar(80) NOT NULL,
  `ativo` tinyint(1) NOT NULL DEFAULT 1,
  `criado_em` datetime NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`id`),
  KEY `idx_cat_parent` (`parent_id`),
  CONSTRAINT `fk_cat_parent` FOREIGN KEY (`parent_id`) REFERENCES `categorias_produto` (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
DROP TABLE IF EXISTS `centros_custo`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8mb4 */;
CREATE TABLE `centros_custo` (
  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `empresa_id` int(10) unsigned NOT NULL COMMENT 'Matriz dona da estrutura',
  `parent_id` int(10) unsigned DEFAULT NULL,
  `codigo` varchar(20) NOT NULL,
  `nome` varchar(120) NOT NULL,
  `gestor_id` int(10) unsigned DEFAULT NULL,
  `analitico` tinyint(1) NOT NULL DEFAULT 1,
  `ativo` tinyint(1) NOT NULL DEFAULT 1,
  `motivo_inativacao` varchar(500) DEFAULT NULL,
  `inativado_em` datetime DEFAULT NULL,
  `inativado_por` int(10) unsigned DEFAULT NULL,
  `criado_em` datetime NOT NULL DEFAULT current_timestamp(),
  `criado_por` int(10) unsigned DEFAULT NULL,
  `atualizado_em` datetime DEFAULT NULL,
  `atualizado_por` int(10) unsigned DEFAULT NULL,
  `versao` int(10) unsigned NOT NULL DEFAULT 1,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_cc_codigo` (`empresa_id`,`codigo`),
  KEY `idx_cc_parent` (`parent_id`),
  KEY `idx_cc_gestor` (`gestor_id`),
  CONSTRAINT `fk_cc_empresa` FOREIGN KEY (`empresa_id`) REFERENCES `empresas_unidades` (`id`),
  CONSTRAINT `fk_cc_gestor` FOREIGN KEY (`gestor_id`) REFERENCES `usuarios` (`id`),
  CONSTRAINT `fk_cc_parent` FOREIGN KEY (`parent_id`) REFERENCES `centros_custo` (`id`),
  CONSTRAINT `ck_cc_inativacao` CHECK (`ativo` = 1 and `motivo_inativacao` is null or `ativo` = 0 and char_length(trim(`motivo_inativacao`)) >= 10)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
DROP TABLE IF EXISTS `colaboradores`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8mb4 */;
CREATE TABLE `colaboradores` (
  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `empresa_id` int(10) unsigned NOT NULL,
  `nome` varchar(120) NOT NULL,
  `documento` varchar(14) DEFAULT NULL,
  `cargo` varchar(80) DEFAULT NULL,
  `setor` varchar(80) DEFAULT NULL,
  `centro_custo_id` int(10) unsigned DEFAULT NULL,
  `telefone` varchar(20) DEFAULT NULL,
  `email` varchar(190) DEFAULT NULL,
  `ativo` tinyint(1) NOT NULL DEFAULT 1,
  `demo` tinyint(1) NOT NULL DEFAULT 0,
  `motivo_inativacao` varchar(500) DEFAULT NULL,
  `inativado_em` datetime DEFAULT NULL,
  `inativado_por` int(10) unsigned DEFAULT NULL,
  `criado_em` datetime NOT NULL DEFAULT current_timestamp(),
  `criado_por` int(10) unsigned DEFAULT NULL,
  `atualizado_em` datetime DEFAULT NULL,
  `atualizado_por` int(10) unsigned DEFAULT NULL,
  `versao` int(10) unsigned NOT NULL DEFAULT 1,
  PRIMARY KEY (`id`),
  KEY `fk_col_empresa` (`empresa_id`),
  KEY `fk_col_cc` (`centro_custo_id`),
  CONSTRAINT `fk_col_cc` FOREIGN KEY (`centro_custo_id`) REFERENCES `centros_custo` (`id`),
  CONSTRAINT `fk_col_empresa` FOREIGN KEY (`empresa_id`) REFERENCES `empresas_unidades` (`id`),
  CONSTRAINT `ck_col_inativacao` CHECK (`ativo` = 1 and `motivo_inativacao` is null or `ativo` = 0 and char_length(trim(`motivo_inativacao`)) >= 10)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
DROP TABLE IF EXISTS `compras`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8mb4 */;
CREATE TABLE `compras` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `empresa_id` int(10) unsigned NOT NULL,
  `numero` int(10) unsigned NOT NULL,
  `fornecedor_id` int(10) unsigned NOT NULL,
  `comprador_id` int(10) unsigned DEFAULT NULL,
  `deposito_id` int(10) unsigned NOT NULL,
  `plano_conta_id` int(10) unsigned DEFAULT NULL COMMENT 'Conta gerencial do título (padrão: compras para estoque)',
  `centro_custo_id` int(10) unsigned DEFAULT NULL,
  `status` enum('RASCUNHO','AGUARDANDO_APROVACAO','APROVADO','RECEBIDO','CANCELADO') NOT NULL DEFAULT 'RASCUNHO',
  `data_emissao` date NOT NULL,
  `previsao_entrega` date DEFAULT NULL,
  `recebido_em` datetime DEFAULT NULL,
  `subtotal` decimal(15,2) NOT NULL DEFAULT 0.00,
  `desconto` decimal(15,2) NOT NULL DEFAULT 0.00,
  `frete` decimal(15,2) NOT NULL DEFAULT 0.00,
  `seguro` decimal(15,2) NOT NULL DEFAULT 0.00,
  `outras_despesas` decimal(15,2) NOT NULL DEFAULT 0.00,
  `ipi` decimal(15,2) NOT NULL DEFAULT 0.00,
  `icms_st` decimal(15,2) NOT NULL DEFAULT 0.00,
  `total` decimal(15,2) NOT NULL DEFAULT 0.00,
  `condicao_pagamento` varchar(120) DEFAULT NULL,
  `nfe_chave` char(44) DEFAULT NULL,
  `nfe_numero` int(10) unsigned DEFAULT NULL,
  `nfe_serie` smallint(5) unsigned DEFAULT NULL,
  `observacoes` text DEFAULT NULL,
  `aprovado_por` int(10) unsigned DEFAULT NULL,
  `aprovado_em` datetime DEFAULT NULL,
  `motivo_cancelamento` varchar(500) DEFAULT NULL,
  `cancelado_em` datetime DEFAULT NULL,
  `cancelado_por` int(10) unsigned DEFAULT NULL,
  `demo` tinyint(1) NOT NULL DEFAULT 0,
  `criado_em` datetime NOT NULL DEFAULT current_timestamp(),
  `criado_por` int(10) unsigned DEFAULT NULL,
  `atualizado_em` datetime DEFAULT NULL,
  `atualizado_por` int(10) unsigned DEFAULT NULL,
  `versao` int(10) unsigned NOT NULL DEFAULT 1,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_compras_numero` (`empresa_id`,`numero`),
  UNIQUE KEY `uq_compras_chave` (`empresa_id`,`nfe_chave`),
  KEY `idx_compras_status` (`empresa_id`,`status`,`data_emissao`),
  KEY `idx_compras_fornecedor` (`fornecedor_id`),
  KEY `fk_compras_deposito` (`deposito_id`),
  KEY `fk_compras_plano` (`plano_conta_id`),
  KEY `fk_compras_cc` (`centro_custo_id`),
  CONSTRAINT `fk_compras_cc` FOREIGN KEY (`centro_custo_id`) REFERENCES `centros_custo` (`id`),
  CONSTRAINT `fk_compras_deposito` FOREIGN KEY (`deposito_id`) REFERENCES `depositos` (`id`),
  CONSTRAINT `fk_compras_empresa` FOREIGN KEY (`empresa_id`) REFERENCES `empresas_unidades` (`id`),
  CONSTRAINT `fk_compras_fornecedor` FOREIGN KEY (`fornecedor_id`) REFERENCES `parceiros` (`id`),
  CONSTRAINT `fk_compras_plano` FOREIGN KEY (`plano_conta_id`) REFERENCES `plano_contas` (`id`),
  CONSTRAINT `ck_compras_valores` CHECK (`subtotal` >= 0 and `desconto` >= 0 and `frete` >= 0 and `seguro` >= 0 and `outras_despesas` >= 0 and `ipi` >= 0 and `icms_st` >= 0 and `total` >= 0),
  CONSTRAINT `ck_compras_chave` CHECK (`nfe_chave` is null or `nfe_chave` regexp '^[0-9]{44}$'),
  CONSTRAINT `ck_compras_cancel` CHECK (`status` <> 'CANCELADO' or char_length(trim(`motivo_cancelamento`)) >= 10)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
DROP TABLE IF EXISTS `compras_itens`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8mb4 */;
CREATE TABLE `compras_itens` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `compra_id` bigint(20) unsigned NOT NULL,
  `ordem` smallint(5) unsigned NOT NULL DEFAULT 0,
  `produto_id` int(10) unsigned NOT NULL,
  `descricao` varchar(160) NOT NULL,
  `codigo_fornecedor` varchar(60) DEFAULT NULL,
  `unidade` varchar(6) NOT NULL,
  `quantidade` decimal(15,3) NOT NULL,
  `custo_unitario` decimal(15,4) NOT NULL,
  `desconto` decimal(15,2) NOT NULL DEFAULT 0.00,
  `ipi` decimal(15,2) NOT NULL DEFAULT 0.00,
  `icms_st` decimal(15,2) NOT NULL DEFAULT 0.00,
  `frete_rateado` decimal(15,2) NOT NULL DEFAULT 0.00 COMMENT 'Frete, seguro e outras despesas rateados',
  `total` decimal(15,2) NOT NULL COMMENT 'Valor do item na nota (qtd x custo - desconto)',
  `custo_entrada_unitario` decimal(15,4) DEFAULT NULL COMMENT 'Custo que entrou no estoque (com IPI, ST e frete)',
  PRIMARY KEY (`id`),
  KEY `idx_ci_compra` (`compra_id`),
  KEY `idx_ci_produto` (`produto_id`),
  CONSTRAINT `fk_ci_compra` FOREIGN KEY (`compra_id`) REFERENCES `compras` (`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_ci_produto` FOREIGN KEY (`produto_id`) REFERENCES `produtos` (`id`),
  CONSTRAINT `ck_ci_valores` CHECK (`quantidade` > 0 and `custo_unitario` >= 0 and `desconto` >= 0 and `ipi` >= 0 and `icms_st` >= 0 and `frete_rateado` >= 0 and `total` >= 0)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
DROP TABLE IF EXISTS `compras_parcelas`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8mb4 */;
CREATE TABLE `compras_parcelas` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `compra_id` bigint(20) unsigned NOT NULL,
  `numero` smallint(5) unsigned NOT NULL,
  `vencimento` date NOT NULL,
  `valor` decimal(15,2) NOT NULL,
  `forma_pagamento_id` int(10) unsigned DEFAULT NULL,
  `lancamento_id` bigint(20) unsigned DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `idx_cp_compra` (`compra_id`),
  KEY `fk_cp_fp` (`forma_pagamento_id`),
  KEY `fk_cp_lanc` (`lancamento_id`),
  CONSTRAINT `fk_cp_compra` FOREIGN KEY (`compra_id`) REFERENCES `compras` (`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_cp_fp` FOREIGN KEY (`forma_pagamento_id`) REFERENCES `formas_pagamento` (`id`),
  CONSTRAINT `fk_cp_lanc` FOREIGN KEY (`lancamento_id`) REFERENCES `lancamentos` (`id`),
  CONSTRAINT `ck_cp_valor` CHECK (`valor` > 0)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
DROP TABLE IF EXISTS `conciliacoes`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8mb4 */;
CREATE TABLE `conciliacoes` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `empresa_id` int(10) unsigned NOT NULL,
  `transacao_id` bigint(20) unsigned NOT NULL,
  `liquidacao_id` bigint(20) unsigned DEFAULT NULL,
  `transferencia_id` bigint(20) unsigned DEFAULT NULL,
  `valor` decimal(15,2) NOT NULL,
  `criado_em` datetime NOT NULL DEFAULT current_timestamp(),
  `criado_por` int(10) unsigned DEFAULT NULL,
  `desfeita_em` datetime DEFAULT NULL,
  `desfeita_por` int(10) unsigned DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `idx_conc_transacao` (`transacao_id`),
  KEY `idx_conc_liq` (`liquidacao_id`),
  KEY `fk_conc_empresa` (`empresa_id`),
  KEY `fk_conc_transf` (`transferencia_id`),
  CONSTRAINT `fk_conc_empresa` FOREIGN KEY (`empresa_id`) REFERENCES `empresas_unidades` (`id`),
  CONSTRAINT `fk_conc_liq` FOREIGN KEY (`liquidacao_id`) REFERENCES `lancamentos_liquidacoes` (`id`),
  CONSTRAINT `fk_conc_transacao` FOREIGN KEY (`transacao_id`) REFERENCES `extratos_transacoes` (`id`),
  CONSTRAINT `fk_conc_transf` FOREIGN KEY (`transferencia_id`) REFERENCES `transferencias` (`id`),
  CONSTRAINT `ck_conc_alvo` CHECK ((`liquidacao_id` is not null) + (`transferencia_id` is not null) = 1)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
DROP TABLE IF EXISTS `configuracoes`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8mb4 */;
CREATE TABLE `configuracoes` (
  `chave` varchar(80) NOT NULL,
  `valor` mediumtext DEFAULT NULL,
  `atualizado_em` datetime NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  PRIMARY KEY (`chave`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
DROP TABLE IF EXISTS `contas_financeiras`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8mb4 */;
CREATE TABLE `contas_financeiras` (
  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `empresa_id` int(10) unsigned NOT NULL,
  `nome` varchar(80) NOT NULL,
  `tipo` enum('BANCO','CAIXA','CARTAO','APLICACAO','OUTRO') NOT NULL DEFAULT 'BANCO',
  `banco_codigo` char(3) DEFAULT NULL,
  `agencia` varchar(10) DEFAULT NULL,
  `conta` varchar(20) DEFAULT NULL,
  `pix_chave` varchar(120) DEFAULT NULL,
  `saldo_inicial` decimal(15,2) NOT NULL DEFAULT 0.00,
  `data_saldo_inicial` date NOT NULL,
  `cor` char(7) DEFAULT NULL,
  `ativo` tinyint(1) NOT NULL DEFAULT 1,
  `motivo_inativacao` varchar(500) DEFAULT NULL,
  `inativado_em` datetime DEFAULT NULL,
  `inativado_por` int(10) unsigned DEFAULT NULL,
  `criado_em` datetime NOT NULL DEFAULT current_timestamp(),
  `criado_por` int(10) unsigned DEFAULT NULL,
  `atualizado_em` datetime DEFAULT NULL,
  `atualizado_por` int(10) unsigned DEFAULT NULL,
  `versao` int(10) unsigned NOT NULL DEFAULT 1,
  PRIMARY KEY (`id`),
  KEY `idx_cf_empresa` (`empresa_id`),
  CONSTRAINT `fk_cf_empresa` FOREIGN KEY (`empresa_id`) REFERENCES `empresas_unidades` (`id`),
  CONSTRAINT `ck_cf_inativacao` CHECK (`ativo` = 1 and `motivo_inativacao` is null or `ativo` = 0 and char_length(trim(`motivo_inativacao`)) >= 10)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
DROP TABLE IF EXISTS `crm_etapas`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8mb4 */;
CREATE TABLE `crm_etapas` (
  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `nome` varchar(60) NOT NULL,
  `ordem` smallint(6) NOT NULL DEFAULT 0,
  `probabilidade` tinyint(3) unsigned NOT NULL DEFAULT 10,
  `cor` char(7) NOT NULL DEFAULT '#64748b',
  `ativo` tinyint(1) NOT NULL DEFAULT 1,
  PRIMARY KEY (`id`),
  CONSTRAINT `ck_ce_prob` CHECK (`probabilidade` between 0 and 100)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
DROP TABLE IF EXISTS `depositos`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8mb4 */;
CREATE TABLE `depositos` (
  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `empresa_id` int(10) unsigned NOT NULL,
  `nome` varchar(80) NOT NULL,
  `padrao` tinyint(1) NOT NULL DEFAULT 0,
  `ativo` tinyint(1) NOT NULL DEFAULT 1,
  `criado_em` datetime NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`id`),
  KEY `idx_dep_empresa` (`empresa_id`),
  CONSTRAINT `fk_dep_empresa` FOREIGN KEY (`empresa_id`) REFERENCES `empresas_unidades` (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
DROP TABLE IF EXISTS `depreciacoes`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8mb4 */;
CREATE TABLE `depreciacoes` (
  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `bem_id` int(10) unsigned NOT NULL,
  `ano` smallint(5) unsigned NOT NULL,
  `mes` tinyint(3) unsigned NOT NULL,
  `valor` decimal(15,2) NOT NULL,
  `lancamento_id` bigint(20) unsigned DEFAULT NULL,
  `criado_em` datetime NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_dep` (`bem_id`,`ano`,`mes`),
  KEY `fk_dep_lanc` (`lancamento_id`),
  CONSTRAINT `fk_dep_bem` FOREIGN KEY (`bem_id`) REFERENCES `bens` (`id`),
  CONSTRAINT `fk_dep_lanc` FOREIGN KEY (`lancamento_id`) REFERENCES `lancamentos` (`id`),
  CONSTRAINT `ck_dep` CHECK (`valor` > 0 and `mes` between 1 and 12)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
DROP TABLE IF EXISTS `email_queue`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8mb4 */;
CREATE TABLE `email_queue` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `to_email` varchar(190) NOT NULL,
  `to_name` varchar(120) DEFAULT NULL,
  `subject` varchar(255) NOT NULL,
  `html` mediumtext NOT NULL,
  `text_body` mediumtext DEFAULT NULL,
  `kind` varchar(40) DEFAULT NULL,
  `status` enum('queued','sent','failed') NOT NULL DEFAULT 'queued',
  `attempts` tinyint(3) unsigned NOT NULL DEFAULT 0,
  `last_error` varchar(500) DEFAULT NULL,
  `send_after` datetime NOT NULL DEFAULT current_timestamp(),
  `sent_at` datetime DEFAULT NULL,
  `created_at` datetime NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`id`),
  KEY `idx_email_queue` (`status`,`send_after`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
DROP TABLE IF EXISTS `empresas_unidades`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8mb4 */;
CREATE TABLE `empresas_unidades` (
  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `tipo` enum('EMPRESA','FILIAL','UNIDADE_NEGOCIO') NOT NULL DEFAULT 'EMPRESA',
  `parent_id` int(10) unsigned DEFAULT NULL,
  `nome` varchar(120) NOT NULL,
  `razao_social` varchar(160) DEFAULT NULL,
  `cnpj` char(14) DEFAULT NULL,
  `ie` varchar(20) DEFAULT NULL,
  `im` varchar(20) DEFAULT NULL,
  `crt` tinyint(3) unsigned DEFAULT NULL COMMENT '1 Simples Nacional, 2 Simples excesso sublimite, 3 Regime normal, 4 MEI',
  `cnae` varchar(10) DEFAULT NULL,
  `cep` char(8) DEFAULT NULL,
  `logradouro` varchar(160) DEFAULT NULL,
  `numero` varchar(20) DEFAULT NULL,
  `complemento` varchar(80) DEFAULT NULL,
  `bairro` varchar(80) DEFAULT NULL,
  `cidade` varchar(80) DEFAULT NULL,
  `uf` char(2) DEFAULT NULL,
  `codigo_municipio` char(7) DEFAULT NULL,
  `telefone` varchar(20) DEFAULT NULL,
  `email` varchar(190) DEFAULT NULL,
  `centro_custo_padrao_id` int(10) unsigned DEFAULT NULL,
  `fechado_ate` date DEFAULT NULL COMMENT 'Último dia de período fechado (imutável)',
  `ativo` tinyint(1) NOT NULL DEFAULT 1,
  `motivo_inativacao` varchar(500) DEFAULT NULL,
  `inativado_em` datetime DEFAULT NULL,
  `inativado_por` int(10) unsigned DEFAULT NULL,
  `criado_em` datetime NOT NULL DEFAULT current_timestamp(),
  `criado_por` int(10) unsigned DEFAULT NULL,
  `atualizado_em` datetime DEFAULT NULL,
  `atualizado_por` int(10) unsigned DEFAULT NULL,
  `versao` int(10) unsigned NOT NULL DEFAULT 1,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_eu_cnpj` (`cnpj`),
  KEY `idx_eu_parent` (`parent_id`),
  KEY `fk_eu_cc_padrao` (`centro_custo_padrao_id`),
  CONSTRAINT `fk_eu_cc_padrao` FOREIGN KEY (`centro_custo_padrao_id`) REFERENCES `centros_custo` (`id`),
  CONSTRAINT `fk_eu_parent` FOREIGN KEY (`parent_id`) REFERENCES `empresas_unidades` (`id`),
  CONSTRAINT `ck_eu_cnpj` CHECK (`cnpj` is null or `cnpj` regexp '^[0-9]{14}$'),
  CONSTRAINT `ck_eu_crt` CHECK (`crt` is null or `crt` between 1 and 4),
  CONSTRAINT `ck_eu_inativacao` CHECK (`ativo` = 1 and `motivo_inativacao` is null or `ativo` = 0 and char_length(trim(`motivo_inativacao`)) >= 10),
  CONSTRAINT `ck_eu_hierarquia` CHECK (`tipo` = 'EMPRESA' and `parent_id` is null or `tipo` <> 'EMPRESA' and `parent_id` is not null)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
DROP TABLE IF EXISTS `emprestimos`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8mb4 */;
CREATE TABLE `emprestimos` (
  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `bem_id` int(10) unsigned NOT NULL,
  `colaborador_id` int(10) unsigned NOT NULL,
  `retirada_em` datetime NOT NULL,
  `previsao_devolucao` datetime DEFAULT NULL,
  `devolvido_em` datetime DEFAULT NULL,
  `condicao_retirada` enum('NOVO','BOM','REGULAR','RUIM') NOT NULL,
  `condicao_devolucao` enum('NOVO','BOM','REGULAR','RUIM') DEFAULT NULL,
  `observacao` varchar(500) DEFAULT NULL,
  `criado_por` int(10) unsigned DEFAULT NULL,
  `recebido_por` int(10) unsigned DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `idx_emp_bem` (`bem_id`,`devolvido_em`),
  KEY `idx_emp_col` (`colaborador_id`),
  CONSTRAINT `fk_emp_bem` FOREIGN KEY (`bem_id`) REFERENCES `bens` (`id`),
  CONSTRAINT `fk_emp_col` FOREIGN KEY (`colaborador_id`) REFERENCES `colaboradores` (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
DROP TABLE IF EXISTS `estoque_movimentos`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8mb4 */;
CREATE TABLE `estoque_movimentos` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `empresa_id` int(10) unsigned NOT NULL,
  `produto_id` int(10) unsigned NOT NULL,
  `deposito_id` int(10) unsigned NOT NULL,
  `data` datetime NOT NULL,
  `tipo` enum('ENTRADA','SAIDA','AJUSTE_ENTRADA','AJUSTE_SAIDA','TRANSFERENCIA_ENTRADA','TRANSFERENCIA_SAIDA','INVENTARIO','DEVOLUCAO_VENDA','DEVOLUCAO_COMPRA','ESTORNO') NOT NULL,
  `quantidade` decimal(15,3) NOT NULL COMMENT 'Positiva = entrada, negativa = saída',
  `custo_unitario` decimal(15,4) NOT NULL DEFAULT 0.0000,
  `custo_total` decimal(15,2) NOT NULL DEFAULT 0.00,
  `saldo_quantidade` decimal(15,3) NOT NULL COMMENT 'Saldo após o movimento',
  `custo_medio` decimal(15,4) NOT NULL COMMENT 'Custo médio após o movimento',
  `origem` varchar(20) NOT NULL DEFAULT 'MANUAL',
  `origem_id` bigint(20) unsigned DEFAULT NULL,
  `documento` varchar(60) DEFAULT NULL,
  `observacao` varchar(255) DEFAULT NULL,
  `estorno_de_id` bigint(20) unsigned DEFAULT NULL,
  `criado_em` datetime NOT NULL DEFAULT current_timestamp(),
  `criado_por` int(10) unsigned DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `idx_em_produto` (`produto_id`,`deposito_id`,`id`),
  KEY `idx_em_data` (`empresa_id`,`data`),
  KEY `idx_em_origem` (`origem`,`origem_id`),
  KEY `fk_em_deposito` (`deposito_id`),
  KEY `fk_em_estorno` (`estorno_de_id`),
  CONSTRAINT `fk_em_deposito` FOREIGN KEY (`deposito_id`) REFERENCES `depositos` (`id`),
  CONSTRAINT `fk_em_empresa` FOREIGN KEY (`empresa_id`) REFERENCES `empresas_unidades` (`id`),
  CONSTRAINT `fk_em_estorno` FOREIGN KEY (`estorno_de_id`) REFERENCES `estoque_movimentos` (`id`),
  CONSTRAINT `fk_em_produto` FOREIGN KEY (`produto_id`) REFERENCES `produtos` (`id`),
  CONSTRAINT `ck_em_qtd` CHECK (`quantidade` <> 0 and `custo_unitario` >= 0 and `custo_medio` >= 0)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
DROP TABLE IF EXISTS `estoque_saldos`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8mb4 */;
CREATE TABLE `estoque_saldos` (
  `produto_id` int(10) unsigned NOT NULL,
  `deposito_id` int(10) unsigned NOT NULL,
  `quantidade` decimal(15,3) NOT NULL DEFAULT 0.000,
  `reservado` decimal(15,3) NOT NULL DEFAULT 0.000,
  `custo_medio` decimal(15,4) NOT NULL DEFAULT 0.0000,
  `ultima_entrada_em` datetime DEFAULT NULL,
  `ultima_saida_em` datetime DEFAULT NULL,
  `atualizado_em` datetime NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  PRIMARY KEY (`produto_id`,`deposito_id`),
  KEY `idx_es_deposito` (`deposito_id`),
  CONSTRAINT `fk_es_deposito` FOREIGN KEY (`deposito_id`) REFERENCES `depositos` (`id`),
  CONSTRAINT `fk_es_produto` FOREIGN KEY (`produto_id`) REFERENCES `produtos` (`id`),
  CONSTRAINT `ck_es_valores` CHECK (`reservado` >= 0 and `custo_medio` >= 0)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
DROP TABLE IF EXISTS `extratos_importacoes`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8mb4 */;
CREATE TABLE `extratos_importacoes` (
  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `empresa_id` int(10) unsigned NOT NULL,
  `conta_financeira_id` int(10) unsigned NOT NULL,
  `arquivo_nome` varchar(190) NOT NULL,
  `formato` enum('OFX','CSV') NOT NULL,
  `sha256` char(64) NOT NULL,
  `periodo_inicio` date DEFAULT NULL,
  `periodo_fim` date DEFAULT NULL,
  `saldo_final` decimal(15,2) DEFAULT NULL,
  `total_transacoes` int(10) unsigned NOT NULL DEFAULT 0,
  `novas_transacoes` int(10) unsigned NOT NULL DEFAULT 0,
  `criado_em` datetime NOT NULL DEFAULT current_timestamp(),
  `criado_por` int(10) unsigned DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_ext_arquivo` (`conta_financeira_id`,`sha256`),
  KEY `fk_ext_empresa` (`empresa_id`),
  CONSTRAINT `fk_ext_conta` FOREIGN KEY (`conta_financeira_id`) REFERENCES `contas_financeiras` (`id`),
  CONSTRAINT `fk_ext_empresa` FOREIGN KEY (`empresa_id`) REFERENCES `empresas_unidades` (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
DROP TABLE IF EXISTS `extratos_transacoes`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8mb4 */;
CREATE TABLE `extratos_transacoes` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `importacao_id` int(10) unsigned NOT NULL,
  `conta_financeira_id` int(10) unsigned NOT NULL,
  `fitid` varchar(120) NOT NULL COMMENT 'Identificador da transação no banco (ou hash da linha no CSV)',
  `data` date NOT NULL,
  `valor` decimal(15,2) NOT NULL COMMENT 'Positivo = crédito; negativo = débito',
  `descricao` varchar(255) NOT NULL,
  `documento` varchar(60) DEFAULT NULL,
  `status` enum('PENDENTE','CONCILIADO','IGNORADO') NOT NULL DEFAULT 'PENDENTE',
  `ignorado_motivo` varchar(255) DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_et_fitid` (`conta_financeira_id`,`fitid`),
  KEY `idx_et_status` (`conta_financeira_id`,`status`,`data`),
  KEY `fk_et_importacao` (`importacao_id`),
  CONSTRAINT `fk_et_conta` FOREIGN KEY (`conta_financeira_id`) REFERENCES `contas_financeiras` (`id`),
  CONSTRAINT `fk_et_importacao` FOREIGN KEY (`importacao_id`) REFERENCES `extratos_importacoes` (`id`),
  CONSTRAINT `ck_et_valor` CHECK (`valor` <> 0)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
DROP TABLE IF EXISTS `fechamentos_mensais`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8mb4 */;
CREATE TABLE `fechamentos_mensais` (
  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `empresa_id` int(10) unsigned NOT NULL COMMENT 'Matriz',
  `ano` smallint(5) unsigned NOT NULL,
  `mes` tinyint(3) unsigned NOT NULL,
  `fechado_em` datetime NOT NULL,
  `fechado_por` int(10) unsigned NOT NULL,
  `snapshot` longtext NOT NULL COMMENT 'DRE e saldos no momento do fechamento (JSON)',
  `hash` char(64) NOT NULL COMMENT 'HMAC do snapshot',
  `audit_hash` char(64) NOT NULL COMMENT 'Último elo da trilha de auditoria no fechamento',
  `observacao` varchar(500) DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_fm` (`empresa_id`,`ano`,`mes`),
  KEY `fk_fm_usuario` (`fechado_por`),
  CONSTRAINT `fk_fm_empresa` FOREIGN KEY (`empresa_id`) REFERENCES `empresas_unidades` (`id`),
  CONSTRAINT `fk_fm_usuario` FOREIGN KEY (`fechado_por`) REFERENCES `usuarios` (`id`),
  CONSTRAINT `ck_fm_json` CHECK (json_valid(`snapshot`)),
  CONSTRAINT `ck_fm_mes` CHECK (`mes` between 1 and 12)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
DROP TABLE IF EXISTS `formas_pagamento`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8mb4 */;
CREATE TABLE `formas_pagamento` (
  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `nome` varchar(60) NOT NULL,
  `tipo` enum('DINHEIRO','PIX','CARTAO_CREDITO','CARTAO_DEBITO','BOLETO','TRANSFERENCIA','CHEQUE','CREDIARIO','OUTRO') NOT NULL,
  `conta_financeira_id` int(10) unsigned DEFAULT NULL COMMENT 'Conta onde o valor cai',
  `parcelas_max` tinyint(3) unsigned NOT NULL DEFAULT 1,
  `intervalo_dias` smallint(5) unsigned NOT NULL DEFAULT 30,
  `prazo_recebimento_dias` smallint(5) unsigned NOT NULL DEFAULT 0 COMMENT 'Dias até o dinheiro cair (cartão D+30, débito D+1)',
  `taxa_percentual` decimal(9,4) NOT NULL DEFAULT 0.0000 COMMENT 'Taxa da adquirente (MDR)',
  `taxa_fixa` decimal(15,2) NOT NULL DEFAULT 0.00,
  `liquidacao_imediata` tinyint(1) NOT NULL DEFAULT 0 COMMENT 'Dinheiro/PIX: título nasce pago',
  `permite_troco` tinyint(1) NOT NULL DEFAULT 0,
  `meio_nfe` char(2) NOT NULL DEFAULT '99' COMMENT 'tPag da NF-e',
  `pdv` tinyint(1) NOT NULL DEFAULT 1 COMMENT 'Aparece no PDV',
  `ordem` smallint(6) NOT NULL DEFAULT 0,
  `ativo` tinyint(1) NOT NULL DEFAULT 1,
  `criado_em` datetime NOT NULL DEFAULT current_timestamp(),
  `versao` int(10) unsigned NOT NULL DEFAULT 1,
  PRIMARY KEY (`id`),
  KEY `fk_fp_conta` (`conta_financeira_id`),
  CONSTRAINT `fk_fp_conta` FOREIGN KEY (`conta_financeira_id`) REFERENCES `contas_financeiras` (`id`),
  CONSTRAINT `ck_fp_parcelas` CHECK (`parcelas_max` between 1 and 48),
  CONSTRAINT `ck_fp_taxa` CHECK (`taxa_percentual` between 0 and 100 and `taxa_fixa` >= 0)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
DROP TABLE IF EXISTS `grupos_tributarios`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8mb4 */;
CREATE TABLE `grupos_tributarios` (
  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `nome` varchar(80) NOT NULL,
  `icms_cst` varchar(3) NOT NULL DEFAULT '102' COMMENT 'CSOSN (Simples) ou CST (regime normal)',
  `icms_aliquota` decimal(9,4) NOT NULL DEFAULT 0.0000,
  `icms_reducao_bc` decimal(9,4) NOT NULL DEFAULT 0.0000,
  `pis_cst` char(2) NOT NULL DEFAULT '49',
  `pis_aliquota` decimal(9,4) NOT NULL DEFAULT 0.0000,
  `cofins_cst` char(2) NOT NULL DEFAULT '49',
  `cofins_aliquota` decimal(9,4) NOT NULL DEFAULT 0.0000,
  `ipi_cst` char(2) DEFAULT NULL,
  `ipi_enquadramento` char(3) NOT NULL DEFAULT '999',
  `ipi_aliquota` decimal(9,4) NOT NULL DEFAULT 0.0000,
  `cfop_interno` char(4) NOT NULL DEFAULT '5102',
  `cfop_interestadual` char(4) NOT NULL DEFAULT '6102',
  `informacoes` varchar(500) DEFAULT NULL,
  `ativo` tinyint(1) NOT NULL DEFAULT 1,
  `criado_em` datetime NOT NULL DEFAULT current_timestamp(),
  `versao` int(10) unsigned NOT NULL DEFAULT 1,
  PRIMARY KEY (`id`),
  CONSTRAINT `ck_gt_cfop` CHECK (`cfop_interno` regexp '^[0-9]{4}$' and `cfop_interestadual` regexp '^[0-9]{4}$')
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
DROP TABLE IF EXISTS `inventarios`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8mb4 */;
CREATE TABLE `inventarios` (
  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `empresa_id` int(10) unsigned NOT NULL,
  `deposito_id` int(10) unsigned NOT NULL,
  `descricao` varchar(120) NOT NULL,
  `status` enum('ABERTO','CONCLUIDO','CANCELADO') NOT NULL DEFAULT 'ABERTO',
  `concluido_em` datetime DEFAULT NULL,
  `concluido_por` int(10) unsigned DEFAULT NULL,
  `criado_em` datetime NOT NULL DEFAULT current_timestamp(),
  `criado_por` int(10) unsigned DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `fk_inv_empresa` (`empresa_id`),
  KEY `fk_inv_deposito` (`deposito_id`),
  CONSTRAINT `fk_inv_deposito` FOREIGN KEY (`deposito_id`) REFERENCES `depositos` (`id`),
  CONSTRAINT `fk_inv_empresa` FOREIGN KEY (`empresa_id`) REFERENCES `empresas_unidades` (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
DROP TABLE IF EXISTS `inventarios_itens`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8mb4 */;
CREATE TABLE `inventarios_itens` (
  `inventario_id` int(10) unsigned NOT NULL,
  `produto_id` int(10) unsigned NOT NULL,
  `quantidade_sistema` decimal(15,3) NOT NULL DEFAULT 0.000,
  `quantidade_contada` decimal(15,3) DEFAULT NULL,
  `custo_medio` decimal(15,4) NOT NULL DEFAULT 0.0000,
  `contado_em` datetime DEFAULT NULL,
  `contado_por` int(10) unsigned DEFAULT NULL,
  PRIMARY KEY (`inventario_id`,`produto_id`),
  KEY `fk_ii_produto` (`produto_id`),
  CONSTRAINT `fk_ii_inventario` FOREIGN KEY (`inventario_id`) REFERENCES `inventarios` (`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_ii_produto` FOREIGN KEY (`produto_id`) REFERENCES `produtos` (`id`),
  CONSTRAINT `ck_ii_qtd` CHECK (`quantidade_contada` is null or `quantidade_contada` >= 0)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
DROP TABLE IF EXISTS `job_runs`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8mb4 */;
CREATE TABLE `job_runs` (
  `name` varchar(60) NOT NULL,
  `last_run_at` datetime DEFAULT NULL,
  `last_status` varchar(255) DEFAULT NULL,
  PRIMARY KEY (`name`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
DROP TABLE IF EXISTS `lancamentos`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8mb4 */;
CREATE TABLE `lancamentos` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `empresa_id` int(10) unsigned NOT NULL,
  `tipo` enum('RECEBER','PAGAR','PROVISAO') NOT NULL,
  `natureza` enum('C','D') NOT NULL COMMENT 'C = aumenta o resultado (receita), D = reduz (custo/despesa)',
  `sinal` tinyint(4) NOT NULL DEFAULT 1 COMMENT '+1 normal, -1 estorno',
  `estorno_de_id` bigint(20) unsigned DEFAULT NULL,
  `documento` varchar(60) DEFAULT NULL,
  `parcela` smallint(5) unsigned NOT NULL DEFAULT 1,
  `parcelas` smallint(5) unsigned NOT NULL DEFAULT 1,
  `parcelamento_id` char(36) DEFAULT NULL COMMENT 'Parcelas lançadas juntas (Titulos::parcelar)',
  `descricao` varchar(255) NOT NULL,
  `parceiro_id` int(10) unsigned DEFAULT NULL,
  `plano_conta_id` int(10) unsigned NOT NULL,
  `conta_financeira_id` int(10) unsigned DEFAULT NULL COMMENT 'Conta prevista para pagar/receber',
  `forma_pagamento_id` int(10) unsigned DEFAULT NULL,
  `valor_total` decimal(15,2) NOT NULL,
  `valor_liquidado` decimal(15,2) NOT NULL DEFAULT 0.00 COMMENT 'Principal já baixado',
  `data_emissao` date NOT NULL,
  `data_competencia` date NOT NULL,
  `data_vencimento` date NOT NULL,
  `data_pagamento` date DEFAULT NULL COMMENT 'Data da baixa que quitou o título',
  `status` enum('ABERTO','PARCIAL','LIQUIDADO','CANCELADO') NOT NULL DEFAULT 'ABERTO',
  `estornado` tinyint(1) NOT NULL DEFAULT 0 COMMENT 'Compensado por estorno (sem caixa)',
  `origem` varchar(20) NOT NULL DEFAULT 'MANUAL',
  `origem_id` bigint(20) unsigned DEFAULT NULL,
  `observacoes` text DEFAULT NULL,
  `demo` tinyint(1) NOT NULL DEFAULT 0,
  `cancelado_em` datetime DEFAULT NULL,
  `cancelado_por` int(10) unsigned DEFAULT NULL,
  `motivo_cancelamento` varchar(500) DEFAULT NULL,
  `criado_em` datetime NOT NULL DEFAULT current_timestamp(),
  `criado_por` int(10) unsigned DEFAULT NULL,
  `atualizado_em` datetime DEFAULT NULL,
  `atualizado_por` int(10) unsigned DEFAULT NULL,
  `versao` int(10) unsigned NOT NULL DEFAULT 1,
  PRIMARY KEY (`id`),
  KEY `idx_lanc_venc` (`empresa_id`,`tipo`,`status`,`data_vencimento`),
  KEY `idx_lanc_comp` (`empresa_id`,`data_competencia`),
  KEY `idx_lanc_origem` (`origem`,`origem_id`),
  KEY `idx_lanc_parceiro` (`parceiro_id`),
  KEY `idx_lanc_conta` (`plano_conta_id`),
  KEY `idx_lanc_estorno` (`estorno_de_id`),
  KEY `fk_lanc_conta` (`conta_financeira_id`),
  KEY `fk_lanc_fp` (`forma_pagamento_id`),
  KEY `idx_lanc_parcelamento` (`parcelamento_id`),
  CONSTRAINT `fk_lanc_conta` FOREIGN KEY (`conta_financeira_id`) REFERENCES `contas_financeiras` (`id`),
  CONSTRAINT `fk_lanc_empresa` FOREIGN KEY (`empresa_id`) REFERENCES `empresas_unidades` (`id`),
  CONSTRAINT `fk_lanc_estorno` FOREIGN KEY (`estorno_de_id`) REFERENCES `lancamentos` (`id`),
  CONSTRAINT `fk_lanc_fp` FOREIGN KEY (`forma_pagamento_id`) REFERENCES `formas_pagamento` (`id`),
  CONSTRAINT `fk_lanc_parceiro` FOREIGN KEY (`parceiro_id`) REFERENCES `parceiros` (`id`),
  CONSTRAINT `fk_lanc_plano` FOREIGN KEY (`plano_conta_id`) REFERENCES `plano_contas` (`id`),
  CONSTRAINT `ck_lanc_sinal` CHECK (`sinal` in (1,-1)),
  CONSTRAINT `ck_lanc_natureza` CHECK (`tipo` = 'RECEBER' and `natureza` = 'C' or `tipo` = 'PAGAR' and `natureza` = 'D' or `tipo` = 'PROVISAO'),
  CONSTRAINT `ck_lanc_valor` CHECK (`valor_total` > 0 and `valor_liquidado` >= 0 and `valor_liquidado` <= `valor_total`),
  CONSTRAINT `ck_lanc_status` CHECK (`status` = 'ABERTO' and `valor_liquidado` = 0 or `status` = 'PARCIAL' and `valor_liquidado` > 0 and `valor_liquidado` < `valor_total` or `status` = 'LIQUIDADO' and `valor_liquidado` = `valor_total` or `status` = 'CANCELADO'),
  CONSTRAINT `ck_lanc_cancel` CHECK (`status` <> 'CANCELADO' or char_length(trim(`motivo_cancelamento`)) >= 10),
  CONSTRAINT `ck_lanc_estorno` CHECK (`sinal` = 1 and `estorno_de_id` is null or `sinal` = -1 and `estorno_de_id` is not null)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
DROP TABLE IF EXISTS `lancamentos_liquidacoes`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8mb4 */;
CREATE TABLE `lancamentos_liquidacoes` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `lancamento_id` bigint(20) unsigned NOT NULL,
  `empresa_id` int(10) unsigned NOT NULL,
  `conta_financeira_id` int(10) unsigned NOT NULL,
  `forma_pagamento_id` int(10) unsigned DEFAULT NULL,
  `data_pagamento` date NOT NULL,
  `valor` decimal(15,2) NOT NULL COMMENT 'Principal abatido do título',
  `juros` decimal(15,2) NOT NULL DEFAULT 0.00,
  `multa` decimal(15,2) NOT NULL DEFAULT 0.00,
  `desconto` decimal(15,2) NOT NULL DEFAULT 0.00,
  `taxa` decimal(15,2) NOT NULL DEFAULT 0.00 COMMENT 'Taxa de cartão/boleto retida',
  `valor_movimentado` decimal(15,2) NOT NULL COMMENT 'Efeito no caixa (sempre positivo; direção pelo tipo do título)',
  `sinal` tinyint(4) NOT NULL DEFAULT 1,
  `estorno_de_id` bigint(20) unsigned DEFAULT NULL,
  `estornada` tinyint(1) NOT NULL DEFAULT 0,
  `lote` varchar(36) DEFAULT NULL COMMENT 'Baixa em lote',
  `conciliado` tinyint(1) NOT NULL DEFAULT 0,
  `observacao` varchar(255) DEFAULT NULL,
  `criado_em` datetime NOT NULL DEFAULT current_timestamp(),
  `criado_por` int(10) unsigned DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `idx_liq_lanc` (`lancamento_id`),
  KEY `idx_liq_data` (`empresa_id`,`data_pagamento`),
  KEY `idx_liq_conta` (`conta_financeira_id`,`data_pagamento`),
  KEY `idx_liq_lote` (`lote`),
  KEY `fk_liq_fp` (`forma_pagamento_id`),
  KEY `fk_liq_estorno` (`estorno_de_id`),
  CONSTRAINT `fk_liq_conta` FOREIGN KEY (`conta_financeira_id`) REFERENCES `contas_financeiras` (`id`),
  CONSTRAINT `fk_liq_empresa` FOREIGN KEY (`empresa_id`) REFERENCES `empresas_unidades` (`id`),
  CONSTRAINT `fk_liq_estorno` FOREIGN KEY (`estorno_de_id`) REFERENCES `lancamentos_liquidacoes` (`id`),
  CONSTRAINT `fk_liq_fp` FOREIGN KEY (`forma_pagamento_id`) REFERENCES `formas_pagamento` (`id`),
  CONSTRAINT `fk_liq_lanc` FOREIGN KEY (`lancamento_id`) REFERENCES `lancamentos` (`id`),
  CONSTRAINT `ck_liq_valores` CHECK (`valor` > 0 and `juros` >= 0 and `multa` >= 0 and `desconto` >= 0 and `taxa` >= 0 and `valor_movimentado` >= 0),
  CONSTRAINT `ck_liq_sinal` CHECK (`sinal` = 1 and `estorno_de_id` is null or `sinal` = -1 and `estorno_de_id` is not null)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
DROP TABLE IF EXISTS `lancamentos_rateio`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8mb4 */;
CREATE TABLE `lancamentos_rateio` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `lancamento_id` bigint(20) unsigned NOT NULL,
  `centro_custo_id` int(10) unsigned NOT NULL,
  `unidade_id` int(10) unsigned DEFAULT NULL COMMENT 'Filial ou unidade de negócio',
  `percentual` decimal(9,4) NOT NULL,
  `valor` decimal(15,2) NOT NULL,
  PRIMARY KEY (`id`),
  KEY `idx_rat_lanc` (`lancamento_id`),
  KEY `idx_rat_cc` (`centro_custo_id`),
  KEY `idx_rat_unidade` (`unidade_id`),
  CONSTRAINT `fk_rat_cc` FOREIGN KEY (`centro_custo_id`) REFERENCES `centros_custo` (`id`),
  CONSTRAINT `fk_rat_lanc` FOREIGN KEY (`lancamento_id`) REFERENCES `lancamentos` (`id`),
  CONSTRAINT `fk_rat_unidade` FOREIGN KEY (`unidade_id`) REFERENCES `empresas_unidades` (`id`),
  CONSTRAINT `ck_rat_valores` CHECK (`percentual` > 0 and `percentual` <= 100 and `valor` > 0)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
DROP TABLE IF EXISTS `manutencoes`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8mb4 */;
CREATE TABLE `manutencoes` (
  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `bem_id` int(10) unsigned NOT NULL,
  `tipo` enum('PREVENTIVA','CORRETIVA') NOT NULL,
  `descricao` varchar(500) NOT NULL,
  `fornecedor_id` int(10) unsigned DEFAULT NULL,
  `data_inicio` date NOT NULL,
  `data_fim` date DEFAULT NULL,
  `custo` decimal(15,2) NOT NULL DEFAULT 0.00,
  `lancamento_id` bigint(20) unsigned DEFAULT NULL,
  `proxima_preventiva` date DEFAULT NULL,
  `status` enum('ABERTA','CONCLUIDA') NOT NULL DEFAULT 'ABERTA',
  `criado_em` datetime NOT NULL DEFAULT current_timestamp(),
  `criado_por` int(10) unsigned DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `idx_man_bem` (`bem_id`),
  KEY `fk_man_fornecedor` (`fornecedor_id`),
  KEY `fk_man_lanc` (`lancamento_id`),
  CONSTRAINT `fk_man_bem` FOREIGN KEY (`bem_id`) REFERENCES `bens` (`id`),
  CONSTRAINT `fk_man_fornecedor` FOREIGN KEY (`fornecedor_id`) REFERENCES `parceiros` (`id`),
  CONSTRAINT `fk_man_lanc` FOREIGN KEY (`lancamento_id`) REFERENCES `lancamentos` (`id`),
  CONSTRAINT `ck_man_custo` CHECK (`custo` >= 0)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
DROP TABLE IF EXISTS `metas_vendas`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8mb4 */;
CREATE TABLE `metas_vendas` (
  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `empresa_id` int(10) unsigned NOT NULL,
  `vendedor_id` int(10) unsigned DEFAULT NULL COMMENT 'NULL = meta da empresa',
  `ano` smallint(5) unsigned NOT NULL,
  `mes` tinyint(3) unsigned NOT NULL,
  `valor_meta` decimal(15,2) NOT NULL,
  `demo` tinyint(1) NOT NULL DEFAULT 0,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_meta` (`empresa_id`,`vendedor_id`,`ano`,`mes`),
  KEY `fk_meta_vendedor` (`vendedor_id`),
  CONSTRAINT `fk_meta_empresa` FOREIGN KEY (`empresa_id`) REFERENCES `empresas_unidades` (`id`),
  CONSTRAINT `fk_meta_vendedor` FOREIGN KEY (`vendedor_id`) REFERENCES `usuarios` (`id`),
  CONSTRAINT `ck_meta` CHECK (`valor_meta` > 0 and `mes` between 1 and 12)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
DROP TABLE IF EXISTS `migrations`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8mb4 */;
CREATE TABLE `migrations` (
  `name` varchar(190) NOT NULL,
  `applied_at` datetime NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`name`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
DROP TABLE IF EXISTS `nfe_importacoes`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8mb4 */;
CREATE TABLE `nfe_importacoes` (
  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `empresa_id` int(10) unsigned NOT NULL,
  `chave` char(44) NOT NULL,
  `emitente_documento` varchar(14) NOT NULL,
  `emitente_nome` varchar(160) NOT NULL,
  `numero` int(10) unsigned NOT NULL,
  `serie` smallint(5) unsigned NOT NULL,
  `data_emissao` datetime NOT NULL,
  `valor_total` decimal(15,2) NOT NULL,
  `arquivo` varchar(100) NOT NULL COMMENT 'XML guardado em storage/private',
  `status` enum('PENDENTE','IMPORTADA','DESCARTADA') NOT NULL DEFAULT 'PENDENTE',
  `compra_id` bigint(20) unsigned DEFAULT NULL,
  `criado_em` datetime NOT NULL DEFAULT current_timestamp(),
  `criado_por` int(10) unsigned DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_ni_chave` (`empresa_id`,`chave`),
  KEY `fk_ni_compra` (`compra_id`),
  CONSTRAINT `fk_ni_compra` FOREIGN KEY (`compra_id`) REFERENCES `compras` (`id`),
  CONSTRAINT `fk_ni_empresa` FOREIGN KEY (`empresa_id`) REFERENCES `empresas_unidades` (`id`),
  CONSTRAINT `ck_ni_chave` CHECK (`chave` regexp '^[0-9]{44}$')
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
DROP TABLE IF EXISTS `nfes`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8mb4 */;
CREATE TABLE `nfes` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `empresa_id` int(10) unsigned NOT NULL,
  `venda_id` bigint(20) unsigned DEFAULT NULL,
  `operacao` enum('VENDA','REMESSA_INDUSTRIALIZACAO','REMESSA_CONSERTO','RETORNO_INDUSTRIALIZACAO','RETORNO_CONSERTO') NOT NULL DEFAULT 'VENDA',
  `ordem_id` int(10) unsigned DEFAULT NULL,
  `bem_id` int(10) unsigned DEFAULT NULL,
  `retorno_previsto` date DEFAULT NULL,
  `chave_referenciada` char(44) DEFAULT NULL,
  `modelo` tinyint(3) unsigned NOT NULL DEFAULT 55,
  `serie` smallint(5) unsigned NOT NULL,
  `numero` int(10) unsigned NOT NULL,
  `chave` char(44) NOT NULL,
  `codigo_numerico` char(8) DEFAULT NULL COMMENT 'cNF: parte aleatória da chave de acesso',
  `tipo_operacao` tinyint(3) unsigned NOT NULL DEFAULT 1 COMMENT '0 entrada, 1 saída',
  `finalidade` tinyint(3) unsigned NOT NULL DEFAULT 1 COMMENT '1 normal, 2 complementar, 3 ajuste, 4 devolução',
  `natureza_operacao` varchar(60) NOT NULL,
  `consumidor_final` tinyint(1) NOT NULL DEFAULT 0,
  `modalidade_frete` tinyint(3) unsigned NOT NULL DEFAULT 9 COMMENT '0 emitente, 1 destinatário, 2 terceiros, 3/4 próprio, 9 sem frete',
  `transportadora_id` int(10) unsigned DEFAULT NULL,
  `destinatario_id` int(10) unsigned DEFAULT NULL,
  `data_emissao` datetime NOT NULL,
  `ambiente` tinyint(3) unsigned NOT NULL DEFAULT 2 COMMENT '1 produção, 2 homologação',
  `valor_produtos` decimal(15,2) NOT NULL DEFAULT 0.00,
  `valor_desconto` decimal(15,2) NOT NULL DEFAULT 0.00,
  `valor_frete` decimal(15,2) NOT NULL DEFAULT 0.00,
  `valor_outros` decimal(15,2) NOT NULL DEFAULT 0.00,
  `valor_icms` decimal(15,2) NOT NULL DEFAULT 0.00,
  `valor_ipi` decimal(15,2) NOT NULL DEFAULT 0.00,
  `valor_pis` decimal(15,2) NOT NULL DEFAULT 0.00,
  `valor_cofins` decimal(15,2) NOT NULL DEFAULT 0.00,
  `valor_tributos_aprox` decimal(15,2) NOT NULL DEFAULT 0.00,
  `valor_total` decimal(15,2) NOT NULL DEFAULT 0.00,
  `valor_servicos_fora` decimal(15,2) NOT NULL DEFAULT 0.00 COMMENT 'Serviços da venda fora da NF-e (NFS-e municipal)',
  `status` enum('RASCUNHO','ASSINADA','ENVIADA','AUTORIZADA','REJEITADA','CANCELADA','DENEGADA','INUTILIZADA') NOT NULL DEFAULT 'RASCUNHO',
  `protocolo` varchar(20) DEFAULT NULL,
  `cstat` smallint(5) unsigned DEFAULT NULL COMMENT 'Último código de situação devolvido pela SEFAZ',
  `transporte` enum('real','simulado') DEFAULT NULL COMMENT 'simulado = SEFAZ simulada (sem validade fiscal)',
  `autorizada_em` datetime DEFAULT NULL,
  `motivo_rejeicao` varchar(500) DEFAULT NULL,
  `xml_arquivo` varchar(100) DEFAULT NULL COMMENT 'XML gerado/assinado em storage/private',
  `xml_autorizado` varchar(120) DEFAULT NULL COMMENT 'procNFe (NF-e + protocolo) em storage/private',
  `tentativas` smallint(5) unsigned NOT NULL DEFAULT 0,
  `transmitida_em` datetime DEFAULT NULL,
  `informacoes_complementares` text DEFAULT NULL,
  `cancelamento_motivo` varchar(500) DEFAULT NULL,
  `cancelada_em` datetime DEFAULT NULL,
  `email_enviado_em` datetime DEFAULT NULL,
  `email_enviado_para` varchar(190) DEFAULT NULL,
  `criado_em` datetime NOT NULL DEFAULT current_timestamp(),
  `criado_por` int(10) unsigned DEFAULT NULL,
  `atualizado_em` datetime DEFAULT NULL,
  `atualizado_por` int(10) unsigned DEFAULT NULL,
  `versao` int(10) unsigned NOT NULL DEFAULT 1,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_nfe_chave` (`chave`),
  UNIQUE KEY `uq_nfe_numero` (`empresa_id`,`modelo`,`serie`,`numero`,`ambiente`),
  KEY `idx_nfe_venda` (`venda_id`),
  KEY `idx_nfe_data` (`empresa_id`,`data_emissao`),
  KEY `fk_nfe_dest` (`destinatario_id`),
  KEY `idx_nfes_operacao` (`empresa_id`,`operacao`,`status`),
  KEY `idx_nfes_ordem` (`ordem_id`),
  KEY `idx_nfes_bem` (`bem_id`),
  CONSTRAINT `fk_nfe_dest` FOREIGN KEY (`destinatario_id`) REFERENCES `parceiros` (`id`),
  CONSTRAINT `fk_nfe_empresa` FOREIGN KEY (`empresa_id`) REFERENCES `empresas_unidades` (`id`),
  CONSTRAINT `fk_nfe_venda` FOREIGN KEY (`venda_id`) REFERENCES `vendas` (`id`),
  CONSTRAINT `ck_nfe_chave` CHECK (`chave` regexp '^[0-9]{44}$'),
  CONSTRAINT `ck_nfe_cancel` CHECK (`status` <> 'CANCELADA' or char_length(trim(`cancelamento_motivo`)) >= 15)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
DROP TABLE IF EXISTS `nfes_eventos`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8mb4 */;
CREATE TABLE `nfes_eventos` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `empresa_id` int(10) unsigned DEFAULT NULL,
  `nfe_id` bigint(20) unsigned NOT NULL,
  `tipo` enum('CANCELAMENTO','CARTA_CORRECAO') NOT NULL,
  `ambiente` tinyint(3) unsigned DEFAULT NULL,
  `sequencia` tinyint(3) unsigned NOT NULL DEFAULT 1,
  `texto` varchar(1000) NOT NULL,
  `protocolo` varchar(20) DEFAULT NULL,
  `cstat` smallint(5) unsigned DEFAULT NULL,
  `motivo` varchar(500) DEFAULT NULL,
  `registrado_em` datetime DEFAULT NULL,
  `transporte` enum('real','simulado') DEFAULT NULL,
  `xml_arquivo` varchar(100) DEFAULT NULL,
  `criado_em` datetime NOT NULL DEFAULT current_timestamp(),
  `criado_por` int(10) unsigned DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `idx_ne_nfe` (`nfe_id`),
  CONSTRAINT `fk_ne_nfe` FOREIGN KEY (`nfe_id`) REFERENCES `nfes` (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
DROP TABLE IF EXISTS `nfes_inutilizacoes`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8mb4 */;
CREATE TABLE `nfes_inutilizacoes` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `empresa_id` int(10) unsigned NOT NULL,
  `ambiente` tinyint(3) unsigned NOT NULL,
  `modelo` tinyint(3) unsigned NOT NULL DEFAULT 55,
  `serie` smallint(5) unsigned NOT NULL,
  `numero_inicial` int(10) unsigned NOT NULL,
  `numero_final` int(10) unsigned NOT NULL,
  `ano` char(2) NOT NULL,
  `justificativa` varchar(255) NOT NULL,
  `status` enum('HOMOLOGADA','REJEITADA') NOT NULL,
  `cstat` smallint(5) unsigned DEFAULT NULL,
  `motivo` varchar(500) DEFAULT NULL,
  `protocolo` varchar(20) DEFAULT NULL,
  `xml_arquivo` varchar(120) DEFAULT NULL,
  `transporte` enum('real','simulado') NOT NULL,
  `criado_em` datetime NOT NULL DEFAULT current_timestamp(),
  `criado_por` int(10) unsigned DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `idx_inut_faixa` (`empresa_id`,`modelo`,`serie`,`ambiente`,`numero_inicial`,`numero_final`),
  CONSTRAINT `ck_inut_faixa` CHECK (`numero_final` >= `numero_inicial` and `numero_inicial` >= 1)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
DROP TABLE IF EXISTS `nfes_itens`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8mb4 */;
CREATE TABLE `nfes_itens` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `nfe_id` bigint(20) unsigned NOT NULL,
  `numero_item` smallint(5) unsigned NOT NULL,
  `produto_id` int(10) unsigned DEFAULT NULL,
  `codigo` varchar(60) NOT NULL,
  `gtin` varchar(14) DEFAULT NULL,
  `descricao` varchar(120) NOT NULL,
  `ncm` char(8) NOT NULL,
  `cest` char(7) DEFAULT NULL,
  `cfop` char(4) NOT NULL,
  `unidade` varchar(6) NOT NULL,
  `quantidade` decimal(15,3) NOT NULL,
  `valor_unitario` decimal(15,4) NOT NULL,
  `valor_total` decimal(15,2) NOT NULL,
  `valor_desconto` decimal(15,2) NOT NULL DEFAULT 0.00,
  `valor_frete` decimal(15,2) NOT NULL DEFAULT 0.00,
  `valor_outros` decimal(15,2) NOT NULL DEFAULT 0.00,
  `origem` tinyint(3) unsigned NOT NULL DEFAULT 0,
  `icms_cst` varchar(3) NOT NULL,
  `icms_base` decimal(15,2) NOT NULL DEFAULT 0.00,
  `icms_aliquota` decimal(9,4) NOT NULL DEFAULT 0.0000,
  `icms_valor` decimal(15,2) NOT NULL DEFAULT 0.00,
  `pis_cst` char(2) NOT NULL,
  `pis_base` decimal(15,2) NOT NULL DEFAULT 0.00,
  `pis_aliquota` decimal(9,4) NOT NULL DEFAULT 0.0000,
  `pis_valor` decimal(15,2) NOT NULL DEFAULT 0.00,
  `cofins_cst` char(2) NOT NULL,
  `cofins_base` decimal(15,2) NOT NULL DEFAULT 0.00,
  `cofins_aliquota` decimal(9,4) NOT NULL DEFAULT 0.0000,
  `cofins_valor` decimal(15,2) NOT NULL DEFAULT 0.00,
  `ipi_cst` char(2) DEFAULT NULL,
  `ipi_aliquota` decimal(9,4) NOT NULL DEFAULT 0.0000,
  `ipi_valor` decimal(15,2) NOT NULL DEFAULT 0.00,
  PRIMARY KEY (`id`),
  KEY `idx_ni_nfe` (`nfe_id`),
  KEY `fk_nitem_produto` (`produto_id`),
  CONSTRAINT `fk_nitem_nfe` FOREIGN KEY (`nfe_id`) REFERENCES `nfes` (`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_nitem_produto` FOREIGN KEY (`produto_id`) REFERENCES `produtos` (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
DROP TABLE IF EXISTS `nfes_retornos`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8mb4 */;
CREATE TABLE `nfes_retornos` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `empresa_id` int(10) unsigned NOT NULL,
  `nfe_id` bigint(20) unsigned NOT NULL COMMENT 'NF-e de remessa emitida por nós',
  `nfe_item_id` bigint(20) unsigned NOT NULL,
  `data_retorno` date NOT NULL,
  `quantidade` decimal(15,3) NOT NULL,
  `chave_nfe_retorno` char(44) DEFAULT NULL COMMENT 'NF-e de retorno emitida pelo terceiro (5902/5916)',
  `numero_nfe_retorno` varchar(20) DEFAULT NULL,
  `observacao` varchar(500) DEFAULT NULL,
  `criado_em` datetime NOT NULL DEFAULT current_timestamp(),
  `criado_por` int(10) unsigned DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `idx_ret_nfe` (`nfe_id`),
  KEY `fk_ret_item` (`nfe_item_id`),
  CONSTRAINT `fk_ret_item` FOREIGN KEY (`nfe_item_id`) REFERENCES `nfes_itens` (`id`),
  CONSTRAINT `fk_ret_nfe` FOREIGN KEY (`nfe_id`) REFERENCES `nfes` (`id`),
  CONSTRAINT `ck_ret_qtd` CHECK (`quantidade` > 0)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
DROP TABLE IF EXISTS `nfes_transmissoes`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8mb4 */;
CREATE TABLE `nfes_transmissoes` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `empresa_id` int(10) unsigned NOT NULL,
  `nfe_id` bigint(20) unsigned DEFAULT NULL,
  `servico` enum('AUTORIZACAO','CONSULTA','CANCELAMENTO','CARTA_CORRECAO','INUTILIZACAO','STATUS') NOT NULL,
  `ambiente` tinyint(3) unsigned NOT NULL,
  `transporte` enum('real','simulado') NOT NULL,
  `chave` char(44) DEFAULT NULL,
  `sucesso` tinyint(1) NOT NULL DEFAULT 0,
  `cstat` smallint(5) unsigned DEFAULT NULL,
  `motivo` varchar(500) DEFAULT NULL,
  `protocolo` varchar(20) DEFAULT NULL,
  `duracao_ms` int(10) unsigned DEFAULT NULL,
  `criado_em` datetime NOT NULL DEFAULT current_timestamp(),
  `criado_por` int(10) unsigned DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `idx_nt_nfe` (`nfe_id`,`id`),
  KEY `idx_nt_empresa` (`empresa_id`,`criado_em`),
  CONSTRAINT `fk_nt_empresa` FOREIGN KEY (`empresa_id`) REFERENCES `empresas_unidades` (`id`),
  CONSTRAINT `fk_nt_nfe` FOREIGN KEY (`nfe_id`) REFERENCES `nfes` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
DROP TABLE IF EXISTS `notificacoes`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8mb4 */;
CREATE TABLE `notificacoes` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `usuario_id` int(10) unsigned NOT NULL,
  `empresa_id` int(10) unsigned DEFAULT NULL,
  `tipo` varchar(40) NOT NULL,
  `titulo` varchar(200) NOT NULL,
  `mensagem` varchar(500) DEFAULT NULL,
  `link` varchar(255) DEFAULT NULL,
  `chave` varchar(120) DEFAULT NULL COMMENT 'Evita notificações duplicadas do mesmo evento',
  `lida_em` datetime DEFAULT NULL,
  `criado_em` datetime NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_notif_chave` (`usuario_id`,`chave`),
  KEY `idx_notif_usuario` (`usuario_id`,`lida_em`,`criado_em`),
  CONSTRAINT `fk_notif_usuario` FOREIGN KEY (`usuario_id`) REFERENCES `usuarios` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
DROP TABLE IF EXISTS `oportunidades`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8mb4 */;
CREATE TABLE `oportunidades` (
  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `empresa_id` int(10) unsigned NOT NULL,
  `titulo` varchar(160) NOT NULL,
  `parceiro_id` int(10) unsigned DEFAULT NULL,
  `contato_nome` varchar(120) DEFAULT NULL,
  `contato_telefone` varchar(20) DEFAULT NULL,
  `contato_email` varchar(190) DEFAULT NULL,
  `responsavel_id` int(10) unsigned DEFAULT NULL,
  `etapa_id` int(10) unsigned NOT NULL,
  `etapa_desde` datetime DEFAULT NULL COMMENT 'Quando entrou na etapa atual',
  `valor_estimado` decimal(15,2) NOT NULL DEFAULT 0.00,
  `previsao_fechamento` date DEFAULT NULL,
  `origem` varchar(40) DEFAULT NULL,
  `rfq_referencia` varchar(60) DEFAULT NULL COMMENT 'Nº da RFQ / cotação do cliente',
  `rfq_peca` varchar(160) DEFAULT NULL COMMENT 'Peça ou produto do cliente',
  `rfq_material` varchar(80) DEFAULT NULL COMMENT 'Material da peça (ex.: PP, ABS, aço SAE 1020)',
  `rfq_cavidades` smallint(5) unsigned DEFAULT NULL COMMENT 'Número de cavidades do molde',
  `rfq_volume_anual` int(10) unsigned DEFAULT NULL COMMENT 'Volume anual estimado de peças',
  `rfq_prazo_desejado` date DEFAULT NULL COMMENT 'Prazo desejado pelo cliente para a entrega',
  `status` enum('ABERTA','GANHA','PERDIDA') NOT NULL DEFAULT 'ABERTA',
  `motivo_perda` varchar(255) DEFAULT NULL,
  `motivo_perda_tipo` varchar(60) DEFAULT NULL COMMENT 'Categoria do motivo de perda (lista fixa)',
  `venda_id` bigint(20) unsigned DEFAULT NULL,
  `ordem` int(11) NOT NULL DEFAULT 0,
  `observacoes` text DEFAULT NULL,
  `fechada_em` datetime DEFAULT NULL,
  `demo` tinyint(1) NOT NULL DEFAULT 0,
  `criado_em` datetime NOT NULL DEFAULT current_timestamp(),
  `criado_por` int(10) unsigned DEFAULT NULL,
  `atualizado_em` datetime DEFAULT NULL,
  `atualizado_por` int(10) unsigned DEFAULT NULL,
  `versao` int(10) unsigned NOT NULL DEFAULT 1,
  PRIMARY KEY (`id`),
  KEY `idx_opo_funil` (`empresa_id`,`status`,`etapa_id`,`ordem`),
  KEY `idx_opo_resp` (`responsavel_id`),
  KEY `fk_opo_parceiro` (`parceiro_id`),
  KEY `fk_opo_etapa` (`etapa_id`),
  KEY `fk_opo_venda` (`venda_id`),
  CONSTRAINT `fk_opo_empresa` FOREIGN KEY (`empresa_id`) REFERENCES `empresas_unidades` (`id`),
  CONSTRAINT `fk_opo_etapa` FOREIGN KEY (`etapa_id`) REFERENCES `crm_etapas` (`id`),
  CONSTRAINT `fk_opo_parceiro` FOREIGN KEY (`parceiro_id`) REFERENCES `parceiros` (`id`),
  CONSTRAINT `fk_opo_resp` FOREIGN KEY (`responsavel_id`) REFERENCES `usuarios` (`id`),
  CONSTRAINT `fk_opo_venda` FOREIGN KEY (`venda_id`) REFERENCES `vendas` (`id`),
  CONSTRAINT `ck_opo_valor` CHECK (`valor_estimado` >= 0)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
DROP TABLE IF EXISTS `orcamento_politicas`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8mb4 */;
CREATE TABLE `orcamento_politicas` (
  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `empresa_id` int(10) unsigned NOT NULL,
  `plano_conta_id` int(10) unsigned DEFAULT NULL COMMENT 'NULL = todas as contas',
  `centro_custo_id` int(10) unsigned DEFAULT NULL COMMENT 'NULL = todos os centros',
  `politica` enum('ALERTA','BLOQUEIO') NOT NULL DEFAULT 'ALERTA',
  `tolerancia_percentual` decimal(9,4) NOT NULL DEFAULT 0.0000,
  `criado_em` datetime NOT NULL DEFAULT current_timestamp(),
  `criado_por` int(10) unsigned DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_op` (`empresa_id`,`plano_conta_id`,`centro_custo_id`),
  KEY `fk_op_plano` (`plano_conta_id`),
  KEY `fk_op_cc` (`centro_custo_id`),
  CONSTRAINT `fk_op_cc` FOREIGN KEY (`centro_custo_id`) REFERENCES `centros_custo` (`id`),
  CONSTRAINT `fk_op_empresa` FOREIGN KEY (`empresa_id`) REFERENCES `empresas_unidades` (`id`),
  CONSTRAINT `fk_op_plano` FOREIGN KEY (`plano_conta_id`) REFERENCES `plano_contas` (`id`),
  CONSTRAINT `ck_op_tol` CHECK (`tolerancia_percentual` between 0 and 1000)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
DROP TABLE IF EXISTS `orcamentos`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8mb4 */;
CREATE TABLE `orcamentos` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `versao_id` int(10) unsigned NOT NULL,
  `ano` smallint(5) unsigned NOT NULL,
  `mes` tinyint(3) unsigned NOT NULL,
  `plano_conta_id` int(10) unsigned NOT NULL,
  `centro_custo_id` int(10) unsigned NOT NULL,
  `valor_previsto` decimal(15,2) NOT NULL DEFAULT 0.00,
  `observacao` varchar(255) DEFAULT NULL,
  `atualizado_em` datetime DEFAULT NULL,
  `atualizado_por` int(10) unsigned DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_orc` (`versao_id`,`mes`,`plano_conta_id`,`centro_custo_id`),
  KEY `idx_orc_conta` (`plano_conta_id`,`ano`,`mes`),
  KEY `idx_orc_cc` (`centro_custo_id`,`ano`,`mes`),
  CONSTRAINT `fk_orc_cc` FOREIGN KEY (`centro_custo_id`) REFERENCES `centros_custo` (`id`),
  CONSTRAINT `fk_orc_plano` FOREIGN KEY (`plano_conta_id`) REFERENCES `plano_contas` (`id`),
  CONSTRAINT `fk_orc_versao` FOREIGN KEY (`versao_id`) REFERENCES `orcamentos_versoes` (`id`) ON DELETE CASCADE,
  CONSTRAINT `ck_orc_mes` CHECK (`mes` between 1 and 12),
  CONSTRAINT `ck_orc_valor` CHECK (`valor_previsto` >= 0)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
DROP TABLE IF EXISTS `orcamentos_versoes`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8mb4 */;
CREATE TABLE `orcamentos_versoes` (
  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `empresa_id` int(10) unsigned NOT NULL COMMENT 'Matriz',
  `ano` smallint(5) unsigned NOT NULL,
  `nome` varchar(80) NOT NULL,
  `status` enum('RASCUNHO','APROVADO','ENCERRADO') NOT NULL DEFAULT 'RASCUNHO',
  `vigente` tinyint(1) NOT NULL DEFAULT 0 COMMENT 'Versão usada para alertas e bloqueios',
  `observacoes` varchar(500) DEFAULT NULL,
  `aprovado_por` int(10) unsigned DEFAULT NULL,
  `aprovado_em` datetime DEFAULT NULL,
  `criado_em` datetime NOT NULL DEFAULT current_timestamp(),
  `criado_por` int(10) unsigned DEFAULT NULL,
  `atualizado_em` datetime DEFAULT NULL,
  `atualizado_por` int(10) unsigned DEFAULT NULL,
  `versao` int(10) unsigned NOT NULL DEFAULT 1,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_ov_nome` (`empresa_id`,`ano`,`nome`),
  CONSTRAINT `fk_ov_empresa` FOREIGN KEY (`empresa_id`) REFERENCES `empresas_unidades` (`id`),
  CONSTRAINT `ck_ov_ano` CHECK (`ano` between 2000 and 2100)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
DROP TABLE IF EXISTS `parceiros`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8mb4 */;
CREATE TABLE `parceiros` (
  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `tipo_pessoa` enum('F','J','E') NOT NULL DEFAULT 'J' COMMENT 'F física, J jurídica, E estrangeiro',
  `nome` varchar(160) NOT NULL COMMENT 'Nome ou razão social',
  `fantasia` varchar(120) DEFAULT NULL,
  `documento` varchar(14) DEFAULT NULL COMMENT 'CPF ou CNPJ (só dígitos)',
  `ie` varchar(20) DEFAULT NULL,
  `ie_indicador` tinyint(3) unsigned NOT NULL DEFAULT 9 COMMENT '1 contribuinte, 2 isento, 9 não contribuinte',
  `im` varchar(20) DEFAULT NULL,
  `email` varchar(190) DEFAULT NULL,
  `email_nfe` varchar(190) DEFAULT NULL,
  `telefone` varchar(20) DEFAULT NULL,
  `celular` varchar(20) DEFAULT NULL,
  `cep` char(8) DEFAULT NULL,
  `logradouro` varchar(160) DEFAULT NULL,
  `numero` varchar(20) DEFAULT NULL,
  `complemento` varchar(80) DEFAULT NULL,
  `bairro` varchar(80) DEFAULT NULL,
  `cidade` varchar(80) DEFAULT NULL,
  `uf` char(2) DEFAULT NULL,
  `codigo_municipio` char(7) DEFAULT NULL,
  `cliente` tinyint(1) NOT NULL DEFAULT 0,
  `fornecedor` tinyint(1) NOT NULL DEFAULT 0,
  `transportadora` tinyint(1) NOT NULL DEFAULT 0,
  `vendedor_id` int(10) unsigned DEFAULT NULL,
  `tabela_preco_id` int(10) unsigned DEFAULT NULL,
  `forma_pagamento_id` int(10) unsigned DEFAULT NULL,
  `prazo_padrao_dias` smallint(5) unsigned DEFAULT NULL,
  `limite_credito` decimal(15,2) DEFAULT NULL,
  `nascimento` date DEFAULT NULL,
  `origem` varchar(40) DEFAULT NULL COMMENT 'Como conheceu: indicação, Instagram...',
  `tags` varchar(255) DEFAULT NULL,
  `observacoes` text DEFAULT NULL,
  `demo` tinyint(1) NOT NULL DEFAULT 0,
  `ativo` tinyint(1) NOT NULL DEFAULT 1,
  `motivo_inativacao` varchar(500) DEFAULT NULL,
  `inativado_em` datetime DEFAULT NULL,
  `inativado_por` int(10) unsigned DEFAULT NULL,
  `criado_em` datetime NOT NULL DEFAULT current_timestamp(),
  `criado_por` int(10) unsigned DEFAULT NULL,
  `atualizado_em` datetime DEFAULT NULL,
  `atualizado_por` int(10) unsigned DEFAULT NULL,
  `versao` int(10) unsigned NOT NULL DEFAULT 1,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_parceiros_documento` (`documento`),
  KEY `idx_parceiros_nome` (`nome`),
  KEY `idx_parceiros_papel` (`cliente`,`fornecedor`,`ativo`),
  KEY `idx_parceiros_vendedor` (`vendedor_id`),
  KEY `fk_parceiros_fp` (`forma_pagamento_id`),
  KEY `fk_parceiros_tp` (`tabela_preco_id`),
  CONSTRAINT `fk_parceiros_fp` FOREIGN KEY (`forma_pagamento_id`) REFERENCES `formas_pagamento` (`id`),
  CONSTRAINT `fk_parceiros_tp` FOREIGN KEY (`tabela_preco_id`) REFERENCES `tabelas_preco` (`id`),
  CONSTRAINT `fk_parceiros_vendedor` FOREIGN KEY (`vendedor_id`) REFERENCES `usuarios` (`id`),
  CONSTRAINT `ck_parceiros_doc` CHECK (`documento` is null or `documento` regexp '^([0-9]{11}|[0-9]{14})$'),
  CONSTRAINT `ck_parceiros_ie` CHECK (`ie_indicador` in (1,2,9)),
  CONSTRAINT `ck_parceiros_limite` CHECK (`limite_credito` is null or `limite_credito` >= 0),
  CONSTRAINT `ck_parceiros_inativacao` CHECK (`ativo` = 1 and `motivo_inativacao` is null or `ativo` = 0 and char_length(trim(`motivo_inativacao`)) >= 10)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
DROP TABLE IF EXISTS `parceiros_contatos`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8mb4 */;
CREATE TABLE `parceiros_contatos` (
  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `parceiro_id` int(10) unsigned NOT NULL,
  `nome` varchar(120) NOT NULL,
  `cargo` varchar(80) DEFAULT NULL,
  `email` varchar(190) DEFAULT NULL,
  `telefone` varchar(20) DEFAULT NULL,
  `principal` tinyint(1) NOT NULL DEFAULT 0,
  PRIMARY KEY (`id`),
  KEY `idx_pc_parceiro` (`parceiro_id`),
  CONSTRAINT `fk_pc_parceiro` FOREIGN KEY (`parceiro_id`) REFERENCES `parceiros` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
DROP TABLE IF EXISTS `perfis`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8mb4 */;
CREATE TABLE `perfis` (
  `codigo` varchar(40) NOT NULL,
  `nome` varchar(80) NOT NULL,
  `descricao` varchar(255) DEFAULT NULL,
  `permissoes` mediumtext NOT NULL,
  `sistema` tinyint(1) NOT NULL DEFAULT 0,
  `criado_em` datetime NOT NULL DEFAULT current_timestamp(),
  `criado_por` int(10) unsigned DEFAULT NULL,
  `atualizado_em` datetime DEFAULT NULL,
  `atualizado_por` int(10) unsigned DEFAULT NULL,
  `versao` int(10) unsigned NOT NULL DEFAULT 1,
  PRIMARY KEY (`codigo`),
  CONSTRAINT `ck_perfis_json` CHECK (json_valid(`permissoes`)),
  CONSTRAINT `ck_perfis_codigo` CHECK (`codigo` regexp '^[A-Z][A-Z0-9_]{1,39}$')
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
DROP TABLE IF EXISTS `plano_contas`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8mb4 */;
CREATE TABLE `plano_contas` (
  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `empresa_id` int(10) unsigned NOT NULL COMMENT 'Matriz dona do plano',
  `parent_id` int(10) unsigned DEFAULT NULL,
  `codigo` varchar(20) NOT NULL,
  `nome` varchar(120) NOT NULL,
  `tipo` enum('RECEITA','DEDUCAO','CUSTO_VARIAVEL','DESPESA_VARIAVEL','DESPESA_FIXA','DEPRECIACAO','RECEITA_FINANCEIRA','DESPESA_FINANCEIRA','IMPOSTO_LUCRO','INVESTIMENTO','NAO_OPERACIONAL','PATRIMONIAL') NOT NULL,
  `analitica` tinyint(1) NOT NULL DEFAULT 1 COMMENT 'Somente contas analíticas recebem lançamentos',
  `papel` varchar(40) DEFAULT NULL COMMENT 'Função automática da conta (cmv, receita_vendas, clientes...) usada pelos módulos',
  `dfc_grupo` enum('OPERACIONAL','INVESTIMENTO','FINANCIAMENTO') NOT NULL DEFAULT 'OPERACIONAL' COMMENT 'Atividade na DFC',
  `descricao` varchar(255) DEFAULT NULL,
  `ativo` tinyint(1) NOT NULL DEFAULT 1,
  `motivo_inativacao` varchar(500) DEFAULT NULL,
  `inativado_em` datetime DEFAULT NULL,
  `inativado_por` int(10) unsigned DEFAULT NULL,
  `criado_em` datetime NOT NULL DEFAULT current_timestamp(),
  `criado_por` int(10) unsigned DEFAULT NULL,
  `atualizado_em` datetime DEFAULT NULL,
  `atualizado_por` int(10) unsigned DEFAULT NULL,
  `versao` int(10) unsigned NOT NULL DEFAULT 1,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_pc_codigo` (`empresa_id`,`codigo`),
  UNIQUE KEY `uq_pc_papel` (`empresa_id`,`papel`),
  KEY `idx_pc_parent` (`parent_id`),
  KEY `idx_pc_tipo` (`empresa_id`,`tipo`),
  CONSTRAINT `fk_pc_empresa` FOREIGN KEY (`empresa_id`) REFERENCES `empresas_unidades` (`id`),
  CONSTRAINT `fk_pc_parent` FOREIGN KEY (`parent_id`) REFERENCES `plano_contas` (`id`),
  CONSTRAINT `ck_pc_codigo` CHECK (`codigo` regexp '^[0-9]+(\\.[0-9]+)*$'),
  CONSTRAINT `ck_pc_inativacao` CHECK (`ativo` = 1 and `motivo_inativacao` is null or `ativo` = 0 and char_length(trim(`motivo_inativacao`)) >= 10)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
DROP TABLE IF EXISTS `producao_apontamentos`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8mb4 */;
CREATE TABLE `producao_apontamentos` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `empresa_id` int(10) unsigned NOT NULL,
  `ordem_id` bigint(20) unsigned NOT NULL,
  `etapa_id` bigint(20) unsigned NOT NULL,
  `recurso_id` int(10) unsigned NOT NULL,
  `colaborador_id` int(10) unsigned NOT NULL,
  `usuario_id` int(10) unsigned DEFAULT NULL,
  `inicio` datetime NOT NULL,
  `fim` datetime DEFAULT NULL COMMENT 'NULL = cronômetro rodando',
  `minutos` int(10) unsigned DEFAULT NULL,
  `tipo` enum('PRODUCAO','SETUP','RETRABALHO') NOT NULL DEFAULT 'PRODUCAO',
  `custo_hora` decimal(15,2) NOT NULL DEFAULT 0.00 COMMENT 'Cópia do custo-hora no início',
  `custo` decimal(15,2) NOT NULL DEFAULT 0.00,
  `observacao` varchar(255) DEFAULT NULL,
  `estornado` tinyint(1) NOT NULL DEFAULT 0,
  `motivo_estorno` varchar(500) DEFAULT NULL,
  `estornado_em` datetime DEFAULT NULL,
  `estornado_por` int(10) unsigned DEFAULT NULL,
  `demo` tinyint(1) NOT NULL DEFAULT 0,
  `criado_em` datetime NOT NULL DEFAULT current_timestamp(),
  `criado_por` int(10) unsigned DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `idx_pap_ordem` (`ordem_id`),
  KEY `idx_pap_etapa` (`etapa_id`),
  KEY `idx_pap_recurso` (`recurso_id`,`inicio`),
  KEY `idx_pap_colab` (`colaborador_id`,`inicio`),
  CONSTRAINT `fk_pap_colab` FOREIGN KEY (`colaborador_id`) REFERENCES `colaboradores` (`id`),
  CONSTRAINT `fk_pap_etapa` FOREIGN KEY (`etapa_id`) REFERENCES `producao_ordens_etapas` (`id`),
  CONSTRAINT `fk_pap_ordem` FOREIGN KEY (`ordem_id`) REFERENCES `producao_ordens` (`id`),
  CONSTRAINT `fk_pap_recurso` FOREIGN KEY (`recurso_id`) REFERENCES `producao_recursos` (`id`),
  CONSTRAINT `ck_pap_tempo` CHECK (`fim` is null or `fim` > `inicio`),
  CONSTRAINT `ck_pap_estorno` CHECK (`estornado` = 0 or char_length(trim(`motivo_estorno`)) >= 10)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
DROP TABLE IF EXISTS `producao_ordens`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8mb4 */;
CREATE TABLE `producao_ordens` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `empresa_id` int(10) unsigned NOT NULL,
  `numero` int(10) unsigned NOT NULL,
  `venda_id` bigint(20) unsigned DEFAULT NULL,
  `venda_item_id` bigint(20) unsigned DEFAULT NULL,
  `cliente_id` int(10) unsigned DEFAULT NULL,
  `produto_id` int(10) unsigned DEFAULT NULL,
  `descricao` varchar(200) NOT NULL,
  `quantidade` decimal(15,3) NOT NULL DEFAULT 1.000,
  `prioridade` enum('BAIXA','NORMAL','ALTA','URGENTE') NOT NULL DEFAULT 'NORMAL',
  `status` enum('PLANEJADA','LIBERADA','EM_PRODUCAO','PAUSADA','EM_TRY_OUT','CONCLUIDA','CANCELADA') NOT NULL DEFAULT 'PLANEJADA',
  `roteiro_id` int(10) unsigned DEFAULT NULL,
  `data_abertura` date NOT NULL,
  `prazo_entrega` date DEFAULT NULL,
  `concluida_em` datetime DEFAULT NULL,
  `responsavel_id` int(10) unsigned DEFAULT NULL,
  `orcado_minutos` int(10) unsigned NOT NULL DEFAULT 0,
  `orcado_horas_valor` decimal(15,2) NOT NULL DEFAULT 0.00,
  `orcado_material` decimal(15,2) NOT NULL DEFAULT 0.00,
  `orcado_terceiros` decimal(15,2) NOT NULL DEFAULT 0.00,
  `valor_venda` decimal(15,2) DEFAULT NULL,
  `motivo_pausa` varchar(500) DEFAULT NULL,
  `motivo_cancelamento` varchar(500) DEFAULT NULL,
  `justificativa_conclusao` varchar(500) DEFAULT NULL,
  `observacoes` text DEFAULT NULL,
  `demo` tinyint(1) NOT NULL DEFAULT 0,
  `criado_em` datetime NOT NULL DEFAULT current_timestamp(),
  `criado_por` int(10) unsigned DEFAULT NULL,
  `atualizado_em` datetime DEFAULT NULL,
  `atualizado_por` int(10) unsigned DEFAULT NULL,
  `versao` int(10) unsigned NOT NULL DEFAULT 1,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_pord_numero` (`empresa_id`,`numero`),
  KEY `idx_pord_status` (`empresa_id`,`status`,`prazo_entrega`),
  KEY `idx_pord_item` (`venda_item_id`),
  KEY `idx_pord_venda` (`venda_id`),
  KEY `idx_pord_cliente` (`cliente_id`),
  KEY `fk_pord_produto` (`produto_id`),
  KEY `fk_pord_roteiro` (`roteiro_id`),
  CONSTRAINT `fk_pord_cliente` FOREIGN KEY (`cliente_id`) REFERENCES `parceiros` (`id`),
  CONSTRAINT `fk_pord_empresa` FOREIGN KEY (`empresa_id`) REFERENCES `empresas_unidades` (`id`),
  CONSTRAINT `fk_pord_item` FOREIGN KEY (`venda_item_id`) REFERENCES `vendas_itens` (`id`),
  CONSTRAINT `fk_pord_produto` FOREIGN KEY (`produto_id`) REFERENCES `produtos` (`id`),
  CONSTRAINT `fk_pord_roteiro` FOREIGN KEY (`roteiro_id`) REFERENCES `producao_roteiros` (`id`),
  CONSTRAINT `fk_pord_venda` FOREIGN KEY (`venda_id`) REFERENCES `vendas` (`id`),
  CONSTRAINT `ck_pord_qtd` CHECK (`quantidade` > 0),
  CONSTRAINT `ck_pord_cancel` CHECK (`status` <> 'CANCELADA' or char_length(trim(`motivo_cancelamento`)) >= 10)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
DROP TABLE IF EXISTS `producao_ordens_etapas`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8mb4 */;
CREATE TABLE `producao_ordens_etapas` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `ordem_id` bigint(20) unsigned NOT NULL,
  `sequencia` smallint(5) unsigned NOT NULL,
  `operacao` varchar(100) NOT NULL,
  `recurso_id` int(10) unsigned DEFAULT NULL,
  `minutos_previstos` int(10) unsigned NOT NULL DEFAULT 0,
  `valor_terceiro` decimal(15,2) NOT NULL DEFAULT 0.00 COMMENT 'Orçado de serviço de terceiro (recurso TERCEIRO)',
  `inicio_prog` date DEFAULT NULL,
  `fim_prog` date DEFAULT NULL,
  `status` enum('PENDENTE','EM_ANDAMENTO','CONCLUIDA') NOT NULL DEFAULT 'PENDENTE',
  `concluida_em` datetime DEFAULT NULL,
  `versao` int(10) unsigned NOT NULL DEFAULT 1,
  PRIMARY KEY (`id`),
  KEY `idx_poet_ordem` (`ordem_id`,`sequencia`),
  KEY `idx_poet_recurso` (`recurso_id`,`inicio_prog`),
  CONSTRAINT `fk_poet_ordem` FOREIGN KEY (`ordem_id`) REFERENCES `producao_ordens` (`id`),
  CONSTRAINT `fk_poet_recurso` FOREIGN KEY (`recurso_id`) REFERENCES `producao_recursos` (`id`),
  CONSTRAINT `ck_poet_prog` CHECK (`fim_prog` is null or `inicio_prog` is null or `fim_prog` >= `inicio_prog`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
DROP TABLE IF EXISTS `producao_ordens_materiais`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8mb4 */;
CREATE TABLE `producao_ordens_materiais` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `ordem_id` bigint(20) unsigned NOT NULL,
  `produto_id` int(10) unsigned NOT NULL,
  `quantidade` decimal(15,3) NOT NULL,
  `custo_unitario` decimal(15,4) NOT NULL DEFAULT 0.0000 COMMENT 'Custo médio na data do planejamento',
  PRIMARY KEY (`id`),
  KEY `idx_pomt_ordem` (`ordem_id`),
  KEY `fk_pomt_produto` (`produto_id`),
  CONSTRAINT `fk_pomt_ordem` FOREIGN KEY (`ordem_id`) REFERENCES `producao_ordens` (`id`),
  CONSTRAINT `fk_pomt_produto` FOREIGN KEY (`produto_id`) REFERENCES `produtos` (`id`),
  CONSTRAINT `ck_pomt_qtd` CHECK (`quantidade` > 0)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
DROP TABLE IF EXISTS `producao_recursos`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8mb4 */;
CREATE TABLE `producao_recursos` (
  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `empresa_id` int(10) unsigned NOT NULL,
  `codigo` varchar(30) NOT NULL,
  `nome` varchar(120) NOT NULL,
  `tipo` enum('MAQUINA','POSTO','TERCEIRO') NOT NULL DEFAULT 'MAQUINA',
  `centro_custo_id` int(10) unsigned DEFAULT NULL,
  `bem_id` int(10) unsigned DEFAULT NULL COMMENT 'Máquina do patrimônio (status EM_MANUTENCAO = indisponível)',
  `fornecedor_id` int(10) unsigned DEFAULT NULL COMMENT 'Terceiro habitual (tratamento térmico etc.)',
  `custo_hora` decimal(15,2) NOT NULL DEFAULT 0.00,
  `custo_hora_origem` enum('MANUAL','CALCULADO') NOT NULL DEFAULT 'MANUAL',
  `capacidade_min_dia` smallint(5) unsigned NOT NULL DEFAULT 480,
  `dias_trabalho` varchar(7) NOT NULL DEFAULT '12345' COMMENT '1=segunda ... 7=domingo',
  `observacoes` text DEFAULT NULL,
  `ativo` tinyint(1) NOT NULL DEFAULT 1,
  `motivo_inativacao` varchar(500) DEFAULT NULL,
  `inativado_em` datetime DEFAULT NULL,
  `inativado_por` int(10) unsigned DEFAULT NULL,
  `demo` tinyint(1) NOT NULL DEFAULT 0,
  `criado_em` datetime NOT NULL DEFAULT current_timestamp(),
  `criado_por` int(10) unsigned DEFAULT NULL,
  `atualizado_em` datetime DEFAULT NULL,
  `atualizado_por` int(10) unsigned DEFAULT NULL,
  `versao` int(10) unsigned NOT NULL DEFAULT 1,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_prec_codigo` (`empresa_id`,`codigo`),
  KEY `idx_prec_cc` (`centro_custo_id`),
  KEY `idx_prec_bem` (`bem_id`),
  KEY `fk_prec_forn` (`fornecedor_id`),
  CONSTRAINT `fk_prec_bem` FOREIGN KEY (`bem_id`) REFERENCES `bens` (`id`),
  CONSTRAINT `fk_prec_cc` FOREIGN KEY (`centro_custo_id`) REFERENCES `centros_custo` (`id`),
  CONSTRAINT `fk_prec_empresa` FOREIGN KEY (`empresa_id`) REFERENCES `empresas_unidades` (`id`),
  CONSTRAINT `fk_prec_forn` FOREIGN KEY (`fornecedor_id`) REFERENCES `parceiros` (`id`),
  CONSTRAINT `ck_prec_valores` CHECK (`custo_hora` >= 0 and `capacidade_min_dia` between 1 and 1440),
  CONSTRAINT `ck_prec_inativacao` CHECK (`ativo` = 1 and `motivo_inativacao` is null or `ativo` = 0 and char_length(trim(`motivo_inativacao`)) >= 10)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
DROP TABLE IF EXISTS `producao_requisicoes`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8mb4 */;
CREATE TABLE `producao_requisicoes` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `empresa_id` int(10) unsigned NOT NULL,
  `ordem_id` bigint(20) unsigned NOT NULL,
  `etapa_id` bigint(20) unsigned DEFAULT NULL,
  `produto_id` int(10) unsigned NOT NULL,
  `deposito_id` int(10) unsigned NOT NULL,
  `centro_custo_id` int(10) unsigned NOT NULL,
  `data` date NOT NULL,
  `quantidade` decimal(15,3) NOT NULL,
  `custo` decimal(15,2) NOT NULL DEFAULT 0.00 COMMENT 'Custo da saída do estoque (custo médio)',
  `classificacao` enum('MATERIA_PRIMA','INSUMO') NOT NULL DEFAULT 'MATERIA_PRIMA',
  `estoque_movimento_id` bigint(20) unsigned DEFAULT NULL,
  `estorno_movimento_id` bigint(20) unsigned DEFAULT NULL,
  `titulo_id` bigint(20) unsigned DEFAULT NULL COMMENT 'Provisão de consumo',
  `observacao` varchar(255) DEFAULT NULL,
  `estornado` tinyint(1) NOT NULL DEFAULT 0,
  `motivo_estorno` varchar(500) DEFAULT NULL,
  `estornado_em` datetime DEFAULT NULL,
  `estornado_por` int(10) unsigned DEFAULT NULL,
  `demo` tinyint(1) NOT NULL DEFAULT 0,
  `criado_em` datetime NOT NULL DEFAULT current_timestamp(),
  `criado_por` int(10) unsigned DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `idx_preq_ordem` (`ordem_id`),
  KEY `fk_preq_etapa` (`etapa_id`),
  KEY `fk_preq_produto` (`produto_id`),
  KEY `fk_preq_deposito` (`deposito_id`),
  KEY `fk_preq_cc` (`centro_custo_id`),
  CONSTRAINT `fk_preq_cc` FOREIGN KEY (`centro_custo_id`) REFERENCES `centros_custo` (`id`),
  CONSTRAINT `fk_preq_deposito` FOREIGN KEY (`deposito_id`) REFERENCES `depositos` (`id`),
  CONSTRAINT `fk_preq_etapa` FOREIGN KEY (`etapa_id`) REFERENCES `producao_ordens_etapas` (`id`),
  CONSTRAINT `fk_preq_ordem` FOREIGN KEY (`ordem_id`) REFERENCES `producao_ordens` (`id`),
  CONSTRAINT `fk_preq_produto` FOREIGN KEY (`produto_id`) REFERENCES `produtos` (`id`),
  CONSTRAINT `ck_preq_qtd` CHECK (`quantidade` > 0),
  CONSTRAINT `ck_preq_estorno` CHECK (`estornado` = 0 or char_length(trim(`motivo_estorno`)) >= 10)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
DROP TABLE IF EXISTS `producao_roteiros`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8mb4 */;
CREATE TABLE `producao_roteiros` (
  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `empresa_id` int(10) unsigned NOT NULL,
  `nome` varchar(100) NOT NULL,
  `descricao` varchar(255) DEFAULT NULL,
  `ativo` tinyint(1) NOT NULL DEFAULT 1,
  `demo` tinyint(1) NOT NULL DEFAULT 0,
  `criado_em` datetime NOT NULL DEFAULT current_timestamp(),
  `criado_por` int(10) unsigned DEFAULT NULL,
  `atualizado_em` datetime DEFAULT NULL,
  `atualizado_por` int(10) unsigned DEFAULT NULL,
  `versao` int(10) unsigned NOT NULL DEFAULT 1,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_prot_nome` (`empresa_id`,`nome`),
  CONSTRAINT `fk_prot_empresa` FOREIGN KEY (`empresa_id`) REFERENCES `empresas_unidades` (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
DROP TABLE IF EXISTS `producao_roteiros_etapas`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8mb4 */;
CREATE TABLE `producao_roteiros_etapas` (
  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `roteiro_id` int(10) unsigned NOT NULL,
  `sequencia` smallint(5) unsigned NOT NULL,
  `operacao` varchar(100) NOT NULL,
  `centro_custo_id` int(10) unsigned DEFAULT NULL COMMENT 'Escolhe o primeiro recurso ativo do centro ao gerar a OP',
  `recurso_id` int(10) unsigned DEFAULT NULL,
  `terceiro` tinyint(1) NOT NULL DEFAULT 0,
  `minutos` int(10) unsigned NOT NULL DEFAULT 0,
  PRIMARY KEY (`id`),
  KEY `idx_pret_roteiro` (`roteiro_id`,`sequencia`),
  KEY `fk_pret_cc` (`centro_custo_id`),
  KEY `fk_pret_recurso` (`recurso_id`),
  CONSTRAINT `fk_pret_cc` FOREIGN KEY (`centro_custo_id`) REFERENCES `centros_custo` (`id`),
  CONSTRAINT `fk_pret_recurso` FOREIGN KEY (`recurso_id`) REFERENCES `producao_recursos` (`id`),
  CONSTRAINT `fk_pret_roteiro` FOREIGN KEY (`roteiro_id`) REFERENCES `producao_roteiros` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
DROP TABLE IF EXISTS `produtos`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8mb4 */;
CREATE TABLE `produtos` (
  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `tipo` enum('PRODUTO','SERVICO') NOT NULL DEFAULT 'PRODUTO',
  `codigo` varchar(40) NOT NULL COMMENT 'SKU / código interno',
  `gtin` varchar(14) DEFAULT NULL COMMENT 'Código de barras EAN/GTIN',
  `nome` varchar(160) NOT NULL,
  `descricao` text DEFAULT NULL,
  `observacoes` text DEFAULT NULL COMMENT 'Observações internas',
  `categoria_id` int(10) unsigned DEFAULT NULL,
  `marca` varchar(60) DEFAULT NULL,
  `unidade` varchar(6) NOT NULL DEFAULT 'UN',
  `fracionavel` tinyint(1) DEFAULT NULL COMMENT 'Aceita quantidade fracionada (NULL = segue a unidade)',
  `unidade_tributavel` varchar(10) DEFAULT NULL COMMENT 'Unidade tributável da NF-e (NULL = mesma da unidade comercial)',
  `fator_tributavel` decimal(15,6) DEFAULT NULL COMMENT 'qTrib = quantidade comercial x fator (NULL = 1)',
  `ncm` char(8) DEFAULT NULL,
  `cest` char(7) DEFAULT NULL,
  `origem` tinyint(3) unsigned NOT NULL DEFAULT 0 COMMENT 'Origem da mercadoria (0 a 8)',
  `grupo_tributario_id` int(10) unsigned DEFAULT NULL,
  `preco_venda` decimal(15,2) NOT NULL DEFAULT 0.00,
  `preco_promocional` decimal(15,2) DEFAULT NULL,
  `promocao_inicio` date DEFAULT NULL,
  `promocao_fim` date DEFAULT NULL,
  `custo_referencia` decimal(15,4) NOT NULL DEFAULT 0.0000 COMMENT 'Último custo de compra (o custo médio fica no saldo)',
  `margem_alvo_percentual` decimal(9,4) DEFAULT NULL,
  `comissao_percentual` decimal(9,4) DEFAULT NULL COMMENT 'Sobrepõe a comissão do vendedor',
  `controla_estoque` tinyint(1) NOT NULL DEFAULT 1,
  `estoque_minimo` decimal(15,3) NOT NULL DEFAULT 0.000,
  `estoque_maximo` decimal(15,3) DEFAULT NULL,
  `localizacao` varchar(40) DEFAULT NULL,
  `peso_bruto_kg` decimal(15,3) DEFAULT NULL,
  `peso_liquido_kg` decimal(15,3) DEFAULT NULL,
  `comprimento_mm` decimal(15,3) DEFAULT NULL,
  `largura_mm` decimal(15,3) DEFAULT NULL,
  `altura_mm` decimal(15,3) DEFAULT NULL,
  `imagem` varchar(120) DEFAULT NULL,
  `demo` tinyint(1) NOT NULL DEFAULT 0,
  `ativo` tinyint(1) NOT NULL DEFAULT 1,
  `motivo_inativacao` varchar(500) DEFAULT NULL,
  `inativado_em` datetime DEFAULT NULL,
  `inativado_por` int(10) unsigned DEFAULT NULL,
  `criado_em` datetime NOT NULL DEFAULT current_timestamp(),
  `criado_por` int(10) unsigned DEFAULT NULL,
  `atualizado_em` datetime DEFAULT NULL,
  `atualizado_por` int(10) unsigned DEFAULT NULL,
  `versao` int(10) unsigned NOT NULL DEFAULT 1,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_produtos_codigo` (`codigo`),
  KEY `idx_produtos_gtin` (`gtin`),
  KEY `idx_produtos_nome` (`nome`),
  KEY `idx_produtos_categoria` (`categoria_id`),
  KEY `fk_produtos_gt` (`grupo_tributario_id`),
  CONSTRAINT `fk_produtos_categoria` FOREIGN KEY (`categoria_id`) REFERENCES `categorias_produto` (`id`),
  CONSTRAINT `fk_produtos_gt` FOREIGN KEY (`grupo_tributario_id`) REFERENCES `grupos_tributarios` (`id`),
  CONSTRAINT `ck_produtos_preco` CHECK (`preco_venda` >= 0 and (`preco_promocional` is null or `preco_promocional` >= 0) and `custo_referencia` >= 0),
  CONSTRAINT `ck_produtos_ncm` CHECK (`ncm` is null or `ncm` regexp '^[0-9]{8}$'),
  CONSTRAINT `ck_produtos_gtin` CHECK (`gtin` is null or `gtin` regexp '^[0-9]{8,14}$'),
  CONSTRAINT `ck_produtos_origem` CHECK (`origem` between 0 and 8),
  CONSTRAINT `ck_produtos_estoque` CHECK (`estoque_minimo` >= 0 and (`estoque_maximo` is null or `estoque_maximo` >= 0)),
  CONSTRAINT `ck_produtos_inativacao` CHECK (`ativo` = 1 and `motivo_inativacao` is null or `ativo` = 0 and char_length(trim(`motivo_inativacao`)) >= 10)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
DROP TABLE IF EXISTS `produtos_fornecedores`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8mb4 */;
CREATE TABLE `produtos_fornecedores` (
  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `produto_id` int(10) unsigned NOT NULL,
  `parceiro_id` int(10) unsigned NOT NULL,
  `codigo_fornecedor` varchar(60) DEFAULT NULL COMMENT 'Código do item na nota do fornecedor (vazio quando ainda não se sabe)',
  `unidade_fornecedor` varchar(6) DEFAULT NULL,
  `fator_conversao` decimal(15,4) NOT NULL DEFAULT 1.0000 COMMENT 'Unidades de estoque por unidade do fornecedor',
  `ultimo_custo` decimal(15,4) DEFAULT NULL,
  `ultima_compra_em` date DEFAULT NULL,
  `prazo_entrega_dias` smallint(5) unsigned DEFAULT NULL COMMENT 'Prazo de entrega do fornecedor, em dias',
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_pf_codigo` (`parceiro_id`,`codigo_fornecedor`),
  KEY `idx_pf_produto` (`produto_id`),
  CONSTRAINT `fk_pf_parceiro` FOREIGN KEY (`parceiro_id`) REFERENCES `parceiros` (`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_pf_produto` FOREIGN KEY (`produto_id`) REFERENCES `produtos` (`id`) ON DELETE CASCADE,
  CONSTRAINT `ck_pf_fator` CHECK (`fator_conversao` > 0)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
DROP TABLE IF EXISTS `rate_limits`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8mb4 */;
CREATE TABLE `rate_limits` (
  `bucket` varchar(190) NOT NULL,
  `hits` int(10) unsigned NOT NULL DEFAULT 0,
  `reset_at` datetime NOT NULL,
  PRIMARY KEY (`bucket`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
DROP TABLE IF EXISTS `recorrencias`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8mb4 */;
CREATE TABLE `recorrencias` (
  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `empresa_id` int(10) unsigned NOT NULL,
  `tipo` enum('RECEBER','PAGAR') NOT NULL,
  `descricao` varchar(255) NOT NULL,
  `parceiro_id` int(10) unsigned DEFAULT NULL,
  `plano_conta_id` int(10) unsigned NOT NULL,
  `conta_financeira_id` int(10) unsigned DEFAULT NULL,
  `valor` decimal(15,2) NOT NULL,
  `dia_vencimento` tinyint(3) unsigned NOT NULL,
  `inicio` date NOT NULL,
  `fim` date DEFAULT NULL,
  `rateio` longtext DEFAULT NULL COMMENT 'JSON [{centro_custo_id, unidade_id, percentual}]',
  `proxima_competencia` date NOT NULL,
  `ativo` tinyint(1) NOT NULL DEFAULT 1,
  `motivo_inativacao` varchar(500) DEFAULT NULL,
  `inativado_em` datetime DEFAULT NULL,
  `inativado_por` int(10) unsigned DEFAULT NULL,
  `criado_em` datetime NOT NULL DEFAULT current_timestamp(),
  `criado_por` int(10) unsigned DEFAULT NULL,
  `atualizado_em` datetime DEFAULT NULL,
  `atualizado_por` int(10) unsigned DEFAULT NULL,
  `versao` int(10) unsigned NOT NULL DEFAULT 1,
  PRIMARY KEY (`id`),
  KEY `fk_rec_empresa` (`empresa_id`),
  KEY `fk_rec_parceiro` (`parceiro_id`),
  KEY `fk_rec_plano` (`plano_conta_id`),
  CONSTRAINT `fk_rec_empresa` FOREIGN KEY (`empresa_id`) REFERENCES `empresas_unidades` (`id`),
  CONSTRAINT `fk_rec_parceiro` FOREIGN KEY (`parceiro_id`) REFERENCES `parceiros` (`id`),
  CONSTRAINT `fk_rec_plano` FOREIGN KEY (`plano_conta_id`) REFERENCES `plano_contas` (`id`),
  CONSTRAINT `ck_rec_valor` CHECK (`valor` > 0 and `dia_vencimento` between 1 and 31),
  CONSTRAINT `ck_rec_rateio` CHECK (`rateio` is null or json_valid(`rateio`)),
  CONSTRAINT `ck_rec_inativacao` CHECK (`ativo` = 1 and `motivo_inativacao` is null or `ativo` = 0 and char_length(trim(`motivo_inativacao`)) >= 10)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
DROP TABLE IF EXISTS `sequencias`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8mb4 */;
CREATE TABLE `sequencias` (
  `empresa_id` int(10) unsigned NOT NULL,
  `tipo` varchar(30) NOT NULL,
  `proximo` bigint(20) unsigned NOT NULL DEFAULT 1,
  PRIMARY KEY (`empresa_id`,`tipo`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
DROP TABLE IF EXISTS `solicitacoes_despesa`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8mb4 */;
CREATE TABLE `solicitacoes_despesa` (
  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `empresa_id` int(10) unsigned NOT NULL,
  `solicitante_id` int(10) unsigned NOT NULL,
  `descricao` varchar(255) NOT NULL,
  `valor_total` decimal(15,2) NOT NULL,
  `excedente` decimal(15,2) NOT NULL DEFAULT 0.00,
  `plano_conta_id` int(10) unsigned NOT NULL,
  `centro_custo_id` int(10) unsigned DEFAULT NULL,
  `payload` longtext NOT NULL COMMENT 'Dados do título a criar quando aprovado (JSON)',
  `justificativa` varchar(500) NOT NULL,
  `status` enum('PENDENTE','APROVADA','REJEITADA') NOT NULL DEFAULT 'PENDENTE',
  `decidido_por` int(10) unsigned DEFAULT NULL,
  `decidido_em` datetime DEFAULT NULL,
  `parecer` varchar(500) DEFAULT NULL,
  `lancamento_id` bigint(20) unsigned DEFAULT NULL,
  `criado_em` datetime NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`id`),
  KEY `idx_sd_status` (`empresa_id`,`status`),
  KEY `fk_sd_solicitante` (`solicitante_id`),
  KEY `fk_sd_plano` (`plano_conta_id`),
  KEY `fk_sd_lanc` (`lancamento_id`),
  CONSTRAINT `fk_sd_empresa` FOREIGN KEY (`empresa_id`) REFERENCES `empresas_unidades` (`id`),
  CONSTRAINT `fk_sd_lanc` FOREIGN KEY (`lancamento_id`) REFERENCES `lancamentos` (`id`),
  CONSTRAINT `fk_sd_plano` FOREIGN KEY (`plano_conta_id`) REFERENCES `plano_contas` (`id`),
  CONSTRAINT `fk_sd_solicitante` FOREIGN KEY (`solicitante_id`) REFERENCES `usuarios` (`id`),
  CONSTRAINT `ck_sd_json` CHECK (json_valid(`payload`)),
  CONSTRAINT `ck_sd_valor` CHECK (`valor_total` > 0)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
DROP TABLE IF EXISTS `tabelas_preco`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8mb4 */;
CREATE TABLE `tabelas_preco` (
  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `nome` varchar(80) NOT NULL,
  `ajuste_percentual` decimal(9,4) NOT NULL DEFAULT 0.0000 COMMENT 'Sobre o preço de venda (ex.: -10 = atacado 10% menor)',
  `ativo` tinyint(1) NOT NULL DEFAULT 1,
  `criado_em` datetime NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`id`),
  CONSTRAINT `ck_tp_ajuste` CHECK (`ajuste_percentual` between -100 and 1000)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
DROP TABLE IF EXISTS `tabelas_preco_itens`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8mb4 */;
CREATE TABLE `tabelas_preco_itens` (
  `tabela_id` int(10) unsigned NOT NULL,
  `produto_id` int(10) unsigned NOT NULL,
  `preco` decimal(15,2) NOT NULL,
  PRIMARY KEY (`tabela_id`,`produto_id`),
  KEY `fk_tpi_produto` (`produto_id`),
  CONSTRAINT `fk_tpi_produto` FOREIGN KEY (`produto_id`) REFERENCES `produtos` (`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_tpi_tabela` FOREIGN KEY (`tabela_id`) REFERENCES `tabelas_preco` (`id`) ON DELETE CASCADE,
  CONSTRAINT `ck_tpi_preco` CHECK (`preco` >= 0)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
DROP TABLE IF EXISTS `transferencias`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8mb4 */;
CREATE TABLE `transferencias` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `empresa_id` int(10) unsigned NOT NULL,
  `conta_origem_id` int(10) unsigned NOT NULL,
  `conta_destino_id` int(10) unsigned NOT NULL,
  `data` date NOT NULL,
  `valor` decimal(15,2) NOT NULL,
  `descricao` varchar(255) NOT NULL,
  `sinal` tinyint(4) NOT NULL DEFAULT 1,
  `estorno_de_id` bigint(20) unsigned DEFAULT NULL,
  `estornada` tinyint(1) NOT NULL DEFAULT 0,
  `conciliado_origem` tinyint(1) NOT NULL DEFAULT 0,
  `conciliado_destino` tinyint(1) NOT NULL DEFAULT 0,
  `demo` tinyint(1) NOT NULL DEFAULT 0,
  `criado_em` datetime NOT NULL DEFAULT current_timestamp(),
  `criado_por` int(10) unsigned DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `idx_transf_data` (`empresa_id`,`data`),
  KEY `fk_transf_origem` (`conta_origem_id`),
  KEY `fk_transf_destino` (`conta_destino_id`),
  KEY `fk_transf_estorno` (`estorno_de_id`),
  CONSTRAINT `fk_transf_destino` FOREIGN KEY (`conta_destino_id`) REFERENCES `contas_financeiras` (`id`),
  CONSTRAINT `fk_transf_empresa` FOREIGN KEY (`empresa_id`) REFERENCES `empresas_unidades` (`id`),
  CONSTRAINT `fk_transf_estorno` FOREIGN KEY (`estorno_de_id`) REFERENCES `transferencias` (`id`),
  CONSTRAINT `fk_transf_origem` FOREIGN KEY (`conta_origem_id`) REFERENCES `contas_financeiras` (`id`),
  CONSTRAINT `ck_transf` CHECK (`valor` > 0 and `conta_origem_id` <> `conta_destino_id`),
  CONSTRAINT `ck_transf_sinal` CHECK (`sinal` = 1 and `estorno_de_id` is null or `sinal` = -1 and `estorno_de_id` is not null)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
DROP TABLE IF EXISTS `unidades_medida`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8mb4 */;
CREATE TABLE `unidades_medida` (
  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `sigla` varchar(6) NOT NULL,
  `descricao` varchar(60) NOT NULL,
  `fracionavel` tinyint(1) NOT NULL DEFAULT 0,
  `ativo` tinyint(1) NOT NULL DEFAULT 1,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_um_sigla` (`sigla`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
DROP TABLE IF EXISTS `usuarios`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8mb4 */;
CREATE TABLE `usuarios` (
  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `nome` varchar(120) NOT NULL,
  `email` varchar(190) NOT NULL,
  `senha_hash` varchar(255) NOT NULL,
  `perfil` varchar(40) NOT NULL,
  `centro_custo_id` int(10) unsigned DEFAULT NULL,
  `todas_empresas` tinyint(1) NOT NULL DEFAULT 0,
  `comissao_percentual` decimal(7,4) NOT NULL DEFAULT 0.0000,
  `desconto_max_percentual` decimal(7,4) DEFAULT NULL,
  `telefone` varchar(20) DEFAULT NULL,
  `totp_secret` varchar(255) DEFAULT NULL,
  `falhas_login` smallint(5) unsigned NOT NULL DEFAULT 0,
  `bloqueado_ate` datetime DEFAULT NULL,
  `ultimo_login_em` datetime DEFAULT NULL,
  `ultimo_login_ip` varchar(45) DEFAULT NULL,
  `senha_alterada_em` datetime DEFAULT NULL,
  `deve_trocar_senha` tinyint(1) NOT NULL DEFAULT 0,
  `preferencias` mediumtext DEFAULT NULL,
  `ativo` tinyint(1) NOT NULL DEFAULT 1,
  `motivo_inativacao` varchar(500) DEFAULT NULL,
  `inativado_em` datetime DEFAULT NULL,
  `inativado_por` int(10) unsigned DEFAULT NULL,
  `criado_em` datetime NOT NULL DEFAULT current_timestamp(),
  `criado_por` int(10) unsigned DEFAULT NULL,
  `atualizado_em` datetime DEFAULT NULL,
  `atualizado_por` int(10) unsigned DEFAULT NULL,
  `versao` int(10) unsigned NOT NULL DEFAULT 1,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_usuarios_email` (`email`),
  KEY `idx_usuarios_perfil` (`perfil`),
  KEY `fk_usuarios_cc` (`centro_custo_id`),
  CONSTRAINT `fk_usuarios_cc` FOREIGN KEY (`centro_custo_id`) REFERENCES `centros_custo` (`id`),
  CONSTRAINT `fk_usuarios_perfil` FOREIGN KEY (`perfil`) REFERENCES `perfis` (`codigo`) ON UPDATE CASCADE,
  CONSTRAINT `ck_usuarios_comissao` CHECK (`comissao_percentual` between 0 and 100),
  CONSTRAINT `ck_usuarios_desconto` CHECK (`desconto_max_percentual` is null or `desconto_max_percentual` between 0 and 100),
  CONSTRAINT `ck_usuarios_inativacao` CHECK (`ativo` = 1 and `motivo_inativacao` is null or `ativo` = 0 and char_length(trim(`motivo_inativacao`)) >= 10),
  CONSTRAINT `ck_usuarios_pref` CHECK (`preferencias` is null or json_valid(`preferencias`))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
DROP TABLE IF EXISTS `usuarios_empresas`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8mb4 */;
CREATE TABLE `usuarios_empresas` (
  `usuario_id` int(10) unsigned NOT NULL,
  `empresa_id` int(10) unsigned NOT NULL,
  PRIMARY KEY (`usuario_id`,`empresa_id`),
  KEY `idx_ue_empresa` (`empresa_id`),
  CONSTRAINT `fk_ue_empresa` FOREIGN KEY (`empresa_id`) REFERENCES `empresas_unidades` (`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_ue_usuario` FOREIGN KEY (`usuario_id`) REFERENCES `usuarios` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
DROP TABLE IF EXISTS `vendas`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8mb4 */;
CREATE TABLE `vendas` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `empresa_id` int(10) unsigned NOT NULL,
  `numero` int(10) unsigned NOT NULL,
  `tipo` enum('ORCAMENTO','PEDIDO','PDV') NOT NULL DEFAULT 'PEDIDO',
  `status` enum('ORCAMENTO','APROVADO','FATURADO','ENTREGUE','CANCELADO','PERDIDO') NOT NULL DEFAULT 'ORCAMENTO',
  `cliente_id` int(10) unsigned DEFAULT NULL COMMENT 'NULL = consumidor final (PDV)',
  `cliente_nome` varchar(160) DEFAULT NULL COMMENT 'Nome livre para consumidor final',
  `cliente_documento` varchar(14) DEFAULT NULL COMMENT 'CPF na nota (PDV)',
  `referencia_cliente` varchar(60) DEFAULT NULL COMMENT 'Nº da RFQ ou do pedido de compra do cliente',
  `vendedor_id` int(10) unsigned DEFAULT NULL,
  `deposito_id` int(10) unsigned NOT NULL,
  `tabela_preco_id` int(10) unsigned DEFAULT NULL,
  `caixa_id` int(10) unsigned DEFAULT NULL,
  `oportunidade_id` int(10) unsigned DEFAULT NULL,
  `data_emissao` date NOT NULL,
  `validade` date DEFAULT NULL,
  `data_faturamento` datetime DEFAULT NULL,
  `previsao_entrega` date DEFAULT NULL,
  `prazo_dias_uteis` smallint(5) unsigned DEFAULT NULL COMMENT 'Maior prazo de fabricação dos itens, em dias úteis',
  `entregue_em` datetime DEFAULT NULL,
  `subtotal` decimal(15,2) NOT NULL DEFAULT 0.00 COMMENT 'Soma bruta dos itens',
  `desconto_itens` decimal(15,2) NOT NULL DEFAULT 0.00,
  `desconto` decimal(15,2) NOT NULL DEFAULT 0.00 COMMENT 'Desconto no total',
  `frete` decimal(15,2) NOT NULL DEFAULT 0.00,
  `outras_despesas` decimal(15,2) NOT NULL DEFAULT 0.00,
  `total` decimal(15,2) NOT NULL DEFAULT 0.00,
  `troco` decimal(15,2) NOT NULL DEFAULT 0.00,
  `custo_total` decimal(15,2) NOT NULL DEFAULT 0.00 COMMENT 'CMV apurado no faturamento',
  `impostos` decimal(15,2) NOT NULL DEFAULT 0.00 COMMENT 'Impostos sobre a venda (provisão)',
  `comissao_valor` decimal(15,2) NOT NULL DEFAULT 0.00,
  `condicao_pagamento` varchar(120) DEFAULT NULL,
  `observacoes` text DEFAULT NULL COMMENT 'Aparece para o cliente',
  `observacoes_internas` text DEFAULT NULL,
  `token_publico` char(32) DEFAULT NULL COMMENT 'Link do orçamento para o cliente',
  `aprovado_cliente_em` datetime DEFAULT NULL,
  `aprovado_cliente_ip` varchar(45) DEFAULT NULL,
  `aprovado_em` datetime DEFAULT NULL COMMENT 'Aprovação do pedido (base do prazo em dias úteis)',
  `motivo_cancelamento` varchar(500) DEFAULT NULL,
  `cancelado_em` datetime DEFAULT NULL,
  `cancelado_por` int(10) unsigned DEFAULT NULL,
  `motivo_perda` varchar(255) DEFAULT NULL,
  `demo` tinyint(1) NOT NULL DEFAULT 0,
  `criado_em` datetime NOT NULL DEFAULT current_timestamp(),
  `criado_por` int(10) unsigned DEFAULT NULL,
  `atualizado_em` datetime DEFAULT NULL,
  `atualizado_por` int(10) unsigned DEFAULT NULL,
  `versao` int(10) unsigned NOT NULL DEFAULT 1,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_vendas_numero` (`empresa_id`,`numero`),
  UNIQUE KEY `uq_vendas_token` (`token_publico`),
  KEY `idx_vendas_status` (`empresa_id`,`status`,`data_emissao`),
  KEY `idx_vendas_fat` (`empresa_id`,`data_faturamento`),
  KEY `idx_vendas_cliente` (`cliente_id`),
  KEY `idx_vendas_vendedor` (`vendedor_id`,`data_emissao`),
  KEY `idx_vendas_caixa` (`caixa_id`),
  KEY `fk_vendas_deposito` (`deposito_id`),
  KEY `fk_vendas_tp` (`tabela_preco_id`),
  KEY `fk_vendas_oportunidade` (`oportunidade_id`),
  CONSTRAINT `fk_vendas_caixa` FOREIGN KEY (`caixa_id`) REFERENCES `caixas` (`id`),
  CONSTRAINT `fk_vendas_cliente` FOREIGN KEY (`cliente_id`) REFERENCES `parceiros` (`id`),
  CONSTRAINT `fk_vendas_deposito` FOREIGN KEY (`deposito_id`) REFERENCES `depositos` (`id`),
  CONSTRAINT `fk_vendas_empresa` FOREIGN KEY (`empresa_id`) REFERENCES `empresas_unidades` (`id`),
  CONSTRAINT `fk_vendas_oportunidade` FOREIGN KEY (`oportunidade_id`) REFERENCES `oportunidades` (`id`),
  CONSTRAINT `fk_vendas_tp` FOREIGN KEY (`tabela_preco_id`) REFERENCES `tabelas_preco` (`id`),
  CONSTRAINT `fk_vendas_vendedor` FOREIGN KEY (`vendedor_id`) REFERENCES `usuarios` (`id`),
  CONSTRAINT `ck_vendas_valores` CHECK (`subtotal` >= 0 and `desconto_itens` >= 0 and `desconto` >= 0 and `frete` >= 0 and `outras_despesas` >= 0 and `total` >= 0 and `troco` >= 0),
  CONSTRAINT `ck_vendas_cancel` CHECK (`status` <> 'CANCELADO' or char_length(trim(`motivo_cancelamento`)) >= 10)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
DROP TABLE IF EXISTS `vendas_itens`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8mb4 */;
CREATE TABLE `vendas_itens` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `venda_id` bigint(20) unsigned NOT NULL,
  `ordem` smallint(5) unsigned NOT NULL DEFAULT 0,
  `produto_id` int(10) unsigned NOT NULL,
  `descricao` varchar(160) NOT NULL,
  `especificacao` text DEFAULT NULL COMMENT 'Descrição técnica: peça, aço, cavidades, tratamento, garantia, try-out',
  `prazo_dias_uteis` smallint(5) unsigned DEFAULT NULL COMMENT 'Prazo de fabricação do item em dias úteis',
  `unidade` varchar(6) NOT NULL,
  `quantidade` decimal(15,3) NOT NULL,
  `preco_unitario` decimal(15,2) NOT NULL,
  `desconto_percentual` decimal(9,4) NOT NULL DEFAULT 0.0000,
  `desconto_valor` decimal(15,2) NOT NULL DEFAULT 0.00,
  `total` decimal(15,2) NOT NULL,
  `custo_unitario` decimal(15,4) DEFAULT NULL COMMENT 'Custo médio no faturamento',
  PRIMARY KEY (`id`),
  KEY `idx_vi_venda` (`venda_id`),
  KEY `idx_vi_produto` (`produto_id`),
  CONSTRAINT `fk_vi_produto` FOREIGN KEY (`produto_id`) REFERENCES `produtos` (`id`),
  CONSTRAINT `fk_vi_venda` FOREIGN KEY (`venda_id`) REFERENCES `vendas` (`id`) ON DELETE CASCADE,
  CONSTRAINT `ck_vi_valores` CHECK (`quantidade` > 0 and `preco_unitario` >= 0 and `desconto_valor` >= 0 and `total` >= 0 and `desconto_percentual` between 0 and 100)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
DROP TABLE IF EXISTS `vendas_parcelas`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8mb4 */;
CREATE TABLE `vendas_parcelas` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `venda_id` bigint(20) unsigned NOT NULL,
  `numero` smallint(5) unsigned NOT NULL,
  `descricao` varchar(120) DEFAULT NULL COMMENT 'Rótulo do marco (ex.: Sinal na aprovação do projeto)',
  `gatilho` enum('PEDIDO','TRY_OUT','ENTREGA','DATA') DEFAULT NULL COMMENT 'Evento que libera a cobrança',
  `percentual` decimal(9,4) DEFAULT NULL COMMENT 'Percentual do total da venda',
  `forma_pagamento_id` int(10) unsigned NOT NULL,
  `vencimento` date NOT NULL,
  `valor` decimal(15,2) NOT NULL,
  `lancamento_id` bigint(20) unsigned DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `idx_vp_venda` (`venda_id`),
  KEY `fk_vp_fp` (`forma_pagamento_id`),
  KEY `fk_vp_lanc` (`lancamento_id`),
  CONSTRAINT `fk_vp_fp` FOREIGN KEY (`forma_pagamento_id`) REFERENCES `formas_pagamento` (`id`),
  CONSTRAINT `fk_vp_lanc` FOREIGN KEY (`lancamento_id`) REFERENCES `lancamentos` (`id`),
  CONSTRAINT `fk_vp_venda` FOREIGN KEY (`venda_id`) REFERENCES `vendas` (`id`) ON DELETE CASCADE,
  CONSTRAINT `ck_vp_valor` CHECK (`valor` > 0)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
/*!40103 SET TIME_ZONE=@OLD_TIME_ZONE */;

/*!40101 SET SQL_MODE=@OLD_SQL_MODE */;
/*!40014 SET FOREIGN_KEY_CHECKS=@OLD_FOREIGN_KEY_CHECKS */;
/*!40014 SET UNIQUE_CHECKS=@OLD_UNIQUE_CHECKS */;
/*!40101 SET CHARACTER_SET_CLIENT=@OLD_CHARACTER_SET_CLIENT */;
/*!40101 SET CHARACTER_SET_RESULTS=@OLD_CHARACTER_SET_RESULTS */;
/*!40101 SET COLLATION_CONNECTION=@OLD_COLLATION_CONNECTION */;
/*!40111 SET SQL_NOTES=@OLD_SQL_NOTES */;


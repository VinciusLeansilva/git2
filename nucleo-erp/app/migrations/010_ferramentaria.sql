-- Ferramentaria: a equipe do chão de fábrica também pode vir dos dados de demonstração
-- (marcados e removíveis junto com os demais em Administração › Configurações).

ALTER TABLE colaboradores ADD COLUMN demo TINYINT(1) NOT NULL DEFAULT 0 AFTER ativo;

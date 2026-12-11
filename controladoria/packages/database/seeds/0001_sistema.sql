-- seeds/0001_sistema.sql  --  usuario tecnico "Sistema" (id 1) e tipos de conta (DRE/DFC). Roda como erp_owner, contexto: usuario 1, origem 'migracao'.
-- O hash abaixo e INUTILIZAVEL de proposito (nao corresponde a nenhuma senha) e o usuario nasce e permanece inativo.
-- O administrador real e criado por CLI na Etapa 2 (nunca por seed).
INSERT INTO erp.usuarios (id, nome, email, senha_hash, perfil, ativo)
OVERRIDING SYSTEM VALUE
VALUES (1, 'Sistema', 'sistema@controladoria.invalid', '$argon2id$v=19$m=65536,t=3,p=4$SEM$LOGIN$INUTILIZAVEL', 'ADMINISTRADOR', true);
-- usuarios.id e IDENTITY: reposiciona a sequencia (proximo = 2) e inativa o tecnico apos a criacao
SELECT setval(pg_get_serial_sequence('erp.usuarios','id'), 1, true);
UPDATE erp.usuarios SET ativo = false, motivo_inativacao = 'Usuario tecnico: nao faz login (migracoes, seeds e jobs).' WHERE id = 1;

INSERT INTO erp.plano_contas_tipos (codigo, descricao, natureza, ordem_dre, grupo_dfc, comportamento) VALUES
 ('RECEITA_BRUTA',           'Receita bruta de vendas/servicos',        'RECEITA', 10,   'OPERACIONAL',  NULL),
 ('DEDUCAO_RECEITA',         'Deducoes da receita (impostos, devolucoes)','DESPESA', 20,  'OPERACIONAL',  'VARIAVEL'),
 ('CUSTO_VARIAVEL',          'Custos variaveis (CMV/CPV/CSP)',          'DESPESA', 30,   'OPERACIONAL',  'VARIAVEL'),
 ('DESPESA_VARIAVEL',        'Despesas variaveis (comissoes, fretes)',  'DESPESA', 40,   'OPERACIONAL',  'VARIAVEL'),
 ('DESPESA_FIXA',            'Despesas fixas (estrutura)',              'DESPESA', 50,   'OPERACIONAL',  'FIXO'),
 ('DEPRECIACAO_AMORTIZACAO', 'Depreciacao e amortizacao',               'DESPESA', 60,   'OPERACIONAL',  'FIXO'),
 ('RECEITA_FINANCEIRA',      'Receitas financeiras',                    'RECEITA', 70,   'OPERACIONAL',  NULL),
 ('DESPESA_FINANCEIRA',      'Despesas financeiras',                    'DESPESA', 71,   'OPERACIONAL',  NULL),
 ('RECEITA_NAO_OPERACIONAL', 'Receitas nao operacionais',               'RECEITA', 80,   'OPERACIONAL',  NULL),
 ('DESPESA_NAO_OPERACIONAL', 'Despesas nao operacionais',               'DESPESA', 81,   'OPERACIONAL',  NULL),
 ('IMPOSTO_SOBRE_LUCRO',     'IRPJ/CSLL',                               'DESPESA', 90,   'OPERACIONAL',  NULL),
 ('INVESTIMENTO_SAIDA',      'Saidas de investimento (capex)',          'DESPESA', NULL, 'INVESTIMENTO', NULL),
 ('INVESTIMENTO_ENTRADA',    'Entradas de investimento (desinvestimento)','RECEITA',NULL, 'INVESTIMENTO', NULL),
 ('FINANCIAMENTO_ENTRADA',   'Captacoes/aportes',                       'RECEITA', NULL, 'FINANCIAMENTO',NULL),
 ('FINANCIAMENTO_SAIDA',     'Amortizacoes/dividendos',                 'DESPESA', NULL, 'FINANCIAMENTO',NULL);

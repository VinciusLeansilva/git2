# Requisitos — ERP de Controladoria (reconstrução)

Especificação fornecida pelo usuário em 10/12/2026. Os itens marcados como **[premissa]** estavam
em aberto no texto original (exemplos entre colchetes) e foram assumidos para a Etapa 1. Eles
precisam ser validados antes da Etapa 2.

## Contexto e objetivo
Reconstruir do zero um ERP focado em **Controladoria**, mantendo as regras contábeis e gerenciais
essenciais e elevando:
- integridade dos dados;
- performance em consultas pesadas;
- segurança;
- rastreabilidade (logs de auditoria);
- experiência do usuário (UI/UX).

## Visão geral
- **Propósito:** gestão financeira, orçamentária e contábil gerencial. Controla receitas, despesas,
  fluxo de caixa e resultados por unidade de negócio.
- **Público-alvo:**
  - controllers e analistas financeiros;
  - gestores de departamento, que aprovam orçamento;
  - diretoria, com visão executiva.
- **Gargalos a resolver [premissa: todos os exemplos citados]:**
  - lentidão ao gerar a DRE consolidada;
  - falta de trilha de auditoria em edições;
  - dificuldade de conciliação bancária;
  - interface complexa.

## Stack [premissa: as primeiras opções sugeridas]
- **Frontend:** Next.js (App Router) + TypeScript + Tailwind CSS + shadcn/ui.
- **Backend:** Node.js com NestJS (TypeScript).
- **Banco de dados:** PostgreSQL (transações ACID e integridade financeira).
- **Autenticação:** JWT (access token + refresh token rotativo) com RBAC.

## Módulos e regras de negócio (obrigatórias)
1. **Controle de acesso e auditoria**
   - Perfis: Administrador, Controller, Gestor de Área e Visualizador.
   - Todo lançamento criado, editado ou estornado registra usuário, data/hora, IP e valores antes/depois.
2. **Estrutura gerencial**
   - Plano de contas hierárquico: receitas, custos variáveis, despesas fixas, investimentos etc.
   - Rateio de lançamentos por múltiplos centros de custo e unidades de negócio, por percentual ou valor fixo.
3. **Orçamento empresarial (budget vs. realizado)**
   - Metas orçamentárias mensais por conta contábil e centro de custo.
   - Alerta ou bloqueio automático quando uma solicitação de despesa ultrapassa o orçamento previsto (forecast/budget).
4. **Contas a pagar, a receber e conciliação bancária**
   - Títulos controlados por regime de **competência** (fato gerador) e de **caixa** (liquidação).
   - Importação de extratos OFX/CSV para conciliação bancária e baixa em lote.
5. **Relatórios gerenciais e dashboards**
   - **DRE gerencial** dinâmica, filtrável por período, unidade e centro de custo.
   - **DFC** realizado e projetado.
   - Indicadores: EBITDA, margem de contribuição, ponto de equilíbrio e variação orçado x realizado.

## Regras críticas de integridade financeira
- **Imutabilidade de períodos fechados:**
  - Depois do fechamento mensal pela controladoria, nenhum lançamento daquele período pode ser alterado ou excluído.
  - Correções são feitas só por lançamento de estorno no período aberto.
- **Precisão numérica:** valores em tipos decimais exatos (`DECIMAL(15,2)`), nunca ponto flutuante.
- **Exclusão lógica (soft delete):**
  - Registros financeiros nunca são apagados fisicamente.
  - Eles são cancelados, com justificativa obrigatória.

## Entidades base (nomes a preservar)
| Tabela | Colunas |
|---|---|
| `empresas_unidades` | id, nome, cnpj |
| `usuarios` | id, nome, email, senha_hash, perfil, centro_custo_id |
| `plano_contas` | id, codigo_estrutural, nome, tipo, conta_pai_id |
| `centros_custo` | id, codigo, nome, gestor_id |
| `orcamentos` | id, ano, mes, plano_conta_id, centro_custo_id, valor_previsto |
| `lancamentos` | id, descricao, valor_total, data_competencia, data_vencimento, data_pagamento, status, plano_conta_id, conta_bancaria_id |
| `lancamentos_rateio` | id, lancamento_id, centro_custo_id, percentual, valor |
| `audit_logs` | id, tabela, registro_id, acao, dados_anteriores, dados_novos, usuario_id, criado_em |

## Ordem de execução (cada etapa só começa após validação do usuário)
1. Arquitetura e modelagem: pastas e DDL completo, com FKs, índices e constraints.
2. Core e autenticação: base do projeto, autenticação e middleware automático de audit log.
3. Cadastros estruturais: CRUDs de plano de contas, centros de custo e contas bancárias.
4. Motor financeiro e rateio: lançamentos com rateio e trava de fechamento mensal.
5. Orçamento e DRE: tela de planejamento orçamentário e query otimizada da DRE (orçado vs. realizado).

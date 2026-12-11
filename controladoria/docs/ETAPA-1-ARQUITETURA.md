# Etapa 1 — Arquitetura e modelagem de dados

> **Status: aguardando sua validação.** Nada das Etapas 2 a 5 foi iniciado.

Entregáveis desta etapa:

| O quê | Onde |
|---|---|
| Este documento: regras, stack, pastas, perfis, desempenho, decisões e pontos para validar | `docs/ETAPA-1-ARQUITETURA.md` |
| DDL completo do PostgreSQL 16, em migrações ordenadas | `packages/database/migrations/` |
| O mesmo DDL num arquivo único (gerado) | `packages/database/ddl-completo.sql` |
| Testes automáticos das regras de integridade, rodando num PostgreSQL real | `packages/database/tests/` |
| Dicionário do modelo: diagrama ER, onde cada regra é garantida, códigos de erro | `docs/modelo-dados.md` |
| PostgreSQL local para desenvolvimento | `infra/docker-compose.yml` |

---

## 1. Regras de controladoria: como entendi e onde ficam garantidas

Princípio adotado: **toda regra crítica é garantida pelo próprio banco de dados** (constraints e
triggers), não só pela API. Assim nenhuma tela, script, importação ou integração futura consegue
furar uma regra. A API repete as validações apenas para dar mensagens melhores ao usuário.

| # | Regra da especificação | Como entendi | Onde fica garantida |
|---|---|---|---|
| 1 | Período fechado é imutável | O fechamento é mensal, por empresa, sequencial e feito pelo Controller. Fechado o mês M, nada com competência até M pode ser criado, alterado ou cancelado, e nenhum pagamento ou recebimento pode ter data até M. Um título de competência fechada ainda pode ser pago num mês aberto: o pagamento é fato do mês aberto. | Triggers de trava em lançamentos, rateio, liquidações e transferências (erro `CT001`). O fechamento e as gravações usam um lock que impede um lançamento de "escapar" durante o fechamento. |
| 2 | Correção só por estorno, no período aberto | Estorno é um novo lançamento espelho, com sinal invertido, competência no mês aberto e o mesmo rateio. O original nunca é alterado. Enquanto o mês está aberto, corrige-se editando (auditado) ou cancelando. | Trigger de estorno: só aceita original de competência fechada, copia o rateio e permite um estorno ativo por original. |
| 3 | Valores em `DECIMAL(15,2)` | Todo valor monetário é `numeric(15,2)`, nunca ponto flutuante. A API recebe valores como texto com até 2 casas e calcula com decimal.js. O rateio percentual distribui os centavos pelo método do maior resto, para fechar exatamente. | Domínios `erp.dinheiro*` e verificação de soma exata do rateio. |
| 4 | Exclusão lógica com justificativa | Nada é apagado. Lançamento é cancelado; cadastro é inativado. Os dois exigem justificativa de pelo menos 10 caracteres e registram quem e quando. | `DELETE` bloqueado por trigger e sem permissão; checks de justificativa; colunas de autoria preenchidas pelo banco, sem possibilidade de forjar. |
| 5 | Auditoria de criação, edição e estorno | Cada alteração grava usuário, data e hora, IP, identificador da requisição e valores antes e depois (só os campos alterados). A trilha só aceita inserção e recebe selos encadeados (hash) que denunciam adulteração. | Trigger de auditoria em todas as tabelas de negócio; `audit_logs` particionada por mês; sem UPDATE ou DELETE; funções `audit.selar()` e `audit.verificar_selos()`. |
| 6 | Quatro perfis (RBAC) | Administrador, Controller, Gestor de Área e Visualizador, com escopo de dados por empresa ou unidade e por centro de custo. | Matriz da seção 4, aplicada na API (Etapa 2). O banco reforça os pontos críticos: só o Controller fecha o mês e dá a aprovação final do orçamento, e quem aprova não pode ser quem solicitou. |
| 7 | Plano de contas hierárquico | Contas sintéticas agrupam; só as analíticas recebem lançamento e orçamento. O código estrutural (ex.: `3.01.002`) define a árvore. Cada conta analítica tem um tipo gerencial (receita bruta, custo variável, despesa fixa etc.) que alimenta DRE, DFC e indicadores. | Checks e trigger de hierarquia; `ltree` para consultar subárvores (erro `CT007`). |
| 8 | Rateio por centros de custo e unidades, por percentual ou valor | Um lançamento se divide em linhas (centro de custo + unidade de negócio), por percentual ou valor fixo, podendo misturar os dois. Ao confirmar, a soma das linhas é igual ao valor total, ao centavo, e os percentuais somam 100%. | Verificação adiada para o COMMIT (erro `CT002`). |
| 9 | Orçado x realizado mensal por conta e centro de custo | Versões de orçamento por ano (BUDGET e FORECAST) com fluxo de aprovação. O FORECAST aprovado prevalece sobre o BUDGET. Versão aprovada fica congelada. | Tabelas de orçamento e triggers de aprovação. |
| 10 | Alerta ou bloqueio de solicitação acima do orçamento | Política por empresa, conta e centro de custo. ALERTA: a aprovação exige justificativa e um Controller. BLOQUEIO: a solicitação não pode ser aprovada. Base mensal ou acumulada no ano, com tolerância percentual. Lançamentos realizados nunca são bloqueados (são fatos); apenas geram aviso. | Trigger na solicitação que recalcula o saldo no próprio banco e ignora o que vier da tela (erro `CT004`). |
| 11 | Competência x caixa | Competência é a data do fato gerador e alimenta a DRE. Caixa é a data da liquidação e alimenta a DFC. Um título pode ter várias liquidações parciais. | Lançamentos (competência) e liquidações (caixa) em tabelas separadas. |
| 12 | Extratos OFX/CSV, conciliação e baixa em lote | Importação sem duplicar arquivo nem transação. Uma transação do extrato pode ser conciliada com vários pagamentos (baixa em lote). Ela só fica conciliada quando os valores batem exatamente. | Unicidade por hash do arquivo e por identificador da transação; trigger de conciliação (erro `CT008`). |
| 13 | DRE, DFC, EBITDA, margem de contribuição, ponto de equilíbrio e variação | Calculados a partir do tipo gerencial de cada conta. Meses fechados são lidos das "fotografias" gravadas no fechamento; meses abertos são agregados na hora por um índice de cobertura. | Tabelas de fotografia do fechamento e índices (seção 5). |

---

## 2. Stack (premissa a validar)

| Camada | Escolha | Por quê |
|---|---|---|
| Frontend | Next.js 15 (App Router), TypeScript, Tailwind, shadcn/ui, TanStack Table e Query, Recharts | Grades grandes (lançamentos, conciliação) e gráficos dos relatórios. |
| Backend | NestJS 11 com TypeScript e Kysely (construtor de SQL tipado) | SQL explícito nas consultas pesadas; nenhum ORM escondendo o que vai ao banco. |
| Banco | PostgreSQL 16 com `citext`, `ltree` e `pgcrypto` | Transações ACID, decimal exato, triggers e particionamento. |
| Autenticação | JWT de 15 minutos + refresh token rotativo em cookie httpOnly (guardado como hash, com detecção de reuso); senhas com argon2id | Revogação rápida e proteção contra roubo de token. |
| Tarefas em segundo plano | pg-boss (fila dentro do próprio PostgreSQL) | Sem Redis; a tarefa entra na mesma transação do negócio. |
| Organização | Monorepo pnpm + Turborepo; pacote `shared` com Zod, matriz RBAC e utilitários de dinheiro | A mesma validação e as mesmas permissões no front e no back. |

---

## 3. Estrutura de pastas

```
controladoria/
├── apps/
│   ├── api/                        # NestJS (a partir da Etapa 2)
│   │   └── src/
│   │       ├── core/               # configuração, conexão, transação com contexto de auditoria, erros CT → HTTP
│   │       ├── auth/               # login, JWT, refresh rotativo, bloqueio por tentativas
│   │       ├── rbac/               # guards de perfil e de escopo (empresa, unidade, centro de custo)
│   │       ├── auditoria/          # consulta da trilha, eventos (login, exportação), selos
│   │       ├── cadastros/          # empresas e unidades, plano de contas, centros de custo, parceiros, bancos
│   │       ├── financeiro/         # lançamentos, rateio, liquidações, baixa em lote, transferências, fechamento
│   │       ├── conciliacao/        # importação OFX/CSV, sugestões de conciliação
│   │       ├── orcamento/          # versões, metas, políticas, solicitações, aprovações
│   │       ├── relatorios/         # DRE, DFC, indicadores
│   │       └── jobs/               # selos de auditoria, partições, conferência de fechamentos
│   └── web/                        # Next.js (a partir da Etapa 2)
│       └── src/app/
│           ├── (publico)/login/
│           └── (app)/
│               ├── painel/
│               ├── cadastros/
│               ├── financeiro/{pagar,receber,conciliacao,fechamento}/
│               ├── orcamento/{planejamento,solicitacoes,aprovacoes}/
│               ├── relatorios/{dre,dfc,indicadores}/
│               └── admin/{usuarios,auditoria}/
├── packages/
│   ├── database/                   # ENTREGUE NESTA ETAPA
│   │   ├── migrations/             # SQL puro, só para frente (0000_bootstrap … permissões)
│   │   ├── seeds/                  # usuário técnico "Sistema", tipos de conta, dados de demonstração
│   │   ├── tests/                  # testes pgTAP das regras de integridade
│   │   ├── scripts/                # migrate.sh, test.sh, perf.sh, gerar-ddl-completo.sh
│   │   └── ddl-completo.sql        # todas as migrações num arquivo (gerado)
│   ├── shared/                     # Zod, matriz RBAC, dinheiro (decimal.js), rateio por maior resto
│   └── config/                     # tsconfig, eslint e prettier compartilhados
├── infra/                          # docker-compose de desenvolvimento; depois Dockerfiles, Caddy, backup
└── docs/                           # requisitos, etapas, modelo de dados, decisões (ADR), runbooks
```

Nesta etapa só existem `packages/database`, `infra` e `docs`. As demais pastas nascem nas etapas
seguintes, conforme a ordem combinada.

---

## 4. Perfis e permissões (RBAC)

Legenda: **C** criar · **L** ler · **E** editar, cancelar ou estornar · **A** aprovar ou fechar ·
**\*** somente dentro do escopo do usuário · **—** sem acesso.

| Recurso | Administrador | Controller | Gestor de Área | Visualizador |
|---|---|---|---|---|
| Usuários e acessos | C L E | L | — | — |
| Empresas e unidades | C L E | C L E (unidades de negócio) | L | L |
| Plano de contas, centros de custo, bancos, parceiros | L | C L E | L\* | L |
| Lançamentos e rateio | — | C L E | L\* | L\* |
| Estorno e cancelamento | — | E | — | — |
| Liquidação e baixa em lote | — | C E | — | — |
| Extratos e conciliação | — | C L E | — | — |
| Fechamento mensal | L | A | L | L |
| Orçamento (versões e metas) | — | C L E + aprovação final | C L E\* no rascunho + A\* do próprio centro de custo | L\* |
| Políticas de controle orçamentário | — | C L E | L\* | — |
| Solicitações de despesa | — | L + A (excesso em modo ALERTA) | C L E\* + A\* (dentro do orçamento; nunca a própria) | — |
| DRE, DFC e indicadores | — | L\* | L\* | L\* |
| Trilha de auditoria | L | L\* | — | — |

**Escopo de dados**

- **Administrador:** global, mas sem acesso a números financeiros (segregação de funções: quem
  administra acessos não mexe em valores).
- **Controller:** subárvores de empresas e unidades que lhe foram concedidas.
- **Gestor de Área:** centros de custo de que é gestor (com os filhos) e os que lhe foram delegados.
- **Visualizador:** subárvores concedidas, só leitura.

**Segregação de funções garantida no banco:** só um Controller ativo fecha o mês e dá a aprovação
final do orçamento; quem aprova uma solicitação nunca é quem a criou; o excesso em modo ALERTA só é
aprovado por Controller, com justificativa.

---

## 5. Desempenho dos relatórios (DRE e DFC)

- **Tabela fato = `lancamentos_rateio`.** Cada linha já carrega empresa, mês de competência, conta,
  centro de custo, unidade, empresa contraparte e valor com sinal. O banco preenche essas colunas a
  partir do lançamento; a API não consegue forjá-las. A DRE é um agrupamento direto nessa tabela.
- **Índice de cobertura parcial** `(empresa_id, competencia) INCLUDE (conta, centro de custo,
  unidade, contraparte, valor_assinado) WHERE vigente`: a consulta é respondida só pelo índice, sem
  ler a tabela.
- **Meses fechados** são lidos das fotografias gravadas no fechamento
  (`fechamentos_saldos_competencia` e `fechamentos_saldos_caixa`), que são ordens de grandeza
  menores. **Meses abertos** são agregados na hora. O orçado entra por `UNION ALL` para o comparativo.
- **Consolidação:** soma da subárvore de empresas (ltree), eliminando operações entre empresas do
  grupo pela coluna de contraparte.
- **Autovacuum mais agressivo** nas tabelas fato, para manter a leitura só pelo índice eficiente.
- **Sem views materializadas na v1:** as fotografias já resolvem o histórico. Réplica de leitura
  só se a carga exigir.
- **Meta:** DRE de 12 meses em menos de 500 ms (p95).

<!-- RESULTADOS-PERF -->

---

## 6. Contrato entre a API e o banco (implementado na Etapa 2)

1. Um middleware gera o `request_id` e obtém o IP real (atrás do proxy).
2. `JwtGuard` e depois `PermissaoGuard` (perfil e escopo); o escopo fica no contexto da requisição.
3. Validação com Zod; dinheiro chega como texto com no máximo 2 casas.
4. Um interceptor abre a transação em READ COMMITTED e, na primeira ida ao banco, grava o contexto:
   `app.usuario_id`, `app.ip`, `app.user_agent`, `app.request_id` e `app.origem`. Os triggers de
   auditoria leem esse contexto. **Sem contexto, o banco recusa a gravação** (`CT009`). O COMMIT
   acontece antes da resposta.
5. Relatórios rodam em transação somente leitura (REPEATABLE READ) com limite de tempo.
6. Falha de login é registrada numa transação própria, em nome do usuário técnico.
7. Tarefas em segundo plano usam origem `job` e são enfileiradas na mesma transação do negócio.

| Erro do banco | HTTP | Significado |
|---|---|---|
| `CT001` | 423 | Período fechado |
| `CT006` ou `55P03` | 423 + `Retry-After` | Fechamento em andamento; tentar de novo |
| `CT003` | 409 | Tentativa de alterar ou apagar algo imutável |
| versão divergente ou `23505` | 409 | Outro usuário alterou o registro, ou duplicidade |
| `40001` ou `40P01` | 1 nova tentativa, depois 409 | Conflito de concorrência |
| `CT002`, `CT004`, `CT005`, `CT007`, `CT008`, `23514`, `23503`, `23502` | 422 | Regra de negócio violada |
| `CT009` | 500 | Defeito da API (gravou sem contexto de auditoria) |
| `57014` | 503 | Consulta passou do tempo limite |

---

## 7. Decisões de arquitetura (resumo das ADRs)

| # | Decisão | Motivo | Alternativa descartada |
|---|---|---|---|
| 1 | Monorepo com validação (Zod) e matriz RBAC no pacote `shared` | Uma única fonte de regras para front e back | Repositórios separados |
| 2 | O PostgreSQL guarda as invariantes (constraints e triggers) | Nenhuma tela, script ou integração fura as regras | Regras só na API |
| 3 | Kysely + migrações em SQL puro, só para frente | SQL explícito e revisável; o DDL é o contrato | ORM com migração gerada |
| 4 | Modelo gerencial de partida simples (título + rateio + liquidação) | É o que a especificação pede; DRE e DFC saem direto | Partidas dobradas completas (contabilidade societária continua no sistema contábil) |
| 5 | Fechamento por marca d'água, com locks e fotografias com hash; sem reabertura | Imutabilidade verificável e relatórios rápidos | Flag por lançamento; reabertura |
| 6 | Auditoria por trigger com contexto por transação; selos encadeados exportados para fora do banco | Não depende de o programador lembrar de auditar; adulteração detectável | Auditoria só na aplicação |
| 7 | `numeric(15,2)` + valores como texto no JSON + decimal.js; rateio pelo maior resto | Exatidão ao centavo de ponta a ponta | `number` do JavaScript |
| 8 | Escopo de dados aplicado na API; Row Level Security adiado | Simplicidade e desempenho na v1; o banco já protege as regras financeiras | RLS desde já |
| 9 | Fila pg-boss dentro do PostgreSQL | Menos infraestrutura; tarefa atômica com o negócio | Redis / BullMQ |
| 10 | JWT de 15 minutos + refresh rotativo no mesmo domínio | Revogação rápida; cookie httpOnly sem CORS | Sessão no servidor; JWT de longa duração |

---

## 8. Testes desta etapa

<!-- RESULTADOS-TESTES -->

---

## 9. Pontos para sua validação

Cada ponto traz a minha recomendação. Basta responder "ok" ou indicar o que muda.

1. **Stack** (seção 2): Next.js + NestJS + PostgreSQL 16. Recomendo manter.
2. **Hospedagem:** a hospedagem compartilhada da Hostinger não oferece PostgreSQL. Recomendo uma VPS
   (4 GB de RAM ou mais) com Docker Compose (PostgreSQL, API, web e Caddy com HTTPS automático) e
   backup externo diário. Alternativa: PostgreSQL gerenciado com servidor no Brasil (LGPD). O ERP
   em PHP atual continua no ar até a v2 ficar pronta.
3. **Estrutura organizacional:** Grupo → Empresa (CNPJ) → Filial (CNPJ) → Unidade de negócio.
   Lançamentos, contas bancárias e fechamentos pertencem à empresa; filial e unidade de negócio são
   dimensões de análise usadas no rateio e no orçamento. Um único plano de contas gerencial para
   todo o grupo, para permitir a consolidação.
4. **Sem reabertura de período:** mês fechado não reabre; tudo se corrige por estorno no mês
   aberto. Se você precisar de reabertura, a alternativa seria: só o Controller, com justificativa,
   guardando as fotografias anteriores.
5. **Estorno só para período fechado:** no mês aberto, corrige-se editando (auditado) ou
   cancelando (com justificativa).
6. **Quinto perfil "Analista Financeiro":** recomendo. Ele lança, liquida e concilia; o Controller
   fica com estorno, aprovações e fechamento (segregação de funções). Sem ele, o Controller faz tudo.
7. **Administrador sem acesso a números:** recomendo. Ele gerencia usuários e acessos e consulta a
   auditoria.
8. **Escopo de dados aplicado na API**, sem Row Level Security na v1.
9. **Regras de orçamento:** base mensal (ou acumulada no ano, conforme a política); o FORECAST
   aprovado prevalece sobre o BUDGET; cada gestor aprova o seu centro de custo e o Controller dá a
   aprovação final. Sem política cadastrada, vale ALERTA com tolerância de 0%.
10. **Orçamento não bloqueia lançamento realizado:** o bloqueio vale para solicitações de despesa.
    Um lançamento realizado (por exemplo, a conta de energia que já chegou) é um fato e só gera
    aviso de estouro.
11. **Operações entre empresas do grupo (intercompany):** são eliminadas na DRE consolidada.
    Precisa ser confirmado agora, porque define o grão das fotografias de fechamento.
12. **DFC na v1:** por empresa, conta bancária e grupo (operacional, investimento e
    financiamento), sem quebra por centro de custo.
13. **Ponto de equilíbrio:** contábil por padrão (custos fixos ÷ margem de contribuição
    percentual); o financeiro (sem depreciação) como opção.

Depois da sua validação começa a **Etapa 2 — Core e autenticação**: base do monorepo, NestJS,
login com JWT e refresh rotativo, guards de perfil e escopo, e o interceptor que grava o contexto de
auditoria em cada transação.

# Modelo de dados — Controladoria v2 (Etapa 1)

PostgreSQL 16 · schemas `erp` (negócio), `audit` (trilha), `ext` (extensões `citext`, `ltree`, `pgcrypto`) · identificadores e mensagens em português (sem acento nos identificadores).
Fonte da verdade: `packages/database/migrations/*.sql` (forward-only). `packages/database/ddl-completo.sql` é a concatenação gerada para revisão.

Regras inegociáveis e como o banco as impõe (resumo):

| Regra | Imposição |
|---|---|
| Período fechado é imutável; correção só por estorno em período aberto | marca d'água `erp.periodo_fechado` + gatilhos `b10_*`/`b20_*` em lançamentos, rateio, liquidações, transferências (CT001) |
| Dinheiro é `numeric(15,2)` (nunca float/money) | domínios `erp.dinheiro*`; teste `t12` varre o catálogo |
| Sem exclusão física; cancelar/inativar com justificativa ≥ 10 caracteres | gatilho `a30_sem_delete` + ausência de GRANT DELETE + `erp.motivo_valido` nos CHECKs |
| Toda criação/edição/estorno/cancelamento é auditada (usuário, data/hora, IP, antes/depois) | gatilho `z90_auditoria` → `audit.fn_registrar_alteracao`; contexto ausente → CT009 |

## 1. Diagrama (ER)

```mermaid
erDiagram
  empresas_unidades ||--o{ empresas_unidades : "parent_id (GRUPO>EMPRESA>FILIAL>UNIDADE_NEGOCIO)"
  empresas_unidades ||--o{ centros_custo : "empresa_id"
  empresas_unidades ||--o{ contas_bancarias : "empresa_id"
  empresas_unidades ||--o| parametros_empresa : "empresa_id"
  empresas_unidades ||--o{ parceiros : "empresa_grupo_id (intercompany)"
  empresas_unidades ||--o{ usuarios_unidades_acesso : "unidade_id"
  usuarios ||--o{ usuarios_unidades_acesso : "usuario_id"
  usuarios ||--o{ usuarios_centros_custo_acesso : "usuario_id"
  centros_custo ||--o{ usuarios_centros_custo_acesso : "centro_custo_id"
  usuarios ||--o{ sessoes_refresh : "usuario_id"
  usuarios }o--o| centros_custo : "centro_custo_id (lotacao)"
  centros_custo }o--o| usuarios : "gestor_id"
  centros_custo ||--o{ centros_custo : "parent_id"
  plano_contas_tipos ||--o{ plano_contas : "tipo"
  plano_contas ||--o{ plano_contas : "conta_pai_id"
  empresas_unidades ||--o{ lancamentos : "empresa_id"
  plano_contas ||--o{ lancamentos : "plano_conta_id"
  parceiros ||--o{ lancamentos : "parceiro_id"
  contas_bancarias ||--o{ lancamentos : "conta_bancaria_id (esperada)"
  lancamentos ||--o{ lancamentos : "estorno_de_id / lancamento_relacionado_id"
  solicitacoes_despesa ||--o| lancamentos : "solicitacao_id (UNIQUE)"
  lancamentos ||--|{ lancamentos_rateio : "lancamento_id"
  centros_custo ||--o{ lancamentos_rateio : "centro_custo_id"
  empresas_unidades ||--o{ lancamentos_rateio : "unidade_id"
  lancamentos ||--o{ lancamentos_liquidacoes : "lancamento_id"
  contas_bancarias ||--o{ lancamentos_liquidacoes : "conta_bancaria_id (BANCARIA)"
  lancamentos ||--o| lancamentos_liquidacoes : "lancamento_abatimento_id (ABATIMENTO)"
  lancamentos_liquidacoes ||--o| lancamentos_liquidacoes : "estorno_de_id"
  contas_bancarias ||--o{ transferencias : "conta_origem_id / conta_destino_id"
  transferencias ||--o| transferencias : "estorno_de_id"
  empresas_unidades ||--o{ fechamentos_mensais : "empresa_id (UNIQUE empresa+competencia)"
  fechamentos_mensais ||--o{ fechamentos_saldos_competencia : "fechamento_id"
  fechamentos_mensais ||--o{ fechamentos_saldos_caixa : "fechamento_id"
  contas_bancarias ||--o{ extratos_importacoes : "conta_bancaria_id"
  extratos_importacoes ||--o{ extratos_transacoes : "importacao_id"
  extratos_transacoes ||--o{ conciliacoes : "extrato_transacao_id"
  lancamentos_liquidacoes ||--o| conciliacoes : "liquidacao_id (ativa)"
  transferencias ||--o{ conciliacoes : "transferencia_id (por conta)"
  empresas_unidades ||--o{ orcamentos_versoes : "empresa_id"
  orcamentos_versoes ||--o{ orcamentos : "versao_id"
  orcamentos_versoes ||--o{ orcamentos_aprovacoes_cc : "versao_id"
  centros_custo ||--o{ orcamentos_aprovacoes_cc : "centro_custo_id"
  plano_contas ||--o{ orcamentos : "plano_conta_id"
  centros_custo ||--o{ orcamentos : "centro_custo_id"
  empresas_unidades ||--o{ orcamento_politicas : "empresa_id"
  empresas_unidades ||--o{ solicitacoes_despesa : "empresa_id"
  orcamentos_versoes ||--o{ solicitacoes_despesa : "versao_orcamento_id (snapshot)"
  usuarios ||--o{ solicitacoes_despesa : "solicitante_id / aprovador_id"
  audit_logs }o..o{ usuarios : "usuario_id (sem FK de proposito)"
  selos ||..o{ audit_logs : "faixa de txid (xid8)"

  empresas_unidades { bigint id PK
    enum tipo
    bigint parent_id FK
    ltree caminho
    erp_cnpj cnpj }
  usuarios { bigint id PK
    citext email UK
    enum perfil
    boolean ativo }
  plano_contas { bigint id PK
    varchar codigo_estrutural UK
    varchar tipo FK
    bigint conta_pai_id FK
    boolean analitica
    ltree caminho }
  centros_custo { bigint id PK
    bigint empresa_id FK
    bigint parent_id FK
    bigint unidade_id FK
    bigint gestor_id FK
    boolean analitico }
  lancamentos { bigint id PK
    bigint empresa_id FK
    enum tipo
    enum status
    numeric_15_2 valor_total
    date data_competencia
    smallint sinal
    numeric_15_2 valor_assinado }
  lancamentos_rateio { bigint id PK
    bigint lancamento_id FK
    bigint centro_custo_id FK
    bigint unidade_id FK
    numeric_15_2 valor
    date competencia
    numeric_15_2 valor_assinado
    boolean vigente }
  lancamentos_liquidacoes { bigint id PK
    enum forma
    date data_pagamento
    numeric_15_2 valor
    numeric_15_2 valor_assinado }
  fechamentos_mensais { bigint id PK
    bigint empresa_id FK
    date competencia
    bytea hash_saldos }
  audit_logs { bigint id PK
    timestamptz criado_em PK
    text tabela
    enum acao
    jsonb dados_anteriores
    jsonb dados_novos
    xid8 txid }
```

Tabelas não desenhadas por brevidade têm as mesmas convenções: `criado_em/criado_por` (e `atualizado_em/atualizado_por/versao` nas mutáveis), `metadata jsonb`.

## 2. Convenções transversais

* **PK** `bigint GENERATED ALWAYS AS IDENTITY` (exceções: vínculos com PK composta; `sessoes_refresh.id uuid`; `audit.audit_logs` usa sequence explícita porque PG16 não suporta IDENTITY em tabela particionada). `empresas_unidades.id < 2^31` (`ck_eu_id_int4`) porque entra como `int4` no advisory lock do período.
* **Domínios** (`0001`): `erp.dinheiro`, `erp.dinheiro_positivo`, `erp.dinheiro_nao_negativo` (numeric(15,2)), `erp.percentual` (numeric(9,6), 0 < p ≤ 100), `erp.competencia` (dia 1), `erp.cnpj` (char(14) com dígitos verificadores). `numeric(15,2)` **arredonda silenciosamente a 3ª casa**: a API valida ≤ 2 casas.
* **ENUMs** apenas para conjuntos estáveis. Qualquer `ALTER TYPE ... ADD VALUE` futuro vai em migração própria (um arquivo só com o `ALTER TYPE`), porque o valor novo não pode ser usado na mesma transação.
* **Identidade não forjável** (`a10_identidade_ins`, `a11_mutavel_ins`, `a20_identidade_upd`): `criado_em/criado_por` são sempre sobrescritos; `atualizado_*` e `versao` são forçados no UPDATE (`versao = OLD.versao + 1`; a API faz `UPDATE ... WHERE id=$1 AND versao=$2`). Colunas de ator de cada transição são forçadas por gatilhos específicos: `cancelado_por/em`, `inativado_por/em`, `aprovado_por/em`, `decidido_por/em`, `aprovador_id`, `desfeita_por/em`, `fechado_por/em`.
* **Exclusão lógica de cadastros** (`erp.tg_inativacao`, `a15_inativacao`): `ativo ⇔ (motivo_inativacao, inativado_em, inativado_por) todos NULL`; inativar exige motivo `erp.motivo_valido` (≥ 10 caracteres após `btrim`); reativar limpa os três (o histórico fica em `audit_logs` como `INATIVACAO`/`REATIVACAO`). Vale para `empresas_unidades, usuarios, plano_contas, centros_custo, parceiros, contas_bancarias, orcamento_politicas`. Inativar nó pai com filhos ativos → CT007.
* **Regra única de justificativa**: `erp.motivo_valido(text)` (≥ 10 caracteres após trim) usada em todos os CHECKs de motivo (`motivo_cancelamento` de lançamentos/solicitações/versões, `motivo_inativacao`, `ignorado_motivo`, `desfeita_motivo`, rejeição de orçamento por CC, `motivo_decisao`).
* **search_path**: banco configurado com `erp, ext` (operadores de `citext`/`ltree` ficam visíveis em qualquer sessão; sem isso `email = 'X'` viraria comparação case-sensitive). Toda função plpgsql/SECURITY DEFINER fixa `SET search_path = pg_catalog, ext, pg_temp` e qualifica `erp.*`/`audit.*`. Somente `erp_owner` tem CREATE em `erp`, `audit`, `ext` (teste `t01`). Logins da API devem usar `ALTER ROLE ... SET search_path = erp, ext`.
* **Gatilhos e ordem**: nomes definem a ordem de disparo (`a10 < a11 < a15 < a20 < a30 < a31 < b10 < b20 < c* < z90_auditoria`). A auditoria é sempre o último AFTER.
* **GENERATED columns** nunca são lidas em BEFORE (PostgreSQL as calcula depois): comparações usam `to_jsonb(NEW) - <colunas geradas>`.

## 3. Módulos, invariantes e objetos que as impõem

### 3.1 Fundação (`0001`) e erros
Funções: `erp.levantar`, `erp.contexto_usuario_id`, `erp.contexto_exigir`, `erp.motivo_valido`, `erp.cnpj_valido`, `erp.cpf_valido`; gatilhos genéricos `erp.tg_identidade_ins/_upd`, `tg_mutavel_ins`, `tg_sem_delete`, `tg_sem_truncate`, `tg_somente_insercao`, `tg_inativacao`. Helper de migração `erp.anexar_padrao(regclass, modo, ...)` (modos `MUTAVEL`, `MUTAVEL_INATIVAVEL`, `INSERT_ONLY`, `LINK`, `INSERT_ONLY_SEM_ATOR`) cria o conjunto padrão de gatilhos e **não é executável pela aplicação**.

### 3.2 Auditoria (`0002`)
| Invariante | Objeto |
|---|---|
| Toda escrita em tabela de negócio grava usuário, IP, user-agent, request_id, origem, antes/depois | `audit.fn_registrar_alteracao` (SECURITY DEFINER) via gatilho `z90_auditoria` |
| UPDATE guarda só as chaves alteradas (+ `campos_alterados`); sem mudança relevante não grava | idem (`atualizado_*`, `versao` e colunas denormalizadas são ignoradas) |
| Colunas sensíveis mascaradas `'***'` (`usuarios.senha_hash`) | 3º argumento do gatilho |
| Ações: `INSERT, UPDATE, DELETE, CANCELAMENTO, ESTORNO, INATIVACAO, REATIVACAO, EVENTO` | `audit.acao` (derivadas por `fn_registrar_alteracao`) |
| Contexto ausente/ inválido → CT009; `origem ∈ {api,job,migracao}`; `origem='api'` exige `app.ip` | `audit.fn_contexto` |
| Append-only (inclusive para o dono) | `a20_somente_anexar`, `a21_sem_truncate` (tabela e partições); sem GRANT de escrita |
| Eventos de aplicação (`LOGIN_SUCESSO`, `EXPORTACAO`, `FECHAMENTO`...) | `audit.registrar_evento` (SECURITY DEFINER) |
| Partições mensais (UTC) + `DEFAULT` | `audit.garantir_particoes(n)`; monitoramento `audit.particao_default_com_linhas()` |
| Detecção de adulteração | `audit.selos` + `audit.selar()` + `audit.verificar_selos()` |

**Selos (xid8)**: `selar()` cobre as linhas com `txid >= último xid_ate` e `txid < pg_snapshot_xmin(pg_current_snapshot())` (todas essas transações já terminaram), ordenadas por `(txid, id)`; `hash = sha256(hash_anterior || sha256 de cada linha)`. `verificar_selos()` devolve o **primeiro** selo inconsistente (conteúdo, quantidade, encadeamento ou faixa). **Os hashes dos selos devem ser exportados para armazenamento WORM fora do banco** (job da Etapa 2): quem controla o banco poderia recalcular a cadeia inteira. Linhas ainda não seladas não são verificadas; rode `selar()` com frequência.

### 3.3 Organização e usuários (`0003`)
| Invariante | Objeto |
|---|---|
| Árvore `GRUPO > EMPRESA > FILIAL > UNIDADE_NEGOCIO`; GRUPO é raiz; EMPRESA/FILIAL têm CNPJ | `ck_eu_grupo_raiz`, `ck_eu_cnpj`, `erp.tg_empresas_unidades_hierarquia` (`b10_hierarquia`, CT007) |
| `parent_id`, `tipo`, `caminho` imutáveis (sem mover subárvores) | idem (CT003) |
| `caminho` ltree = pai.caminho ‖ id; consulta de subárvore `caminho <@` | gatilho + `ix_eu_caminho` (GiST) |
| EMPRESA ancestral | `erp.empresa_da_unidade`, `erp.validar_empresa` |
| e-mail único case-insensitive; senha argon2id | `uq_usuarios_email` (citext), `ck_usuarios_senha_argon2id` |
| escopo de dados do usuário | `usuarios_unidades_acesso`, `usuarios_centros_custo_acesso` (delegações) — PK composta, DELETE físico permitido e auditado |
| refresh tokens (somente sha256) | `sessoes_refresh` (sem auditoria de linha; eventos via `registrar_evento`) |

### 3.4 Cadastros (`0004`)
| Invariante | Objeto |
|---|---|
| `plano_contas_tipos` dirige DRE/DFC (seed; `erp_app` só lê) | tabela + privilégios |
| `codigo_estrutural` `^[0-9]+(\.[0-9]+)*$`; filho estende o código do pai em 1 nível; pai sintético; tipo do filho = tipo do pai tipado | `ck_pc_codigo`, `erp.tg_plano_contas_regras` (CT007) |
| `nivel = 1 ⇔ sem pai`; analítica exige tipo | `ck_pc_nivel_pai`, `ck_pc_analitica_tipada` |
| `codigo_estrutural`/`conta_pai_id` imutáveis; tipo imutável com movimento; analítica não muda com filhos/movimento | gatilho (CT003/CT005/CT007) + `erp.conta_tem_movimento` |
| CC: empresa EMPRESA, pai sintético da mesma empresa, unidade dentro da subárvore, `parent_id/empresa_id` imutáveis | `erp.tg_centros_custo_regras` |
| Parceiro: CPF/CNPJ válidos e únicos; `empresa_grupo_id` = EMPRESA (intercompany) | `ck_parceiros_documento`, `uq_parceiros_documento`, `tg_parceiros_regras` |
| Conta bancária: não-CAIXA exige banco/agência/número; única por empresa; `saldo_inicial` imutável após movimento | `ck_cb_dados`, `uq_cb_banco_agencia_numero`, `tg_contas_bancarias_regras` |
| Validadores reutilizados | `erp.validar_conta_analitica`, `erp.validar_cc_analitico`, `erp.validar_unidade` |

### 3.5 Fechamento — base (`0005`) e `fechar_mes` (`0009`)
| Invariante | Objeto |
|---|---|
| **Marca d'água**: fechado ⇔ `data < max(competencia fechada)+1 mês` (o 1º fechamento também congela os meses anteriores) | `erp.periodo_fechado` (usa `uq_fechamentos_empresa_competencia`, varredura reversa) |
| Serialização escritor × fechamento | `erp.travar_periodo(empresa, exclusivo)`: advisory `(7301, empresa_id::int4)`; CT005 se isolamento ≠ READ COMMITTED |
| Fechamento sequencial, só de mês encerrado, imutável, sem reabertura | gatilho `b10_regras` (vale até para inserção direta do dono) + `a20_somente_insercao` |
| Só CONTROLLER ativo fecha; `lock_timeout 5s` → CT006 | `erp.fechar_mes` (SECURITY DEFINER, `SET lock_timeout`) |
| Snapshot nasce completo: grão `plano_conta × CC × unidade × contraparte_empresa_id` (competência) e `conta × plano × contraparte` (caixa) | `fechamentos_saldos_competencia/_caixa` (`UNIQUE NULLS NOT DISTINCT`), `erp.apurar_saldos_competencia/_caixa` |
| Verificação de integridade do snapshot | `fechamentos_mensais.hash_saldos`; `erp.hash_saldos_fechamento(id)` (do gravado) × `erp.hash_saldos_apurado(empresa, mes)` (reagregação viva) — job da Etapa 2 compara |
| `erp_app` não escreve em `fechamentos_*` | sem GRANT INSERT/UPDATE; só `fechar_mes` |

`total_receitas`/`total_despesas`: soma líquida de `valor_assinado` por natureza da conta (RECEITA / −DESPESA); `resultado = Σ valor_assinado` (CHECK `resultado = receitas − despesas`).

### 3.6 Lançamentos e rateio (`0007`)
| Invariante | Objeto |
|---|---|
| Valor > 0, `valor_pago ≤ valor_total`, coerência status × valor_pago × data_pagamento | `ck_lanc_pago`, `ck_lanc_status_pago`, `ck_lanc_data_pagamento` |
| Soft delete: cancelar exige motivo ≥ 10; só ABERTO/EFETIVADO sem pagamento e sem estorno ativo; cancelado é imutável | `ck_lanc_cancelamento`, `ck_lanc_motivo`, `erp.tg_lancamentos_upd` (CT005/CT003) |
| **Período fechado**: INSERT/UPDATE/cancelamento → CT001; em período fechado só `status`, `valor_pago`, `data_pagamento` podem mudar (lista branca; status só entre ABERTO/PARCIAL/LIQUIDADO/ESTORNADO) | `erp.tg_lancamentos_ins`, `tg_lancamentos_upd` |
| Mover `data_competencia` para dentro de período fechado → CT001 | idem |
| `valor_pago`/`data_pagamento`/status só mudam coerentes com as liquidações reais | `erp.pagamento_derivado` + `tg_lancamentos_upd` (CT005) |
| `empresa_id, tipo, origem, parceiro_id, estorno_de_id, solicitacao_id, lancamento_relacionado_id, contraparte_empresa_id` imutáveis (contraparte é snapshot do parceiro) | `tg_lancamentos_upd` (CT003) |
| **Estorno só se a competência do original está FECHADA**; mesma empresa/tipo/conta/valor; não estorna cancelado/estorno; 1 estorno ativo por original; competência do estorno aberta | `tg_lancamentos_ins`, `uq_lanc_estorno_ativo` |
| Original ABERTO/PARCIAL → `ESTORNADO` (valor_pago mantido; LIQUIDADO permanece); cancelar o estorno reabre o original | `tg_lancamentos_pos_ins`, `tg_lancamentos_pos_upd`; CHECK `ESTORNADO ⇒ valor_pago < valor_total` |
| Estorno espelha o rateio ativo do original; checagens de "ativo" não valem para estorno | `tg_lancamentos_pos_ins`, `tg_rateio_regras` |
| Reclassificação = estorno + lançamento `origem='RECLASSIFICACAO'` (sem caixa, EFETIVADO) com `lancamento_relacionado_id` | `ck_lanc_relacionado`, `ck_lanc_reclassificacao` |
| Rateio: ≥ 1 linha ativa; Σ valor = valor_total; Σ% = 100 (±0,0001); valor de linha PERCENTUAL = `round((total − Σ VALOR) × pct/100, 2)` ±0,01 — verificado **no COMMIT**, restrito ao lançamento | constraint triggers `ct_rateio_lancamento_ins/_upd`, `ct_rateio_linha` → `erp.verificar_rateio(id)` (CT002) |
| CC analítico/ativo/da mesma empresa; unidade na subárvore da empresa e = unidade padrão do CC | `tg_rateio_regras` → `validar_cc_analitico`, `validar_unidade` (CT007) |
| Editar rateio = inativar linhas + inserir novas; linha só muda `ativo true→false`; denormalizadas não forjáveis | `tg_rateio_regras` (CT003), `uq_rateio_ativo` |
| Fato da DRE: `empresa_id, data_competencia, competencia, plano_conta_id, contraparte_empresa_id, valor_assinado, vigente` sempre copiados do pai | `tg_rateio_regras`; propagação `tg_lancamentos_pos_upd` (só quando mudam data/conta/cancelado) |

### 3.7 Liquidações e transferências (`0008`) — INSERT-ONLY
| Invariante | Objeto |
|---|---|
| `forma ∈ {BANCARIA, ABATIMENTO}`; BANCARIA ⇒ conta, ABATIMENTO ⇒ lançamento de desconto | `ck_liq_forma` |
| ABATIMENTO: lançamento `origem='DESCONTO'`, EFETIVADO, mesma empresa, tipo oposto, relacionado ao título, `valor_total = valor`; abate uma vez | `tg_liquidacoes_ins` (CT005), `uq_liq_abatimento` |
| Não liquida CANCELADO/EFETIVADO/ESTORNADO nem título sem caixa | `tg_liquidacoes_ins` (CT005) |
| Líquido pago (liquidações − reversões) ∈ [0, valor_total] | idem |
| Data de pagamento em mês fechado → CT001; pagar em mês aberto título de competência fechada é permitido | idem |
| Reversão = nova linha (`estorno_de_id`, 1 por original, não reverte reversão) | `uq_liq_estorno` + gatilho |
| Recalcula `valor_pago/status/data_pagamento` do título | `tg_liquidacoes_pos` (AFTER INSERT) |
| Denormalizadas (`empresa_id, plano_conta_id, contraparte_empresa_id, competencia, valor_assinado`) | `tg_liquidacoes_ins` |
| Transferências: mesma empresa, contas distintas e ativas, data em período aberto, reversão por `estorno_de_id` | `ck_transf_contas`, `tg_transferencias_ins` |

Exemplo: título PAGAR 100 pago com 5 de desconto ⇒ `BANCARIA 95` + `ABATIMENTO 5` ligada a um lançamento `DESCONTO` RECEBER 5 EFETIVADO (sem caixa) ⇒ DRE −95, DFC −95.

### 3.8 Conciliação bancária (`0010`)
| Invariante | Objeto |
|---|---|
| O mesmo arquivo não entra duas vezes na conta | `uq_ei_arquivo (conta, sha256)` |
| Dedupe de transações (bancos repetem FITID) | `uq_et_dedupe (conta, fitid, data, valor)`; CSV: `fitid = hash(data,valor,descrição,documento) ‖ ':' ‖ ordinal` |
| Transação CONCILIADO ⇔ Σ conciliações ativas = valor (exato); senão PENDENTE; IGNORADO exige motivo e não tem conciliação ativa | `erp.status_derivado_transacao`, `tg_extratos_transacoes_regras`, `tg_conciliacoes_pos` (CT008) |
| `conciliacoes.valor` = `valor_assinado` da liquidação BANCÁRIA da mesma conta, ou a perna da transferência naquela conta (origem −, destino +, reversão invertida) | `tg_conciliacoes_regras` (CT008) |
| Liquidação concilia uma vez; perna de transferência uma vez; desfazer = `ativo true→false` com motivo | `uq_conc_liquidacao`, `uq_conc_transferencia`, `ck_conc_*` |

### 3.9 Orçamento e controle de despesa (`0006`, `0011`)
| Invariante | Objeto |
|---|---|
| Versão `RASCUNHO → EM_APROVACAO → APROVADO → SUBSTITUIDO`; `CANCELADO` só de RASCUNHO/EM_APROVACAO, com motivo ≥ 10 e ator forçado | `erp.tg_orcamentos_versoes_regras` (CT005), `ck_ov_*` |
| Versão e linhas congeladas fora do RASCUNHO; "remover" linha = `valor_previsto = 0` | `tg_orcamentos_versoes_regras`, `tg_orcamentos_regras` (CT003) |
| Um APROVADO por (empresa, ano, tipo); FORECAST aprovado substitui o anterior | `uq_ov_aprovado` + gatilho |
| Aprovação por CC (gestor, delegado ou CONTROLLER); versão só APROVADA com todos os CCs com linhas aprovados e por CONTROLLER ativo | `orcamentos_aprovacoes_cc`, `tg_oacc_regras`, `tg_orcamentos_versoes_regras` |
| Grão `UNIQUE NULLS NOT DISTINCT (versão, ano, mês, conta, CC, unidade)`; unidade opcional | `uq_orc_grao` |
| `valor_assinado`: RECEITA +, DESPESA − | `tg_orcamentos_regras` |
| `erp.analisar_orcamento(...)`: versão controladora = FORECAST aprovado, senão BUDGET; política mais específica (CC+conta > conta > CC > padrão; default ALERTA/0%); base `MENSAL` ou `ACUMULADO_ANO` | função em `0011` |
| Solicitação: snapshot **sempre** sobrescrito pelo gatilho (valores da API ignorados); BLOQUEIO+excede ⇒ CT004; ALERTA+excede ⇒ justificativa ≥ 10 e aprovador CONTROLLER (CT005); aprovador ≠ solicitante; solicitante/aprovador/decididor forçados do contexto | `erp.tg_solicitacoes_regras`, `ck_sol_*`; lock `pg_advisory_xact_lock(hashtextextended('orc:empresa:conta:cc',0))` antes de ler realizado |
| Lançamento com `solicitacao_id` exige solicitação APROVADA (mesma empresa/conta/valor, PAGAR) e a marca EFETIVADA na mesma transação | `tg_lancamentos_solicitacao` (BEFORE), `tg_lancamentos_efetiva_solicitacao` (AFTER), `ck_lanc_solicitacao` |
| **Lançamentos realizados nunca são bloqueados pelo orçamento** (fatos contábeis); a API exibe alerta não bloqueante via `analisar_orcamento` | não há colunas de excesso em `lancamentos` (teste `t09`) |

Convenção de variação: **variação = realizado − orçado; favorável ⇔ variação > 0** (para contas de DESPESA a exibição inverte o rótulo; o banco só guarda os fatos com sinal).

## 4. Erros (SQLSTATE classe `CT`)

`RAISE EXCEPTION USING ERRCODE='CTnnn', MESSAGE='<pt-BR>', DETAIL='<json máquina-legível>'` (via `erp.levantar`). Violações de CHECK/UNIQUE/FK mantêm os SQLSTATE padrão (23514/23505/23503) e a API deve mapeá-los para 422/409.

| SQLSTATE | Nome | HTTP | Quando |
|---|---|---|---|
| CT001 | PERIODO_FECHADO | 423 | escrita dependente de período fechado (lançamento, rateio, liquidação, transferência, linha FORECAST de orçamento) |
| CT002 | RATEIO_INVALIDO | 422 | soma/percentual/linha PERCENTUAL do rateio no COMMIT |
| CT003 | IMUTAVEL | 409 | DELETE/TRUNCATE físico, UPDATE em INSERT-ONLY/append-only, coluna imutável, registro final; estorno salvo; rateio de estorno fora do espelho; valor/conta/CC de lançamento vindo de solicitação; perfil/ativo/senha do usuário 1 |
| CT004 | ORCAMENTO_BLOQUEADO | 422 | solicitação sobre orçamento com política BLOQUEIO |
| CT005 | ESTADO_INVALIDO | 422 | transição/estado inválido, motivo curto, perfil errado (fechamento, aprovação), isolamento ≠ READ COMMITTED, estorno em período aberto, liquidação em título que não aceita, nova liquidação em título com estorno ativo (H1), cancelar/alterar DESCONTO referenciado por ABATIMENTO (H2), primeiro fechamento que não é o mês mais antigo com movimento (H4), motivo de estorno ausente (M4), próprio perfil (S2) |
| CT006 | FECHAMENTO_OCUPADO | 423 | `lock_timeout` ao fechar (repetível) |
| CT007 | HIERARQUIA_INVALIDA | 422 | referência/hierarquia inválida (empresa, CC, conta, unidade, pai) |
| CT008 | CONCILIACAO_INVALIDA | 422 | conciliação inconsistente |
| CT009 | CONTEXTO_AUSENTE | 500 | `app.usuario_id/ip/origem` ausentes ou inválidos (bug da API) |
| 42501 | (privilégio) | 403/500 | tentativa direta de escrita em tabela protegida |

## 5. Convenções de sinal

* `lancamentos.sinal`: RECEBER **+1**, PAGAR **−1**; estorno **inverte**. `valor_assinado = valor_total × sinal` (efeito no resultado). O mesmo sinal vai para `lancamentos_rateio.valor_assinado` e `lancamentos_liquidacoes.valor_assinado` (liquidação: reversão inverte).
* `orcamentos.valor_assinado`: RECEITA **+**, DESPESA **−**; `valor_previsto` é sempre ≥ 0.
* DRE = Σ `rateio.valor_assinado` (vigente) por tipo de conta × mês. `solicitações/analisar_orcamento` trabalham com despesa positiva (`realizado = −Σ valor_assinado`).
* Conciliação: `extratos_transacoes.valor` + crédito / − débito; igual a `valor_assinado` da liquidação (ou perna da transferência: origem −, destino +).
* Subtotais da DRE (Etapa 5): RL = 10+20; MC = RL+30+40; EBITDA = MC+50; EBIT = EBITDA+60; LAIR = EBIT+70+71+80+81; LL = LAIR+90 (códigos de `ordem_dre`).

## 6. Papéis e privilégios

Cinco grupos NOLOGIN (criados em `0000`): `erp_owner` (dono dos objetos), `erp_app` (API, sem poder administrativo), `erp_admin` (gestão de usuários/acessos), `erp_job` (jobs de auditoria/partições), `erp_leitura` (BI). Logins são membros dos grupos; o login do dia a dia da API é membro de `erp_app` (e de `erp_admin` só no serviço/rotas administrativas).

| | `erp_owner` | `erp_app` | `erp_admin` | `erp_job` | `erp_leitura` | PUBLIC |
|---|---|---|---|---|---|---|
| Tabelas normais `erp.*` | tudo (gatilhos valem) | SELECT, INSERT (colunas, sem `id`/geradas), UPDATE | idem `erp_app` | SELECT | SELECT (por tabela) | nada |
| INSERT-ONLY (liquidações, transferências, importações de extrato) | tudo (UPDATE barrado) | SELECT, INSERT | idem | SELECT | SELECT | nada |
| `fechamentos_*`, `plano_contas_tipos` | tudo | SELECT (escrita só por `erp.fechar_mes`) | SELECT | SELECT | SELECT | nada |
| `usuarios` | tudo | INSERT **não**; UPDATE só `nome, tentativas_login_falhas, bloqueado_ate, ultimo_login_em, metadata` | INSERT e UPDATE de `perfil, ativo, motivo_inativacao, senha_hash, email, centro_custo_id` | SELECT | SELECT sem `senha_hash` | nada |
| `usuarios_unidades_acesso`, `usuarios_centros_custo_acesso` | tudo | SELECT | INSERT, DELETE | SELECT | SELECT | nada |
| `sessoes_refresh` (auditada, `token_hash` mascarado, sem TRUNCATE) | tudo | SELECT, INSERT (usuário ativo), UPDATE só `revogado_em, motivo_revogacao, substituido_por` | idem UPDATE | SELECT, **DELETE** (expurgo) | nenhum | nada |
| DELETE em geral | barrado (CT003) | não | só tabelas de acesso | só `sessoes_refresh` | não | nada |
| schema `audit` | tudo | SELECT; EXECUTE `registrar_evento` (allow-list) | idem | SELECT; EXECUTE `registrar_evento`, `selar`, `verificar_selos`, `garantir_particoes`, `particao_default_com_linhas` | nenhum | nada |
| Sequências | dono | sem USAGE (identity gerada; INSERT exclui `id`) | idem | — | — | nada |
| EXECUTE `erp.*` | tudo | padrão exceto `anexar_padrao`, `travar_periodo_exclusivo`, `fechar_mes` | idem `erp_app` | idem | `empresa_da_unidade, periodo_fechado, hoje, analisar_orcamento` | revogado |

Regras de segregação (RBAC): `erp_app` não consegue gravar `perfil`/`ativo`/`senha_hash` (a trava é o privilégio de coluna, não só a aplicação). O usuário 1 (Sistema) só tem perfil/ativo/senha alterados por membros de `erp_owner` (CT003); ninguém altera o próprio perfil (CT005). `fechar_mes` só é executável por membros de `erp_owner`/CONTROLLER via papel dedicado da API de fechamento (perfil validado no banco).

Funções SECURITY DEFINER (lista fechada, testada em `t11`): `erp.fechar_mes`, `erp.travar_periodo`, `erp.travar_periodo_exclusivo`, `erp.travar_orcamento`, `audit.fn_registrar_alteracao`, `audit.registrar_evento` (wrapper com allow-list), `audit.selar`, `audit.verificar_selos`, `audit.garantir_particoes`, `audit.particao_default_com_linhas` — dono `erp_owner`, `search_path` fixo, EXECUTE revogado de PUBLIC. `audit._registrar_evento` (interna, sem allow-list) é só do dono.

Eventos de auditoria permitidos ao wrapper público: `LOGIN_SUCESSO, LOGIN_FALHA, LOGOUT, TOKEN_REUSO_DETECTADO, EXPORTACAO, RELATORIO_GERADO, SENHA_ALTERADA` (`FECHAMENTO` é reservado a `fechar_mes`). Limites: `dados` <= 16 KB, `tabela` <= 63, `registro_id` <= 200, `user_agent` <= 512.

Contexto de auditoria (S5): `app.origem='migracao'` só para membros de `erp_owner`; `'job'` só para membros de `erp_job`; `app.ip` é obrigatório em toda sessão `erp_app`/`erp_admin`. A checagem usa `session_user` (não muda com `SET ROLE`).

Selos (S1): `audit.selos` tem `UNIQUE(xid_de)` e `UNIQUE NULLS NOT DISTINCT(hash_anterior)` (a cadeia não bifurca); `selar()` exige READ COMMITTED e calcula o limite depois do advisory lock.

Bootstrap sem superusuário (`0000`): roda como `dba` (LOGIN CREATEROLE NOSUPERUSER, dono do banco). Cria os 5 grupos, schema `ext`, schemas `erp`/`audit`, revoga tudo de PUBLIC. `createrole_self_grant='set, inherit'` dá ao `dba` SET/INHERIT temporariamente; **ao final do `0000` o dba perde SET e INHERIT dos 5 grupos (mantém só ADMIN)**: não consegue assumir `erp_owner`. A credencial do migrador **equivale ao dono**: guardar offline, usar só no deploy, nunca no runtime. `pgTAP` (não-trusted) é criado pelo superusuário somente no banco de teste.

**Hardening opcional de superusuário** (`scripts/hardening-superusuario.sql`, executado uma vez por cluster por um superusuário; `test.sh`/`perf.sh` o aplicam): revoga de PUBLIC `pg_advisory_*` e `lo_*` (large objects), concede ao `erp_owner` o que as funções SECURITY DEFINER precisam, ao dba as variantes bigint de lock usadas pelo `migrate.sh`, e `GRANT SET ON PARAMETER temp_file_limit` (grant global do cluster) ao dba para criar logins com esse limite. Sem o script o sistema funciona, mas `erp_app` ainda consegue tomar o advisory de período diretamente (negação de serviço) — as funções `travar_*` já são SECURITY DEFINER e testadas com e sem o script.

Logins (fora das migrações; exemplo com limites de papel):

```sql
-- como dba:
SET createrole_self_grant = 'set, inherit';
CREATE ROLE erp_migrador LOGIN PASSWORD '...' ;          -- migrate.sh concede erp_owner a ele após o 0000
CREATE ROLE erp_api LOGIN PASSWORD '...' IN ROLE erp_app CONNECTION LIMIT 50;
ALTER ROLE erp_api SET search_path = erp, ext;
ALTER ROLE erp_api SET statement_timeout = '60s';
ALTER ROLE erp_api SET idle_in_transaction_session_timeout = '30s';
ALTER ROLE erp_api SET lock_timeout = '10s';
ALTER ROLE erp_api SET temp_file_limit = '1GB';           -- requer o grant do hardening
CREATE ROLE erp_bi  LOGIN PASSWORD '...' IN ROLE erp_leitura CONNECTION LIMIT 10;
```

Logins de teste: `erp_teste` (união app+admin, usado nos `t*.sql` cujas fixtures criam usuários), `erp_teste_app`, `erp_teste_admin`, `erp_teste_job`, `erp_teste_leitura`, todos com os timeouts acima.

## 7. Ordem de locks (evita deadlock)

Toda escrita dependente de período obedece à mesma sequência:

1. advisory do período da empresa — `erp.travar_periodo(empresa)` (compartilhado, SECURITY DEFINER; escritores) / `erp.travar_periodo_exclusivo(empresa)` (só dono; `fechar_mes`). A assinatura antiga `travar_periodo(bigint, boolean)` foi removida;
2. linha do lançamento pai (`FOR UPDATE` em liquidação/estorno; `FOR NO KEY UPDATE` em rateio);
3. linhas filhas e tabelas relacionadas (rateio, liquidações, solicitação, transação de extrato);
4. advisory de orçamento `erp.travar_orcamento(empresa, conta, cc)` (SECURITY DEFINER; solicitações e linhas FORECAST) — fluxo de solicitação nunca toma o lock de período, logo não há ciclo.

`fechar_mes` espera os escritores em andamento (que seguram o compartilhado até o COMMIT) e escritores que chegam depois enxergam o período fechado (CT001). Em REPEATABLE READ/SERIALIZABLE o snapshot seria anterior à espera: `travar_periodo` rejeita (CT005). Verificações diferidas (`verificar_rateio`) são O(linhas do lançamento) via `ix_rateio_lancamento`.

Conciliação (H3): o INSERT/UPDATE de `conciliacoes` trava a linha de `extratos_transacoes` `FOR UPDATE` antes de qualquer validação (ramos insert e update), serializando conciliações concorrentes da mesma transação. Soft stall (L4, sem deadlock): se o caminho de UPDATE pegar o lock de linha antes do advisory de período, ele pode esperar atrás de um `fechar_mes` em andamento; o `lock_timeout` o libera (CT006) e nada fica preso em ciclo.

## 8. Contrato com a API (Etapa 2)

* Toda transação que escreve deve executar, antes: `set_config('app.usuario_id', <id>, true)`, `app.ip` (inet), `app.user_agent`, `app.request_id` (uuid), `app.origem` (`'api'` | `'job'`; `'migracao'` só dono). Sem isso, ou com origem/IP indevidos para o login → CT009. Migrações/seeds usam usuário 1 (Sistema) e `'migracao'` (`scripts/migrate.sh`).
* Estorno de lançamento, reversão de liquidação e reversão de transferência exigem `motivo_estorno` (>= 10 caracteres, CT005). O estorno é imutável após salvo e seu rateio vem só do espelho do original (escrita direta → CT003; conferência diferida CT002).
* Eventos de auditoria da API: somente via `audit.registrar_evento` (allow-list, §6). Jobs: `audit.selar()`/`verificar_selos()`/`garantir_particoes(12)` com login `erp_job`.
* Datas de negócio usam `erp.hoje()` (`America/Sao_Paulo`), nunca `current_date`.
* Isolamento **READ COMMITTED** (padrão) em escritas de lançamento/rateio/liquidação/transferência/fechamento (CT005 caso contrário).
* Mapear CT001/CT006 → 423; CT002/CT004/CT005/CT007/CT008 → 422; CT003 → 409; CT009 → 500 (+ alerta).
* Atualizações com `WHERE id=$1 AND versao=$2` (0 linhas ⇒ conflito 409).
* O rateio PERCENTUAL é calculado na API (maior resto) com `valor` materializado; o banco confere.
* Jobs: `audit.selar()` + exportação dos hashes (WORM); `audit.verificar_selos()`; `audit.garantir_particoes(12)` mensal (padrão 12 meses; a migração já cria -1..+12); reagregação viva × `hash_saldos` dos meses fechados.
* Alerta de orçamento em lançamento realizado: `erp.analisar_orcamento` (não bloqueante).

## 9. Como executar

```bash
cd packages/database
# banco novo + bootstrap (dba sem superusuário) + migrações (erp_owner) + seeds + TODOS os testes (pgTAP, 2 sessões, leitura)
scripts/test.sh                       # exige: PostgreSQL local, pgTAP (postgresql-16-pgtap), pg_prove
# smoke de desempenho (~200k lançamentos, 24 meses): recria o ambiente descartável; rode separado do test.sh
scripts/perf.sh
# hardening opcional (superusuário, uma vez por cluster): scripts/hardening-superusuario.sql
# aplicar em um banco real (variáveis em scripts/lib.sh / infra/.env.example)
DBA_PASSWORD=... MIGRATOR_PASSWORD=... DB_NAME=controladoria scripts/migrate.sh all     # migrations + seeds (SEEDS_DEMO=0 omite o demo)
scripts/gerar-ddl-completo.sh         # regenera ddl-completo.sql
```

`migrate.sh` toma um advisory lock de execução (duas migrações não rodam juntas; exit 4 se ocupado), **recusa** arquivo novo que ordena antes do último aplicado (exit 3) e arquivo aplicado e alterado (exit 2), e aceita o cabeçalho `-- migrate:sem-transacao` (para `CREATE INDEX CONCURRENTLY`). Registra cada arquivo em `public.schema_migrations` (checksum sha256) na mesma transação do arquivo e **recusa** arquivo já aplicado e alterado. `test.sh`/`perf.sh` recriam roles e bancos descartáveis e **recusam** nomes de banco que não terminem em `_teste`/`_perf`; `lib.sh` rejeita as senhas de exemplo do `.env.example`. Rode um por vez. Contra o `infra/docker-compose.yml`: `SUPER_PSQL` (array no lib.sh) pode ser sobrescrito: `SUPER_PSQL="psql -X -v ON_ERROR_STOP=1 -q -h 127.0.0.1 -U postgres" PGPASSWORD=... scripts/test.sh`.

Suíte (`packages/database/tests`): `t01..t14` (login `erp_teste`, união app+admin; `t13` correções de integridade, `t14` revisão de segurança), `owner/o01..o03` (adulteração como dono), `app/s01` (somente `erp_app`), `admin/a01`, `job/j01,j02`, `leitura/l01`, `migrate_checks.sh` (lock/ordem/checksum/sem-transação do migrate.sh), `concorrencia.sh` (duas sessões `psql`: `fechar_mes` espera escritor em andamento e inclui a linha comitada; escritor tardio recebe CT001; escritor lento → CT006).

## 10. Desempenho (resumo; números reais no relatório de `perf.sh`)

* Fato da DRE: `ix_rateio_dre (empresa_id, competencia) INCLUDE (plano_conta_id, centro_custo_id, unidade_id, contraparte_empresa_id, valor_assinado) WHERE vigente` → Index Only Scan, Heap Fetches 0 após VACUUM (autovacuum agressivo `scale_factor=0.02` nas tabelas de fato mantém o visibility map). `random_page_cost = 1.1` é apenas uma dica de ajuste para SSD, **não requisito**: o plano coberto funciona com o padrão (`PERF_RANDOM_PAGE_COST=default` no `perf.sh` o confirma).
* Meses fechados são lidos de `fechamentos_saldos_competencia` (tiny); só os abertos agregam ao vivo (`UNION ALL`).
* Todo índice tem justificativa em `0012_indices.sql`; todo FK (exceto colunas de ator) tem índice (teste `t12`).
* Carga mensal de lançamentos/rateio com gatilhos ativos ≈ 3,0 mil lançamentos/s (≈ 4,2 mil linhas de rateio/s, 2,4 linhas de auditoria por lançamento). `ix_lanc_aging` e `ix_liq_conta_data` ganharam INCLUDE (cobertura de aging/caixa); os índices de rateio por unidade/conta/contraparte (0 scans) foram removidos.
* **DRE (L3):** ordenar contas pelos segmentos numéricos do código (`string_to_array(codigo,'.')::int[]`), não pela ordem de `ltree`/texto (`1.10` ficaria antes de `1.2`).

## 11. Pontos para validação do usuário

* Fechamento **sem reabertura** (leitura estrita do requisito); só estorno em período aberto.
* `parceiro_id` imutável após criação (a contraparte intercompany é um snapshot); corrigir parceiro = cancelar/recriar (período aberto) ou estornar.
* Somente CONTROLLER fecha mês e aprova orçamento final (segregação de funções); ADMINISTRADOR não.
* Premissas de [REQUISITOS.md](REQUISITOS.md) marcadas **[premissa]** seguem em aberto.

## 12. Regras adicionadas na revisão (resumo)

* **C1** estorno salvo é imutável; seu rateio só nasce do espelho (depth do gatilho); `verificar_rateio` confere (cc, unidade, valor) contra o original (CT002).
* **H1** título com estorno ativo rejeita nova liquidação não-reversão; status: estorno ativo e pago<total => ESTORNADO, pago=total => LIQUIDADO; cancelar o estorno recalcula pelos pagamentos.
* **H2** DESCONTO referenciado por ABATIMENTO não revertido não pode ser cancelado nem mudar valor/conta; reverter o abatimento libera.
* **H4** primeiro `fechar_mes` só fecha o mês mais antigo com movimento (lançamentos não cancelados, liquidações, transferências), ou qualquer mês se não há dados.
* **H5** lançamento com `solicitacao_id` tem valor/conta/CC imutáveis (CC do rateio = CC da solicitação); cancelá-lo devolve a solicitação a APROVADA (único caminho EFETIVADA->APROVADA); `uq_lanc_solicitacao` é parcial (`status<>'CANCELADO'`).
* **M1** `aprovado_por/em` só mudam na transição para APROVADO. **M2** linhas FORECAST de competência fechada: CT001; linhas BUDGET de meses passados só em RASCUNHO (permitido por desenho).
* **M3** a conciliação **não** é bloqueada por período fechado (é verificação posterior sobre extrato; não altera saldos fechados).
* **M6 (runbook partição default):** `garantir_particoes` cria 12 meses à frente; o job `erp_job` mensal deve chamá-lo e alarmar se `audit.particao_default_com_linhas()` > 0. Se houver linhas na default: criar a partição do mês faltante com `garantir_particoes`, mover as linhas (`INSERT ... SELECT` + `DELETE` como dono, uma transação, após `DETACH`/`ATTACH` conforme volume) e conferir `verificar_selos`.
* **S11** `erp.hoje()` em vez de `current_date`. **S12** docker-compose fixa `postgres:16.15` (tag a confirmar no registry) e `log_parameter_max_length=0`.

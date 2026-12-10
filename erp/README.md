# ERP de Controladoria

Backend FastAPI + SQLite (stdlib `sqlite3`, sem ORM) para controladoria: cadastros, contabilidade
(partidas dobradas, títulos, balancete, DRE), emissão de NF-e em homologação e controle de ferramentas
com depreciação. Blueprint: `docs/ARQUITETURA.md`.

## Como rodar

```bash
cd erp
pip install -r requirements.txt
ERP_PASSWORD='troque-esta-senha' uvicorn app.main:app --reload   # http://127.0.0.1:8000
python -m pytest -q                  # testes (cada teste usa um banco temporário)
```

O caminho do banco vem da variável `ERP_DB` (padrão `erp.db`). O esquema e o plano de contas inicial
são criados automaticamente. A interface `static/index.html` é servida em `/` (404 se ausente).

## Configuração e autenticação

Todas as rotas `/api/*` (exceto `POST /api/login` e `POST /api/logout`) exigem sessão; sem ela respondem 401.
A interface mostra a tela de login quando `/api/me` retorna 401 (ou em qualquer 401) e tem o botão "Sair".

| Variável | Padrão | Descrição |
|---|---|---|
| `ERP_DB` | `erp.db` | Caminho do banco SQLite |
| `ERP_USER` | `admin` | Usuário único (administrador) |
| `ERP_PASSWORD` | aleatória | Senha. Se ausente, uma senha aleatória é gerada na inicialização e exibida **uma vez** no log |
| `ERP_SECRET` | aleatório por processo | Segredo HMAC do cookie de sessão. Defina para manter sessões entre reinícios/múltiplos workers |
| `ERP_COOKIE_SECURE` | desligado | `1` marca o cookie como `Secure` (obrigatório ao servir via HTTPS) |
| `ERP_DOCS` | desligado | `1` habilita `/docs`, `/redoc` e `/openapi.json` (desabilitados por padrão) |

- `POST /api/login` `{usuario, senha}` define o cookie `erp_session` (HttpOnly, SameSite=Strict, 12 h, token assinado com HMAC-SHA256);
  `POST /api/logout` limpa o cookie; `GET /api/me` retorna o usuário logado.
- Limite de tentativas: 5 falhas por minuto por IP geram 429 (em memória, por processo; atrás de proxy reverso todos
  os clientes compartilham o IP do proxy). O token é stateless: o logout apenas remove o cookie; para invalidar
  sessões emitidas, troque `ERP_SECRET`.
- Respostas incluem `X-Content-Type-Options`, `X-Frame-Options: DENY`, `Referrer-Policy` e `Content-Security-Policy`.
  Erros inesperados retornam `{"detail":"Erro interno"}` (500) sem detalhes; o stack trace fica apenas no log.
- Antes de expor publicamente: defina `ERP_PASSWORD` e `ERP_SECRET` fortes, use HTTPS com `ERP_COOKIE_SECURE=1`.

Convenções: valores monetários são inteiros em centavos (campos `*_cents`); datas em ISO (`AAAA-MM-DD`);
títulos a pagar exigem `conta_contrapartida_id`; campos de texto opcionais aceitam `null` (tratado como `""`);
limites: textos com `max_length`, sem caracteres de controle, valores `*_cents` entre 0 e 10^13, até 990 itens por NF-e;
erros: 422 validação, 404 não encontrado, 409 transição de estado inválida/duplicidade/registro em uso.
Cada requisição abre sua própria conexão e é transacional (commit ou rollback).

## Módulos

- **Cadastros**: empresa (singleton; CNPJ validado), parceiros (CPF/CNPJ com dígito verificador), produtos (NCM 8, CFOP 4).
- **Controladoria**: plano de contas, centros de custo, lançamentos imutáveis com partidas dobradas
  (>= 2 partidas, contas analíticas, débitos = créditos), títulos a pagar/receber, balancete e DRE.
- **NF-e**: geração do XML 4.00 (modelo 55, `tpAmb=2`, sem assinatura) com chave de acesso (DV módulo 11).
  A emissão é atômica: numeração, NF-e, itens, título a receber e dois lançamentos contábeis.
  CRT 3 usa grupo ICMS com CST (00/40/41/50); CRT 1/2 usa ICMSSN com CSOSN (102/103/300/400); os códigos do produto
  devem ser compatíveis com o CRT da empresa (422 caso contrário). PIS/COFINS aceitam CST 01/02/04-09/49/99; grupos
  sem valor (ICMS 40/41/50, ICMSSN, PIS/COFINS NT) saem zerados e não entram nos totais nem na contabilização.
  A numeração é alocada atomicamente (índice único `serie+numero`). Exige IE da empresa (ou `ISENTO` informado),
  IE do destinatário quando `ind_ie_dest=1`, e `qtd` com no máximo 4 casas. Em `tpAmb=2` o `dest/xNome` é
  "NF-E EMITIDA EM AMBIENTE DE HOMOLOGACAO - SEM VALOR FISCAL". O XML contém um comentário de escopo
  (homologação, sem assinatura/transmissão) posicionado antes do elemento raiz `<NFe>`.
- **Ferramentas**: colaboradores, ferramentas, empréstimo/devolução, manutenção, baixa, alertas de atraso e
  depreciação linear mensal idempotente (lançamento D Despesa de depreciação / C Depreciação acumulada);
  a parcela é limitada ao saldo depreciável restante e a última competência absorve o saldo (soma exata).
  Estados: DISPONIVEL -> EMPRESTADA -> DISPONIVEL; DISPONIVEL -> MANUTENCAO -> DISPONIVEL; qualquer exceto EMPRESTADA -> BAIXADA (terminal).

## Endpoints (prefixo `/api`)

- `GET/PUT /empresa`
- `GET/POST /parceiros`, `GET/PUT/DELETE /parceiros/{id}`; idem `/produtos`
- `GET/POST /contas`, `GET/PUT/DELETE /contas/{id}`; idem `/centros-custo`
- `GET/POST /lancamentos` (`?inicio=&fim=`), `GET /lancamentos/{id}`
- `GET/POST /titulos` (`?tipo=&status=`), `POST /titulos/{id}/baixar`, `POST /titulos/{id}/cancelar`
- `GET /relatorios/balancete?inicio=&fim=`, `GET /relatorios/dre?inicio=&fim=&centro_custo_id=`
- `POST /nfe`, `GET /nfe`, `GET /nfe/{id}`, `GET /nfe/{id}/xml`
- `GET/POST /colaboradores`, `GET/PUT/DELETE /colaboradores/{id}`
- `GET/POST /ferramentas` (`GET ?data=` para simular a data do cálculo de `atrasada`), `GET/PUT/DELETE /ferramentas/{id}`
- `POST /ferramentas/{id}/emprestar | devolver | manutencao/iniciar | manutencao/concluir | baixar`
- `GET /ferramentas/{id}/historico`, `GET /ferramentas/alertas/atrasadas?data=`
- `POST /ferramentas/depreciacao?competencia=AAAA-MM`

`GET /ferramentas` retorna, por item, `atrasada` e `depreciacao_acumulada_cents`.

## Fora de escopo

Transmissão à SEFAZ, assinatura digital do XML (XMLDSig), NFC-e e motor tributário completo
(ST, DIFAL, IPI). O XML gerado é apenas para homologação/conferência de layout e não tem valor fiscal.

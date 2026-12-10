# ERP de Controladoria

Backend FastAPI + SQLite (stdlib `sqlite3`, sem ORM) para controladoria: cadastros, contabilidade
(partidas dobradas, títulos, balancete, DRE), emissão de NF-e em homologação e controle de ferramentas
com depreciação. Blueprint: `docs/ARQUITETURA.md`.

## Como rodar

```bash
cd erp
pip install -r requirements.txt
uvicorn app.main:app --reload        # http://127.0.0.1:8000  (docs: /docs)
python -m pytest -q                  # testes (cada teste usa um banco temporário)
```

O caminho do banco vem da variável `ERP_DB` (padrão `erp.db`). O esquema e o plano de contas inicial
são criados automaticamente. A interface `static/index.html` é servida em `/` (404 se ausente).

Convenções: valores monetários são inteiros em centavos (campos `*_cents`); datas em ISO (`AAAA-MM-DD`);
erros: 422 validação, 404 não encontrado, 409 transição de estado inválida/duplicidade/registro em uso.
Cada requisição abre sua própria conexão e é transacional (commit ou rollback).

## Módulos

- **Cadastros**: empresa (singleton; CNPJ validado), parceiros (CPF/CNPJ com dígito verificador), produtos (NCM 8, CFOP 4).
- **Controladoria**: plano de contas, centros de custo, lançamentos imutáveis com partidas dobradas
  (>= 2 partidas, contas analíticas, débitos = créditos), títulos a pagar/receber, balancete e DRE.
- **NF-e**: geração do XML 4.00 (modelo 55, `tpAmb=2`, sem assinatura) com chave de acesso (DV módulo 11).
  A emissão é atômica: numeração, NF-e, itens, título a receber e dois lançamentos contábeis.
  CRT 3 usa grupo ICMS com CST; CRT 1/2 usa grupo ICMSSN com CSOSN.
- **Ferramentas**: colaboradores, ferramentas, empréstimo/devolução, manutenção, baixa, alertas de atraso e
  depreciação linear mensal idempotente (lançamento D Despesa de depreciação / C Depreciação acumulada).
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

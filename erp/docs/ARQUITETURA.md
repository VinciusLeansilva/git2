# ERP de Controladoria — Blueprint (gerado pelo agente ecc:architect)

Stack: Python 3.13, FastAPI, sqlite3 (stdlib), frontend vanilla HTML/JS, pytest.
Run: `cd erp && uvicorn app.main:app --reload` (DB path via env `ERP_DB`, default `erp.db`).
Money = INTEGER centavos in DB; API accepts/returns `*_cents` integer fields. Dates ISO TEXT.

## Layout
```
erp/
  README.md, requirements.txt
  app/main.py            FastAPI app, routers under /api, serves static/index.html at "/"
  app/db.py              sqlite3 conn (row_factory, foreign_keys=ON), DDL, seed plano de contas
  app/schemas.py         Pydantic models
  app/validators.py      CPF/CNPJ DV, NCM(8), CFOP(4), chave DV mod 11
  app/routers/{cadastros,contabil,nfe,ferramentas}.py
  app/services/{contabil_service,nfe_service,ferramentas_service}.py
  static/index.html      vanilla JS SPA (tabs per module)
  tests/conftest.py, test_validators.py, test_contabil.py, test_nfe.py, test_ferramentas.py
```

## Schema
- empresa (id=1 singleton): cnpj, ie, razao_social, nome_fantasia, crt, logradouro, numero, bairro, cod_municipio (IBGE 7), municipio, uf, cep, serie_nfe, prox_numero_nfe
- parceiros: id, tipo (CLIENTE/FORNECEDOR/AMBOS), cpf_cnpj UNIQUE, nome, ie, ind_ie_dest, logradouro, numero, bairro, cod_municipio, municipio, uf, cep, email
- produtos: id, codigo UNIQUE, descricao, ncm, cfop, unidade, preco_cents, cst_icms, aliq_icms, cst_pis, aliq_pis, cst_cofins, aliq_cofins
- contas: id, codigo UNIQUE (1.1.01), nome, tipo (ATIVO/PASSIVO/PL/RECEITA/DEDUCAO/CUSTO/DESPESA), natureza (D/C), analitica BOOL. Seed: Caixa, Bancos, Clientes, Ferramentas (imobilizado), Depreciação acumulada, Fornecedores, Impostos a recolher, Capital social, Receita de vendas, Deduções (ICMS/PIS/COFINS), CMV, Despesas gerais, Despesa de depreciação
- centros_custo: id, codigo UNIQUE, nome, ativo
- lancamentos: id, data, historico, origem (MANUAL/NFE/TITULO/DEPREC), origem_id
- partidas: id, lancamento_id, conta_id, centro_custo_id NULL, tipo (D/C), valor_cents > 0
- titulos: id, tipo (PAGAR/RECEBER), parceiro_id, descricao, valor_cents, vencimento, status (ABERTO/PAGO/CANCELADO), data_pagamento, conta_contrapartida_id, nfe_id NULL
- nfes: id, numero, serie, chave UNIQUE, dh_emi, parceiro_id, natureza_op, valor_total_cents, status (GERADA/CANCELADA), xml TEXT
- nfe_itens: id, nfe_id, produto_id, qtd, valor_unit_cents, valor_cents, icms/pis/cofins base+valor
- colaboradores: id, matricula UNIQUE, nome, ativo
- ferramentas: id, codigo_patrimonial UNIQUE, descricao, centro_custo_id, valor_aquisicao_cents, valor_residual_cents, vida_util_meses, data_aquisicao, status (DISPONIVEL/EMPRESTADA/MANUTENCAO/BAIXADA)
- emprestimos: id, ferramenta_id, colaborador_id, data_saida, previsao_devolucao, data_devolucao NULL, obs
- manutencoes: id, ferramenta_id, data_inicio, data_fim NULL, descricao, custo_cents
- depreciacoes: id, ferramenta_id, competencia YYYY-MM, valor_cents, lancamento_id, UNIQUE(ferramenta_id, competencia)

## REST (prefix /api)
- Cadastros: GET/PUT /empresa; GET/POST /parceiros, GET/PUT/DELETE /parceiros/{id}; same for /produtos
- Controladoria: CRUD /contas, /centros-custo; GET/POST /lancamentos (?inicio=&fim=), GET /lancamentos/{id};
  GET/POST /titulos?tipo=&status=, POST /titulos/{id}/baixar {data_pagamento, conta_id (Caixa/Bancos)}, POST /titulos/{id}/cancelar;
  GET /relatorios/balancete?inicio=&fim=; GET /relatorios/dre?inicio=&fim=&centro_custo_id=
- NF-e: POST /nfe {parceiro_id, itens:[{produto_id, qtd, valor_unit_cents?}], vencimento, forma_pag, natureza_op?}; GET /nfe; GET /nfe/{id}; GET /nfe/{id}/xml (application/xml, attachment `{chave}-nfe.xml`)
- Ferramentas: CRUD /colaboradores, /ferramentas; POST /ferramentas/{id}/emprestar {colaborador_id, previsao_devolucao, obs?}, /devolver, /manutencao/iniciar {descricao}, /manutencao/concluir {custo_cents}, /baixar;
  GET /ferramentas/{id}/historico; GET /ferramentas/alertas/atrasadas?data=; POST /ferramentas/depreciacao?competencia=YYYY-MM (idempotent)

## Business rules
1. CPF/CNPJ: strip mask, reject repeated digits, mod-11 DVs. Validate on parceiro and empresa.
2. Partidas dobradas: ≥2 partidas, value>0, analytic accounts only, sum D == sum C (centavos) else 422; single transaction; lançamentos immutable.
3. Chave 44 = cUF(2)+AAMM(4)+CNPJ(14)+"55"+serie(3)+nNF(9)+"1"+cNF(8 random)+cDV. DV: weights 2..9 from right; r=sum%11; DV=0 if r<2 else 11-r. Id="NFe"+chave.
4. NF-e XML 4.00: ns http://www.portalfiscal.inf.br/nfe, <NFe><infNFe versao="4.00">: ide, emit, dest, det[nItem]/prod+imposto (ICMS by CST or CSOSN per CRT, PIS, COFINS), total/ICMSTot, transp(modFrete=9), pag/detPag. 2-decimal values, 4-decimal qty. xml.etree, NO Signature, tpAmb=2. Empresa must be configured.
5. Emission atomic: allocate number, store nfe+items+xml, create titulo RECEBER, lançamento D Clientes/C Receita, lançamento D Deduções/C Impostos a recolher. vNF == sum vProd. Rollback on failure.
6. Ferramenta state machine: DISPONIVEL→EMPRESTADA→DISPONIVEL; DISPONIVEL→MANUTENCAO→DISPONIVEL; any but EMPRESTADA→BAIXADA (terminal). Active colaborador only. Invalid → 409.
7. Atrasada: data_devolucao IS NULL AND previsao_devolucao < hoje; list returns `atrasada` flag.
8. Depreciação linear: (aquisição−residual)/vida_util, rounded; last month absorbs difference; starts month after acquisition; stops at depreciable value or BAIXADA; posts D Despesa depreciação (cc of tool)/C Depreciação acumulada; idempotent.
9. Balancete per account (saldo anterior, débitos, créditos, saldo final), totals D==C. DRE: Receita bruta − Deduções = Líquida − Custos = Lucro bruto − Despesas = Resultado; optional cc filter.

OUT OF SCOPE: SEFAZ transmission, XML digital signature, NFC-e, full tax engine (ST, DIFAL, IPI).

from conftest import conta_id


def lanc(client, partidas, data="2026-03-10", historico="x"):
    return client.post("/api/lancamentos", json={"data": data, "historico": historico, "partidas": partidas})


def P(cid, tipo, v, cc=None):
    return {"conta_id": cid, "tipo": tipo, "valor_cents": v, "centro_custo_id": cc}


def test_plano_seed(client):
    codigos = {c["codigo"] for c in client.get("/api/contas").json()}
    assert {"1.1.01", "1.1.02", "1.1.03", "1.2.01", "1.2.02", "2.1.01", "2.1.02", "3.1.01",
            "4.1.01", "4.2.01", "5.1.01", "6.1.01", "6.1.02"} <= codigos


def test_contas_crud(client):
    r = client.post("/api/contas", json={"codigo": "1.1.09", "nome": "Aplicacoes", "tipo": "ATIVO", "natureza": "D", "analitica": True})
    assert r.status_code == 201
    cid = r.json()["id"]
    assert client.post("/api/contas", json={"codigo": "1.1.09", "nome": "Dup", "tipo": "ATIVO", "natureza": "D", "analitica": True}).status_code == 409
    assert client.post("/api/contas", json={"codigo": "9", "nome": "Ruim", "tipo": "XXX", "natureza": "D", "analitica": True}).status_code == 422
    assert client.put(f"/api/contas/{cid}", json={"codigo": "1.1.09", "nome": "Aplic", "tipo": "ATIVO", "natureza": "D", "analitica": True}).json()["nome"] == "Aplic"
    assert client.get(f"/api/contas/{cid}").status_code == 200
    assert client.delete(f"/api/contas/{cid}").status_code == 204
    assert client.get(f"/api/contas/{cid}").status_code == 404


def test_conta_com_movimento_nao_exclui(client):
    cx, cap = conta_id(client, "1.1.01"), conta_id(client, "3.1.01")
    assert lanc(client, [P(cx, "D", 100), P(cap, "C", 100)]).status_code == 201
    assert client.delete(f"/api/contas/{cx}").status_code == 409


def test_centros_custo_crud(client):
    r = client.post("/api/centros-custo", json={"codigo": "CC1", "nome": "Obra", "ativo": True})
    assert r.status_code == 201
    i = r.json()["id"]
    assert client.post("/api/centros-custo", json={"codigo": "CC1", "nome": "Dup"}).status_code == 409
    assert client.put(f"/api/centros-custo/{i}", json={"codigo": "CC1", "nome": "Obra2", "ativo": False}).json()["ativo"] is False
    assert len(client.get("/api/centros-custo").json()) == 1
    assert client.delete(f"/api/centros-custo/{i}").status_code == 204
    assert client.delete(f"/api/centros-custo/{i}").status_code == 404


def test_lancamento_balanceado(client):
    cx, cap = conta_id(client, "1.1.01"), conta_id(client, "3.1.01")
    r = lanc(client, [P(cx, "D", 100000), P(cap, "C", 100000)])
    assert r.status_code == 201
    body = r.json()
    assert body["origem"] == "MANUAL" and len(body["partidas"]) == 2
    assert client.get(f"/api/lancamentos/{body['id']}").json()["id"] == body["id"]
    assert client.get("/api/lancamentos/9999").status_code == 404


def test_lancamento_desbalanceado_422(client):
    cx, cap = conta_id(client, "1.1.01"), conta_id(client, "3.1.01")
    assert lanc(client, [P(cx, "D", 100), P(cap, "C", 99)]).status_code == 422
    assert client.get("/api/lancamentos").json() == []


def test_lancamento_regras_422(client):
    cx, cap = conta_id(client, "1.1.01"), conta_id(client, "3.1.01")
    assert lanc(client, [P(cx, "D", 100)]).status_code == 422
    assert lanc(client, []).status_code == 422
    assert lanc(client, [P(cx, "D", 0), P(cap, "C", 0)]).status_code == 422
    assert lanc(client, [P(cx, "D", -5), P(cap, "C", -5)]).status_code == 422
    assert lanc(client, [P(cx, "X", 5), P(cap, "C", 5)]).status_code == 422
    assert lanc(client, [P(cx, "D", 5), P(9999, "C", 5)]).status_code == 422
    assert lanc(client, [P(cx, "D", 5), P(cap, "C", 5)], data="10/03/2026").status_code == 422


def test_lancamento_conta_sintetica_422(client):
    sint = client.post("/api/contas", json={"codigo": "1.1", "nome": "Circulante", "tipo": "ATIVO", "natureza": "D", "analitica": False}).json()
    cap = conta_id(client, "3.1.01")
    assert lanc(client, [P(sint["id"], "D", 5), P(cap, "C", 5)]).status_code == 422


def test_lancamento_imutavel(client):
    cx, cap = conta_id(client, "1.1.01"), conta_id(client, "3.1.01")
    i = lanc(client, [P(cx, "D", 5), P(cap, "C", 5)]).json()["id"]
    assert client.put(f"/api/lancamentos/{i}", json={}).status_code == 405
    assert client.delete(f"/api/lancamentos/{i}").status_code == 405


def test_lancamentos_filtro_periodo(client):
    cx, cap = conta_id(client, "1.1.01"), conta_id(client, "3.1.01")
    lanc(client, [P(cx, "D", 5), P(cap, "C", 5)], data="2026-01-10")
    lanc(client, [P(cx, "D", 7), P(cap, "C", 7)], data="2026-03-10")
    r = client.get("/api/lancamentos", params={"inicio": "2026-02-01", "fim": "2026-12-31"}).json()
    assert len(r) == 1 and r[0]["data"] == "2026-03-10"


def test_titulos_fluxo(client, parceiro):
    r = client.post("/api/titulos", json={"tipo": "PAGAR", "parceiro_id": parceiro["id"], "descricao": "Aluguel", "valor_cents": 50000, "vencimento": "2026-04-05", "conta_contrapartida_id": conta_id(client, "6.1.01")})
    assert r.status_code == 201 and r.json()["status"] == "ABERTO"
    tid = r.json()["id"]
    assert len(client.get("/api/titulos", params={"tipo": "PAGAR", "status": "ABERTO"}).json()) == 1
    assert client.get("/api/titulos", params={"tipo": "RECEBER"}).json() == []
    cx = conta_id(client, "1.1.01")
    b = client.post(f"/api/titulos/{tid}/baixar", json={"data_pagamento": "2026-04-05", "conta_id": cx})
    assert b.status_code == 200 and b.json()["status"] == "PAGO"
    assert client.post(f"/api/titulos/{tid}/baixar", json={"data_pagamento": "2026-04-06", "conta_id": cx}).status_code == 409
    assert client.post(f"/api/titulos/{tid}/cancelar").status_code == 409
    lancs = client.get("/api/lancamentos").json()
    assert len(lancs) == 1 and lancs[0]["origem"] == "TITULO"
    assert {(p["tipo"], p["valor_cents"]) for p in lancs[0]["partidas"]} == {("D", 50000), ("C", 50000)}


def test_titulo_baixa_conta_invalida_e_cancelar(client, parceiro):
    tid = client.post("/api/titulos", json={"tipo": "RECEBER", "parceiro_id": parceiro["id"], "descricao": "x", "valor_cents": 100, "vencimento": "2026-04-05"}).json()["id"]
    assert client.post(f"/api/titulos/{tid}/baixar", json={"data_pagamento": "2026-04-05", "conta_id": conta_id(client, "4.1.01")}).status_code == 422
    assert client.post(f"/api/titulos/{tid}/baixar", json={"data_pagamento": "2026-04-05", "conta_id": 9999}).status_code == 422
    assert client.post(f"/api/titulos/{tid}/cancelar").json()["status"] == "CANCELADO"
    assert client.post(f"/api/titulos/{tid}/cancelar").status_code == 409
    assert client.post("/api/titulos/999/cancelar").status_code == 404
    assert client.post("/api/titulos/999/baixar", json={"data_pagamento": "2026-04-05", "conta_id": conta_id(client, "1.1.01")}).status_code == 404


def test_titulo_validacoes(client, parceiro):
    base = {"tipo": "PAGAR", "parceiro_id": parceiro["id"], "descricao": "x", "valor_cents": 100, "vencimento": "2026-04-05",
            "conta_contrapartida_id": conta_id(client, "6.1.01")}
    assert client.post("/api/titulos", json={**base, "valor_cents": 0}).status_code == 422
    assert client.post("/api/titulos", json={**base, "tipo": "X"}).status_code == 422
    assert client.post("/api/titulos", json={**base, "vencimento": "amanha"}).status_code == 422
    assert client.post("/api/titulos", json={**base, "parceiro_id": 999}).status_code == 404
    assert client.post("/api/titulos", json={**base, "valor_cents": 10.5}).status_code == 422


def _seed_dre(client):
    cx, cap, rec = conta_id(client, "1.1.01"), conta_id(client, "3.1.01"), conta_id(client, "4.1.01")
    ded, imp = conta_id(client, "4.2.01"), conta_id(client, "2.1.02")
    cmv, desp = conta_id(client, "5.1.01"), conta_id(client, "6.1.01")
    cc = client.post("/api/centros-custo", json={"codigo": "CC1", "nome": "Obra"}).json()["id"]
    assert lanc(client, [P(cx, "D", 500000), P(cap, "C", 500000)], data="2026-01-02").status_code == 201
    assert lanc(client, [P(cx, "D", 100000), P(rec, "C", 100000)], data="2026-03-02").status_code == 201
    assert lanc(client, [P(ded, "D", 10000), P(imp, "C", 10000)], data="2026-03-02").status_code == 201
    assert lanc(client, [P(cmv, "D", 30000, cc), P(cx, "C", 30000)], data="2026-03-03").status_code == 201
    assert lanc(client, [P(desp, "D", 5000, cc), P(cx, "C", 5000)], data="2026-03-04").status_code == 201
    return cc


def test_balancete(client):
    _seed_dre(client)
    r = client.get("/api/relatorios/balancete", params={"inicio": "2026-03-01", "fim": "2026-03-31"})
    assert r.status_code == 200
    b = r.json()
    assert b["total_debitos_cents"] == b["total_creditos_cents"] == 145000
    caixa = next(c for c in b["contas"] if c["codigo"] == "1.1.01")
    assert caixa["saldo_anterior_cents"] == 500000
    assert caixa["debitos_cents"] == 100000 and caixa["creditos_cents"] == 35000
    assert caixa["saldo_final_cents"] == 565000
    receita = next(c for c in b["contas"] if c["codigo"] == "4.1.01")
    assert receita["saldo_final_cents"] == 100000  # natureza credora


def test_balancete_vazio(client):
    b = client.get("/api/relatorios/balancete").json()
    assert b["contas"] == [] and b["total_debitos_cents"] == 0


def test_dre(client):
    cc = _seed_dre(client)
    d = client.get("/api/relatorios/dre", params={"inicio": "2026-01-01", "fim": "2026-12-31"}).json()
    assert d["receita_bruta_cents"] == 100000
    assert d["deducoes_cents"] == 10000
    assert d["receita_liquida_cents"] == 90000
    assert d["custos_cents"] == 30000
    assert d["lucro_bruto_cents"] == 60000
    assert d["despesas_cents"] == 5000
    assert d["resultado_cents"] == 55000
    f = client.get("/api/relatorios/dre", params={"centro_custo_id": cc}).json()
    assert f["receita_bruta_cents"] == 0 and f["custos_cents"] == 30000
    assert f["despesas_cents"] == 5000 and f["resultado_cents"] == -35000

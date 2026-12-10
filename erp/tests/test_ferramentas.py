from conftest import conta_id


def mk_tool(client, cod="F1", **kw):
    body = {"codigo_patrimonial": cod, "descricao": "Furadeira", "valor_aquisicao_cents": 120000,
            "valor_residual_cents": 12000, "vida_util_meses": 12, "data_aquisicao": "2026-01-15", **kw}
    r = client.post("/api/ferramentas", json=body)
    assert r.status_code == 201, r.text
    return r.json()


def mk_col(client, mat="M1", ativo=True):
    r = client.post("/api/colaboradores", json={"matricula": mat, "nome": "Joao", "ativo": ativo})
    assert r.status_code == 201, r.text
    return r.json()


def status(client, tid):
    return client.get(f"/api/ferramentas/{tid}").json()["status"]


def test_colaboradores_crud(client):
    c = mk_col(client)
    assert client.post("/api/colaboradores", json={"matricula": "M1", "nome": "X"}).status_code == 409
    assert client.put(f"/api/colaboradores/{c['id']}", json={"matricula": "M1", "nome": "Novo", "ativo": False}).json()["ativo"] is False
    assert len(client.get("/api/colaboradores").json()) == 1
    assert client.get("/api/colaboradores/99").status_code == 404
    assert client.delete(f"/api/colaboradores/{c['id']}").status_code == 204


def test_ferramenta_crud_e_validacao(client):
    t = mk_tool(client)
    assert t["status"] == "DISPONIVEL"
    assert client.post("/api/ferramentas", json={**t}).status_code == 409  # codigo duplicado
    base = {"codigo_patrimonial": "F9", "descricao": "d", "valor_aquisicao_cents": 100, "valor_residual_cents": 0, "vida_util_meses": 10, "data_aquisicao": "2026-01-01"}
    assert client.post("/api/ferramentas", json={**base, "vida_util_meses": 0}).status_code == 422
    assert client.post("/api/ferramentas", json={**base, "valor_residual_cents": 200}).status_code == 422
    assert client.post("/api/ferramentas", json={**base, "data_aquisicao": "xx"}).status_code == 422
    assert client.post("/api/ferramentas", json={**base, "centro_custo_id": 999}).status_code == 422
    r = client.put(f"/api/ferramentas/{t['id']}", json={**base, "codigo_patrimonial": "F1", "descricao": "Nova"})
    assert r.status_code == 200 and r.json()["descricao"] == "Nova"
    assert client.get("/api/ferramentas/999").status_code == 404
    assert client.delete(f"/api/ferramentas/{t['id']}").status_code == 204


def test_emprestar_devolver(client):
    t, c = mk_tool(client), mk_col(client)
    r = client.post(f"/api/ferramentas/{t['id']}/emprestar", json={"colaborador_id": c["id"], "previsao_devolucao": "2026-05-10"})
    assert r.status_code == 200 and r.json()["status"] == "EMPRESTADA"
    assert client.post(f"/api/ferramentas/{t['id']}/emprestar", json={"colaborador_id": c["id"], "previsao_devolucao": "2026-05-10"}).status_code == 409
    assert client.post(f"/api/ferramentas/{t['id']}/baixar").status_code == 409
    assert client.post(f"/api/ferramentas/{t['id']}/manutencao/iniciar", json={"descricao": "x"}).status_code == 409
    assert client.delete(f"/api/ferramentas/{t['id']}").status_code == 409
    assert client.post(f"/api/ferramentas/{t['id']}/devolver").json()["status"] == "DISPONIVEL"
    assert client.post(f"/api/ferramentas/{t['id']}/devolver").status_code == 409
    h = client.get(f"/api/ferramentas/{t['id']}/historico").json()
    assert len(h["emprestimos"]) == 1 and h["emprestimos"][0]["data_devolucao"] is not None


def test_emprestar_colaborador_inativo_ou_inexistente(client):
    t, c = mk_tool(client), mk_col(client, ativo=False)
    body = {"colaborador_id": c["id"], "previsao_devolucao": "2026-05-10"}
    assert client.post(f"/api/ferramentas/{t['id']}/emprestar", json=body).status_code == 409
    assert client.post(f"/api/ferramentas/{t['id']}/emprestar", json={**body, "colaborador_id": 999}).status_code == 404
    assert client.post("/api/ferramentas/999/emprestar", json=body).status_code == 404
    assert client.post(f"/api/ferramentas/{t['id']}/emprestar", json={**body, "previsao_devolucao": "x"}).status_code == 422
    assert status(client, t["id"]) == "DISPONIVEL"


def test_manutencao_ciclo(client):
    t = mk_tool(client)
    assert client.post(f"/api/ferramentas/{t['id']}/manutencao/concluir", json={"custo_cents": 1}).status_code == 409
    assert client.post(f"/api/ferramentas/{t['id']}/manutencao/iniciar", json={"descricao": "troca de mandril"}).json()["status"] == "MANUTENCAO"
    c = mk_col(client)
    assert client.post(f"/api/ferramentas/{t['id']}/emprestar", json={"colaborador_id": c["id"], "previsao_devolucao": "2026-05-10"}).status_code == 409
    assert client.post(f"/api/ferramentas/{t['id']}/manutencao/concluir", json={"custo_cents": -1}).status_code == 422
    assert client.post(f"/api/ferramentas/{t['id']}/manutencao/concluir", json={"custo_cents": 4500}).json()["status"] == "DISPONIVEL"
    h = client.get(f"/api/ferramentas/{t['id']}/historico").json()
    assert h["manutencoes"][0]["custo_cents"] == 4500 and h["manutencoes"][0]["data_fim"] is not None


def test_baixar_terminal(client):
    t = mk_tool(client)
    assert client.post(f"/api/ferramentas/{t['id']}/baixar").json()["status"] == "BAIXADA"
    assert client.post(f"/api/ferramentas/{t['id']}/baixar").status_code == 409
    c = mk_col(client)
    assert client.post(f"/api/ferramentas/{t['id']}/emprestar", json={"colaborador_id": c["id"], "previsao_devolucao": "2026-05-10"}).status_code == 409
    assert client.post(f"/api/ferramentas/{t['id']}/manutencao/iniciar", json={"descricao": "x"}).status_code == 409


def test_baixar_de_manutencao(client):
    t = mk_tool(client)
    client.post(f"/api/ferramentas/{t['id']}/manutencao/iniciar", json={"descricao": "x"})
    assert client.post(f"/api/ferramentas/{t['id']}/baixar").json()["status"] == "BAIXADA"


def test_atrasadas_e_flag(client):
    t1, t2 = mk_tool(client, "F1"), mk_tool(client, "F2")
    c = mk_col(client)
    client.post(f"/api/ferramentas/{t1['id']}/emprestar", json={"colaborador_id": c["id"], "previsao_devolucao": "2026-05-10"})
    client.post(f"/api/ferramentas/{t2['id']}/emprestar", json={"colaborador_id": c["id"], "previsao_devolucao": "2026-05-20"})
    r = client.get("/api/ferramentas/alertas/atrasadas", params={"data": "2026-05-15"})
    assert r.status_code == 200
    assert [x["id"] for x in r.json()] == [t1["id"]]
    assert client.get("/api/ferramentas/alertas/atrasadas", params={"data": "2026-05-10"}).json() == []
    assert client.get("/api/ferramentas/alertas/atrasadas", params={"data": "2026-06-01"}).json().__len__() == 2
    assert client.get("/api/ferramentas/alertas/atrasadas", params={"data": "bad"}).status_code == 422
    lst = {x["id"]: x for x in client.get("/api/ferramentas", params={"data": "2026-05-15"}).json()}
    assert lst[t1["id"]]["atrasada"] is True and lst[t2["id"]]["atrasada"] is False
    client.post(f"/api/ferramentas/{t1['id']}/devolver")
    assert client.get("/api/ferramentas/alertas/atrasadas", params={"data": "2026-06-01"}).json().__len__() == 1


def test_depreciacao_mensal_e_idempotente(client):
    t = mk_tool(client)  # (120000-12000)/12 = 9000
    r = client.post("/api/ferramentas/depreciacao", params={"competencia": "2026-02"})
    assert r.status_code == 200 and r.json()["total_cents"] == 9000
    ls = client.get("/api/lancamentos").json()
    assert len(ls) == 1 and ls[0]["origem"] == "DEPREC" and ls[0]["data"] == "2026-02-28"
    des, acu = conta_id(client, "6.1.02"), conta_id(client, "1.2.02")
    assert {(p["conta_id"], p["tipo"], p["valor_cents"]) for p in ls[0]["partidas"]} == {(des, "D", 9000), (acu, "C", 9000)}
    again = client.post("/api/ferramentas/depreciacao", params={"competencia": "2026-02"}).json()
    assert again["total_cents"] == 0
    assert len(client.get("/api/lancamentos").json()) == 1
    f = client.get(f"/api/ferramentas/{t['id']}").json()
    assert f["depreciacao_acumulada_cents"] == 9000
    assert client.get(f"/api/ferramentas/{t['id']}/historico").json()["depreciacoes"][0]["competencia"] == "2026-02"


def test_depreciacao_nao_inicia_no_mes_da_aquisicao(client):
    mk_tool(client)
    assert client.post("/api/ferramentas/depreciacao", params={"competencia": "2026-01"}).json()["total_cents"] == 0
    assert client.post("/api/ferramentas/depreciacao", params={"competencia": "2025-12"}).json()["total_cents"] == 0
    assert client.get("/api/lancamentos").json() == []


def test_depreciacao_ultimo_mes_absorve_e_para(client):
    t = mk_tool(client, valor_aquisicao_cents=10000, valor_residual_cents=0, vida_util_meses=3, data_aquisicao="2026-01-31")
    vals = []
    for comp in ["2026-02", "2026-03", "2026-04", "2026-05"]:
        vals.append(client.post("/api/ferramentas/depreciacao", params={"competencia": comp}).json()["total_cents"])
    assert vals == [3333, 3333, 3334, 0]
    assert client.get(f"/api/ferramentas/{t['id']}").json()["depreciacao_acumulada_cents"] == 10000


def test_depreciacao_ignora_baixada_e_usa_cc(client):
    cc = client.post("/api/centros-custo", json={"codigo": "CC1", "nome": "Obra"}).json()["id"]
    t1 = mk_tool(client, "F1", centro_custo_id=cc)
    t2 = mk_tool(client, "F2")
    client.post(f"/api/ferramentas/{t2['id']}/baixar")
    r = client.post("/api/ferramentas/depreciacao", params={"competencia": "2026-02"}).json()
    assert r["total_cents"] == 9000
    l = client.get("/api/lancamentos").json()[0]
    d = next(p for p in l["partidas"] if p["tipo"] == "D")
    assert d["centro_custo_id"] == cc


def test_depreciacao_competencia_invalida(client):
    assert client.post("/api/ferramentas/depreciacao", params={"competencia": "2026-13"}).status_code == 422
    assert client.post("/api/ferramentas/depreciacao", params={"competencia": "202602"}).status_code == 422
    assert client.post("/api/ferramentas/depreciacao").status_code == 422


def _meses(inicio_ano, inicio_mes, n):
    y, m = inicio_ano, inicio_mes
    for _ in range(n):
        yield f"{y}-{m:02d}"
        m += 1
        if m > 12:
            y, m = y + 1, 1


def test_depreciacao_7_centavos_em_14_meses_soma_exato(client):
    t = mk_tool(client, valor_aquisicao_cents=7, valor_residual_cents=0, vida_util_meses=14, data_aquisicao="2026-01-10")
    total = 0
    for comp in _meses(2026, 2, 16):  # 14 competencias + 2 apos o fim
        r = client.post("/api/ferramentas/depreciacao", params={"competencia": comp}).json()
        total += r["total_cents"]
        assert all(g["valor_cents"] > 0 for g in r["gerados"])
    assert total == 7
    f = client.get(f"/api/ferramentas/{t['id']}").json()
    assert f["depreciacao_acumulada_cents"] == 7
    deps = client.get(f"/api/ferramentas/{t['id']}/historico").json()["depreciacoes"]
    assert all(d["valor_cents"] == 1 for d in deps) and len(deps) == 7


def test_depreciacao_nunca_excede_depreciavel_e_ultimo_mes_leva_saldo(client):
    # meses pulados: no ultimo mes leva o saldo restante, sem ultrapassar
    t = mk_tool(client, valor_aquisicao_cents=10000, valor_residual_cents=1000, vida_util_meses=3, data_aquisicao="2026-01-31")
    r1 = client.post("/api/ferramentas/depreciacao", params={"competencia": "2026-02"}).json()
    assert r1["total_cents"] == 3000
    r3 = client.post("/api/ferramentas/depreciacao", params={"competencia": "2026-04"}).json()
    assert r3["total_cents"] == 6000  # saldo restante (9000 - 3000)
    assert client.get(f"/api/ferramentas/{t['id']}").json()["depreciacao_acumulada_cents"] == 9000
    assert client.post("/api/ferramentas/depreciacao", params={"competencia": "2026-03"}).json()["total_cents"] == 0


def test_depreciacao_valor_zero_ignorado(client):
    mk_tool(client, valor_aquisicao_cents=500, valor_residual_cents=500, vida_util_meses=12, data_aquisicao="2026-01-01")
    r = client.post("/api/ferramentas/depreciacao", params={"competencia": "2026-02"}).json()
    assert r["gerados"] == [] and r["total_cents"] == 0


def test_atrasadas_inclui_colaborador_no_topo(client):
    t = mk_tool(client)
    c = mk_col(client)
    client.post(f"/api/ferramentas/{t['id']}/emprestar", json={"colaborador_id": c["id"], "previsao_devolucao": "2026-05-10", "obs": None})
    r = client.get("/api/ferramentas/alertas/atrasadas", params={"data": "2026-05-15"}).json()[0]
    assert r["colaborador_nome"] == "Joao" and r["colaborador_id"] == c["id"]
    assert r["previsao_devolucao"] == "2026-05-10"
    assert r["emprestimo"]["previsao_devolucao"] == "2026-05-10"
    assert r["emprestimo"]["obs"] == ""

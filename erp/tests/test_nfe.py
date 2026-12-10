import xml.etree.ElementTree as ET
import pytest
from fastapi.testclient import TestClient
from app import validators
from conftest import conta_id, empresa_payload, login

NS = {"n": "http://www.portalfiscal.inf.br/nfe"}


def emitir(client, parceiro, produto, qtd=2, **extra):
    body = {"parceiro_id": parceiro["id"], "itens": [{"produto_id": produto["id"], "qtd": qtd}],
            "vencimento": "2026-06-30", "forma_pag": "01", **extra}
    return client.post("/api/nfe", json=body)


def test_emitir_nfe_completa(client, empresa, parceiro, produto):
    r = emitir(client, parceiro, produto)
    assert r.status_code == 201, r.text
    n = r.json()
    assert n["numero"] == 1 and n["serie"] == 1 and n["status"] == "GERADA"
    assert n["valor_total_cents"] == 20000
    chave = n["chave"]
    assert len(chave) == 44 and validators.valid_chave(chave)
    assert chave[:2] == "35" and chave[6:20] == "11222333000181" and chave[20:22] == "55"
    assert chave[22:25] == "001" and chave[25:34] == "000000001" and chave[34] == "1"
    # numeracao sequencial
    assert emitir(client, parceiro, produto).json()["numero"] == 2
    assert client.get("/api/empresa").json()["prox_numero_nfe"] == 3


def test_xml_estrutura(client, empresa, parceiro, produto):
    n = emitir(client, parceiro, produto).json()
    r = client.get(f"/api/nfe/{n['id']}/xml")
    assert r.status_code == 200
    assert r.headers["content-type"].startswith("application/xml")
    assert f"{n['chave']}-nfe.xml" in r.headers["content-disposition"]
    root = ET.fromstring(r.content)
    assert root.tag == "{http://www.portalfiscal.inf.br/nfe}NFe"
    assert root.find(".//n:Signature", NS) is None
    inf = root.find("n:infNFe", NS)
    assert inf.get("versao") == "4.00" and inf.get("Id") == "NFe" + n["chave"]
    assert inf.find("n:ide/n:tpAmb", NS).text == "2"
    assert inf.find("n:ide/n:mod", NS).text == "55"
    assert inf.find("n:ide/n:cDV", NS).text == n["chave"][-1]
    assert inf.find("n:emit/n:CNPJ", NS).text == "11222333000181"
    assert inf.find("n:dest/n:CPF", NS).text == "52998224725"
    assert inf.find("n:det", NS).get("nItem") == "1"
    assert inf.find("n:det/n:prod/n:qCom", NS).text == "2.0000"
    assert inf.find("n:det/n:prod/n:vProd", NS).text == "200.00"
    assert inf.find("n:total/n:ICMSTot/n:vNF", NS).text == "200.00"
    assert inf.find("n:transp/n:modFrete", NS).text == "9"
    assert inf.find("n:pag/n:detPag/n:vPag", NS).text == "200.00"
    assert inf.find("n:det/n:imposto/n:ICMS/n:ICMS00/n:CST", NS).text == "00"
    assert inf.find("n:det/n:imposto/n:ICMS/n:ICMS00/n:vICMS", NS).text == "36.00"
    assert inf.find("n:det/n:imposto/n:PIS/n:PISAliq/n:vPIS", NS).text == "3.30"
    assert inf.find("n:det/n:imposto/n:COFINS/n:COFINSAliq/n:vCOFINS", NS).text == "15.20"
    assert b"Signature" not in r.content.replace(b"<!--", b"").split(b"-->")[-1]


@pytest.mark.parametrize("crt", [1, 2])
def test_xml_simples_usa_csosn(client, parceiro, produto, crt):
    assert client.put("/api/empresa", json=empresa_payload(crt)).status_code == 200
    # CRT 1/2 exige CSOSN no produto (CST 00 e rejeitado na emissao: ver test_fiscal.py)
    produto = client.post("/api/produtos", json={"codigo": "SN", "descricao": "Prod SN", "ncm": "84713012", "cfop": "5102",
                                                 "preco_cents": 10000, "cst_icms": "102", "cst_pis": "01",
                                                 "aliq_pis": 1.65, "cst_cofins": "01", "aliq_cofins": 7.6}).json()
    n = emitir(client, parceiro, produto).json()
    root = ET.fromstring(client.get(f"/api/nfe/{n['id']}/xml").content)
    icms = root.find(".//n:det/n:imposto/n:ICMS", NS)
    assert icms.find(".//n:CSOSN", NS) is not None
    assert icms.find(".//n:CST", NS) is None
    assert root.find(".//n:emit/n:CRT", NS).text == str(crt)


def test_emissao_gera_titulo_e_lancamentos(client, empresa, parceiro, produto):
    n = emitir(client, parceiro, produto).json()
    ts = client.get("/api/titulos", params={"tipo": "RECEBER"}).json()
    assert len(ts) == 1 and ts[0]["valor_cents"] == 20000 and ts[0]["nfe_id"] == n["id"]
    assert ts[0]["vencimento"] == "2026-06-30"
    ls = client.get("/api/lancamentos").json()
    assert len(ls) == 2 and all(x["origem"] == "NFE" and x["origem_id"] == n["id"] for x in ls)
    cli, rec = conta_id(client, "1.1.03"), conta_id(client, "4.1.01")
    ded, imp = conta_id(client, "4.2.01"), conta_id(client, "2.1.02")
    pares = {frozenset((p["conta_id"], p["tipo"], p["valor_cents"]) for p in l["partidas"]) for l in ls}
    assert frozenset({(cli, "D", 20000), (rec, "C", 20000)}) in pares
    imp_total = 3600 + 330 + 1520
    assert frozenset({(ded, "D", imp_total), (imp, "C", imp_total)}) in pares


def test_valor_unit_customizado_e_multiplos_itens(client, empresa, parceiro, produto):
    body = {"parceiro_id": parceiro["id"], "vencimento": "2026-06-30", "forma_pag": "01",
            "itens": [{"produto_id": produto["id"], "qtd": 1.5, "valor_unit_cents": 3333},
                      {"produto_id": produto["id"], "qtd": 1}]}
    n = client.post("/api/nfe", json=body).json()
    assert n["valor_total_cents"] == 5000 + 10000  # round(1.5*3333)=4999.5 -> 5000 (half-up)
    d = client.get(f"/api/nfe/{n['id']}").json()
    assert sum(i["valor_cents"] for i in d["itens"]) == d["valor_total_cents"]


def test_nfe_validacoes(client, empresa, parceiro, produto):
    base = {"parceiro_id": parceiro["id"], "itens": [{"produto_id": produto["id"], "qtd": 1}], "vencimento": "2026-06-30"}
    assert client.post("/api/nfe", json={**base, "itens": []}).status_code == 422
    assert client.post("/api/nfe", json={**base, "itens": [{"produto_id": produto["id"], "qtd": 0}]}).status_code == 422
    assert client.post("/api/nfe", json={**base, "vencimento": "x"}).status_code == 422
    assert client.post("/api/nfe", json={**base, "parceiro_id": 999}).status_code == 404
    assert client.post("/api/nfe", json={**base, "itens": [{"produto_id": 999, "qtd": 1}]}).status_code == 404
    assert client.get("/api/nfe").json() == []


def test_empresa_nao_configurada(client, parceiro, produto):
    assert emitir(client, parceiro, produto).status_code == 409


def test_empresa_validacao(client):
    p = empresa_payload()
    assert client.put("/api/empresa", json={**p, "cnpj": "11.222.333/0001-82"}).status_code == 422
    assert client.put("/api/empresa", json={**p, "crt": 7}).status_code == 422
    assert client.put("/api/empresa", json={**p, "cod_municipio": "123"}).status_code == 422
    ok = client.put("/api/empresa", json=p).json()
    assert ok["cnpj"] == "11222333000181"


def test_get_list_e_404(client, empresa, parceiro, produto):
    n = emitir(client, parceiro, produto).json()
    assert [x["id"] for x in client.get("/api/nfe").json()] == [n["id"]]
    assert "xml" not in client.get("/api/nfe").json()[0]
    assert client.get("/api/nfe/999").status_code == 404
    assert client.get("/api/nfe/999/xml").status_code == 404


def test_rollback_atomico(tmp_path, monkeypatch, empresa_payload=empresa_payload):
    monkeypatch.setenv("ERP_DB", str(tmp_path / "rb.db"))
    from app.main import app
    from app.services import contabil_service
    with TestClient(app, raise_server_exceptions=False) as c:
        login(c)
        assert c.put("/api/empresa", json=empresa_payload()).status_code == 200
        pid = c.post("/api/parceiros", json={"tipo": "CLIENTE", "cpf_cnpj": "52998224725", "nome": "C"}).json()["id"]
        prod = c.post("/api/produtos", json={"codigo": "A", "descricao": "A", "ncm": "84713012", "cfop": "5102", "unidade": "UN", "preco_cents": 1000, "aliq_icms": 18}).json()
        orig = contabil_service.criar_lancamento
        calls = {"n": 0}

        def boom(*a, **k):
            calls["n"] += 1
            if calls["n"] == 2:
                raise RuntimeError("falha")
            return orig(*a, **k)

        monkeypatch.setattr(contabil_service, "criar_lancamento", boom)
        r = c.post("/api/nfe", json={"parceiro_id": pid, "itens": [{"produto_id": prod["id"], "qtd": 1}], "vencimento": "2026-06-30"})
        assert r.status_code == 500
        monkeypatch.setattr(contabil_service, "criar_lancamento", orig)
        assert c.get("/api/nfe").json() == []
        assert c.get("/api/titulos").json() == []
        assert c.get("/api/lancamentos").json() == []
        assert c.get("/api/empresa").json()["prox_numero_nfe"] == 1


def test_parceiros_crud(client):
    p = {"tipo": "FORNECEDOR", "cpf_cnpj": "11.222.333/0001-81", "nome": "Forn"}
    r = client.post("/api/parceiros", json=p)
    assert r.status_code == 201 and r.json()["cpf_cnpj"] == "11222333000181"
    i = r.json()["id"]
    assert client.post("/api/parceiros", json=p).status_code == 409
    assert client.post("/api/parceiros", json={**p, "cpf_cnpj": "123"}).status_code == 422
    assert client.post("/api/parceiros", json={**p, "cpf_cnpj": "529.982.247-26"}).status_code == 422
    assert client.post("/api/parceiros", json={**p, "cpf_cnpj": "529.982.247-25", "tipo": "X"}).status_code == 422
    assert client.put(f"/api/parceiros/{i}", json={**p, "nome": "Novo"}).json()["nome"] == "Novo"
    assert client.put("/api/parceiros/999", json=p).status_code == 404
    assert len(client.get("/api/parceiros").json()) == 1
    assert client.delete(f"/api/parceiros/{i}").status_code == 204
    assert client.get(f"/api/parceiros/{i}").status_code == 404


def test_parceiro_nome_unicode_e_sql(client):
    nome = "Zé'; DROP TABLE parceiros;-- 日本 😀"
    r = client.post("/api/parceiros", json={"tipo": "AMBOS", "cpf_cnpj": "52998224725", "nome": nome})
    assert r.status_code == 201 and r.json()["nome"] == nome
    assert len(client.get("/api/parceiros").json()) == 1


def test_produtos_crud(client, produto):
    base = {k: v for k, v in produto.items() if k != "id"}
    assert client.post("/api/produtos", json=base).status_code == 409
    assert client.post("/api/produtos", json={**base, "codigo": "P2", "ncm": "123"}).status_code == 422
    assert client.post("/api/produtos", json={**base, "codigo": "P2", "cfop": "12"}).status_code == 422
    assert client.post("/api/produtos", json={**base, "codigo": "P2", "preco_cents": -1}).status_code == 422
    assert client.put(f"/api/produtos/{produto['id']}", json={**base, "descricao": "Nova"}).json()["descricao"] == "Nova"
    assert client.get("/api/produtos/999").status_code == 404


def test_produto_e_parceiro_usados_nao_excluem(client, empresa, parceiro, produto):
    emitir(client, parceiro, produto)
    assert client.delete(f"/api/produtos/{produto['id']}").status_code == 409
    assert client.delete(f"/api/parceiros/{parceiro['id']}").status_code == 409

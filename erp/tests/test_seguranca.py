import pytest
from fastapi.testclient import TestClient

from conftest import CPF_OK, empresa_payload


def test_headers_de_seguranca(client):
    for path in ("/", "/api/empresa"):
        h = client.get(path).headers
        assert h["x-content-type-options"] == "nosniff"
        assert h["x-frame-options"] == "DENY"
        assert h["referrer-policy"] == "same-origin"
        csp = h["content-security-policy"]
        assert "default-src 'self'" in csp and "frame-ancestors 'none'" in csp
    assert client.get("/api/me").headers["x-frame-options"] == "DENY"


def test_headers_tambem_em_401(anon_client):
    r = anon_client.get("/api/empresa")
    assert r.status_code == 401 and r.headers["x-content-type-options"] == "nosniff"


def test_excecao_generica_nao_vaza(tmp_path, monkeypatch):
    monkeypatch.setenv("ERP_DB", str(tmp_path / "e.db"))
    from app.main import app
    from app.services import nfe_service
    from conftest import login

    def boom(*a, **k):
        raise RuntimeError("segredo interno /etc/passwd")

    monkeypatch.setattr(nfe_service, "obter_empresa", boom)
    with TestClient(app, raise_server_exceptions=False) as c:
        login(c)
        r = c.get("/api/empresa")
    assert r.status_code == 500 and r.json() == {"detail": "Erro interno"}
    assert "passwd" not in r.text
    assert r.headers["x-frame-options"] == "DENY"


# ---------- limites e caracteres de controle ----------
def parc(**kw):
    return {"tipo": "CLIENTE", "cpf_cnpj": CPF_OK, "nome": "Fulano", **kw}


def test_campos_opcionais_aceitam_null(client):
    r = client.post("/api/parceiros", json=parc(email=None, ie=None, obs=None, logradouro=None))
    assert r.status_code == 201, r.text
    assert r.json()["email"] == "" and r.json()["ie"] == ""
    r = client.put("/api/empresa", json={**empresa_payload(), "ie": None, "nome_fantasia": None})
    assert r.status_code == 200 and r.json()["nome_fantasia"] == ""


def test_campo_obrigatorio_null_rejeitado(client):
    assert client.post("/api/parceiros", json=parc(nome=None)).status_code == 422


@pytest.mark.parametrize("ch", ["\x00", "\x01", "\x08", "\x0b", "\x0c", "\x0e", "\x1f"])
def test_caracteres_de_controle_rejeitados(client, ch):
    assert client.post("/api/parceiros", json=parc(nome="a" + ch + "b")).status_code == 422
    assert client.post("/api/centros-custo", json={"codigo": "X" + ch, "nome": "n"}).status_code == 422


def test_tab_e_newline_permitidos_em_historico(client):
    # \t \n \r nao fazem parte da lista proibida
    assert client.post("/api/centros-custo", json={"codigo": "A", "nome": "linha1\nlinha2"}).status_code == 201


def test_max_length_strings(client):
    assert client.post("/api/parceiros", json=parc(nome="a" * 61)).status_code == 422
    assert client.post("/api/parceiros", json=parc(nome="a" * 60)).status_code == 201
    assert client.post("/api/parceiros", json=parc(cpf_cnpj="11222333000181", nome="b", email="e" * 200)).status_code == 422


def test_ncm_cfop_somente_digitos_ascii(client):
    base = {"codigo": "Z", "descricao": "d", "ncm": "84713012", "cfop": "5102", "preco_cents": 1}
    assert client.post("/api/produtos", json={**base, "ncm": "٨٤٧١٣٠١٢"}).status_code == 422  # digitos arabes
    assert client.post("/api/produtos", json={**base, "cfop": "５１０２"}).status_code == 422  # fullwidth
    assert client.post("/api/produtos", json={**base, "ncm": "84713012\n"}).status_code == 422
    assert client.post("/api/produtos", json={**base, "cfop": "5102\n"}).status_code == 422
    assert client.post("/api/produtos", json=base).status_code == 201


def test_cpf_com_digitos_unicode_rejeitado(client):
    assert client.post("/api/parceiros", json=parc(cpf_cnpj="٥٢٩٩٨٢٢٤٧٢٥")).status_code == 422


def test_limites_numericos(client, parceiro):
    assert client.post("/api/produtos", json={"codigo": "L", "descricao": "d", "ncm": "84713012", "cfop": "5102",
                                              "preco_cents": 10**13 + 1}).status_code == 422
    assert client.post("/api/produtos", json={"codigo": "L", "descricao": "d", "ncm": "84713012", "cfop": "5102",
                                              "preco_cents": -1}).status_code == 422
    base = {"tipo": "RECEBER", "parceiro_id": parceiro["id"], "descricao": "x", "vencimento": "2026-04-05"}
    assert client.post("/api/titulos", json={**base, "valor_cents": 10**13 + 1}).status_code == 422
    assert client.post("/api/titulos", json={**base, "valor_cents": 10**13}).status_code == 201
    assert client.post("/api/titulos", json={**base, "valor_cents": 100, "parceiro_id": 2**70}).status_code == 422


def test_lancamento_limites(client):
    from conftest import conta_id
    cx, cap = conta_id(client, "1.1.01"), conta_id(client, "3.1.01")
    p = lambda c, t: {"conta_id": c, "tipo": t, "valor_cents": 1}
    ok = {"data": "2026-03-10", "historico": "h", "partidas": [p(cx, "D"), p(cap, "C")]}
    assert client.post("/api/lancamentos", json={**ok, "historico": "h" * 501}).status_code == 422
    many = [p(cx, "D"), p(cap, "C")] * 101  # 202 partidas
    assert client.post("/api/lancamentos", json={**ok, "partidas": many}).status_code == 422
    big = [{"conta_id": cx, "tipo": "D", "valor_cents": 10**13 + 1}, {"conta_id": cap, "tipo": "C", "valor_cents": 10**13 + 1}]
    assert client.post("/api/lancamentos", json={**ok, "partidas": big}).status_code == 422


def test_nfe_item_limites(client, empresa, parceiro, produto):
    base = {"parceiro_id": parceiro["id"], "vencimento": "2026-06-30"}
    item = lambda **k: {"produto_id": produto["id"], "qtd": 1, **k}
    assert client.post("/api/nfe", json={**base, "itens": [item(qtd=1e9 + 1)]}).status_code == 422
    assert client.post("/api/nfe", json={**base, "itens": [item(valor_unit_cents=10**13 + 1)]}).status_code == 422
    assert client.post("/api/nfe", json={**base, "itens": [item()] * 991}).status_code == 422
    assert client.post("/api/nfe", json={**base, "itens": [item()], "natureza_op": "n" * 61}).status_code == 422
    # NaN/Infinity (JSON nao padrao) rejeitados
    r = client.post("/api/nfe", content='{"parceiro_id":1,"vencimento":"2026-06-30","itens":[{"produto_id":1,"qtd":NaN}]}',
                    headers={"content-type": "application/json"})
    assert r.status_code == 422
    r = client.post("/api/nfe", content='{"parceiro_id":1,"vencimento":"2026-06-30","itens":[{"produto_id":1,"qtd":Infinity}]}',
                    headers={"content-type": "application/json"})
    assert r.status_code == 422


def test_ferramenta_limites(client):
    base = {"codigo_patrimonial": "F", "descricao": "d", "valor_aquisicao_cents": 100, "vida_util_meses": 12,
            "data_aquisicao": "2026-01-01"}
    assert client.post("/api/ferramentas", json={**base, "valor_aquisicao_cents": 10**13 + 1}).status_code == 422
    assert client.post("/api/ferramentas", json={**base, "descricao": "x" * 121}).status_code == 422
    assert client.post("/api/ferramentas", json={**base}).status_code == 201


def test_query_patterns_ascii(client):
    assert client.get("/api/lancamentos", params={"inicio": "٢٠٢٦-٠١-٠١"}).status_code == 422
    assert client.post("/api/ferramentas/depreciacao", params={"competencia": "٢٠٢٦-٠٢"}).status_code == 422


def test_422_nao_ecoa_entrada(anon_client):
    r = anon_client.post("/api/login", json={"usuario": "a" * 500, "senha": "segredo-enviado"})
    assert r.status_code == 422
    assert "segredo-enviado" not in r.text and "input" not in r.json()["detail"][0]

import pytest
from fastapi.testclient import TestClient

CNPJ_EMP = "11.222.333/0001-81"
CPF_OK = "529.982.247-25"


@pytest.fixture
def client(tmp_path, monkeypatch):
    monkeypatch.setenv("ERP_DB", str(tmp_path / "test.db"))
    from app.main import app
    with TestClient(app) as c:
        yield c


def empresa_payload(crt=3):
    return {
        "cnpj": CNPJ_EMP, "ie": "123456789012", "razao_social": "Empresa Teste Ltda",
        "nome_fantasia": "Teste", "crt": crt, "logradouro": "Rua A", "numero": "100",
        "bairro": "Centro", "cod_municipio": "3550308", "municipio": "Sao Paulo",
        "uf": "SP", "cep": "01001000", "serie_nfe": 1,
    }


@pytest.fixture
def empresa(client):
    r = client.put("/api/empresa", json=empresa_payload())
    assert r.status_code == 200, r.text
    return r.json()


@pytest.fixture
def parceiro(client):
    r = client.post("/api/parceiros", json={
        "tipo": "CLIENTE", "cpf_cnpj": CPF_OK, "nome": "Cliente Um", "ind_ie_dest": 9,
        "logradouro": "Rua B", "numero": "5", "bairro": "Bairro", "cod_municipio": "3550308",
        "municipio": "Sao Paulo", "uf": "SP", "cep": "01001000", "email": "c@x.com"})
    assert r.status_code == 201, r.text
    return r.json()


@pytest.fixture
def produto(client):
    r = client.post("/api/produtos", json={
        "codigo": "P1", "descricao": "Produto 1", "ncm": "84713012", "cfop": "5102",
        "unidade": "UN", "preco_cents": 10000, "cst_icms": "00", "aliq_icms": 18.0,
        "cst_pis": "01", "aliq_pis": 1.65, "cst_cofins": "01", "aliq_cofins": 7.6})
    assert r.status_code == 201, r.text
    return r.json()


def conta_id(client, codigo):
    for c in client.get("/api/contas").json():
        if c["codigo"] == codigo:
            return c["id"]
    raise KeyError(codigo)

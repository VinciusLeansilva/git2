import sqlite3
import threading
import xml.etree.ElementTree as ET

import pytest

from conftest import CPF_OK, conta_id, empresa_payload

NS = {"n": "http://www.portalfiscal.inf.br/nfe"}
HOMOLOG = "NF-E EMITIDA EM AMBIENTE DE HOMOLOGACAO - SEM VALOR FISCAL"


def mk_prod(client, codigo="P", **kw):
    body = {"codigo": codigo, "descricao": "Prod", "ncm": "84713012", "cfop": "5102", "unidade": "UN",
            "preco_cents": 10000, "cst_icms": "00", "aliq_icms": 18.0, "cst_pis": "01", "aliq_pis": 1.65,
            "cst_cofins": "01", "aliq_cofins": 7.6, **kw}
    return client.post("/api/produtos", json=body)


def emitir(client, parceiro, produto, qtd=1, **extra):
    return client.post("/api/nfe", json={"parceiro_id": parceiro["id"], "vencimento": "2026-06-30",
                                         "itens": [{"produto_id": produto["id"], "qtd": qtd}], **extra})


def xml_of(client, nfe):
    return ET.fromstring(client.get(f"/api/nfe/{nfe['id']}/xml").content)


# ---------- 8. numeracao ----------
def test_unique_serie_numero(client, empresa):
    from app import db
    conn = db.connect()
    conn.execute("INSERT INTO parceiros (tipo, cpf_cnpj, nome) VALUES ('CLIENTE','1','a')")
    ins = ("INSERT INTO nfes (numero, serie, chave, dh_emi, parceiro_id, natureza_op, valor_total_cents, xml)"
           " VALUES (?,?,?,?,1,'x',1,'x')")
    conn.execute(ins, (1, 1, "a", "d"))
    conn.execute(ins, (1, 2, "b", "d"))  # outra serie ok
    with pytest.raises(sqlite3.IntegrityError):
        conn.execute(ins, (1, 1, "c", "d"))
    conn.close()


def test_numeracao_concorrente_sem_duplicar(client, empresa, parceiro, produto):
    from app import db
    from app.schemas import NfeIn
    from app.services import nfe_service
    body = NfeIn(parceiro_id=parceiro["id"], vencimento="2026-06-30", itens=[{"produto_id": produto["id"], "qtd": 1}])
    nums, erros = [], []

    def work():
        conn = db.connect()
        try:
            nums.append(nfe_service.emitir(conn, body)["numero"])
        except Exception as e:  # pragma: no cover
            erros.append(repr(e))
        finally:
            conn.close()

    ts = [threading.Thread(target=work) for _ in range(8)]
    [t.start() for t in ts]
    [t.join() for t in ts]
    assert not erros, erros
    assert sorted(nums) == list(range(1, 9))
    assert client.get("/api/empresa").json()["prox_numero_nfe"] == 9


# ---------- 9. PIS/COFINS NT e totais ----------
def test_pis_cofins_nt_zerados_e_totais_batem(client, empresa, parceiro):
    p = mk_prod(client, "NT", cst_pis="04", aliq_pis=1.65, cst_cofins="06", aliq_cofins=7.6, cst_icms="40").json()
    n = emitir(client, parceiro, p, qtd=2).json()
    root = xml_of(client, n)
    assert root.find(".//n:PIS/n:PISNT/n:CST", NS).text == "04"
    assert root.find(".//n:COFINS/n:COFINSNT/n:CST", NS).text == "06"
    assert root.find(".//n:ICMSTot/n:vPIS", NS).text == "0.00"
    assert root.find(".//n:ICMSTot/n:vCOFINS", NS).text == "0.00"
    assert root.find(".//n:ICMSTot/n:vICMS", NS).text == "0.00"
    assert root.find(".//n:ICMSTot/n:vBC", NS).text == "0.00"
    d = client.get(f"/api/nfe/{n['id']}").json()["itens"][0]
    assert d["pis_valor_cents"] == 0 and d["cofins_valor_cents"] == 0 and d["icms_valor_cents"] == 0
    assert d["pis_base_cents"] == 0 and d["icms_base_cents"] == 0
    # nada de tributos contabilizados
    assert all(l["historico"].startswith("Venda") for l in client.get("/api/lancamentos").json())


def test_totais_igualam_soma_das_tags(client, empresa, parceiro):
    a = mk_prod(client, "A").json()
    b = mk_prod(client, "B", cst_pis="05", cst_cofins="99", aliq_cofins=3.0, cst_icms="41").json()
    body = {"parceiro_id": parceiro["id"], "vencimento": "2026-06-30",
            "itens": [{"produto_id": a["id"], "qtd": 3, "valor_unit_cents": 3333},
                      {"produto_id": b["id"], "qtd": 1.5, "valor_unit_cents": 777}]}
    n = client.post("/api/nfe", json=body).json()
    root = xml_of(client, n)
    for tag, path in [("vICMS", ".//n:det/n:imposto/n:ICMS//n:vICMS"), ("vPIS", ".//n:det/n:imposto/n:PIS//n:vPIS"),
                      ("vCOFINS", ".//n:det/n:imposto/n:COFINS//n:vCOFINS"),
                      ("vProd", ".//n:det/n:prod/n:vProd"), ("vBC", ".//n:det/n:imposto/n:ICMS//n:vBC")]:
        soma = sum(round(float(x.text) * 100) for x in root.findall(path, NS))
        tot = round(float(root.find(f".//n:ICMSTot/n:{tag}", NS).text) * 100)
        assert soma == tot, tag
    assert root.find(".//n:det[2]/n:imposto/n:COFINS/n:COFINSOutr/n:CST", NS).text == "99"


def test_icms_40_41_50_mapeia_cst(client, empresa, parceiro):
    for cst in ("40", "41", "50"):
        p = mk_prod(client, f"I{cst}", cst_icms=cst).json()
        root = xml_of(client, emitir(client, parceiro, p).json())
        assert root.find(".//n:ICMS/n:ICMS40/n:CST", NS).text == cst
        assert root.find(".//n:ICMS/n:ICMS40/n:vICMS", NS) is None


# ---------- 10. codigos aceitos ----------
@pytest.mark.parametrize("campo,valor", [("cst_icms", "10"), ("cst_icms", "60"), ("cst_icms", "101"), ("cst_icms", "abc"),
                                         ("cst_icms", "900"), ("cst_pis", "03"), ("cst_pis", "00"), ("cst_pis", "50"),
                                         ("cst_cofins", "03"), ("cst_cofins", "100"), ("cst_pis", "١١")])
def test_codigos_nao_implementados_422(client, campo, valor):
    assert mk_prod(client, "X", **{campo: valor}).status_code == 422


@pytest.mark.parametrize("cst", ["00", "40", "41", "50", "102", "103", "300", "400"])
def test_icms_aceitos(client, cst):
    assert mk_prod(client, "X" + cst, cst_icms=cst).status_code == 201


@pytest.mark.parametrize("cst", ["01", "02", "04", "05", "06", "07", "08", "09", "49", "99"])
def test_pis_cofins_aceitos(client, cst):
    assert mk_prod(client, "Y" + cst, cst_pis=cst, cst_cofins=cst).status_code == 201


def test_crt3_rejeita_csosn_na_emissao(client, empresa, parceiro):
    p = mk_prod(client, "SN", cst_icms="102").json()
    r = emitir(client, parceiro, p)
    assert r.status_code == 422 and "CRT" in r.json()["detail"]
    assert client.get("/api/nfe").json() == []
    assert client.get("/api/empresa").json()["prox_numero_nfe"] == 1


@pytest.mark.parametrize("crt", [1, 2])
def test_crt12_rejeita_cst_na_emissao(client, parceiro, crt):
    client.put("/api/empresa", json=empresa_payload(crt))
    p = mk_prod(client, "C").json()  # CST 00
    r = emitir(client, parceiro, p)
    assert r.status_code == 422 and "CRT" in r.json()["detail"]


@pytest.mark.parametrize("csosn", ["102", "103", "300", "400"])
def test_simples_csosn_xml(client, parceiro, csosn):
    client.put("/api/empresa", json=empresa_payload(1))
    p = mk_prod(client, "S", cst_icms=csosn, aliq_icms=0).json()
    n = emitir(client, parceiro, p).json()
    root = xml_of(client, n)
    assert root.find(".//n:ICMS/n:ICMSSN102/n:CSOSN", NS).text == csosn
    assert root.find(".//n:ICMSTot/n:vICMS", NS).text == "0.00"


# ---------- 11. emissao ----------
def test_empresa_sem_ie_nao_emite(client, parceiro, produto):
    client.put("/api/empresa", json={**empresa_payload(), "ie": ""})
    r = emitir(client, parceiro, produto)
    assert r.status_code == 422 and "IE" in r.json()["detail"]


def test_empresa_ie_isento_explicito(client, parceiro, produto):
    assert client.put("/api/empresa", json={**empresa_payload(), "ie": "isento"}).json()["ie"] == "ISENTO"
    n = emitir(client, parceiro, produto).json()
    assert xml_of(client, n).find(".//n:emit/n:IE", NS).text == "ISENTO"


def test_ie_invalida_422(client):
    assert client.put("/api/empresa", json={**empresa_payload(), "ie": "abc"}).status_code == 422


def test_qtd_mais_de_4_casas_422(client, empresa, parceiro, produto):
    assert emitir(client, parceiro, produto, qtd=1.00001).status_code == 422
    assert emitir(client, parceiro, produto, qtd=0.00001).status_code == 422
    r = emitir(client, parceiro, produto, qtd=1.2345)
    assert r.status_code == 201 and r.json()["valor_total_cents"] == 12345
    assert xml_of(client, r.json()).find(".//n:det/n:prod/n:qCom", NS).text == "1.2345"


def test_valor_item_excedendo_limite_422(client, empresa, parceiro, produto):
    body = {"parceiro_id": parceiro["id"], "vencimento": "2026-06-30",
            "itens": [{"produto_id": produto["id"], "qtd": 1e9, "valor_unit_cents": 10**13}]}
    assert client.post("/api/nfe", json=body).status_code == 422


def test_dest_xnome_homologacao(client, empresa, parceiro, produto):
    n = emitir(client, parceiro, produto).json()
    assert xml_of(client, n).find(".//n:dest/n:xNome", NS).text == HOMOLOG
    # cadastro do parceiro permanece intacto
    assert client.get(f"/api/parceiros/{parceiro['id']}").json()["nome"] == "Cliente Um"


def test_ind_ie_dest_1_exige_ie(client, empresa):
    p = client.post("/api/parceiros", json={"tipo": "CLIENTE", "cpf_cnpj": "11222333000181", "nome": "PJ",
                                           "ind_ie_dest": 1, "ie": ""}).json()
    prod = mk_prod(client, "Q").json()
    r = emitir(client, p, prod)
    assert r.status_code == 422 and "IE" in r.json()["detail"]
    client.put(f"/api/parceiros/{p['id']}", json={"tipo": "CLIENTE", "cpf_cnpj": "11222333000181", "nome": "PJ",
                                                  "ind_ie_dest": 1, "ie": "111222333444"})
    n = emitir(client, p, prod)
    assert n.status_code == 201
    assert xml_of(client, n.json()).find(".//n:dest/n:IE", NS).text == "111222333444"


# ---------- 12. comentario ----------
def test_comentario_fora_de_nfe(client, empresa, parceiro, produto):
    n = emitir(client, parceiro, produto).json()
    raw = client.get(f"/api/nfe/{n['id']}/xml").content
    assert raw.startswith(b'<?xml version="1.0" encoding="UTF-8"?>')
    root = ET.fromstring(raw, parser=ET.XMLParser(target=ET.TreeBuilder(insert_comments=True)))
    assert all(c.tag is not ET.Comment for c in root.iter())
    assert b"<!--" in raw and raw.find(b"<!--") < raw.find(b"<NFe")


# ---------- 6. empresa prox_numero ----------
def test_empresa_prox_numero_persiste(client):
    r = client.put("/api/empresa", json={**empresa_payload(), "prox_numero_nfe": 500})
    assert r.status_code == 200 and r.json()["prox_numero_nfe"] == 500
    assert client.get("/api/empresa").json()["prox_numero_nfe"] == 500
    assert client.put("/api/empresa", json={**empresa_payload(), "prox_numero_nfe": 0}).status_code == 422
    assert client.put("/api/empresa", json={**empresa_payload(), "prox_numero_nfe": -3}).status_code == 422
    # omitido: mantem o valor atual
    assert client.put("/api/empresa", json=empresa_payload()).json()["prox_numero_nfe"] == 500


def test_emissao_usa_prox_numero_configurado(client, parceiro, produto):
    client.put("/api/empresa", json={**empresa_payload(), "prox_numero_nfe": 77})
    n = emitir(client, parceiro, produto).json()
    assert n["numero"] == 77 and n["chave"][25:34] == "000000077"


def test_serie_zero_rejeitada(client):
    assert client.put("/api/empresa", json={**empresa_payload(), "serie_nfe": 0}).status_code == 422


# ---------- 14. titulo PAGAR ----------
def test_titulo_pagar_exige_contrapartida(client, parceiro):
    base = {"tipo": "PAGAR", "parceiro_id": parceiro["id"], "descricao": "x", "valor_cents": 100,
            "vencimento": "2026-04-05"}
    assert client.post("/api/titulos", json=base).status_code == 422
    assert client.post("/api/titulos", json={**base, "conta_contrapartida_id": None}).status_code == 422
    ok = client.post("/api/titulos", json={**base, "conta_contrapartida_id": conta_id(client, "6.1.01")})
    assert ok.status_code == 201
    # RECEBER continua opcional
    assert client.post("/api/titulos", json={**base, "tipo": "RECEBER"}).status_code == 201

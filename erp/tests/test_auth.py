import pytest
from fastapi.testclient import TestClient

from conftest import SENHA, USUARIO, login


def test_api_exige_sessao(anon_client):
    for path in ["/api/me", "/api/empresa", "/api/parceiros", "/api/nfe", "/api/ferramentas",
                 "/api/titulos", "/api/relatorios/dre", "/api/lancamentos"]:
        r = anon_client.get(path)
        assert r.status_code == 401, path
    assert anon_client.post("/api/parceiros", json={}).status_code == 401
    assert anon_client.put("/api/empresa", json={}).status_code == 401
    assert anon_client.delete("/api/parceiros/1").status_code == 401


def test_raiz_e_publica(anon_client):
    assert anon_client.get("/").status_code in (200, 404)


def test_login_ok_define_cookie_seguro(anon_client):
    r = anon_client.post("/api/login", json={"usuario": USUARIO, "senha": SENHA})
    assert r.status_code == 200
    sc = r.headers["set-cookie"].lower()
    assert "httponly" in sc and "samesite=strict" in sc and "secure" not in sc.replace("samesite", "")
    assert "max-age=43200" in sc
    me = anon_client.get("/api/me")
    assert me.status_code == 200 and me.json() == {"usuario": USUARIO}


def test_cookie_secure_por_env(anon_client, monkeypatch):
    monkeypatch.setenv("ERP_COOKIE_SECURE", "1")
    r = anon_client.post("/api/login", json={"usuario": USUARIO, "senha": SENHA})
    assert "secure" in r.headers["set-cookie"].lower().replace("samesite", "")


@pytest.mark.parametrize("u,s", [("admin", "errada"), ("outro", SENHA), ("", ""), ("admin", SENHA + "x")])
def test_login_invalido(anon_client, u, s):
    r = anon_client.post("/api/login", json={"usuario": u, "senha": s})
    assert r.status_code == 401
    assert "set-cookie" not in r.headers
    assert anon_client.get("/api/me").status_code == 401


def test_login_corpo_invalido(anon_client):
    assert anon_client.post("/api/login", json={"usuario": "a"}).status_code == 422
    assert anon_client.post("/api/login", json={"usuario": "a" * 1000, "senha": "x"}).status_code == 422


def test_logout_encerra_sessao(client):
    assert client.get("/api/me").status_code == 200
    assert client.post("/api/logout").status_code == 200
    assert client.get("/api/me").status_code == 401


def test_token_adulterado_ou_expirado(anon_client, monkeypatch):
    login(anon_client)
    tok = anon_client.cookies.get("erp_session")
    anon_client.cookies.set("erp_session", tok[:-2] + ("aa" if tok[-2:] != "aa" else "bb"))
    assert anon_client.get("/api/me").status_code == 401
    anon_client.cookies.set("erp_session", "lixo")
    assert anon_client.get("/api/me").status_code == 401
    # expirado
    from app import auth
    login(anon_client)
    real = auth.time.time
    monkeypatch.setattr(auth.time, "time", lambda: real() + 13 * 3600)
    assert anon_client.get("/api/me").status_code == 401


def test_token_assinado_com_outro_segredo_e_rejeitado(anon_client):
    from app import auth
    tok = auth.make_token("admin", secret=b"outro-segredo")
    anon_client.cookies.set("erp_session", tok)
    assert anon_client.get("/api/me").status_code == 401


def test_rate_limit_login(anon_client):
    for _ in range(5):
        assert anon_client.post("/api/login", json={"usuario": "admin", "senha": "x"}).status_code == 401
    r = anon_client.post("/api/login", json={"usuario": "admin", "senha": SENHA})
    assert r.status_code == 429  # mesmo com senha correta enquanto bloqueado
    assert "set-cookie" not in r.headers


def test_rate_limit_expira(anon_client, monkeypatch):
    from app import auth
    for _ in range(5):
        anon_client.post("/api/login", json={"usuario": "admin", "senha": "x"})
    real = auth.time.time
    monkeypatch.setattr(auth.time, "time", lambda: real() + 61)
    assert anon_client.post("/api/login", json={"usuario": "admin", "senha": SENHA}).status_code == 200


def test_docs_desabilitados_por_padrao(anon_client):
    assert anon_client.get("/docs").status_code == 404
    assert anon_client.get("/openapi.json").status_code == 404


def test_docs_habilitados_por_env(tmp_path, monkeypatch):
    monkeypatch.setenv("ERP_DOCS", "1")
    monkeypatch.setenv("ERP_DB", str(tmp_path / "d.db"))
    from app.main import create_app
    with TestClient(create_app()) as c:
        assert c.get("/openapi.json").status_code == 200


def test_senha_gerada_quando_ausente(monkeypatch):
    from app import auth
    monkeypatch.delenv("ERP_PASSWORD", raising=False)
    monkeypatch.setattr(auth, "_generated_password", None)
    p = auth.get_password()
    assert len(p) >= 12 and auth.get_password() == p

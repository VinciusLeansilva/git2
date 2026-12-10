from pathlib import Path
import pytest

INDEX = Path(__file__).resolve().parent.parent / "static" / "index.html"


def test_raiz_serve_index_ou_404(client):
    r = client.get("/")
    if INDEX.exists():
        assert r.status_code == 200 and "html" in r.headers["content-type"]
    else:
        assert r.status_code == 404


def test_db_isolado_por_teste(client):
    assert client.get("/api/parceiros").json() == []

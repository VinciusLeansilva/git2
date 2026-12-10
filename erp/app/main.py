"""ERP de Controladoria - aplicacao FastAPI.

Execucao: uvicorn app.main:app --reload   (banco via env ERP_DB, padrao erp.db)
"""
from pathlib import Path

from fastapi import FastAPI, HTTPException
from fastapi.responses import FileResponse

from .routers import cadastros, contabil, ferramentas, nfe

STATIC_INDEX = Path(__file__).resolve().parent.parent / "static" / "index.html"

app = FastAPI(title="ERP de Controladoria", version="1.0.0")
for r in (cadastros.router, contabil.router, nfe.router, ferramentas.router):
    app.include_router(r, prefix="/api")


@app.get("/", include_in_schema=False)
def index():
    if not STATIC_INDEX.is_file():
        raise HTTPException(404, "static/index.html nao encontrado")
    return FileResponse(STATIC_INDEX, media_type="text/html")

"""ERP de Controladoria - aplicacao FastAPI.

Execucao: uvicorn app.main:app --reload   (banco via env ERP_DB, padrao erp.db)
Autenticacao: ERP_USER / ERP_PASSWORD / ERP_SECRET / ERP_COOKIE_SECURE; /docs apenas com ERP_DOCS=1.
"""
import logging
import os
from pathlib import Path

from fastapi import APIRouter, Depends, FastAPI, HTTPException, Request
from fastapi.exceptions import RequestValidationError
from fastapi.responses import FileResponse, JSONResponse

from . import auth
from .routers import cadastros, contabil, ferramentas, nfe

STATIC_INDEX = Path(__file__).resolve().parent.parent / "static" / "index.html"
log = logging.getLogger("uvicorn.error")

SECURITY_HEADERS = {
    "X-Content-Type-Options": "nosniff",
    "X-Frame-Options": "DENY",
    "Referrer-Policy": "same-origin",
    "Content-Security-Policy": ("default-src 'self'; style-src 'self' 'unsafe-inline'; "
                                "script-src 'self' 'unsafe-inline'; frame-ancestors 'none'"),
}


def create_app() -> FastAPI:
    docs = os.environ.get("ERP_DOCS") == "1"
    app = FastAPI(title="ERP de Controladoria", version="1.0.0",
                  docs_url="/docs" if docs else None, redoc_url="/redoc" if docs else None,
                  openapi_url="/openapi.json" if docs else None)
    auth.get_password()  # gera/loga a senha aleatoria no startup quando ERP_PASSWORD nao esta definida

    app.include_router(auth.router, prefix="/api")
    protegido = APIRouter(dependencies=[Depends(auth.require_auth)])
    for r in (cadastros.router, contabil.router, nfe.router, ferramentas.router):
        protegido.include_router(r)
    app.include_router(protegido, prefix="/api")

    @app.middleware("http")
    async def security_headers(request: Request, call_next):
        response = await call_next(request)
        for k, val in SECURITY_HEADERS.items():
            response.headers.setdefault(k, val)
        return response

    @app.exception_handler(RequestValidationError)
    async def erro_validacao(request: Request, exc: RequestValidationError):
        # Nao devolve "input"/"ctx": evita ecoar dados enviados (ex.: senha) e valores nao serializaveis (NaN).
        detail = [{"loc": list(e.get("loc", ())), "msg": str(e.get("msg", "")), "type": e.get("type", "")}
                  for e in exc.errors()]
        return JSONResponse({"detail": detail}, status_code=422)

    @app.exception_handler(Exception)
    async def erro_generico(request: Request, exc: Exception):
        log.exception("Erro nao tratado em %s %s", request.method, request.url.path)
        return JSONResponse({"detail": "Erro interno"}, status_code=500, headers=SECURITY_HEADERS)

    @app.get("/", include_in_schema=False)
    def index():
        if not STATIC_INDEX.is_file():
            raise HTTPException(404, "static/index.html nao encontrado")
        return FileResponse(STATIC_INDEX, media_type="text/html")

    return app


app = create_app()

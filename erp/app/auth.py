"""Autenticacao de administrador unico: cookie de sessao HMAC (stateless) + limite de tentativas.

Variaveis de ambiente: ERP_USER (padrao "admin"), ERP_PASSWORD (se ausente, gera aleatoria no startup),
ERP_SECRET (segredo HMAC; se ausente, aleatorio por processo), ERP_COOKIE_SECURE=1 (cookie Secure).
"""
import base64
import hashlib
import hmac
import json
import logging
import os
import secrets
import threading
import time
from collections import deque

from fastapi import APIRouter, HTTPException, Request, Response

from .schemas import LoginIn

log = logging.getLogger("uvicorn.error")

COOKIE = "erp_session"
SESSION_SECONDS = 12 * 3600
MAX_FAILS = 5
WINDOW_SECONDS = 60
_MAX_TRACKED_IPS = 10_000

_generated_password: str | None = None
_random_secret = secrets.token_bytes(32)
_fails: dict[str, deque] = {}
_lock = threading.Lock()


def get_user() -> str:
    return os.environ.get("ERP_USER") or "admin"


def get_password() -> str:
    """Senha configurada; se ausente, gera uma aleatoria (uma vez) e registra no log."""
    global _generated_password
    env = os.environ.get("ERP_PASSWORD")
    if env:
        return env
    with _lock:
        if _generated_password is None:
            _generated_password = secrets.token_urlsafe(12)
            log.warning("ERP_PASSWORD nao definida. Senha gerada para esta execucao: usuario=%s senha=%s",
                        get_user(), _generated_password)
    return _generated_password


def get_secret() -> bytes:
    env = os.environ.get("ERP_SECRET")
    return env.encode() if env else _random_secret


def _b64(b: bytes) -> str:
    return base64.urlsafe_b64encode(b).rstrip(b"=").decode()


def _unb64(s: str) -> bytes:
    return base64.urlsafe_b64decode(s + "=" * (-len(s) % 4))


def make_token(usuario: str, secret: bytes | None = None, now: float | None = None) -> str:
    payload = _b64(json.dumps({"u": usuario, "exp": int((now or time.time()) + SESSION_SECONDS)},
                              separators=(",", ":")).encode())
    sig = hmac.new(secret or get_secret(), payload.encode(), hashlib.sha256).hexdigest()
    return f"{payload}.{sig}"


def verify_token(token: str | None) -> str | None:
    """Retorna o usuario se o token e valido e nao expirou; senao None."""
    if not token or token.count(".") != 1:
        return None
    payload, sig = token.split(".")
    esperado = hmac.new(get_secret(), payload.encode(), hashlib.sha256).hexdigest()
    if not hmac.compare_digest(sig.encode(), esperado.encode()):
        return None
    try:
        data = json.loads(_unb64(payload))
        usuario, exp = data["u"], data["exp"]
    except (ValueError, KeyError, TypeError):
        return None
    if not isinstance(usuario, str) or not isinstance(exp, (int, float)) or exp < time.time():
        return None
    if not hmac.compare_digest(usuario.encode(), get_user().encode()):
        return None
    return usuario


def require_auth(request: Request) -> str:
    usuario = verify_token(request.cookies.get(COOKIE))
    if usuario is None:
        raise HTTPException(401, "Nao autenticado")
    return usuario


# ---------- limite de tentativas ----------
def reset_rate_limit() -> None:
    with _lock:
        _fails.clear()


def _ip(request: Request) -> str:
    return request.client.host if request.client else "?"


def _recent(ip: str, now: float) -> deque:
    q = _fails.get(ip)
    if q is not None:
        while q and q[0] <= now - WINDOW_SECONDS:
            q.popleft()
        if not q:
            del _fails[ip]
            return deque()
    return q if q is not None else deque()


def _bloqueado(ip: str) -> bool:
    with _lock:
        return len(_recent(ip, time.time())) >= MAX_FAILS


def _registrar_falha(ip: str) -> None:
    now = time.time()
    with _lock:
        q = _recent(ip, now)
        q.append(now)
        _fails[ip] = q
        if len(_fails) > _MAX_TRACKED_IPS:  # evita crescimento ilimitado
            for k in [k for k in _fails if not _recent(k, now)][:1000]:
                _fails.pop(k, None)


router = APIRouter(tags=["auth"])


@router.post("/login")
def login(d: LoginIn, request: Request, response: Response):
    ip = _ip(request)
    if _bloqueado(ip):
        raise HTTPException(429, "Muitas tentativas de login; aguarde um minuto", headers={"Retry-After": "60"})
    ok_u = hmac.compare_digest(d.usuario.encode(), get_user().encode())
    ok_p = hmac.compare_digest(d.senha.encode(), get_password().encode())
    if not (ok_u and ok_p):
        _registrar_falha(ip)
        raise HTTPException(401, "Usuario ou senha invalidos")
    with _lock:
        _fails.pop(ip, None)
    response.set_cookie(COOKIE, make_token(get_user()), max_age=SESSION_SECONDS, httponly=True,
                        samesite="strict", secure=os.environ.get("ERP_COOKIE_SECURE") == "1", path="/")
    return {"usuario": get_user()}


@router.post("/logout")
def logout(response: Response):
    # idempotente e sem exigir sessao: sempre limpa o cookie (sessao expirada tambem consegue sair)
    response.delete_cookie(COOKIE, path="/", httponly=True, samesite="strict",
                           secure=os.environ.get("ERP_COOKIE_SECURE") == "1")
    return {"ok": True}


@router.get("/me")
def me(request: Request):
    return {"usuario": require_auth(request)}

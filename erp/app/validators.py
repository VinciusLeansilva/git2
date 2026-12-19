"""Validadores de documentos fiscais (CPF, CNPJ, NCM, CFOP, chave de acesso)."""
import re


def only_digits(value) -> str:
    return re.sub(r"[^0-9]", "", value) if isinstance(value, str) else ""


def _dv(digits: str, weights: list[int]) -> int:
    r = sum(int(d) * w for d, w in zip(digits, weights)) % 11
    return 0 if r < 2 else 11 - r


def valid_cpf(value) -> bool:
    d = only_digits(value)
    if len(d) != 11 or len(set(d)) == 1:
        return False
    d1 = _dv(d[:9], list(range(10, 1, -1)))
    d2 = _dv(d[:9] + str(d1), list(range(11, 1, -1)))
    return d[9:] == f"{d1}{d2}"


def valid_cnpj(value) -> bool:
    d = only_digits(value)
    if len(d) != 14 or len(set(d)) == 1:
        return False
    w1 = [5, 4, 3, 2, 9, 8, 7, 6, 5, 4, 3, 2]
    d1 = _dv(d[:12], w1)
    d2 = _dv(d[:12] + str(d1), [6] + w1)
    return d[12:] == f"{d1}{d2}"


def valid_cpf_cnpj(value) -> bool:
    d = only_digits(value)
    return valid_cpf(d) if len(d) == 11 else valid_cnpj(d) if len(d) == 14 else False


def valid_ncm(value) -> bool:
    return isinstance(value, str) and re.fullmatch(r"[0-9]{8}", value) is not None


def valid_cfop(value) -> bool:
    return isinstance(value, str) and re.fullmatch(r"[1-7][0-9]{3}", value) is not None


def chave_dv(chave43: str) -> int:
    """DV modulo 11 da chave de acesso: pesos 2..9 da direita para a esquerda."""
    total, w = 0, 2
    for ch in reversed(chave43):
        total += int(ch) * w
        w = 2 if w == 9 else w + 1
    r = total % 11
    return 0 if r < 2 else 11 - r


def valid_chave(chave) -> bool:
    if not isinstance(chave, str) or not re.fullmatch(r"[0-9]{44}", chave):
        return False
    return chave_dv(chave[:43]) == int(chave[43])

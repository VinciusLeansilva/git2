import pytest
from app import validators as v

CHAVE = "35120211222333000181550010000001231000000454"


@pytest.mark.parametrize("doc", ["11.222.333/0001-81", "11222333000181"])
def test_cnpj_valido(doc):
    assert v.valid_cnpj(doc)


@pytest.mark.parametrize("doc", ["11.222.333/0001-82", "00000000000000", "1122233300018", "", None, "abc"])
def test_cnpj_invalido(doc):
    assert not v.valid_cnpj(doc)


@pytest.mark.parametrize("doc", ["529.982.247-25", "52998224725"])
def test_cpf_valido(doc):
    assert v.valid_cpf(doc)


@pytest.mark.parametrize("doc", ["529.982.247-26", "111.111.111-11", "123", "", None])
def test_cpf_invalido(doc):
    assert not v.valid_cpf(doc)


def test_cpf_cnpj_dispatch():
    assert v.valid_cpf_cnpj("529.982.247-25")
    assert v.valid_cpf_cnpj("11.222.333/0001-81")
    assert not v.valid_cpf_cnpj("12345")


def test_only_digits():
    assert v.only_digits("11.222.333/0001-81") == "11222333000181"


def test_ncm_cfop():
    assert v.valid_ncm("84713012") and not v.valid_ncm("8471301") and not v.valid_ncm("8471301a")
    assert v.valid_cfop("5102") and not v.valid_cfop("510") and not v.valid_cfop("51a2")


def test_chave_dv_conhecida():
    assert v.chave_dv(CHAVE[:43]) == 4
    assert v.valid_chave(CHAVE)


def test_chave_invalida():
    assert not v.valid_chave(CHAVE[:43] + "5")
    assert not v.valid_chave(CHAVE[:-1])
    assert not v.valid_chave("x" * 44)


def test_chave_dv_zero_quando_resto_menor_que_2():
    # a soma ponderada cuja resto e 0 ou 1 deve dar DV 0
    for i in range(1000):
        base = f"{i:043d}"
        s = 0
        w = 2
        for d in reversed(base):
            s += int(d) * w
            w = 2 if w == 9 else w + 1
        if s % 11 < 2:
            assert v.chave_dv(base) == 0
            return
    pytest.fail("no case")

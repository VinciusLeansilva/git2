"""Modelos Pydantic. Valores monetarios sempre em centavos inteiros (*_cents)."""
import re
from datetime import date
from decimal import Decimal
from typing import Annotated, Literal, Optional

from pydantic import BaseModel, ConfigDict, Field, StrictInt, ValidationInfo, field_validator, model_validator

from . import validators as v

MAX_CENTS = 10**13
MAX_ID = 2**63 - 1
_CONTROL = re.compile(r"[\x00-\x08\x0b\x0c\x0e-\x1f]")

# Tipos reutilizaveis (limites defensivos)
Id = Annotated[StrictInt, Field(ge=1, le=MAX_ID)]
Cents = Annotated[StrictInt, Field(ge=0, le=MAX_CENTS)]
CentsPos = Annotated[StrictInt, Field(gt=0, le=MAX_CENTS)]
Aliq = Annotated[float, Field(ge=0, le=100, allow_inf_nan=False)]

# CST/CSOSN efetivamente implementados na geracao do XML
ICMS_CST = ("00", "40", "41", "50")          # CRT 3
ICMS_CSOSN = ("102", "103", "300", "400")    # CRT 1/2
PIS_COFINS_CST = ("01", "02", "04", "05", "06", "07", "08", "09", "49", "99")
PIS_COFINS_NT = ("04", "05", "06", "07", "08", "09")


def _iso_date(value: str) -> str:
    if not isinstance(value, str) or not re.fullmatch(r"[0-9]{4}-[0-9]{2}-[0-9]{2}", value):
        raise ValueError("data deve estar no formato AAAA-MM-DD")
    date.fromisoformat(value)
    return value


def _ie(value: str) -> str:
    """IE: vazio, 'ISENTO' ou 2 a 14 digitos (pontuacao removida)."""
    x = value.strip()
    if not x:
        return ""
    if x.upper() == "ISENTO":
        return "ISENTO"
    d = v.only_digits(x)
    if not 2 <= len(d) <= 14 or re.sub(r"[0-9.\-/ ]", "", x):
        raise ValueError("IE invalida: use 2 a 14 digitos ou ISENTO")
    return d


class _Base(BaseModel):
    """Base: None -> '' em campos str opcionais e rejeicao de caracteres de controle."""
    model_config = ConfigDict(allow_inf_nan=False)

    @field_validator("*", mode="before")
    @classmethod
    def _none_para_vazio(cls, val, info: ValidationInfo):
        if val is None:
            f = cls.model_fields.get(info.field_name)
            if f is not None and f.annotation is str and f.default == "":
                return ""
        return val

    @field_validator("*", mode="after")
    @classmethod
    def _sem_controle(cls, val):
        if isinstance(val, str) and _CONTROL.search(val):
            raise ValueError("caracteres de controle nao sao permitidos")
        return val


def _digits_field(value: str, n: int, nome: str, allow_empty=True) -> str:
    d = v.only_digits(value)
    if d == "" and allow_empty:
        return ""
    if len(d) != n:
        raise ValueError(f"{nome} deve ter {n} digitos")
    return d


class _Endereco(_Base):
    logradouro: str = Field(default="", max_length=60)
    numero: str = Field(default="", max_length=60)
    bairro: str = Field(default="", max_length=60)
    cod_municipio: str = Field(default="", max_length=20)
    municipio: str = Field(default="", max_length=60)
    uf: str = Field(default="", max_length=10)
    cep: str = Field(default="", max_length=20)

    @field_validator("cod_municipio")
    @classmethod
    def _cm(cls, x):
        return _digits_field(x, 7, "cod_municipio")

    @field_validator("cep")
    @classmethod
    def _cep(cls, x):
        return _digits_field(x, 8, "cep")

    @field_validator("uf")
    @classmethod
    def _uf(cls, x):
        x = x.strip().upper()
        if x and not re.fullmatch(r"[A-Z]{2}", x):
            raise ValueError("uf invalida")
        return x


class EmpresaIn(_Endereco):
    cnpj: str = Field(max_length=30)
    razao_social: str = Field(min_length=1, max_length=60)
    crt: Literal[1, 2, 3]
    ie: str = Field(default="", max_length=30)
    nome_fantasia: str = Field(default="", max_length=60)
    serie_nfe: StrictInt = Field(default=1, ge=1, le=999)
    prox_numero_nfe: Optional[StrictInt] = Field(default=None, ge=1, le=999_999_999)
    uf: str = Field(min_length=2, max_length=10)
    cod_municipio: str = Field(min_length=7, max_length=20)

    @field_validator("ie")
    @classmethod
    def _ie_v(cls, x):
        return _ie(x)

    @field_validator("cnpj")
    @classmethod
    def _cnpj(cls, x):
        if not v.valid_cnpj(x):
            raise ValueError("CNPJ invalido")
        return v.only_digits(x)


class ParceiroIn(_Endereco):
    tipo: Literal["CLIENTE", "FORNECEDOR", "AMBOS"]
    cpf_cnpj: str = Field(max_length=30)
    nome: str = Field(min_length=1, max_length=60)
    ie: str = Field(default="", max_length=30)
    ind_ie_dest: Literal[1, 2, 9] = 9
    email: str = Field(default="", max_length=60)

    @field_validator("ie")
    @classmethod
    def _ie_v(cls, x):
        return _ie(x)

    @field_validator("cpf_cnpj")
    @classmethod
    def _doc(cls, x):
        if not v.valid_cpf_cnpj(x):
            raise ValueError("CPF/CNPJ invalido")
        return v.only_digits(x)


class ProdutoIn(_Base):
    codigo: str = Field(min_length=1, max_length=60)
    descricao: str = Field(min_length=1, max_length=120)
    ncm: str = Field(max_length=20)
    cfop: str = Field(max_length=20)
    unidade: str = Field(default="UN", min_length=1, max_length=6)
    preco_cents: Cents
    cst_icms: str = Field(default="00", max_length=10)
    aliq_icms: Aliq = 0
    cst_pis: str = Field(default="01", max_length=10)
    aliq_pis: Aliq = 0
    cst_cofins: str = Field(default="01", max_length=10)
    aliq_cofins: Aliq = 0

    @field_validator("ncm")
    @classmethod
    def _ncm(cls, x):
        if not v.valid_ncm(x):
            raise ValueError("NCM deve ter 8 digitos")
        return x

    @field_validator("cfop")
    @classmethod
    def _cfop(cls, x):
        if not v.valid_cfop(x):
            raise ValueError("CFOP deve ter 4 digitos")
        return x

    @field_validator("cst_icms")
    @classmethod
    def _cst_icms(cls, x):
        if x not in ICMS_CST + ICMS_CSOSN:
            raise ValueError("CST/CSOSN de ICMS nao suportado; aceitos: CST " + ", ".join(ICMS_CST)
                             + " (CRT 3) e CSOSN " + ", ".join(ICMS_CSOSN) + " (CRT 1/2)")
        return x

    @field_validator("cst_pis", "cst_cofins")
    @classmethod
    def _cst_pc(cls, x):
        if x not in PIS_COFINS_CST:
            raise ValueError("CST de PIS/COFINS nao suportado; aceitos: " + ", ".join(PIS_COFINS_CST))
        return x


class ContaIn(_Base):
    codigo: str = Field(min_length=1, max_length=20)
    nome: str = Field(min_length=1, max_length=120)
    tipo: Literal["ATIVO", "PASSIVO", "PL", "RECEITA", "DEDUCAO", "CUSTO", "DESPESA"]
    natureza: Literal["D", "C"]
    analitica: bool = True


class CentroCustoIn(_Base):
    codigo: str = Field(min_length=1, max_length=20)
    nome: str = Field(min_length=1, max_length=120)
    ativo: bool = True


class PartidaIn(_Base):
    conta_id: Id
    centro_custo_id: Optional[Id] = None
    tipo: Literal["D", "C"]
    valor_cents: CentsPos


class LancamentoIn(_Base):
    data: str
    historico: str = Field(default="", max_length=500)
    partidas: list[PartidaIn] = Field(min_length=2, max_length=200)

    @field_validator("data")
    @classmethod
    def _d(cls, x):
        return _iso_date(x)

    @model_validator(mode="after")
    def _balanceado(self):
        d = sum(p.valor_cents for p in self.partidas if p.tipo == "D")
        c = sum(p.valor_cents for p in self.partidas if p.tipo == "C")
        if d != c:
            raise ValueError(f"partidas desbalanceadas: debitos={d} creditos={c}")
        return self


class TituloIn(_Base):
    tipo: Literal["PAGAR", "RECEBER"]
    parceiro_id: Id
    descricao: str = Field(default="", max_length=120)
    valor_cents: CentsPos
    vencimento: str
    conta_contrapartida_id: Optional[Id] = None

    @model_validator(mode="after")
    def _pagar_exige_contrapartida(self):
        if self.tipo == "PAGAR" and self.conta_contrapartida_id is None:
            raise ValueError("conta_contrapartida_id e obrigatoria para titulos PAGAR")
        return self

    @field_validator("vencimento")
    @classmethod
    def _d(cls, x):
        return _iso_date(x)


class BaixaIn(_Base):
    data_pagamento: str
    conta_id: Id

    @field_validator("data_pagamento")
    @classmethod
    def _d(cls, x):
        return _iso_date(x)


class NfeItemIn(_Base):
    produto_id: Id
    qtd: float = Field(gt=0, le=1e9, allow_inf_nan=False)
    valor_unit_cents: Optional[CentsPos] = None

    @field_validator("qtd")
    @classmethod
    def _qtd_4_casas(cls, x):
        if Decimal(repr(x)).as_tuple().exponent < -4:
            raise ValueError("qtd admite no maximo 4 casas decimais")
        return x


class NfeIn(_Base):
    parceiro_id: Id
    itens: list[NfeItemIn] = Field(min_length=1, max_length=990)
    vencimento: str
    forma_pag: str = Field(default="01", pattern=r"^[0-9]{2}$")
    natureza_op: str = Field(default="VENDA DE MERCADORIA", min_length=1, max_length=60)

    @field_validator("vencimento")
    @classmethod
    def _d(cls, x):
        return _iso_date(x)


class LoginIn(_Base):
    usuario: str = Field(max_length=100)
    senha: str = Field(max_length=200)


class ColaboradorIn(_Base):
    matricula: str = Field(min_length=1, max_length=30)
    nome: str = Field(min_length=1, max_length=120)
    ativo: bool = True


class FerramentaIn(_Base):
    codigo_patrimonial: str = Field(min_length=1, max_length=30)
    descricao: str = Field(min_length=1, max_length=120)
    centro_custo_id: Optional[Id] = None
    valor_aquisicao_cents: Cents
    valor_residual_cents: Cents = 0
    vida_util_meses: StrictInt = Field(gt=0, le=1200)
    data_aquisicao: str

    @field_validator("data_aquisicao")
    @classmethod
    def _d(cls, x):
        return _iso_date(x)

    @model_validator(mode="after")
    def _res(self):
        if self.valor_residual_cents > self.valor_aquisicao_cents:
            raise ValueError("valor residual maior que valor de aquisicao")
        return self


class EmprestimoIn(_Base):
    colaborador_id: Id
    previsao_devolucao: str
    obs: str = Field(default="", max_length=500)

    @field_validator("previsao_devolucao")
    @classmethod
    def _d(cls, x):
        return _iso_date(x)


class ManutencaoIniciarIn(_Base):
    descricao: str = Field(default="", max_length=500)


class ManutencaoConcluirIn(_Base):
    custo_cents: Cents

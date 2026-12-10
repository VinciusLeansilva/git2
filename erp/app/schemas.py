"""Modelos Pydantic. Valores monetarios sempre em centavos inteiros (*_cents)."""
import re
from datetime import date
from typing import Literal, Optional

from pydantic import BaseModel, Field, StrictInt, field_validator, model_validator

from . import validators as v


def _iso_date(value: str) -> str:
    if not isinstance(value, str) or not re.fullmatch(r"\d{4}-\d{2}-\d{2}", value):
        raise ValueError("data deve estar no formato AAAA-MM-DD")
    date.fromisoformat(value)
    return value


def _digits_field(value: str, n: int, nome: str, allow_empty=True) -> str:
    d = v.only_digits(value)
    if d == "" and allow_empty:
        return ""
    if len(d) != n:
        raise ValueError(f"{nome} deve ter {n} digitos")
    return d


class _Endereco(BaseModel):
    logradouro: str = ""
    numero: str = ""
    bairro: str = ""
    cod_municipio: str = ""
    municipio: str = ""
    uf: str = ""
    cep: str = ""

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
    cnpj: str
    razao_social: str = Field(min_length=1)
    crt: Literal[1, 2, 3]
    ie: str = ""
    nome_fantasia: str = ""
    serie_nfe: int = Field(default=1, ge=1, le=999)
    uf: str = Field(min_length=2)
    cod_municipio: str = Field(min_length=7)

    @field_validator("cnpj")
    @classmethod
    def _cnpj(cls, x):
        if not v.valid_cnpj(x):
            raise ValueError("CNPJ invalido")
        return v.only_digits(x)


class ParceiroIn(_Endereco):
    tipo: Literal["CLIENTE", "FORNECEDOR", "AMBOS"]
    cpf_cnpj: str
    nome: str = Field(min_length=1)
    ie: str = ""
    ind_ie_dest: Literal[1, 2, 9] = 9
    email: str = ""

    @field_validator("cpf_cnpj")
    @classmethod
    def _doc(cls, x):
        if not v.valid_cpf_cnpj(x):
            raise ValueError("CPF/CNPJ invalido")
        return v.only_digits(x)


class ProdutoIn(BaseModel):
    codigo: str = Field(min_length=1)
    descricao: str = Field(min_length=1)
    ncm: str
    cfop: str
    unidade: str = "UN"
    preco_cents: StrictInt = Field(ge=0)
    cst_icms: str = "00"
    aliq_icms: float = Field(default=0, ge=0, le=100)
    cst_pis: str = "01"
    aliq_pis: float = Field(default=0, ge=0, le=100)
    cst_cofins: str = "01"
    aliq_cofins: float = Field(default=0, ge=0, le=100)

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

    @field_validator("cst_icms", "cst_pis", "cst_cofins")
    @classmethod
    def _cst(cls, x):
        if not re.fullmatch(r"\d{2,3}", x):
            raise ValueError("CST/CSOSN invalido")
        return x


class ContaIn(BaseModel):
    codigo: str = Field(min_length=1)
    nome: str = Field(min_length=1)
    tipo: Literal["ATIVO", "PASSIVO", "PL", "RECEITA", "DEDUCAO", "CUSTO", "DESPESA"]
    natureza: Literal["D", "C"]
    analitica: bool = True


class CentroCustoIn(BaseModel):
    codigo: str = Field(min_length=1)
    nome: str = Field(min_length=1)
    ativo: bool = True


class PartidaIn(BaseModel):
    conta_id: StrictInt
    centro_custo_id: Optional[StrictInt] = None
    tipo: Literal["D", "C"]
    valor_cents: StrictInt = Field(gt=0)


class LancamentoIn(BaseModel):
    data: str
    historico: str = ""
    partidas: list[PartidaIn] = Field(min_length=2)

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


class TituloIn(BaseModel):
    tipo: Literal["PAGAR", "RECEBER"]
    parceiro_id: StrictInt
    descricao: str = ""
    valor_cents: StrictInt = Field(gt=0)
    vencimento: str
    conta_contrapartida_id: Optional[StrictInt] = None

    @field_validator("vencimento")
    @classmethod
    def _d(cls, x):
        return _iso_date(x)


class BaixaIn(BaseModel):
    data_pagamento: str
    conta_id: StrictInt

    @field_validator("data_pagamento")
    @classmethod
    def _d(cls, x):
        return _iso_date(x)


class NfeItemIn(BaseModel):
    produto_id: StrictInt
    qtd: float = Field(gt=0)
    valor_unit_cents: Optional[StrictInt] = Field(default=None, gt=0)


class NfeIn(BaseModel):
    parceiro_id: StrictInt
    itens: list[NfeItemIn] = Field(min_length=1)
    vencimento: str
    forma_pag: str = Field(default="01", pattern=r"^\d{2}$")
    natureza_op: str = "VENDA DE MERCADORIA"

    @field_validator("vencimento")
    @classmethod
    def _d(cls, x):
        return _iso_date(x)


class ColaboradorIn(BaseModel):
    matricula: str = Field(min_length=1)
    nome: str = Field(min_length=1)
    ativo: bool = True


class FerramentaIn(BaseModel):
    codigo_patrimonial: str = Field(min_length=1)
    descricao: str = Field(min_length=1)
    centro_custo_id: Optional[StrictInt] = None
    valor_aquisicao_cents: StrictInt = Field(ge=0)
    valor_residual_cents: StrictInt = Field(default=0, ge=0)
    vida_util_meses: StrictInt = Field(gt=0)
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


class EmprestimoIn(BaseModel):
    colaborador_id: StrictInt
    previsao_devolucao: str
    obs: str = ""

    @field_validator("previsao_devolucao")
    @classmethod
    def _d(cls, x):
        return _iso_date(x)


class ManutencaoIniciarIn(BaseModel):
    descricao: str = ""


class ManutencaoConcluirIn(BaseModel):
    custo_cents: StrictInt = Field(ge=0)

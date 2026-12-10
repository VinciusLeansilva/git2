"""Emissao de NF-e modelo 55 (layout 4.00) em homologacao, SEM assinatura e SEM transmissao.

Fora de escopo: assinatura digital (XMLDSig), comunicacao com a SEFAZ, NFC-e, ST/DIFAL/IPI.
"""
import secrets
import sqlite3
import xml.etree.ElementTree as ET
from datetime import datetime, timedelta, timezone
from decimal import ROUND_HALF_UP, Decimal

from fastapi import HTTPException

from .. import validators
from ..schemas import ICMS_CSOSN, ICMS_CST, MAX_CENTS, PIS_COFINS_NT
from . import contabil_service as cs

NS = "http://www.portalfiscal.inf.br/nfe"
ET.register_namespace("", NS)

UF_CODIGO = {"RO": 11, "AC": 12, "AM": 13, "RR": 14, "PA": 15, "AP": 16, "TO": 17, "MA": 21, "PI": 22,
             "CE": 23, "RN": 24, "PB": 25, "PE": 26, "AL": 27, "SE": 28, "BA": 29, "MG": 31, "ES": 32,
             "RJ": 33, "SP": 35, "PR": 41, "SC": 42, "RS": 43, "MS": 50, "MT": 51, "GO": 52, "DF": 53}

TP_AMB = 2  # homologacao
XNOME_DEST_HOMOLOG = "NF-E EMITIDA EM AMBIENTE DE HOMOLOGACAO - SEM VALOR FISCAL"
NOTA_ESCOPO = (" Documento gerado em homologacao (tpAmb=2). Assinatura digital e transmissao a SEFAZ "
               "estao fora do escopo deste sistema. ")


def _q(tag):
    return f"{{{NS}}}{tag}"


def _sub(parent, tag, text=None, **attrs):
    el = ET.SubElement(parent, _q(tag), {k: str(v) for k, v in attrs.items()})
    if text is not None:
        el.text = str(text)
    return el


def money(cents: int) -> str:
    return f"{Decimal(cents) / 100:.2f}"


def _round_cents(x: Decimal) -> int:
    return int(x.quantize(Decimal(1), rounding=ROUND_HALF_UP))


def obter_empresa(conn) -> dict:
    return dict(conn.execute("SELECT * FROM empresa WHERE id = 1").fetchone())


def atualizar_empresa(conn, d) -> dict:
    conn.execute(
        "UPDATE empresa SET cnpj=?, ie=?, razao_social=?, nome_fantasia=?, crt=?, logradouro=?, numero=?,"
        " bairro=?, cod_municipio=?, municipio=?, uf=?, cep=?, serie_nfe=?,"
        " prox_numero_nfe=COALESCE(?, prox_numero_nfe) WHERE id=1",
        (d.cnpj, d.ie, d.razao_social, d.nome_fantasia, d.crt, d.logradouro, d.numero, d.bairro,
         d.cod_municipio, d.municipio, d.uf, d.cep, d.serie_nfe, d.prox_numero_nfe))
    conn.commit()
    return obter_empresa(conn)


def _empresa_configurada(e: dict) -> bool:
    return bool(e["cnpj"] and e["razao_social"] and e["uf"] in UF_CODIGO and len(e["cod_municipio"]) == 7)


def _validar_codigos_crt(prod: dict, crt: int) -> None:
    cst = prod["cst_icms"]
    if crt == 3 and cst not in ICMS_CST:
        raise HTTPException(422, f"produto {prod['codigo']}: CSOSN {cst} incompativel com CRT 3; "
                                 f"use CST {', '.join(ICMS_CST)}")
    if crt in (1, 2) and cst not in ICMS_CSOSN:
        raise HTTPException(422, f"produto {prod['codigo']}: CST {cst} incompativel com CRT {crt}; "
                                 f"use CSOSN {', '.join(ICMS_CSOSN)}")


def _impostos(prod: dict, base: int, crt: int) -> dict:
    """Calcula tributos do item (modelo simplificado: aliquota ad valorem sobre vProd).

    Grupos sem valor (ICMS 40/41/50, ICMSSN, PIS/COFINS NT) tem base, aliquota e valor zerados,
    de modo que os totais do XML coincidem com a soma das tags emitidas.
    """
    def calc(aliq):
        return _round_cents(Decimal(base) * Decimal(str(aliq)) / 100)

    cst = prod["cst_icms"]
    if crt == 3:
        icms = {"grupo": "CST", "cod": cst}
        if cst == "00":
            icms.update(base=base, aliq=prod["aliq_icms"], valor=calc(prod["aliq_icms"]))
        else:
            icms.update(base=0, aliq=0, valor=0)
    else:
        icms = {"grupo": "CSOSN", "cod": cst, "base": 0, "aliq": 0, "valor": 0}

    def pc(cod, aliq):
        if cod in PIS_COFINS_NT:
            return {"cod": cod, "base": 0, "aliq": 0, "valor": 0}
        return {"cod": cod, "base": base, "aliq": aliq, "valor": calc(aliq)}

    return {"icms": icms, "pis": pc(prod["cst_pis"], prod["aliq_pis"]),
            "cofins": pc(prod["cst_cofins"], prod["aliq_cofins"])}


def _xml_icms(imposto, icms, crt):
    g = _sub(imposto, "ICMS")
    if icms["grupo"] == "CST":
        if icms["cod"] == "00":
            x = _sub(g, "ICMS00")
            _sub(x, "orig", 0)
            _sub(x, "CST", "00")
            _sub(x, "modBC", 3)
            _sub(x, "vBC", money(icms["base"]))
            _sub(x, "pICMS", f"{icms['aliq']:.4f}")
            _sub(x, "vICMS", money(icms["valor"]))
        else:
            x = _sub(g, "ICMS40")
            _sub(x, "orig", 0)
            _sub(x, "CST", icms["cod"])
    else:
        x = _sub(g, "ICMSSN102")
        _sub(x, "orig", 0)
        _sub(x, "CSOSN", icms["cod"])


def _xml_pis_cofins(imposto, nome, t):
    g = _sub(imposto, nome)
    cod = t["cod"]
    if cod in ("01", "02"):
        x = _sub(g, f"{nome}Aliq")
        _sub(x, "CST", cod)
        _sub(x, f"vBC", money(t["base"]))
        _sub(x, f"p{nome}", f"{t['aliq']:.4f}")
        _sub(x, f"v{nome}", money(t["valor"]))
    elif cod in PIS_COFINS_NT:
        x = _sub(g, f"{nome}NT")
        _sub(x, "CST", cod)
    else:
        x = _sub(g, f"{nome}Outr")
        _sub(x, "CST", cod)
        _sub(x, "vBC", money(t["base"]))
        _sub(x, f"p{nome}", f"{t['aliq']:.4f}")
        _sub(x, f"v{nome}", money(t["valor"]))


def montar_xml(emp, parc, itens, chave, numero, dh_emi, natureza_op, forma_pag, total) -> str:
    root = ET.Element(_q("NFe"))
    inf = _sub(root, "infNFe", versao="4.00", Id="NFe" + chave)
    ide = _sub(inf, "ide")
    _sub(ide, "cUF", UF_CODIGO[emp["uf"]])
    _sub(ide, "cNF", chave[35:43])
    _sub(ide, "natOp", natureza_op)
    _sub(ide, "mod", 55)
    _sub(ide, "serie", emp["serie_nfe"])
    _sub(ide, "nNF", numero)
    _sub(ide, "dhEmi", dh_emi)
    _sub(ide, "tpNF", 1)
    _sub(ide, "idDest", 1 if parc["uf"] in ("", emp["uf"]) else 2)
    _sub(ide, "cMunFG", emp["cod_municipio"])
    _sub(ide, "tpImp", 1)
    _sub(ide, "tpEmis", 1)
    _sub(ide, "cDV", chave[43])
    _sub(ide, "tpAmb", TP_AMB)
    _sub(ide, "finNFe", 1)
    _sub(ide, "indFinal", 1)
    _sub(ide, "indPres", 1)
    _sub(ide, "procEmi", 0)
    _sub(ide, "verProc", "ERP-Controladoria 1.0")

    emit = _sub(inf, "emit")
    _sub(emit, "CNPJ", emp["cnpj"])
    _sub(emit, "xNome", emp["razao_social"])
    if emp["nome_fantasia"]:
        _sub(emit, "xFant", emp["nome_fantasia"])
    en = _sub(emit, "enderEmit")
    _sub(en, "xLgr", emp["logradouro"] or "NAO INFORMADO")
    _sub(en, "nro", emp["numero"] or "S/N")
    _sub(en, "xBairro", emp["bairro"] or "NAO INFORMADO")
    _sub(en, "cMun", emp["cod_municipio"])
    _sub(en, "xMun", emp["municipio"] or "NAO INFORMADO")
    _sub(en, "UF", emp["uf"])
    if emp["cep"]:
        _sub(en, "CEP", emp["cep"])
    _sub(emit, "IE", emp["ie"])  # obrigatoria (validada em emitir); "ISENTO" apenas se informado
    _sub(emit, "CRT", emp["crt"])

    dest = _sub(inf, "dest")
    _sub(dest, "CPF" if len(parc["cpf_cnpj"]) == 11 else "CNPJ", parc["cpf_cnpj"])
    _sub(dest, "xNome", XNOME_DEST_HOMOLOG if TP_AMB == 2 else parc["nome"])
    ed = _sub(dest, "enderDest")
    _sub(ed, "xLgr", parc["logradouro"] or "NAO INFORMADO")
    _sub(ed, "nro", parc["numero"] or "S/N")
    _sub(ed, "xBairro", parc["bairro"] or "NAO INFORMADO")
    _sub(ed, "cMun", parc["cod_municipio"] or emp["cod_municipio"])
    _sub(ed, "xMun", parc["municipio"] or emp["municipio"] or "NAO INFORMADO")
    _sub(ed, "UF", parc["uf"] or emp["uf"])
    if parc["cep"]:
        _sub(ed, "CEP", parc["cep"])
    _sub(dest, "indIEDest", parc["ind_ie_dest"])
    if parc["ind_ie_dest"] == 1:
        _sub(dest, "IE", parc["ie"])
    if parc["email"]:
        _sub(dest, "email", parc["email"])

    tot = {"vBC": 0, "vICMS": 0, "vProd": 0, "vPIS": 0, "vCOFINS": 0}
    for n, it in enumerate(itens, 1):
        p, t = it["produto"], it["impostos"]
        det = _sub(inf, "det", nItem=n)
        pr = _sub(det, "prod")
        _sub(pr, "cProd", p["codigo"])
        _sub(pr, "cEAN", "SEM GTIN")
        _sub(pr, "xProd", p["descricao"])
        _sub(pr, "NCM", p["ncm"])
        _sub(pr, "CFOP", p["cfop"])
        _sub(pr, "uCom", p["unidade"])
        _sub(pr, "qCom", f"{it['qtd']:.4f}")
        _sub(pr, "vUnCom", money(it["valor_unit_cents"]))
        _sub(pr, "vProd", money(it["valor_cents"]))
        _sub(pr, "cEANTrib", "SEM GTIN")
        _sub(pr, "uTrib", p["unidade"])
        _sub(pr, "qTrib", f"{it['qtd']:.4f}")
        _sub(pr, "vUnTrib", money(it["valor_unit_cents"]))
        _sub(pr, "indTot", 1)
        imp = _sub(det, "imposto")
        _xml_icms(imp, t["icms"], emp["crt"])
        _xml_pis_cofins(imp, "PIS", t["pis"])
        _xml_pis_cofins(imp, "COFINS", t["cofins"])
        tot["vBC"] += t["icms"]["base"]
        tot["vICMS"] += t["icms"]["valor"]
        tot["vProd"] += it["valor_cents"]
        tot["vPIS"] += t["pis"]["valor"]
        tot["vCOFINS"] += t["cofins"]["valor"]

    icmstot = _sub(_sub(inf, "total"), "ICMSTot")
    for tag in ("vBC", "vICMS"):
        _sub(icmstot, tag, money(tot[tag]))
    for tag in ("vICMSDeson", "vFCP", "vBCST", "vST", "vFCPST", "vFCPSTRet"):
        _sub(icmstot, tag, "0.00")
    _sub(icmstot, "vProd", money(tot["vProd"]))
    for tag in ("vFrete", "vSeg", "vDesc", "vII", "vIPI", "vIPIDevol"):
        _sub(icmstot, tag, "0.00")
    _sub(icmstot, "vPIS", money(tot["vPIS"]))
    _sub(icmstot, "vCOFINS", money(tot["vCOFINS"]))
    _sub(icmstot, "vOutro", "0.00")
    _sub(icmstot, "vNF", money(total))

    _sub(_sub(inf, "transp"), "modFrete", 9)
    dp = _sub(_sub(inf, "pag"), "detPag")
    _sub(dp, "tPag", forma_pag)
    _sub(dp, "vPag", money(total))

    # O comentario fica fora de <NFe> (apos a declaracao XML) para nao alterar o conteudo do documento.
    return ('<?xml version="1.0" encoding="UTF-8"?>' + f"<!--{NOTA_ESCOPO}-->"
            + ET.tostring(root, encoding="unicode"))


def _gerar_chave(emp, numero, agora) -> str:
    base = (f"{UF_CODIGO[emp['uf']]:02d}{agora:%y%m}{emp['cnpj']}55{emp['serie_nfe']:03d}{numero:09d}1"
            f"{secrets.randbelow(10**8):08d}")
    return base + str(validators.chave_dv(base))


def emitir(conn, d) -> dict:
    # Trava de escrita antes de ler a empresa: serie e numero sao lidos/incrementados atomicamente
    # (emissoes concorrentes se serializam; erros fazem rollback via get_db).
    if not conn.in_transaction:
        conn.execute("BEGIN IMMEDIATE")
    emp = obter_empresa(conn)
    if not _empresa_configurada(emp):
        raise HTTPException(409, "empresa nao configurada: preencha PUT /api/empresa antes de emitir")
    if not emp["ie"]:
        raise HTTPException(422, "IE da empresa obrigatoria para emitir NF-e (informe a IE ou 'ISENTO')")
    parc = cs.get_or_404(conn, "parceiros", d.parceiro_id, "parceiro")
    if parc["ind_ie_dest"] == 1 and not parc["ie"]:
        raise HTTPException(422, "destinatario contribuinte (ind_ie_dest=1) exige IE no cadastro do parceiro")
    itens = []
    for it in d.itens:
        prod = cs.get_or_404(conn, "produtos", it.produto_id, "produto")
        _validar_codigos_crt(prod, emp["crt"])
        unit = it.valor_unit_cents if it.valor_unit_cents is not None else prod["preco_cents"]
        if unit <= 0:
            raise HTTPException(422, f"produto {prod['codigo']} sem preco; informe valor_unit_cents")
        qtd = Decimal(repr(it.qtd))
        qtd4 = qtd.quantize(Decimal("0.0001"), rounding=ROUND_HALF_UP)
        if qtd4 != qtd:
            raise HTTPException(422, "qtd admite no maximo 4 casas decimais")
        valor = _round_cents(qtd4 * unit)
        if valor <= 0:
            raise HTTPException(422, "valor do item deve ser positivo")
        if valor > MAX_CENTS:
            raise HTTPException(422, f"valor do item {prod['codigo']} excede o limite permitido")
        itens.append({"produto": prod, "qtd": float(qtd4), "valor_unit_cents": unit, "valor_cents": valor,
                      "impostos": _impostos(prod, valor, emp["crt"])})
    total = sum(i["valor_cents"] for i in itens)
    if total > MAX_CENTS:
        raise HTTPException(422, "valor total da NF-e excede o limite permitido")

    numero = emp["prox_numero_nfe"]
    conn.execute("UPDATE empresa SET prox_numero_nfe = prox_numero_nfe + 1 WHERE id = 1")
    agora = datetime.now(timezone(timedelta(hours=-3)))
    chave = _gerar_chave(emp, numero, agora)
    dh_emi = agora.isoformat(timespec="seconds")
    xml = montar_xml(emp, parc, itens, chave, numero, dh_emi, d.natureza_op, d.forma_pag, total)

    try:
        cur = conn.execute(
            "INSERT INTO nfes (numero, serie, chave, dh_emi, parceiro_id, natureza_op, valor_total_cents, status, xml)"
            " VALUES (?,?,?,?,?,?,?,'GERADA',?)",
            (numero, emp["serie_nfe"], chave, dh_emi, parc["id"], d.natureza_op, total, xml))
    except sqlite3.IntegrityError:
        raise HTTPException(409, f"numero {numero}/serie {emp['serie_nfe']} ja utilizado; ajuste o proximo numero")
    nfe_id = cur.lastrowid
    imposto_total = 0
    for it in itens:
        t = it["impostos"]
        conn.execute(
            "INSERT INTO nfe_itens (nfe_id, produto_id, qtd, valor_unit_cents, valor_cents, icms_base_cents,"
            " icms_valor_cents, pis_base_cents, pis_valor_cents, cofins_base_cents, cofins_valor_cents)"
            " VALUES (?,?,?,?,?,?,?,?,?,?,?)",
            (nfe_id, it["produto"]["id"], it["qtd"], it["valor_unit_cents"], it["valor_cents"],
             t["icms"]["base"], t["icms"]["valor"], t["pis"]["base"], t["pis"]["valor"],
             t["cofins"]["base"], t["cofins"]["valor"]))
        imposto_total += t["icms"]["valor"] + t["pis"]["valor"] + t["cofins"]["valor"]

    conn.execute(
        "INSERT INTO titulos (tipo, parceiro_id, descricao, valor_cents, vencimento, nfe_id)"
        " VALUES ('RECEBER',?,?,?,?,?)",
        (parc["id"], f"NF-e {numero}/{emp['serie_nfe']}", total, d.vencimento, nfe_id))

    data_emi = dh_emi[:10]
    cs.criar_lancamento(conn, data_emi, f"Venda NF-e {numero}", "NFE", nfe_id, [
        {"conta_id": cs.conta_por_codigo(conn, cs.COD_CLIENTES), "tipo": "D", "valor_cents": total},
        {"conta_id": cs.conta_por_codigo(conn, cs.COD_RECEITA), "tipo": "C", "valor_cents": total}])
    if imposto_total > 0:
        cs.criar_lancamento(conn, data_emi, f"Tributos NF-e {numero}", "NFE", nfe_id, [
            {"conta_id": cs.conta_por_codigo(conn, cs.COD_DEDUCOES), "tipo": "D", "valor_cents": imposto_total},
            {"conta_id": cs.conta_por_codigo(conn, cs.COD_IMPOSTOS), "tipo": "C", "valor_cents": imposto_total}])
    conn.commit()
    return obter(conn, nfe_id)


def obter(conn, id_) -> dict:
    n = cs.get_or_404(conn, "nfes", id_, "nfe")
    n.pop("xml")
    n["itens"] = cs.rows(conn.execute("SELECT * FROM nfe_itens WHERE nfe_id = ? ORDER BY id", (id_,)))
    t = conn.execute("SELECT id FROM titulos WHERE nfe_id = ?", (id_,)).fetchone()
    n["titulo_id"] = t["id"] if t else None
    return n


def listar(conn) -> list[dict]:
    return cs.rows(conn.execute(
        "SELECT id, numero, serie, chave, dh_emi, parceiro_id, natureza_op, valor_total_cents, status"
        " FROM nfes ORDER BY id"))


def obter_xml(conn, id_) -> tuple[str, str]:
    n = cs.get_or_404(conn, "nfes", id_, "nfe")
    return n["xml"], n["chave"]

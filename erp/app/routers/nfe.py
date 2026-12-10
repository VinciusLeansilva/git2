from fastapi import APIRouter, Depends, Response

from ..db import get_db
from ..schemas import NfeIn
from ..services import nfe_service

router = APIRouter(tags=["nfe"])


@router.post("/nfe", status_code=201)
def emitir(d: NfeIn, conn=Depends(get_db)):
    return nfe_service.emitir(conn, d)


@router.get("/nfe")
def listar(conn=Depends(get_db)):
    return nfe_service.listar(conn)


@router.get("/nfe/{id_}/xml")
def xml(id_: int, conn=Depends(get_db)):
    conteudo, chave = nfe_service.obter_xml(conn, id_)
    return Response(content=conteudo, media_type="application/xml",
                    headers={"Content-Disposition": f'attachment; filename="{chave}-nfe.xml"'})


@router.get("/nfe/{id_}")
def obter(id_: int, conn=Depends(get_db)):
    return nfe_service.obter(conn, id_)

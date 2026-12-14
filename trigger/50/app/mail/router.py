"""Rotas administrativas do motor de e-mail."""

from __future__ import annotations

from fastapi import APIRouter, Depends
from pydantic import BaseModel, Field

from app.auth.deps import require_admin
from app.database import Usuario
from app.mail.envio import status_envio
from app.mail.modelos import enviar_modelo

router = APIRouter(prefix="/api/mail", tags=["mail"])


class TesteEmailIn(BaseModel):
    destino: str = Field(min_length=5, max_length=254)


@router.get("/status")
def get_status(_: Usuario = Depends(require_admin)) -> dict:
    return status_envio()


@router.post("/teste")
def post_teste(body: TesteEmailIn, _: Usuario = Depends(require_admin)) -> dict:
    resultado = enviar_modelo("teste", body.destino, {"detalhe": "Disparo administrativo."})
    return resultado.como_dict()

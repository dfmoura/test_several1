"""API de questionamento ao órgão competente (visão de filial)."""

from __future__ import annotations

from typing import Annotated, Any

from fastapi import APIRouter, Body, Depends, HTTPException, Request
from pydantic import BaseModel, Field
from sqlalchemy.orm import Session

from app.auth.deps import require_login
from app.database import Usuario, get_db
from app.escopo import codigos_uasg_escopo_usuario, eh_visao_filial
from app.questionamento.service import (
    QuestionamentoError,
    desativar,
    marcar_respondido,
    questionamento_da_contratacao,
    registrar,
)

router = APIRouter(prefix="/api/questionamento", tags=["questionamento"])


class RegistrarBody(BaseModel):
    referencia: str | None = Field(None, max_length=120)
    observacao: str | None = Field(None, max_length=500)


def _raise(exc: QuestionamentoError) -> None:
    raise HTTPException(status_code=exc.status_code, detail=exc.message) from exc


def _filial_id(ctx) -> int | None:
    if ctx.unidade_contexto is not None and ctx.unidade_contexto.tipo == "filial":
        return int(ctx.unidade_contexto.id)
    if ctx.ids_filiais and len(ctx.ids_filiais) == 1:
        return int(ctx.ids_filiais[0])
    return None


@router.post("/contratacoes/{contratacao_id}")
def post_registrar(
    contratacao_id: int,
    request: Request,
    db: Session = Depends(get_db),
    user: Annotated[Usuario, Depends(require_login)] = None,  # type: ignore[assignment]
    body: Annotated[RegistrarBody | None, Body()] = None,
) -> dict[str, Any]:
    """Registra questionamento enviado ao órgão (exige responsável na filial)."""
    ctx, escopo = codigos_uasg_escopo_usuario(request, db, user)
    payload = body or RegistrarBody()
    try:
        return registrar(
            db,
            user=user,
            ctx=ctx,
            escopo_uasgs=escopo,
            contratacao_id=contratacao_id,
            referencia=payload.referencia,
            observacao=payload.observacao,
        )
    except QuestionamentoError as exc:
        _raise(exc)
        raise  # pragma: no cover


@router.post("/contratacoes/{contratacao_id}/responder")
def post_responder(
    contratacao_id: int,
    request: Request,
    db: Session = Depends(get_db),
    user: Annotated[Usuario, Depends(require_login)] = None,  # type: ignore[assignment]
) -> dict[str, Any]:
    """Marca o questionamento ativo como respondido."""
    ctx, escopo = codigos_uasg_escopo_usuario(request, db, user)
    try:
        return marcar_respondido(
            db,
            user=user,
            ctx=ctx,
            escopo_uasgs=escopo,
            contratacao_id=contratacao_id,
        )
    except QuestionamentoError as exc:
        _raise(exc)
        raise  # pragma: no cover


@router.delete("/contratacoes/{contratacao_id}")
def delete_questionamento(
    contratacao_id: int,
    request: Request,
    db: Session = Depends(get_db),
    user: Annotated[Usuario, Depends(require_login)] = None,  # type: ignore[assignment]
) -> dict[str, Any]:
    """Retira o questionamento ativo (soft)."""
    ctx, escopo = codigos_uasg_escopo_usuario(request, db, user)
    try:
        return desativar(
            db,
            user=user,
            ctx=ctx,
            escopo_uasgs=escopo,
            contratacao_id=contratacao_id,
        )
    except QuestionamentoError as exc:
        _raise(exc)
        raise  # pragma: no cover


@router.get("/contratacoes/{contratacao_id}")
def get_status(
    contratacao_id: int,
    request: Request,
    db: Session = Depends(get_db),
    user: Annotated[Usuario, Depends(require_login)] = None,  # type: ignore[assignment]
) -> dict[str, Any]:
    """Status do questionamento da contratação (escopo filial)."""
    ctx, escopo = codigos_uasg_escopo_usuario(request, db, user)
    if not eh_visao_filial(ctx):
        raise HTTPException(
            status_code=403,
            detail=(
                "Questionamento disponível apenas na visão de filial. "
                "Use o filtro de visão ou acesse com um login de filial."
            ),
        )
    from app.database import Contratacao

    c = db.get(Contratacao, contratacao_id)
    if c is None:
        raise HTTPException(status_code=404, detail="Contratação não encontrada.")
    if escopo is not None and c.unidade_compradora not in escopo:
        raise HTTPException(status_code=403, detail="Contratação fora do escopo.")

    q = questionamento_da_contratacao(
        db,
        contratacao_id=contratacao_id,
        unidade_id=_filial_id(ctx),
    )
    return {
        "contratacao_id": contratacao_id,
        "questionamento": q,
    }

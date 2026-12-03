"""Questionamento ao órgão competente (visão de filial).

Decisão: só na visão filial; exige responsável ativo na filial para
registrar. Ciclo ``enviado`` → ``respondido``. Um ativo por
(contratação, filial). Preferência operacional — não altera ACL.
"""

from __future__ import annotations

from datetime import datetime, timezone
from typing import Any

from sqlalchemy import func, select, update
from sqlalchemy.orm import Session

from app.acompanhamento.service import responsavel_da_contratacao
from app.database import (
    Contratacao,
    QuestionamentoContratacao,
    STATUS_QUESTIONAMENTO,
    Usuario,
)
from app.escopo import ContextoEscopo, eh_visao_filial


class QuestionamentoError(Exception):
    def __init__(self, message: str, status_code: int = 400):
        super().__init__(message)
        self.message = message
        self.status_code = status_code


def _exigir_filial(ctx: ContextoEscopo) -> None:
    if not eh_visao_filial(ctx):
        raise QuestionamentoError(
            "Questionamento disponível apenas na visão de filial. "
            "Use o filtro de visão ou acesse com um login de filial.",
            status_code=403,
        )


def _unidade_filial_id(ctx: ContextoEscopo) -> int:
    _exigir_filial(ctx)
    if ctx.unidade_contexto is not None and ctx.unidade_contexto.tipo == "filial":
        return int(ctx.unidade_contexto.id)
    ids = ctx.ids_filiais or []
    if len(ids) == 1:
        return int(ids[0])
    raise QuestionamentoError(
        "Não foi possível determinar a filial do escopo para o questionamento.",
        status_code=400,
    )


def _obter_contratacao_no_escopo(
    db: Session,
    *,
    contratacao_id: int,
    escopo_uasgs: list[str] | None,
) -> Contratacao:
    c = db.get(Contratacao, contratacao_id)
    if c is None:
        raise QuestionamentoError("Contratação não encontrada.", status_code=404)
    if escopo_uasgs is not None and c.unidade_compradora not in escopo_uasgs:
        raise QuestionamentoError(
            "Contratação fora do escopo da filial.",
            status_code=403,
        )
    return c


def _username(db: Session, usuario_id: int) -> str:
    u = db.get(Usuario, usuario_id)
    return (u.username if u and u.username else str(usuario_id))


def _now() -> datetime:
    return datetime.now(timezone.utc).replace(tzinfo=None)


def _payload(db: Session, row: QuestionamentoContratacao) -> dict[str, Any]:
    return {
        "id": int(row.id),
        "contratacao_id": int(row.contratacao_id),
        "unidade_id": int(row.unidade_id),
        "usuario_id": int(row.usuario_id),
        "usuario": {
            "id": int(row.usuario_id),
            "username": _username(db, int(row.usuario_id)),
        },
        "status": row.status,
        "referencia": row.referencia,
        "observacao": row.observacao,
        "ativo": bool(row.ativo),
        "enviado_em": row.enviado_em.isoformat() if row.enviado_em else None,
        "respondido_em": (
            row.respondido_em.isoformat() if row.respondido_em else None
        ),
        "criado_em": row.criado_em.isoformat() if row.criado_em else None,
        "atualizado_em": (
            row.atualizado_em.isoformat() if row.atualizado_em else None
        ),
    }


def questionamento_da_contratacao(
    db: Session,
    *,
    contratacao_id: int,
    unidade_id: int | None,
) -> dict[str, Any] | None:
    """Questionamento ativo da contratação na filial (no máximo um)."""
    stmt = select(QuestionamentoContratacao).where(
        QuestionamentoContratacao.contratacao_id == contratacao_id,
        QuestionamentoContratacao.ativo.is_(True),
    )
    if unidade_id is not None:
        stmt = stmt.where(QuestionamentoContratacao.unidade_id == unidade_id)
    stmt = stmt.order_by(
        QuestionamentoContratacao.atualizado_em.desc(),
        QuestionamentoContratacao.id.desc(),
    )
    row = db.scalars(stmt).first()
    if row is None:
        return None
    return _payload(db, row)


def mapa_questionamentos(
    db: Session,
    *,
    contratacao_ids: list[int],
    unidade_id: int | None,
) -> dict[int, dict[str, Any]]:
    """Mapa contratação → questionamento ativo na filial."""
    if not contratacao_ids:
        return {}
    stmt = (
        select(QuestionamentoContratacao)
        .where(
            QuestionamentoContratacao.ativo.is_(True),
            QuestionamentoContratacao.contratacao_id.in_(contratacao_ids),
        )
        .order_by(
            QuestionamentoContratacao.contratacao_id,
            QuestionamentoContratacao.atualizado_em.desc(),
            QuestionamentoContratacao.id.desc(),
        )
    )
    if unidade_id is not None:
        stmt = stmt.where(QuestionamentoContratacao.unidade_id == unidade_id)

    out: dict[int, dict[str, Any]] = {}
    for row in db.scalars(stmt).all():
        key = int(row.contratacao_id)
        if key in out:
            continue
        out[key] = _payload(db, row)
    return out


def subquery_questionamento_ids(
    unidade_ids: list[int] | None = None,
    *,
    status: str | None = None,
):
    """IDs de contratação com questionamento ativo (opcionalmente por status)."""
    stmt = select(QuestionamentoContratacao.contratacao_id).where(
        QuestionamentoContratacao.ativo.is_(True),
    )
    if unidade_ids is not None:
        if not unidade_ids:
            return select(QuestionamentoContratacao.contratacao_id).where(
                QuestionamentoContratacao.id == -1
            )
        stmt = stmt.where(QuestionamentoContratacao.unidade_id.in_(unidade_ids))
    if status is not None:
        st = status.strip().lower()
        if st in STATUS_QUESTIONAMENTO:
            stmt = stmt.where(QuestionamentoContratacao.status == st)
    return stmt


def registrar(
    db: Session,
    *,
    user: Usuario,
    ctx: ContextoEscopo,
    escopo_uasgs: list[str] | None,
    contratacao_id: int,
    referencia: str | None = None,
    observacao: str | None = None,
) -> dict[str, Any]:
    """Registra questionamento enviado — exige responsável ativo na filial."""
    unidade_id = _unidade_filial_id(ctx)
    c = _obter_contratacao_no_escopo(
        db, contratacao_id=contratacao_id, escopo_uasgs=escopo_uasgs
    )

    resp = responsavel_da_contratacao(
        db, contratacao_id=c.id, unidade_id=unidade_id
    )
    if resp is None:
        raise QuestionamentoError(
            "Só é possível registrar questionamento em contratação "
            "com responsável nesta filial.",
            status_code=400,
        )

    ativo = db.scalar(
        select(QuestionamentoContratacao).where(
            QuestionamentoContratacao.contratacao_id == c.id,
            QuestionamentoContratacao.unidade_id == unidade_id,
            QuestionamentoContratacao.ativo.is_(True),
        )
    )
    if ativo is not None:
        raise QuestionamentoError(
            "Já existe questionamento ativo nesta contratação para a filial.",
            status_code=409,
        )

    # Desativa históricos residuais da mesma chave (idempotência defensiva).
    db.execute(
        update(QuestionamentoContratacao)
        .where(
            QuestionamentoContratacao.contratacao_id == c.id,
            QuestionamentoContratacao.unidade_id == unidade_id,
            QuestionamentoContratacao.ativo.is_(True),
        )
        .values(ativo=False)
    )

    ref = (referencia or "").strip()[:120] or None
    obs = (observacao or "").strip()[:500] or None
    row = QuestionamentoContratacao(
        contratacao_id=c.id,
        unidade_id=unidade_id,
        usuario_id=user.id,
        status="enviado",
        referencia=ref,
        observacao=obs,
        ativo=True,
        enviado_em=_now(),
        respondido_em=None,
    )
    db.add(row)
    db.commit()
    db.refresh(row)
    return _payload(db, row)


def marcar_respondido(
    db: Session,
    *,
    user: Usuario,
    ctx: ContextoEscopo,
    escopo_uasgs: list[str] | None,
    contratacao_id: int,
) -> dict[str, Any]:
    """Marca o questionamento ativo como respondido pelo órgão."""
    _ = user
    unidade_id = _unidade_filial_id(ctx)
    c = _obter_contratacao_no_escopo(
        db, contratacao_id=contratacao_id, escopo_uasgs=escopo_uasgs
    )
    row = db.scalar(
        select(QuestionamentoContratacao).where(
            QuestionamentoContratacao.contratacao_id == c.id,
            QuestionamentoContratacao.unidade_id == unidade_id,
            QuestionamentoContratacao.ativo.is_(True),
        )
    )
    if row is None:
        raise QuestionamentoError(
            "Não há questionamento ativo nesta contratação.",
            status_code=404,
        )
    if row.status == "respondido":
        return _payload(db, row)

    row.status = "respondido"
    row.respondido_em = _now()
    db.commit()
    db.refresh(row)
    return _payload(db, row)


def desativar(
    db: Session,
    *,
    user: Usuario,
    ctx: ContextoEscopo,
    escopo_uasgs: list[str] | None,
    contratacao_id: int,
) -> dict[str, Any]:
    """Retira o questionamento ativo (soft) — correção operacional."""
    _ = user
    unidade_id = _unidade_filial_id(ctx)
    c = _obter_contratacao_no_escopo(
        db, contratacao_id=contratacao_id, escopo_uasgs=escopo_uasgs
    )
    row = db.scalar(
        select(QuestionamentoContratacao).where(
            QuestionamentoContratacao.contratacao_id == c.id,
            QuestionamentoContratacao.unidade_id == unidade_id,
            QuestionamentoContratacao.ativo.is_(True),
        )
    )
    if row is None:
        raise QuestionamentoError(
            "Não há questionamento ativo nesta contratação.",
            status_code=404,
        )
    row.ativo = False
    db.commit()
    db.refresh(row)
    return _payload(db, row)


def cobertura_por_filial(
    db: Session,
    *,
    ids_filiais: list[int],
    escopo_uasgs: list[str] | None,
    ids_periodo: set[str] | None = None,
) -> dict[int, dict[str, int]]:
    """Por filial: distinct com questionamento e respondidos no escopo."""
    out: dict[int, dict[str, int]] = {
        int(fid): {
            "com_questionamento": 0,
            "questionamento_respondido": 0,
        }
        for fid in ids_filiais
    }
    if not ids_filiais:
        return out
    if escopo_uasgs is not None and not escopo_uasgs:
        return out
    if ids_periodo is not None and not ids_periodo:
        return out

    stmt = (
        select(
            QuestionamentoContratacao.unidade_id,
            QuestionamentoContratacao.status,
            func.count(func.distinct(QuestionamentoContratacao.contratacao_id)),
        )
        .join(
            Contratacao,
            Contratacao.id == QuestionamentoContratacao.contratacao_id,
        )
        .where(
            QuestionamentoContratacao.ativo.is_(True),
            QuestionamentoContratacao.unidade_id.in_(ids_filiais),
        )
        .group_by(
            QuestionamentoContratacao.unidade_id,
            QuestionamentoContratacao.status,
        )
    )
    if escopo_uasgs is not None:
        stmt = stmt.where(Contratacao.unidade_compradora.in_(escopo_uasgs))
    if ids_periodo is not None:
        stmt = stmt.where(Contratacao.id_compra.in_(ids_periodo))

    for fid, status, n in db.execute(stmt).all():
        if fid is None:
            continue
        key = int(fid)
        out.setdefault(
            key,
            {"com_questionamento": 0, "questionamento_respondido": 0},
        )
        n_i = int(n or 0)
        out[key]["com_questionamento"] += n_i
        if status == "respondido":
            out[key]["questionamento_respondido"] += n_i
    return out


def cobertura_rede(
    db: Session,
    *,
    ids_filiais: list[int] | None,
    escopo_uasgs: list[str] | None,
    ids_periodo: set[str] | None = None,
) -> dict[str, int]:
    """Distinct na rede: com questionamento e respondidos."""
    vazio = {"com_questionamento": 0, "questionamento_respondido": 0}
    if escopo_uasgs is not None and not escopo_uasgs:
        return vazio
    if ids_periodo is not None and not ids_periodo:
        return vazio
    if ids_filiais is not None and not ids_filiais:
        return vazio

    base = (
        select(QuestionamentoContratacao.contratacao_id)
        .join(
            Contratacao,
            Contratacao.id == QuestionamentoContratacao.contratacao_id,
        )
        .where(QuestionamentoContratacao.ativo.is_(True))
    )
    if ids_filiais is not None:
        base = base.where(QuestionamentoContratacao.unidade_id.in_(ids_filiais))
    if escopo_uasgs is not None:
        base = base.where(Contratacao.unidade_compradora.in_(escopo_uasgs))
    if ids_periodo is not None:
        base = base.where(Contratacao.id_compra.in_(ids_periodo))

    n_com = int(
        db.scalar(
            select(func.count()).select_from(
                base.distinct().subquery()
            )
        )
        or 0
    )
    n_resp = int(
        db.scalar(
            select(func.count()).select_from(
                base.where(QuestionamentoContratacao.status == "respondido")
                .distinct()
                .subquery()
            )
        )
        or 0
    )
    return {
        "com_questionamento": n_com,
        "questionamento_respondido": n_resp,
    }

"""Job fase 3 — fila QSA→CNPJ (status consultável pela UI).

Isolado do job de CNPJ pendentes (fase 2 / manual). Lightsail: lotes pequenos.
"""

from __future__ import annotations

import threading
from datetime import datetime, timezone
from typing import Any

from app import config as app_config
from app import database as dbmod
from app.enriquecimento.qsa_resolucao import processar_pendentes_qsa

_lock = threading.Lock()

status: dict[str, Any] = {
    "running": False,
    "fase": "idle",
    "total": 0,
    "processados": 0,
    "ok": 0,
    "erros": 0,
    "atual": None,
    "ultimo_erro": None,
    "log": [],
    "iniciado_em": None,
    "resultado": None,
}


def _now_iso() -> str:
    return datetime.now(timezone.utc).isoformat()


def _log(msg: str) -> None:
    linha = f"[{datetime.now().strftime('%H:%M:%S')}] {msg}"
    logs = status.get("log") or []
    status["log"] = ([*logs, linha])[-60:]


def status_publico() -> dict[str, Any]:
    return dict(status)


def iniciar_e_executar(
    *,
    limit: int | None = None,
    max_sec: float | None = None,
) -> dict[str, Any]:
    """Processa pendentes QSA (síncrono; lotes pequenos / Lightsail)."""
    lim = (
        int(limit)
        if limit is not None
        else max(
            1,
            int(getattr(app_config, "QSA_CNPJ_JOB_MANUAL_DEFAULT_LIMIT", 20) or 20),
        )
    )
    lim = max(0, min(lim, 100))
    teto = (
        float(max_sec)
        if max_sec is not None
        else float(getattr(app_config, "QSA_CNPJ_JOB_MAX_SEC", 0) or 0)
    )

    with _lock:
        if status.get("running"):
            raise RuntimeError("Já existe um job QSA→CNPJ em andamento.")
        from app.enriquecimento import job as job_cnpj
        from app.propostas_abertas import job_mercado_ia

        if job_cnpj.status.get("running"):
            raise RuntimeError(
                "Job de CNPJ pendentes em andamento — aguarde antes da fase 3 QSA."
            )
        if job_mercado_ia.status.get("running"):
            raise RuntimeError(
                "Job de preços de mercado (IA) em andamento — aguarde antes da fase 3 QSA."
            )
        status.update(
            running=True,
            fase="resolvendo",
            total=0,
            processados=0,
            ok=0,
            erros=0,
            atual=None,
            ultimo_erro=None,
            log=[],
            iniciado_em=_now_iso(),
            resultado=None,
        )

    db = dbmod.SessionLocal()
    try:

        def on_item(rotulo: str, ok: bool, erro: str | None) -> None:
            status["processados"] = int(status.get("processados") or 0) + 1
            status["atual"] = rotulo
            if ok:
                status["ok"] = int(status.get("ok") or 0) + 1
                _log(f"OK {rotulo}")
            else:
                status["erros"] = int(status.get("erros") or 0) + 1
                status["ultimo_erro"] = erro
                _log(f"ERRO {rotulo}: {(erro or '')[:120]}")

        result = processar_pendentes_qsa(
            db,
            limit=lim,
            max_sec=teto if teto > 0 else None,
            on_item=on_item,
        )
        status["total"] = result.get("total", 0)
        status["resultado"] = result
        status["fase"] = "concluido"
        _log(
            f"Concluído: {result.get('ok_count', 0)} ok / {result.get('erros', 0)} erro(s)"
            f" · parada={result.get('motivo_parada') or '—'}"
        )
        return result
    finally:
        db.close()
        status["running"] = False
        status["atual"] = None

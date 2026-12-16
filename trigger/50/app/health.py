"""Health check — Compose, monitores externos e probes da VM."""

from __future__ import annotations

from fastapi import APIRouter
from fastapi.responses import JSONResponse
from sqlalchemy import text

from app import database
from app.config import APP_VERSION, COLETA_SCHEDULER, POWER_BI_ENABLED

router = APIRouter(tags=["health"])


def check_db() -> tuple[bool, str | None]:
    """Retorna (ok, erro_opcional) com SELECT 1 no SQLite."""
    try:
        db = database.SessionLocal()
        try:
            db.execute(text("SELECT 1"))
        finally:
            db.close()
        return True, None
    except Exception as exc:  # noqa: BLE001 — reportado no payload do health
        return False, str(exc)


def check_coleta_scheduler() -> dict:
    """Auto-cura o poll se COLETA_SCHEDULER=1 e a thread morreu.

    Não derruba o health (Compose/Uptime): DB continua sendo o critério de 503.
    """
    if not COLETA_SCHEDULER:
        return {"ok": True, "habilitado": False, "thread_viva": False}
    try:
        from app.coleta.agendamento import disparador_status

        st = disparador_status()
        viva = bool(st.get("thread_viva"))
        return {
            "ok": viva,
            "habilitado": True,
            "thread_viva": viva,
            "job_em_andamento": bool(st.get("job_em_andamento")),
            "threads": st.get("threads") or [],
        }
    except Exception as exc:  # noqa: BLE001
        return {
            "ok": False,
            "habilitado": True,
            "thread_viva": False,
            "error": str(exc)[:200],
        }


@router.get("/api/health")
def health():
    """Sem auth. 200 se app+DB ok; 503 se o banco não responde.

    Adequado a UptimeRobot/Hetrix e healthcheck do Compose.
    """
    db_ok, db_err = check_db()
    sched = check_coleta_scheduler()
    body = {
        "status": "ok" if db_ok else "degraded",
        "produto": "observatorio-social-brasil",
        "version": APP_VERSION,
        "fase": "9",
        "analytics": "nativo",
        "power_bi": POWER_BI_ENABLED,
        "checks": {
            "database": {"ok": db_ok, "error": db_err},
            "coleta_scheduler": sched,
        },
    }
    return JSONResponse(content=body, status_code=200 if db_ok else 503)

"""Agendamento diário lean — config persistida + tick invocável (cron ou scheduler).

Disparador in-process (COLETA_SCHEDULER=1):
- Thread de *poll* leve (nunca bloqueia no HTTP da coleta).
- Job de coleta/pós-coleta em thread dedicada (1 por vez).
- Auto-cura: health/obter_agendamento reerguem o poll se morrer.
"""

from __future__ import annotations

import logging
import threading
from datetime import datetime, timedelta, timezone
from typing import Any
from zoneinfo import ZoneInfo

from sqlalchemy import select, update
from sqlalchemy.orm import Session

from app import database as dbmod
from app.coleta.motor import ColetaError, executar_lote, iniciar_execucao
from app.config import COLETA_SCHEDULER, COLETA_SCHEDULER_POLL_SEC
from app.database import AgendamentoColeta, ExecucaoColeta, TarefaColeta

# Fuso operacional Brasil (Lightsail geralmente UTC; horário local configurável).
_TZ = ZoneInfo("America/Sao_Paulo")
_log = logging.getLogger("osb.coleta.agendamento")

_scheduler_stop = threading.Event()
_scheduler_thread: threading.Thread | None = None
_scheduler_lock = threading.Lock()

_job_thread: threading.Thread | None = None
_job_lock = threading.Lock()
_job_estado: dict[str, Any] = {
    "running": False,
    "started_em": None,
    "finished_em": None,
    "last_result": None,
    "last_error": None,
}

# Execuções órfãs (processo morto no meio) — idade mínima para abandonar.
_ORFAO_MAX_AGE_HOURS = 6


def _utcnow() -> datetime:
    return datetime.now(timezone.utc).replace(tzinfo=None)


def _agora_local() -> datetime:
    return datetime.now(_TZ)


def garantir_agendamento(db: Session) -> AgendamentoColeta:
    row = db.get(AgendamentoColeta, 1)
    if row is None:
        row = AgendamentoColeta(id=1, ativo=False, hora_local="02:00", periodo_dias=365)
        db.add(row)
        db.commit()
        db.refresh(row)
    return row


def periodo_agendado(db: Session) -> int:
    """Fonte de verdade do período da coleta central (manual e agendada)."""
    return int(garantir_agendamento(db).periodo_dias)


def _alvo_hoje(agora_local: datetime, hora_local: str) -> datetime:
    hh, mm = hora_local.split(":")
    return agora_local.replace(
        hour=int(hh), minute=int(mm), second=0, microsecond=0
    )


def _chave_dia(agora_local: datetime) -> str:
    return agora_local.strftime("%Y-%m-%d")


def _proximo_alvo_iso(row: AgendamentoColeta, agora: datetime) -> str | None:
    if not row.ativo:
        return None
    alvo = _alvo_hoje(agora, row.hora_local)
    chave = _chave_dia(agora)
    # Já disparou hoje → próximo é amanhã no mesmo horário.
    # Ainda não disparou → alvo de hoje (catch-up imediato se já passou).
    if row.ultimo_disparo_chave == chave:
        return (alvo + timedelta(days=1)).isoformat()
    return alvo.isoformat()


def _status_operacional(row: AgendamentoColeta, agora: datetime) -> str:
    if not row.ativo:
        return "inativo"
    chave = _chave_dia(agora)
    if row.ultimo_disparo_chave == chave:
        return "disparado_hoje"
    # Sem disparador in-process: cron externo ainda pode chamar /agendamento/tick.
    if not COLETA_SCHEDULER:
        return "ativo_sem_disparador"
    alvo = _alvo_hoje(agora, row.hora_local)
    if agora < alvo:
        return "aguardando_hora"
    return "pendente_catchup"


def job_em_andamento() -> bool:
    viva = bool(_job_thread and _job_thread.is_alive())
    return bool(_job_estado.get("running") or viva)


def _thread_poll_viva() -> bool:
    """Fonte de verdade: enumerate() do processo (não só o handle guardado)."""
    if any(t.name == "coleta-sched" for t in threading.enumerate()):
        return True
    return bool(_scheduler_thread and _scheduler_thread.is_alive())


def disparador_status() -> dict[str, Any]:
    """Status do disparador; tenta auto-cura se habilitado e morto."""
    garantir_scheduler_vivo()
    viva = _thread_poll_viva()
    return {
        "modo": "scheduler" if COLETA_SCHEDULER else "off",
        "habilitado": bool(COLETA_SCHEDULER),
        "thread_viva": viva,
        "poll_sec": COLETA_SCHEDULER_POLL_SEC,
        "job_em_andamento": job_em_andamento(),
        "threads": sorted({t.name for t in threading.enumerate()}),
        "job": {
            "running": bool(_job_estado.get("running")),
            "started_em": _job_estado.get("started_em"),
            "finished_em": _job_estado.get("finished_em"),
            "last_result": _job_estado.get("last_result"),
            "last_error": _job_estado.get("last_error"),
        },
    }


def obter_agendamento(db: Session) -> dict[str, Any]:
    row = garantir_agendamento(db)
    agora = _agora_local()
    # Fase 2 (CNPJ) — telemetria ao lado do disparo noturno (sem segundo cron).
    from app.enriquecimento.service import obter_pos_coleta_status, orcamento_pos_coleta

    cadeia: dict[str, Any] = {
        "fase2_cnpj": orcamento_pos_coleta(db),
    }
    try:
        from app.enriquecimento.qsa_resolucao import orcamento_job_qsa

        cadeia["fase3_qsa"] = orcamento_job_qsa()
    except Exception as exc:  # noqa: BLE001
        cadeia["fase3_qsa"] = {"habilitado": False, "erro": str(exc)[:120]}
    try:
        from app.propostas_abertas.job_mercado_ia import orcamento_job_mercado_ia

        cadeia["fase4_mercado_ia"] = orcamento_job_mercado_ia()
    except Exception as exc:  # noqa: BLE001
        cadeia["fase4_mercado_ia"] = {"habilitado": False, "erro": str(exc)[:120]}

    return {
        "ativo": row.ativo,
        "hora_local": row.hora_local,
        "periodo_dias": row.periodo_dias,
        "ultimo_disparo_chave": row.ultimo_disparo_chave,
        "ultimo_execucao_id": row.ultimo_execucao_id,
        "atualizado_em": row.atualizado_em.isoformat() if row.atualizado_em else None,
        "timezone": "America/Sao_Paulo",
        "disparador": disparador_status(),
        "status_operacional": _status_operacional(row, agora),
        "proximo_alvo_local": _proximo_alvo_iso(row, agora),
        "pos_coleta": {
            "orcamento": cadeia["fase2_cnpj"],
            "ultimo": obter_pos_coleta_status(db),
        },
        "cadeia_noturna": cadeia,
    }


def atualizar_agendamento(
    db: Session,
    *,
    ativo: bool | None = None,
    hora_local: str | None = None,
    periodo_dias: int | None = None,
) -> dict[str, Any]:
    row = garantir_agendamento(db)
    if ativo is not None:
        row.ativo = bool(ativo)
    if hora_local is not None:
        h = hora_local.strip()
        try:
            datetime.strptime(h, "%H:%M")
        except ValueError as exc:
            raise ColetaError("hora_local deve ser HH:MM.") from exc
        row.hora_local = h
    if periodo_dias is not None:
        if periodo_dias < 1 or periodo_dias > 3660:
            raise ColetaError("periodo_dias fora do intervalo permitido (1–3660).")
        row.periodo_dias = int(periodo_dias)
    row.atualizado_em = _utcnow()
    db.commit()
    return obter_agendamento(db)


def abandonar_execucoes_orfas(
    db: Session | None = None,
    *,
    max_age_hours: float = _ORFAO_MAX_AGE_HOURS,
) -> dict[str, Any]:
    """Marca ``em_execucao`` antigas (sem término) como ``cancelada``.

    Seguro após recreate/crash: não toca execuções recentes (ainda podem ser reais).
    """
    owns = db is None
    session = db or dbmod.SessionLocal()
    try:
        corte = _utcnow() - timedelta(hours=max(1.0, float(max_age_hours)))
        rows = list(
            session.scalars(
                select(ExecucaoColeta).where(
                    ExecucaoColeta.situacao == "em_execucao",
                    ExecucaoColeta.terminado_em.is_(None),
                )
            ).all()
        )
        ids: list[int] = []
        for exe in rows:
            ref = exe.iniciado_em or exe.criado_em
            if ref is None or ref > corte:
                continue
            exe.situacao = "cancelada"
            exe.terminado_em = _utcnow()
            nota = (
                f"Abandonada automaticamente (órfã >{int(max_age_hours)}h; "
                f"processo reiniciado ou disparador recuperado)."
            )
            exe.resumo = (exe.resumo or "").strip()
            if exe.resumo:
                exe.resumo = f"{exe.resumo}\n{nota}"
            else:
                exe.resumo = nota
            session.execute(
                update(TarefaColeta)
                .where(
                    TarefaColeta.execucao_id == exe.id,
                    TarefaColeta.situacao.in_(("pendente", "em_execucao")),
                )
                .values(
                    situacao="cancelada",
                    terminado_em=_utcnow(),
                    erro="Cancelada: execução órfã abandonada no startup.",
                )
            )
            ids.append(int(exe.id))
        if ids:
            session.commit()
            _log.warning("Execuções órfãs abandonadas: %s", ids)
        return {"abandonadas": ids, "corte_utc": corte.isoformat()}
    finally:
        if owns:
            session.close()


def tick_agendamento(
    db: Session | None = None,
    *,
    forcar: bool = False,
) -> dict[str, Any]:
    """Se ativo e já passou o horário (ou forcar), dispara. Idempotente por dia.

    Catch-up: se o processo perdeu a janela estreita, o próximo poll após o horário
    ainda dispara uma vez no dia (sem exigir os 15 minutos iniciais).
    """
    owns = db is None
    session = db or dbmod.SessionLocal()
    try:
        row = garantir_agendamento(session)
        agora = _agora_local()
        chave = _chave_dia(agora)

        if not row.ativo and not forcar:
            return {"disparado": False, "motivo": "inativo", "chave_dia": chave}

        if not forcar:
            alvo = _alvo_hoje(agora, row.hora_local)
            if agora < alvo:
                return {
                    "disparado": False,
                    "motivo": "aguardando_hora",
                    "chave_dia": chave,
                    "alvo_local": alvo.strftime("%H:%M"),
                }
            if row.ultimo_disparo_chave == chave:
                return {
                    "disparado": False,
                    "motivo": "ja_disparado_hoje",
                    "chave_dia": chave,
                    "execucao_id": row.ultimo_execucao_id,
                }

        origem = "agendado" if not forcar else "manual"
        # 1) Cria execução + marca o dia *antes* do HTTP longo — evita catch-up
        #    duplicado se o processo reiniciar no meio da coleta.
        exe = iniciar_execucao(
            session,
            origem=origem,
            periodo_dias=row.periodo_dias,
        )
        row.ultimo_disparo_chave = chave
        row.ultimo_execucao_id = exe.id
        row.atualizado_em = _utcnow()
        session.commit()

        # 2) Roda o lote (pode levar minutos; idempotência do dia já gravada).
        exe = executar_lote(session, exe.id)
        return {
            "disparado": True,
            "motivo": "forcado" if forcar else "agendado",
            "chave_dia": chave,
            "execucao_id": exe.id,
            "situacao": exe.situacao,
        }
    except ColetaError as exc:
        return {"disparado": False, "motivo": "erro", "erro": exc.message}
    finally:
        if owns:
            session.close()


def _rodar_job_tick(*, forcar: bool = False) -> None:
    """Worker dedicado — isola HTTP longo da thread de poll."""
    global _job_estado
    _job_estado = {
        **_job_estado,
        "running": True,
        "started_em": _utcnow().isoformat(),
        "finished_em": None,
        "last_error": None,
    }
    try:
        result = tick_agendamento(forcar=forcar)
        _job_estado["last_result"] = result
        _log.info(
            "Tick coleta finalizado: disparado=%s motivo=%s exe=%s",
            result.get("disparado"),
            result.get("motivo"),
            result.get("execucao_id"),
        )
    except Exception as exc:  # noqa: BLE001
        _job_estado["last_error"] = str(exc)[:500]
        _log.exception("Tick coleta falhou no worker: %s", exc)
    finally:
        _job_estado["running"] = False
        _job_estado["finished_em"] = _utcnow().isoformat()


def _disparar_job_async(*, forcar: bool = False) -> bool:
    """Inicia worker se não houver job em andamento. True se enfileirou."""
    global _job_thread
    with _job_lock:
        if job_em_andamento():
            return False
        t = threading.Thread(
            target=_rodar_job_tick,
            kwargs={"forcar": forcar},
            name="coleta-job",
            daemon=True,
        )
        _job_thread = t
        t.start()
        return True


def _loop_scheduler(poll_sec: float = 60.0) -> None:
    # WARNING: aparece nos logs do uvicorn sem config extra de logging.
    _log.warning("Scheduler de coleta iniciado (poll=%ss).", poll_sec)
    # Primeiro ciclo curto: confirma presença da thread e permite catch-up rápido.
    primeiro = True
    while True:
        timeout = 2.0 if primeiro else poll_sec
        primeiro = False
        if _scheduler_stop.wait(timeout):
            break
        try:
            # Só consulta se deve disparar; o HTTP fica no worker.
            probe = _probe_deve_disparar()
            if not probe.get("deve"):
                continue
            if _disparar_job_async(forcar=False):
                _log.warning(
                    "Job de coleta agendado (chave=%s).",
                    probe.get("chave_dia"),
                )
            else:
                _log.debug("Job já em andamento — poll ignora.")
        except Exception:  # noqa: BLE001
            _log.exception("Erro no poll do scheduler (ignorado).")
    _log.warning("Scheduler de coleta encerrado.")


def _probe_deve_disparar() -> dict[str, Any]:
    """Leitura rápida: evita abrir coleta se não for a hora / já disparou."""
    session = dbmod.SessionLocal()
    try:
        row = garantir_agendamento(session)
        agora = _agora_local()
        chave = _chave_dia(agora)
        if not row.ativo:
            return {"deve": False, "motivo": "inativo", "chave_dia": chave}
        alvo = _alvo_hoje(agora, row.hora_local)
        if agora < alvo:
            return {"deve": False, "motivo": "aguardando_hora", "chave_dia": chave}
        if row.ultimo_disparo_chave == chave:
            return {"deve": False, "motivo": "ja_disparado_hoje", "chave_dia": chave}
        return {"deve": True, "motivo": "agendar", "chave_dia": chave}
    finally:
        session.close()


def garantir_scheduler_vivo(*, poll_sec: float | None = None) -> bool:
    """Garante thread de poll viva quando COLETA_SCHEDULER=1. True se (re)iniciou."""
    if not COLETA_SCHEDULER:
        return False
    with _scheduler_lock:
        if _thread_poll_viva():
            return False
        _log.warning(
            "Disparador de coleta ausente/morto — reiniciando thread de poll."
        )
        _start_scheduler_locked(poll_sec=poll_sec)
        return True


def _start_scheduler_locked(*, poll_sec: float | None = None) -> None:
    global _scheduler_stop, _scheduler_thread
    sec = COLETA_SCHEDULER_POLL_SEC if poll_sec is None else poll_sec
    # Encerra poll anterior (se houver) e usa Event novo — evita stop=True fantasma.
    try:
        _scheduler_stop.set()
    except Exception:  # noqa: BLE001
        pass
    _scheduler_stop = threading.Event()
    _scheduler_thread = threading.Thread(
        target=_loop_scheduler,
        kwargs={"poll_sec": sec},
        name="coleta-sched",  # ≤15 chars (TASK_COMM_LEN)
        daemon=True,
    )
    _scheduler_thread.start()


def iniciar_scheduler(*, poll_sec: float | None = None) -> None:
    """Thread daemon opcional — só sobe se COLETA_SCHEDULER=1."""
    if not COLETA_SCHEDULER:
        _log.warning("COLETA_SCHEDULER off — disparador in-process não sobe.")
        return
    try:
        abandonar_execucoes_orfas()
    except Exception:  # noqa: BLE001
        _log.exception("Falha ao abandonar execuções órfãs (seguindo).")
    with _scheduler_lock:
        if _thread_poll_viva():
            return
        _start_scheduler_locked(poll_sec=poll_sec)
        _log.warning(
            "Disparador de coleta ativo. threads=%s",
            sorted({t.name for t in threading.enumerate()}),
        )


def parar_scheduler() -> None:
    _scheduler_stop.set()
    _log.warning("Parada do disparador de coleta solicitada.")

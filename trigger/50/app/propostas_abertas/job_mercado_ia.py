"""Job fase 4 — busca preços de mercado (IA) item a item · só Materiais.

Reutiliza ``analise_preco.executar_busca_mercado`` (mesma rotina do botão
no detalhe de Propostas abertas). Processa apenas itens que ainda **não**
têm análise IA com status ``ok``. Cadência conservadora entre itens.
Falha em um item não interrompe a fila. Mutex com jobs CNPJ e QSA.
"""

from __future__ import annotations

import threading
import time
from datetime import datetime, timezone
from typing import Any

from app import config as app_config
from app import database as dbmod
from app.propostas_abertas.analise_preco import executar_busca_mercado
from app.propostas_abertas.service import listar_itens_materiais_propostas_abertas

_lock = threading.Lock()
_cancel = False

status: dict[str, Any] = {
    "running": False,
    "fase": "idle",
    "cancelado": False,
    "intervalo_sec": 0.0,
    "total": 0,
    "processados": 0,
    "ok": 0,
    "erros": 0,
    "atual": None,
    "ultimo_erro": None,
    "log": [],
    "iniciado_em": None,
    "atualizado_em": None,
    "resultado": None,
}


def _now_iso() -> str:
    return datetime.now(timezone.utc).isoformat()


def _log(msg: str) -> None:
    linha = f"[{datetime.now().strftime('%H:%M:%S')}] {msg}"
    logs = status.get("log") or []
    status["log"] = ([*logs, linha])[-80:]
    status["atualizado_em"] = _now_iso()


def status_publico() -> dict[str, Any]:
    return dict(status)


def orcamento_job_mercado_ia() -> dict[str, Any]:
    lim = max(0, int(getattr(app_config, "MERCADO_IA_JOB_LIMIT", 0) or 0))
    return {
        "habilitado": lim > 0,
        "limit": lim,
        "max_sec": max(0.0, float(getattr(app_config, "MERCADO_IA_JOB_MAX_SEC", 0) or 0)),
        "intervalo_sec": max(
            0.0, float(getattr(app_config, "MERCADO_IA_LOTE_INTERVALO_SEC", 0) or 0)
        ),
        "manual_default_limit": max(
            1,
            int(getattr(app_config, "MERCADO_IA_JOB_MANUAL_DEFAULT_LIMIT", 20) or 20),
        ),
    }


def pedir_cancelamento() -> dict[str, Any]:
    global _cancel
    with _lock:
        if not status.get("running"):
            return {"ok": False, "mensagem": "Nenhum job de preços de mercado em andamento"}
        _cancel = True
        status["fase"] = "cancelando"
        _log("Cancelamento solicitado — conclui o item atual e encerra.")
        return {"ok": True, "mensagem": "Cancelamento solicitado"}


def iniciar_e_executar(
    *,
    limit: int | None = None,
    max_sec: float | None = None,
) -> dict[str, Any]:
    """Processa Materiais abertos sem análise ok (síncrono; Lightsail)."""
    global _cancel

    intervalo = max(
        0.0, float(getattr(app_config, "MERCADO_IA_LOTE_INTERVALO_SEC", 2) or 0)
    )
    lim = (
        int(limit)
        if limit is not None
        else max(
            1,
            int(getattr(app_config, "MERCADO_IA_JOB_MANUAL_DEFAULT_LIMIT", 20) or 20),
        )
    )
    lim = max(0, min(lim, 500))
    teto = (
        float(max_sec)
        if max_sec is not None
        else float(getattr(app_config, "MERCADO_IA_JOB_MAX_SEC", 0) or 0)
    )

    with _lock:
        if status.get("running"):
            raise RuntimeError("Já existe uma busca de preços de mercado em andamento")
        from app.enriquecimento import job as job_cnpj
        from app.enriquecimento import job_qsa

        if job_cnpj.status.get("running"):
            raise RuntimeError(
                "Job de CNPJ pendentes em andamento — aguarde antes da fase 4 mercado IA."
            )
        if job_qsa.status.get("running"):
            raise RuntimeError(
                "Job QSA→CNPJ em andamento — aguarde antes da fase 4 mercado IA."
            )
        _cancel = False
        status.update(
            running=True,
            fase="preparando",
            cancelado=False,
            intervalo_sec=intervalo,
            total=0,
            processados=0,
            ok=0,
            erros=0,
            atual=None,
            ultimo_erro=None,
            log=[],
            iniciado_em=_now_iso(),
            atualizado_em=_now_iso(),
            resultado=None,
        )

    try:
        db = dbmod.SessionLocal()
        try:
            fila = listar_itens_materiais_propostas_abertas(db)
        finally:
            db.close()

        if lim > 0:
            fila = fila[:lim]

        status["total"] = len(fila)
        status["fase"] = "buscando"
        _log(
            f"{len(fila)} material(is) sem preço de mercado IA · "
            f"intervalo {intervalo:g}s entre itens"
            + (f" · teto {int(teto)}s" if teto > 0 else "")
        )

        if not fila:
            result = {
                "ok": True,
                "mensagem": (
                    "Nenhum Material pendente de preço de mercado IA "
                    "(todos já analisados ou sem itens abertos)"
                ),
                "total": 0,
                "ok_count": 0,
                "erros": 0,
                "pulado": False,
            }
            status["resultado"] = result
            status["fase"] = "concluido"
            return result

        iniciado = time.monotonic()
        for idx, item in enumerate(fila):
            if _cancel:
                status["cancelado"] = True
                _log("Job interrompido a pedido do usuário.")
                break
            if teto > 0 and (time.monotonic() - iniciado) >= teto:
                _log(f"Teto de tempo ({int(teto)}s) atingido — encerrando lote.")
                break

            item_id = int(item["item_id"])
            rotulo = item.get("descricao") or item.get("id_compra_item") or f"#{item_id}"
            status["atual"] = {
                "item_id": item_id,
                "id_compra_item": item.get("id_compra_item"),
                "descricao": item.get("descricao"),
                "indice": idx + 1,
            }
            status["fase"] = "buscando"
            _log(f"({idx + 1}/{len(fila)}) Buscando mercado · item {item_id} · {rotulo}")

            db = dbmod.SessionLocal()
            try:
                row = executar_busca_mercado(db, item_id, usuario=None)
                if row.status == "ok":
                    status["ok"] = int(status.get("ok") or 0) + 1
                    _log(f"({idx + 1}/{len(fila)}) OK · item {item_id}")
                else:
                    status["erros"] = int(status.get("erros") or 0) + 1
                    status["ultimo_erro"] = row.erro or "Análise com status de erro"
                    _log(
                        f"({idx + 1}/{len(fila)}) Erro · item {item_id}: "
                        f"{status['ultimo_erro']}"
                    )
            except Exception as exc:  # noqa: BLE001 — isola falha por item
                status["erros"] = int(status.get("erros") or 0) + 1
                status["ultimo_erro"] = str(exc)
                _log(f"({idx + 1}/{len(fila)}) Falha · item {item_id}: {exc}")
            finally:
                db.close()
                status["processados"] = int(status.get("processados") or 0) + 1
                status["atualizado_em"] = _now_iso()

            if idx < len(fila) - 1 and not _cancel:
                time.sleep(intervalo)

        result = {
            "ok": not status.get("cancelado"),
            "cancelado": bool(status.get("cancelado")),
            "total": status.get("total"),
            "processados": status.get("processados"),
            "ok_count": status.get("ok"),
            "erros": status.get("erros"),
            "pulado": False,
            "mensagem": (
                "Cancelado pelo usuário"
                if status.get("cancelado")
                else "Busca de preços de mercado (Materiais) concluída"
            ),
        }
        status["resultado"] = result
        status["fase"] = "concluido"
        _log(result["mensagem"])
        return result
    except Exception as exc:  # noqa: BLE001
        result = {"ok": False, "erro": str(exc), "pulado": False}
        status["resultado"] = result
        _log(f"Falha no job: {exc}")
        return result
    finally:
        status["running"] = False
        status["fase"] = "idle"
        status["atual"] = None
        status["atualizado_em"] = _now_iso()
        _cancel = False


def tentar_mercado_ia_pos_fase3(db: Any = None) -> dict[str, Any]:
    """Hook fase 4 após fase 3 — nunca levanta; LIMIT=0 = desligado."""
    _ = db
    lim = max(0, int(getattr(app_config, "MERCADO_IA_JOB_LIMIT", 0) or 0))
    if lim <= 0:
        return {
            "ok": True,
            "pulado": True,
            "motivo_parada": "pulado",
            "total": 0,
            "ok_count": 0,
            "erros": 0,
        }
    teto = float(getattr(app_config, "MERCADO_IA_JOB_MAX_SEC", 0) or 0)
    try:
        from app.enriquecimento import job as job_cnpj
        from app.enriquecimento import job_qsa

        if job_cnpj.status.get("running") or job_qsa.status.get("running"):
            return {
                "ok": True,
                "pulado": True,
                "motivo_parada": "job_ocupado",
                "total": 0,
                "ok_count": 0,
                "erros": 0,
            }
        result = iniciar_e_executar(limit=lim, max_sec=teto or None)
        return {**result, "pulado": bool(result.get("pulado"))}
    except RuntimeError as exc:
        return {
            "ok": True,
            "pulado": True,
            "motivo_parada": "ocupado",
            "erro": str(exc)[:300],
            "total": 0,
            "ok_count": 0,
            "erros": 0,
        }
    except Exception as exc:  # noqa: BLE001 — fase 4 nunca derruba a cadeia
        return {
            "ok": False,
            "pulado": True,
            "motivo_parada": "erro",
            "erro": str(exc)[:300],
            "total": 0,
            "ok_count": 0,
            "erros": 0,
        }

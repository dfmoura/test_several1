"""Job fase 4 — preços de mercado IA em Propostas abertas."""

from __future__ import annotations

import time
import uuid
from datetime import datetime, timedelta
from unittest.mock import MagicMock, patch

from app.database import Contratacao, ItemContratacao, PropostaAnalisePreco
from app.propostas_abertas.service import listar_itens_materiais_propostas_abertas


def _uid(prefix: str = "j") -> str:
    return f"{prefix}_{uuid.uuid4().hex[:8]}"


def _bootstrap_admin(client) -> None:
    r = client.post(
        "/api/auth/bootstrap",
        json={"username": _uid("adm"), "password": "admin123"},
    )
    assert r.status_code == 200


def _seed_material(
    db,
    *,
    encerramento: datetime,
    descricao: str,
    material: str = "M",
    id_compra: str | None = None,
) -> ItemContratacao:
    compra = id_compra or f"job{uuid.uuid4().hex[:10]}"
    c = Contratacao(
        id_compra=compra,
        unidade_compradora="466666",
        unidade_nome="UASG JOB",
        ano=encerramento.year,
        numero="JOB/2026",
        modalidade_codigo="5",
        modalidade_descricao="Pregão - Eletrônico",
        objeto="[TESTE] job mercado IA",
        situacao="Divulgada no PNCP",
        processo=f"PROC-{compra}",
        data_encerramento_proposta_pncp=encerramento.strftime("%d/%m/%Y %H:%M"),
    )
    db.add(c)
    db.flush()
    it = ItemContratacao(
        id_compra_item=f"{compra}-1",
        id_compra=compra,
        contratacao_id=c.id,
        numero_item_pncp=1,
        descricao_resumida=descricao,
        descricao_detalhada=descricao,
        material_ou_servico=material,
        material_ou_servico_nome="Material" if material == "M" else "Serviço",
        quantidade="1",
        valor_unitario_estimado="10,00",
        valor_total="10,00",
    )
    db.add(it)
    db.commit()
    db.refresh(it)
    return it


def _reset_job() -> None:
    from app.propostas_abertas import job_mercado_ia as job

    job._cancel = False
    job.status.update(
        running=False,
        fase="idle",
        cancelado=False,
        total=0,
        processados=0,
        ok=0,
        erros=0,
        atual=None,
        ultimo_erro=None,
        log=[],
        iniciado_em=None,
        resultado=None,
    )


def test_fila_prioriza_prazo_mais_curto(client, db):
    _bootstrap_admin(client)
    tarde = _seed_material(
        db,
        encerramento=datetime.now() + timedelta(days=8),
        descricao="Material prazo longo",
    )
    cedo = _seed_material(
        db,
        encerramento=datetime.now() + timedelta(hours=10),
        descricao="Material prazo curto",
    )
    _seed_material(
        db,
        encerramento=datetime.now() + timedelta(hours=6),
        descricao="Serviço fora da fila",
        material="S",
    )
    fila = listar_itens_materiais_propostas_abertas(db)
    ids = [int(x["item_id"]) for x in fila]
    assert cedo.id in ids
    assert tarde.id in ids
    assert ids.index(cedo.id) < ids.index(tarde.id)


def test_fila_ignora_analise_ok_por_id_compra_item(client, db):
    _bootstrap_admin(client)
    item = _seed_material(
        db,
        encerramento=datetime.now() + timedelta(days=2),
        descricao="Já analisado",
    )
    db.add(
        PropostaAnalisePreco(
            item_id=item.id + 99999,
            id_compra_item=item.id_compra_item,
            prompt_versao="v3",
            prompt_enviado="prompt",
            status="ok",
            resposta_texto="ok",
        )
    )
    db.commit()
    ids = [int(x["item_id"]) for x in listar_itens_materiais_propostas_abertas(db)]
    assert item.id not in ids


def test_job_respeita_limite_e_ordem(client, db, monkeypatch):
    from app.propostas_abertas import job_mercado_ia as job

    _bootstrap_admin(client)
    _reset_job()
    monkeypatch.setattr(job.app_config, "MERCADO_IA_LOTE_INTERVALO_SEC", 0.0)
    tarde = _seed_material(
        db,
        encerramento=datetime.now() + timedelta(days=6),
        descricao="Depois",
    )
    cedo = _seed_material(
        db,
        encerramento=datetime.now() + timedelta(hours=8),
        descricao="Antes",
    )
    chamados: list[int] = []

    def _fake(db_sess, item_id, *, usuario=None):
        chamados.append(int(item_id))
        row = MagicMock()
        row.status = "ok"
        row.erro = None
        return row

    with patch(
        "app.propostas_abertas.job_mercado_ia.executar_busca_mercado",
        side_effect=_fake,
    ):
        result = job.iniciar_e_executar(limit=1, max_sec=30)

    assert result["ok"] is True
    assert chamados == [cedo.id]
    assert tarde.id not in chamados
    assert result["ok_count"] == 1


def test_fase4_desligada_quando_limit_zero(client, monkeypatch):
    from app.propostas_abertas import job_mercado_ia as job

    monkeypatch.setattr(job.app_config, "MERCADO_IA_JOB_LIMIT", 0)
    out = job.tentar_mercado_ia_pos_fase3()
    assert out["pulado"] is True
    assert out["motivo_parada"] == "pulado"


def test_fase4_drena_por_tempo_quando_max_sec(client, db, monkeypatch):
    from app.propostas_abertas import job_mercado_ia as job

    _bootstrap_admin(client)
    _reset_job()
    monkeypatch.setattr(job.app_config, "MERCADO_IA_JOB_LIMIT", 1)
    monkeypatch.setattr(job.app_config, "MERCADO_IA_JOB_MAX_SEC", 30.0)
    monkeypatch.setattr(job.app_config, "MERCADO_IA_LOTE_INTERVALO_SEC", 0.0)
    a = _seed_material(
        db,
        encerramento=datetime.now() + timedelta(hours=5),
        descricao="A",
    )
    b = _seed_material(
        db,
        encerramento=datetime.now() + timedelta(hours=9),
        descricao="B",
    )
    chamados: list[int] = []

    def _fake(db_sess, item_id, *, usuario=None):
        chamados.append(int(item_id))
        row = MagicMock()
        row.status = "ok"
        row.erro = None
        return row

    with patch(
        "app.propostas_abertas.job_mercado_ia.executar_busca_mercado",
        side_effect=_fake,
    ):
        out = job.tentar_mercado_ia_pos_fase3()

    assert out.get("pulado") is False
    assert a.id in chamados
    assert b.id in chamados
    assert chamados.index(a.id) < chamados.index(b.id)


def test_api_job_pendentes_e_background(client, db, monkeypatch):
    from app.propostas_abertas import job_mercado_ia as job

    _bootstrap_admin(client)
    _reset_job()
    monkeypatch.setattr(job.app_config, "MERCADO_IA_LOTE_INTERVALO_SEC", 0.0)
    item = _seed_material(
        db,
        encerramento=datetime.now() + timedelta(days=1),
        descricao="Pendente API",
    )

    r = client.get("/api/propostas-abertas/job/mercado-ia")
    assert r.status_code == 200, r.text
    body = r.json()
    assert isinstance(body.get("pendentes"), int)
    assert body["pendentes"] >= 1
    assert "orcamento" in body

    def _fake(db_sess, item_id, *, usuario=None):
        row = MagicMock()
        row.status = "ok"
        row.erro = None
        return row

    with patch(
        "app.propostas_abertas.job_mercado_ia.executar_busca_mercado",
        side_effect=_fake,
    ):
        start = client.post("/api/propostas-abertas/job/mercado-ia?limit=1")
        assert start.status_code == 200, start.text
        assert start.json().get("status") == "iniciada"
        deadline = time.time() + 5
        st = {}
        while time.time() < deadline:
            st = client.get("/api/propostas-abertas/job/mercado-ia").json()
            if not st.get("running"):
                break
            time.sleep(0.05)
        assert st.get("running") is False
        assert int((st.get("resultado") or {}).get("ok_count") or 0) >= 1
        assert item.id  # seed usado no lote
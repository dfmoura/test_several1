"""Resolução QSA PJ (raiz→14 via IA + gate API free) e plataforma IA."""

from __future__ import annotations

import uuid
from unittest.mock import patch

from sqlalchemy import select

from app.database import CnpjResolucaoQsa, Fornecedor, IaProvedor
from app.enriquecimento.qsa_resolucao import (
    STATUS_ENRIQUECIDO,
    STATUS_PENDENTE,
    documento_raiz_pj,
    enfileirar_socio_pj,
    normalizar_nome_empresa,
    orcamento_job_qsa,
    processar_pendentes_qsa,
    resolver_socio_pj,
    tentar_resolver_qsa_pos_fase2,
)
from app.ia_client import ChatResultado
from app.ia_crypto import criptografar_api_key, mascarar_api_key, reset_fernet_cache


def _uid(prefix: str = "u") -> str:
    return f"{prefix}_{uuid.uuid4().hex[:8]}"


def _bootstrap_admin(client) -> None:
    r = client.post(
        "/api/auth/bootstrap",
        json={"username": _uid("adm"), "password": "admin123"},
    )
    assert r.status_code == 200


def test_documento_raiz_e_nome():
    assert documento_raiz_pj("57841291") == "57841291"
    assert documento_raiz_pj("***123456**") is None
    assert documento_raiz_pj("12345678000195") is None
    assert normalizar_nome_empresa("  Dunke Holding Ltda ") == "DUNKE HOLDING LTDA"


def test_normaliza_dv_invalido_da_ia():
    from app.enriquecimento.qsa_resolucao import (
        calcular_cnpj_com_dv,
        cnpj_dv_valido,
        normalizar_candidato_cnpj14,
    )

    # IA errou o DV (...000100); correto é ...000168
    assert not cnpj_dv_valido("57841291000100")
    assert calcular_cnpj_com_dv("578412910001") == "57841291000168"
    assert (
        normalizar_candidato_cnpj14("57841291000100", raiz="57841291")
        == "57841291000168"
    )
    assert normalizar_candidato_cnpj14("11111111000191", raiz="57841291") is None


def test_ia_crypto_mascara_e_roundtrip(tmp_path, monkeypatch):
    monkeypatch.setenv("IA_TOKEN_SECRET", "segredo-teste-observatorio-ia")
    reset_fernet_cache()
    key = "sk-test-abcdef1234567890"
    assert "…" in mascarar_api_key(key) or "••••" in mascarar_api_key(key)
    enc = criptografar_api_key(key)
    assert enc != key
    from app.ia_crypto import descriptografar_api_key

    assert descriptografar_api_key(enc) == key
    reset_fernet_cache()


def test_enfileirar_socio_pj_idempotente(client, db):
    _bootstrap_admin(client)
    a = enfileirar_socio_pj(
        db, raiz="57841291", nome="DUNKE HOLDING LTDA", commit=True
    )
    b = enfileirar_socio_pj(
        db, raiz="57841291", nome="Dunke Holding Ltda", commit=True
    )
    assert a is not None and b is not None
    assert a.id == b.id
    n = db.scalar(
        select(CnpjResolucaoQsa).where(CnpjResolucaoQsa.raiz == "57841291")
    )
    assert n.status == STATUS_PENDENTE


def test_resolver_ia_valida_e_enriquece(client, db):
    _bootstrap_admin(client)
    ni = "57841291000168"

    def fake_chat(*_a, **_k):
        return ChatResultado(
            ok=True,
            texto='{"cnpj":"57841291000168","razao_social":"DUNKE HOLDING LTDA"}',
            provedor_id=1,
            provedor_nome="teste",
            provedor_tipo="openai",
            modelo="gpt-4o-mini",
        )

    def fake_cnpj(cnpj, **_kw):
        return {
            "ni": cnpj,
            "razao_social": "DUNKE HOLDING LTDA",
            "fonte_cnpj": "brasilapi",
            "codigo_cnae": 6462000,
            "nome_cnae": "Holdings",
            "cnaes": [],
            "qsa": [],
            "cnpj_dados_json": "{}",
            "cnpj_enriquecido_em": None,
            "cnpj_pendente": False,
            "cnpj_ultimo_erro": None,
        }

    with (
        patch("app.enriquecimento.qsa_resolucao.ia_client.chat", side_effect=fake_chat),
        patch(
            "app.enriquecimento.qsa_resolucao.consultar_cnpj_publico",
            side_effect=fake_cnpj,
        ),
        patch(
            "app.enriquecimento.qsa_resolucao.enriquecer_cnpj",
            side_effect=lambda db, cnpj, forcar=False: {
                "ok": True,
                "cache": False,
                "ni": cnpj,
                "fonte_cnpj": "brasilapi",
            },
        ),
    ):
        out = resolver_socio_pj(
            db, raiz="57841291", nome="DUNKE HOLDING LTDA", forcar=True
        )
    assert out["ok"] is True
    assert out["ni"] == ni
    row = db.scalar(
        select(CnpjResolucaoQsa).where(CnpjResolucaoQsa.raiz == "57841291")
    )
    assert row.status == STATUS_ENRIQUECIDO
    assert row.ni_14 == ni


def test_resolver_rejeita_raiz_diferente(client, db):
    _bootstrap_admin(client)

    def fake_chat(*_a, **_k):
        return ChatResultado(
            ok=True,
            texto='{"cnpj":"11111111000191","razao_social":"OUTRA"}',
            provedor_nome="teste",
        )

    with patch(
        "app.enriquecimento.qsa_resolucao.ia_client.chat", side_effect=fake_chat
    ):
        out = resolver_socio_pj(
            db, raiz="57841291", nome="DUNKE HOLDING LTDA", forcar=True
        )
    assert out["ok"] is False
    assert "raiz" in (out.get("erro") or "").lower()


def test_api_ia_provedores_admin(client, db):
    _bootstrap_admin(client)
    r = client.post(
        "/api/sistema/ia-provedores",
        json={
            "nome": "OpenAI Teste",
            "provedor": "openai",
            "api_key": "sk-test-abcdef1234567890",
            "modelo": "gpt-4o-mini",
            "prioridade": 10,
        },
    )
    assert r.status_code == 201, r.text
    body = r.json()
    assert body["api_key_mascara"]
    assert "sk-test" not in body["api_key_mascara"] or "…" in body["api_key_mascara"]
    assert "api_key_criptografada" not in body

    lista = client.get("/api/sistema/ia-provedores")
    assert lista.status_code == 200
    assert lista.json()["total"] >= 1

    row = db.scalar(select(IaProvedor))
    assert row is not None
    assert row.api_key_criptografada != "sk-test-abcdef1234567890"


def test_processar_pendentes_qsa_lote_e_hook_desligado(client, db, monkeypatch):
    _bootstrap_admin(client)
    enfileirar_socio_pj(
        db, raiz="57841291", nome="DUNKE HOLDING LTDA", commit=True
    )
    enfileirar_socio_pj(
        db, raiz="12345678", nome="OUTRA HOLDING LTDA", commit=True
    )

    def fake_resolver(db, *, raiz, nome, qualificacao=None, forcar=False, **_kw):
        _ = qualificacao
        _ = forcar
        row = db.scalar(
            select(CnpjResolucaoQsa).where(CnpjResolucaoQsa.raiz == raiz)
        )
        assert row is not None
        if raiz == "57841291":
            row.status = STATUS_ENRIQUECIDO
            row.ni_14 = "57841291000168"
            db.commit()
            return {"ok": True, "ni": row.ni_14, "cache": False}
        row.status = STATUS_PENDENTE
        db.commit()
        return {"ok": False, "erro": "simulado"}

    with (
        patch(
            "app.enriquecimento.qsa_resolucao.ia_pronta_para_qsa",
            return_value=True,
        ),
        patch(
            "app.enriquecimento.qsa_resolucao.resolver_socio_pj",
            side_effect=fake_resolver,
        ),
    ):
        out = processar_pendentes_qsa(
            db, limit=10, intervalo_sec=0, backoff_sec=0, exigir_ia=True
        )
    assert out["processados"] == 2
    assert out["ok_count"] == 1
    assert out["erros"] == 1

    monkeypatch.setenv("QSA_CNPJ_JOB_LIMIT", "0")
    # Releitura do módulo config já carregado — força via patch do getattr path.
    monkeypatch.setattr(
        "app.enriquecimento.qsa_resolucao.app_config.QSA_CNPJ_JOB_LIMIT", 0
    )
    assert orcamento_job_qsa()["habilitado"] is False
    skip = tentar_resolver_qsa_pos_fase2(db)
    assert skip.get("pulado") is True
    assert skip.get("motivo_parada") == "pulado"


def test_api_job_qsa_e_mutex_com_job_cnpj(client, db):
    _bootstrap_admin(client)
    enfileirar_socio_pj(
        db, raiz="57841291", nome="DUNKE HOLDING LTDA", commit=True
    )

    resumo = client.get("/api/enriquecimento/resumo")
    assert resumo.status_code == 200
    body = resumo.json()
    assert "job_qsa" in body
    assert "orcamento_qsa" in body
    assert body["orcamento_qsa"]["habilitado"] is False

    with (
        patch(
            "app.enriquecimento.qsa_resolucao.ia_pronta_para_qsa",
            return_value=True,
        ),
        patch(
            "app.enriquecimento.qsa_resolucao.resolver_socio_pj",
            return_value={"ok": True, "ni": "57841291000168", "cache": False},
        ),
    ):
        r = client.post("/api/enriquecimento/job/qsa?limit=5")
    assert r.status_code == 200, r.text
    assert r.json()["ok"] is True

    from app.enriquecimento import job as job_cnpj

    job_cnpj.status["running"] = True
    try:
        blocked = client.post("/api/enriquecimento/job/qsa?limit=1")
        assert blocked.status_code == 409
    finally:
        job_cnpj.status["running"] = False

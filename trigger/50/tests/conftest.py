"""Fixtures isoladas — nunca usam data/observatorio.db de desenvolvimento."""

from __future__ import annotations

import hashlib
from pathlib import Path

import pytest
from fastapi.testclient import TestClient


def _cpf_dv(digitos: str, pesos: range) -> str:
    total = sum(int(d) * p for d, p in zip(digitos, pesos, strict=True))
    resto = total % 11
    return "0" if resto < 2 else str(11 - resto)


def cpf_valido_de(seed: str) -> str:
    """Gera CPF válido e estável a partir de um seed (ex.: username)."""
    n = int(hashlib.sha256(seed.encode()).hexdigest()[:8], 16) % (10**9)
    base = f"{n:09d}"
    if base == base[0] * 9:
        base = "123456789"
    d1 = _cpf_dv(base, range(10, 1, -1))
    d2 = _cpf_dv(base + d1, range(11, 1, -1))
    return base + d1 + d2


def perfil_usuario(username: str, **overrides) -> dict:
    """Campos de perfil exigidos no POST /api/auth/usuarios."""
    local = username.replace(".", "_").replace("-", "_")
    body = {
        "nome": f"Nome Completo {username}",
        "email": f"{local}@example.com",
        "telefone": "11987654321",
        "cpf": cpf_valido_de(username),
        "data_nascimento": "1990-05-15",
    }
    body.update(overrides)
    return body


def usuario_create_payload(
    username: str,
    *,
    password: str = "consulta1",
    papel: str = "consulta",
    **overrides,
) -> dict:
    payload = {
        "username": username,
        "password": password,
        "papel": papel,
        **perfil_usuario(username),
    }
    payload.update(overrides)
    return payload


@pytest.fixture()
def client(tmp_path: Path, monkeypatch: pytest.MonkeyPatch):
    db_path = tmp_path / "test.db"
    monkeypatch.setenv("OBSERVATORIO_DB_PATH", str(db_path))
    monkeypatch.setenv("AUTH_DISABLED", "0")
    monkeypatch.setenv("AUTH_MFA_REQUIRED", "false")
    monkeypatch.setenv("COLETA_SCHEDULER", "0")
    monkeypatch.setenv("MAIL_MAILER", "memoria")
    # Isola testes da cadeia HTTP pública (hook pós-coleta fica off).
    monkeypatch.setenv("CNPJ_PUBLICO_POS_COLETA_LIMIT", "0")
    monkeypatch.setenv("CNPJ_PUBLICO_POS_COLETA_MAX_SEC", "0")
    monkeypatch.setenv("CNPJ_PUBLICO_POS_COLETA_ATE_HORA", "06:00")
    monkeypatch.setenv("CNPJ_PUBLICO_POS_COLETA_DESCANSO_SEC", "0")
    monkeypatch.setenv("QSA_CNPJ_JOB_LIMIT", "0")
    monkeypatch.setenv("MERCADO_IA_JOB_LIMIT", "0")
    monkeypatch.delenv("AUTH_BOOTSTRAP_USERNAME", raising=False)
    monkeypatch.delenv("AUTH_BOOTSTRAP_PASSWORD", raising=False)

    import app.config as cfg
    import app.coleta.agendamento as agendamento_mod
    from app.database import configure_engine

    # .env de dev pode ter AUTH_BOOTSTRAP_* — zera no módulo já importado.
    monkeypatch.setattr(cfg, "DB_PATH", db_path)
    monkeypatch.setattr(cfg, "AUTH_BOOTSTRAP_USERNAME", "")
    monkeypatch.setattr(cfg, "AUTH_BOOTSTRAP_PASSWORD", "")
    monkeypatch.setattr(cfg, "CNPJ_PUBLICO_POS_COLETA_LIMIT", 0)
    monkeypatch.setattr(cfg, "CNPJ_PUBLICO_POS_COLETA_MAX_SEC", 0.0)
    monkeypatch.setattr(cfg, "CNPJ_PUBLICO_POS_COLETA_ATE_HORA", "06:00")
    monkeypatch.setattr(cfg, "CNPJ_PUBLICO_POS_COLETA_DESCANSO_SEC", 0.0)
    monkeypatch.setattr(cfg, "CNPJ_PUBLICO_LOTE_INTERVALO_SEC", 0.0)
    monkeypatch.setattr(cfg, "CNPJ_PUBLICO_LOTE_BACKOFF_SEC", 0.0)
    monkeypatch.setattr(cfg, "QSA_CNPJ_JOB_LIMIT", 0)
    monkeypatch.setattr(cfg, "MERCADO_IA_JOB_LIMIT", 0)
    monkeypatch.setattr(cfg, "MERCADO_IA_LOTE_INTERVALO_SEC", 0.0)
    # Scheduler off nos testes (mesmo se .env local tiver COLETA_SCHEDULER=1).
    monkeypatch.setattr(cfg, "COLETA_SCHEDULER", False)
    monkeypatch.setattr(agendamento_mod, "COLETA_SCHEDULER", False)
    # service importa os símbolos por nome no import-time
    import app.auth.service as auth_service

    monkeypatch.setattr(auth_service, "AUTH_BOOTSTRAP_USERNAME", "")
    monkeypatch.setattr(auth_service, "AUTH_BOOTSTRAP_PASSWORD", "")
    configure_engine(db_path)

    from app.auth.rate_limit import login_limiter, mfa_limiter
    from app.main import app

    login_limiter.reset()
    mfa_limiter.reset()

    with TestClient(app) as c:
        yield c


@pytest.fixture()
def db(client):  # noqa: ARG001 — garante init via lifespan do TestClient
    from app.database import SessionLocal

    session = SessionLocal()
    try:
        yield session
    finally:
        session.close()

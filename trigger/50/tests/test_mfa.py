"""MFA TOTP — login legado intacto + challenge / setup / recovery."""

from __future__ import annotations

import uuid

from app.auth.mfa import mfa_ativo, plain_secret
from app.auth.mfa_crypto import reset_mfa_fernet_cache
from app.auth.totp import totp_code, verify_totp
from app.config import AUTH_MFA_PENDING_COOKIE, AUTH_SESSION_COOKIE


def _uid(prefix: str = "mfa") -> str:
    return f"{prefix}_{uuid.uuid4().hex[:10]}"


def _bootstrap_admin(client, username: str, password: str = "admin123"):
    r = client.post(
        "/api/auth/bootstrap",
        json={"username": username, "password": password},
    )
    assert r.status_code == 200, r.text
    return r


def test_totp_gera_e_verifica():
    from app.auth.totp import generate_secret

    secret = generate_secret()
    code = totp_code(secret)
    assert len(code) == 6
    assert verify_totp(secret, code) is True
    assert verify_totp(secret, "000000") is False or code == "000000"


def test_login_sem_mfa_inalterado(client):
    user = _uid("adm")
    _bootstrap_admin(client, user)
    client.post("/api/auth/logout")

    ok = client.post(
        "/api/auth/login",
        json={"username": user, "password": "admin123"},
    )
    assert ok.status_code == 200
    body = ok.json()
    assert body["username"] == user
    assert body.get("mfa_required") is not True
    assert body.get("mfa_enabled") is False
    assert client.cookies.get(AUTH_SESSION_COOKIE)
    assert client.get("/api/auth/me").status_code == 200


def test_mfa_setup_confirm_e_challenge(client, db, monkeypatch):
    monkeypatch.setenv("AUTH_MFA_SECRET", "test-mfa-secret-for-unit-suite-xx")
    reset_mfa_fernet_cache()

    user = _uid("adm")
    _bootstrap_admin(client, user)

    st = client.get("/api/auth/mfa")
    assert st.status_code == 200
    assert st.json()["mfa_enabled"] is False
    assert st.json()["mfa_required"] is False

    setup = client.post("/api/auth/mfa/setup")
    assert setup.status_code == 200, setup.text
    secret = setup.json()["secret"]
    assert setup.json()["otpauth_uri"].startswith("otpauth://totp/")

    from sqlalchemy import select

    from app.database import Usuario

    row = db.scalar(select(Usuario).where(Usuario.username == user))
    assert row is not None
    assert not mfa_ativo(row)
    assert plain_secret(row) == secret

    code = totp_code(secret)
    conf = client.post("/api/auth/mfa/confirm", json={"code": code})
    assert conf.status_code == 200, conf.text
    recovery = conf.json()["recovery_codes"]
    assert len(recovery) == 8
    assert conf.json()["mfa_enabled"] is True

    db.refresh(row)
    assert mfa_ativo(row)

    client.post("/api/auth/logout")
    # Sem cookie de sessão após logout
    assert client.get("/api/auth/me").status_code == 401

    login = client.post(
        "/api/auth/login",
        json={"username": user, "password": "admin123"},
    )
    assert login.status_code == 200
    assert login.json()["mfa_required"] is True
    # Sessão plena ainda não — pending cookie ≠ autenticação
    assert client.get("/api/auth/me").status_code == 401
    assert client.cookies.get(AUTH_MFA_PENDING_COOKIE)

    wrong = "000001"
    if wrong == totp_code(secret):
        wrong = "000002"
    bad = client.post("/api/auth/mfa/challenge", json={"code": wrong})
    assert bad.status_code == 401
    assert client.get("/api/auth/me").status_code == 401

    challenge = client.post(
        "/api/auth/mfa/challenge",
        json={"code": totp_code(secret)},
    )
    assert challenge.status_code == 200, challenge.text
    assert challenge.json()["username"] == user
    assert challenge.json()["mfa_enabled"] is True
    assert client.get("/api/auth/me").status_code == 200


def test_mfa_recovery_code_one_shot(client, db, monkeypatch):
    monkeypatch.setenv("AUTH_MFA_SECRET", "test-mfa-secret-for-recovery-xx")
    reset_mfa_fernet_cache()

    user = _uid("adm")
    _bootstrap_admin(client, user)

    setup = client.post("/api/auth/mfa/setup")
    secret = setup.json()["secret"]
    conf = client.post(
        "/api/auth/mfa/confirm",
        json={"code": totp_code(secret)},
    )
    assert conf.status_code == 200
    recovery = conf.json()["recovery_codes"][0]

    client.post("/api/auth/logout")
    login = client.post(
        "/api/auth/login",
        json={"username": user, "password": "admin123"},
    )
    assert login.json().get("mfa_required") is True

    ok = client.post(
        "/api/auth/mfa/challenge",
        json={"recovery_code": recovery},
    )
    assert ok.status_code == 200, ok.text
    assert client.get("/api/auth/me").status_code == 200

    client.post("/api/auth/logout")
    client.post(
        "/api/auth/login",
        json={"username": user, "password": "admin123"},
    )
    reused = client.post(
        "/api/auth/mfa/challenge",
        json={"recovery_code": recovery},
    )
    assert reused.status_code == 401


def test_mfa_disable_exige_senha_e_codigo(client, monkeypatch):
    monkeypatch.setenv("AUTH_MFA_SECRET", "test-mfa-secret-for-disable-xx")
    reset_mfa_fernet_cache()

    user = _uid("adm")
    _bootstrap_admin(client, user)
    setup = client.post("/api/auth/mfa/setup")
    secret = setup.json()["secret"]
    assert (
        client.post(
            "/api/auth/mfa/confirm",
            json={"code": totp_code(secret)},
        ).status_code
        == 200
    )

    bad = client.post(
        "/api/auth/mfa/disable",
        json={"password": "errada999", "code": totp_code(secret)},
    )
    assert bad.status_code == 401

    ok = client.post(
        "/api/auth/mfa/disable",
        json={"password": "admin123", "code": totp_code(secret)},
    )
    assert ok.status_code == 200, ok.text
    assert ok.json()["mfa_enabled"] is False

    client.post("/api/auth/logout")
    login = client.post(
        "/api/auth/login",
        json={"username": user, "password": "admin123"},
    )
    assert login.status_code == 200
    assert login.json().get("mfa_required") is not True
    assert client.get("/api/auth/me").status_code == 200


def test_mfa_enrollment_obrigatorio_quando_flag(client, monkeypatch):
    monkeypatch.setenv("AUTH_MFA_SECRET", "test-mfa-secret-for-enroll-xx")
    monkeypatch.setenv("AUTH_MFA_REQUIRED", "true")
    reset_mfa_fernet_cache()

    user = _uid("adm")
    # Bootstrap ainda cria sessão (primeiro admin) — flag vale no login seguinte.
    _bootstrap_admin(client, user)
    client.post("/api/auth/logout")

    login = client.post(
        "/api/auth/login",
        json={"username": user, "password": "admin123"},
    )
    assert login.status_code == 200
    assert login.json().get("mfa_enrollment_required") is True
    assert client.get("/api/auth/me").status_code == 401

    setup = client.post("/api/auth/mfa/enroll/setup")
    assert setup.status_code == 200, setup.text
    secret = setup.json()["secret"]

    conf = client.post(
        "/api/auth/mfa/enroll/confirm",
        json={"code": totp_code(secret)},
    )
    assert conf.status_code == 200, conf.text
    assert conf.json()["mfa_enabled"] is True
    assert len(conf.json()["recovery_codes"]) == 8
    assert client.get("/api/auth/me").status_code == 200

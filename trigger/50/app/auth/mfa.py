"""MFA TOTP opt-in — domínio (espelha ADR-019 / BL-039 do sistema 57)."""

from __future__ import annotations

import json
import re
import secrets
from datetime import datetime, timezone

from sqlalchemy.orm import Session

from app.auth.mfa_crypto import criptografar_mfa_secret, descriptografar_mfa_secret
from app.auth.passwords import hash_senha, verificar_senha
from app.auth.totp import generate_secret, otpauth_uri, verify_totp
from app.config import AUTH_MFA_ISSUER
from app.database import Usuario


class MfaError(Exception):
    def __init__(self, message: str, status_code: int = 400):
        super().__init__(message)
        self.message = message
        self.status_code = status_code


def _utcnow() -> datetime:
    return datetime.now(timezone.utc).replace(tzinfo=None)


def mfa_ativo(user: Usuario) -> bool:
    return bool(user.mfa_enabled_at and (user.mfa_secret_cipher or "").strip())


def recovery_restantes(user: Usuario) -> int:
    hashes = _ler_recovery_hashes(user)
    return len(hashes)


def _ler_recovery_hashes(user: Usuario) -> list[str]:
    raw = (user.mfa_recovery_hashes or "").strip()
    if not raw:
        return []
    try:
        data = json.loads(raw)
    except json.JSONDecodeError:
        return []
    if not isinstance(data, list):
        return []
    return [h for h in data if isinstance(h, str) and h]


def _gravar_recovery_hashes(user: Usuario, hashes: list[str]) -> None:
    user.mfa_recovery_hashes = json.dumps(hashes) if hashes else None


def _conta_otpauth(user: Usuario) -> str:
    if (user.email or "").strip():
        return user.email.strip().lower()
    return user.username


def _qr_data_uri(uri: str) -> str | None:
    """QR local (sem API externa). None se segno indisponível."""
    try:
        import segno
    except ImportError:
        import sys
        from pathlib import Path

        vendor = Path(__file__).resolve().parent.parent / "_vendor"
        if not vendor.is_dir():
            return None
        sys.path.insert(0, str(vendor))
        try:
            import segno  # type: ignore
        except ImportError:
            return None
    try:
        qr = segno.make(uri, error="h")
        return qr.svg_data_uri(scale=5, border=2)
    except Exception:
        return None


def plain_secret(user: Usuario) -> str | None:
    return descriptografar_mfa_secret(user.mfa_secret_cipher or "")


def begin_setup(db: Session, user: Usuario) -> dict:
    """Inicia enrollment: grava segredo cifrado sem ativar MFA."""
    if mfa_ativo(user):
        raise MfaError(
            "Authenticator já está ativo. Desative antes de reconfigurar.",
            status_code=409,
        )
    secret = generate_secret()
    user.mfa_secret_cipher = criptografar_mfa_secret(secret)
    user.mfa_enabled_at = None
    user.mfa_recovery_hashes = None
    db.commit()
    db.refresh(user)
    uri = otpauth_uri(secret, _conta_otpauth(user), issuer=AUTH_MFA_ISSUER)
    return {
        "secret": secret,
        "otpauth_uri": uri,
        "issuer": AUTH_MFA_ISSUER,
        "account": _conta_otpauth(user),
        "qr_svg": _qr_data_uri(uri),
    }


def confirm_setup(db: Session, user: Usuario, code: str) -> list[str]:
    """Confirma 1º código e ativa MFA. Devolve recovery codes em claro (só agora)."""
    if mfa_ativo(user):
        raise MfaError("Authenticator já está ativo.", status_code=409)
    secret = plain_secret(user)
    if secret is None or not verify_totp(secret, code):
        raise MfaError(
            "Código inválido. Confira o app Authenticator e tente de novo."
        )
    plain_codes = _gerar_recovery_codes()
    hashes = [hash_senha(_normalizar_recovery(c)) for c in plain_codes]
    user.mfa_enabled_at = _utcnow()
    _gravar_recovery_hashes(user, hashes)
    db.commit()
    db.refresh(user)
    return plain_codes


def verify_login_code(user: Usuario, code: str) -> bool:
    if not mfa_ativo(user):
        return False
    secret = plain_secret(user)
    if secret is None:
        return False
    return verify_totp(secret, code)


def consume_recovery_code(db: Session, user: Usuario, recovery_code: str) -> bool:
    if not mfa_ativo(user):
        return False
    normalized = _normalizar_recovery(recovery_code)
    hashes = _ler_recovery_hashes(user)
    if not normalized or not hashes:
        return False
    for i, hashed in enumerate(hashes):
        if verificar_senha(normalized, hashed):
            restante = hashes[:i] + hashes[i + 1 :]
            _gravar_recovery_hashes(user, restante)
            db.commit()
            db.refresh(user)
            return True
    return False


def disable_mfa(
    db: Session,
    user: Usuario,
    *,
    password: str,
    code: str,
    senha_hash: str,
) -> None:
    if not verificar_senha(password, senha_hash):
        raise MfaError("Senha incorreta.", status_code=401)
    if not verify_login_code(user, code):
        raise MfaError("Código do Authenticator inválido.")
    user.mfa_secret_cipher = None
    user.mfa_enabled_at = None
    user.mfa_recovery_hashes = None
    db.commit()
    db.refresh(user)


def _gerar_recovery_codes(count: int = 8) -> list[str]:
    codes: list[str] = []
    for _ in range(count):
        raw = secrets.token_hex(4).upper()
        codes.append(f"{raw[:4]}-{raw[4:8]}")
    return codes


def _normalizar_recovery(code: str) -> str:
    return re.sub(r"[^A-Za-z0-9]", "", code or "").upper()

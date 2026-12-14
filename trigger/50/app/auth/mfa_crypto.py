"""Criptografia do segredo TOTP em repouso (Fernet dedicado).

Independente de IA_TOKEN_SECRET / .ia_fernet_key — girar a chave de IA
não pode invalidar o Authenticator (ADR-019 adaptado ao Observatório).
"""

from __future__ import annotations

import logging
from functools import lru_cache

from cryptography.fernet import Fernet, InvalidToken

from app.config import AUTH_MFA_SECRET, DATA_DIR

logger = logging.getLogger(__name__)

_SECRET_FILE = DATA_DIR / ".mfa_fernet_key"


def _normalizar_secret(raw: str) -> bytes:
    texto = (raw or "").strip()
    if not texto:
        raise ValueError("Segredo MFA vazio.")
    if len(texto) == 44:
        try:
            Fernet(texto.encode("ascii"))
            return texto.encode("ascii")
        except (ValueError, TypeError):
            pass
    import base64
    import hashlib

    digest = hashlib.pbkdf2_hmac(
        "sha256",
        texto.encode("utf-8"),
        b"observatorio-mfa-totp-v1",
        120_000,
        dklen=32,
    )
    return base64.urlsafe_b64encode(digest)


def _carregar_ou_criar_arquivo() -> bytes:
    DATA_DIR.mkdir(parents=True, exist_ok=True)
    if _SECRET_FILE.is_file():
        raw = _SECRET_FILE.read_text(encoding="utf-8").strip()
        if raw:
            return _normalizar_secret(raw)
    key = Fernet.generate_key()
    _SECRET_FILE.write_text(key.decode("ascii") + "\n", encoding="utf-8")
    try:
        _SECRET_FILE.chmod(0o600)
    except OSError:
        pass
    logger.info("Chave Fernet MFA criada em %s", _SECRET_FILE.name)
    return key


@lru_cache(maxsize=1)
def _fernet() -> Fernet:
    if AUTH_MFA_SECRET:
        return Fernet(_normalizar_secret(AUTH_MFA_SECRET))
    return Fernet(_carregar_ou_criar_arquivo())


def criptografar_mfa_secret(plain: str) -> str:
    texto = (plain or "").strip()
    if not texto:
        raise ValueError("Segredo TOTP vazio.")
    return _fernet().encrypt(texto.encode("utf-8")).decode("ascii")


def descriptografar_mfa_secret(token: str) -> str | None:
    if not token:
        return None
    try:
        return _fernet().decrypt(token.encode("ascii")).decode("utf-8")
    except (InvalidToken, ValueError, TypeError):
        return None


def reset_mfa_fernet_cache() -> None:
    """Útil em testes após alterar o segredo."""
    _fernet.cache_clear()

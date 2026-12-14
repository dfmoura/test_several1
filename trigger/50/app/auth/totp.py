"""TOTP RFC 6238 (HMAC-SHA1, 30s, 6 dígitos) — Google Authenticator e compatíveis.

Sem dependência externa de pacote TOTP (espelha ADR-019 do sistema 57).
"""

from __future__ import annotations

import hashlib
import hmac
import secrets
import struct
import time

_BASE32 = "ABCDEFGHIJKLMNOPQRSTUVWXYZ234567"


def generate_secret(nbytes: int = 20) -> str:
    return _base32_encode(secrets.token_bytes(nbytes))


def otpauth_uri(
    secret_base32: str,
    account: str,
    *,
    issuer: str = "OSB Observatorio",
) -> str:
    """Key URI para apps Authenticator.

    O label usa ':' literal entre issuer e conta (não %3A) — apps rejeitam %3A.
    """
    from urllib.parse import quote

    label = f"{quote(issuer)}:{quote(account)}"
    query = f"secret={quote(secret_base32)}&issuer={quote(issuer)}"
    return f"otpauth://totp/{label}?{query}"


def totp_code(secret_base32: str, timestamp: int | None = None) -> str:
    ts = int(time.time() if timestamp is None else timestamp)
    counter = ts // 30
    secret = _base32_decode(secret_base32)
    msg = struct.pack(">Q", counter)
    digest = hmac.new(secret, msg, hashlib.sha1).digest()
    offset = digest[-1] & 0x0F
    truncated = (
        ((digest[offset] & 0x7F) << 24)
        | ((digest[offset + 1] & 0xFF) << 16)
        | ((digest[offset + 2] & 0xFF) << 8)
        | (digest[offset + 3] & 0xFF)
    )
    return f"{truncated % 1_000_000:06d}"


def verify_totp(secret_base32: str, code: str, *, window: int = 1) -> bool:
    cleaned = "".join((code or "").split())
    if not cleaned.isdigit() or len(cleaned) != 6:
        return False
    now = int(time.time())
    for i in range(-window, window + 1):
        candidate = totp_code(secret_base32, now + (i * 30))
        if hmac.compare_digest(candidate, cleaned):
            return True
    return False


def _base32_encode(data: bytes) -> str:
    bits = "".join(f"{b:08b}" for b in data)
    out: list[str] = []
    for i in range(0, len(bits), 5):
        chunk = bits[i : i + 5]
        if len(chunk) < 5:
            chunk = chunk.ljust(5, "0")
        out.append(_BASE32[int(chunk, 2)])
    return "".join(out)


def _base32_decode(secret: str) -> bytes:
    cleaned = (secret or "").strip().upper().replace(" ", "").rstrip("=")
    bits = ""
    for ch in cleaned:
        idx = _BASE32.find(ch)
        if idx < 0:
            raise ValueError("Segredo TOTP inválido.")
        bits += f"{idx:05b}"
    # Descarta bits incompletos do padding
    bytelike = bits[: len(bits) - (len(bits) % 8)]
    return bytes(int(bytelike[i : i + 8], 2) for i in range(0, len(bytelike), 8))

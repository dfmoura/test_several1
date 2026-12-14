"""Hash e verificação de senhas (bcrypt)."""

from __future__ import annotations

import secrets

import bcrypt

_MAX_SENHA_BYTES = 72
# Sem I/l/1/O/0 — legível em e-mail e suporte.
_ALFABETO_TEMP = "ABCDEFGHJKLMNPQRSTUVWXYZabcdefghijkmnopqrstuvwxyz23456789"


def _senha_bytes(senha: str) -> bytes:
    raw = senha.encode("utf-8")
    if len(raw) > _MAX_SENHA_BYTES:
        raise ValueError("Senha muito longa (máximo 72 bytes).")
    return raw


def hash_senha(senha: str) -> str:
    if not senha or len(senha) < 6:
        raise ValueError("Senha deve ter ao menos 6 caracteres.")
    digest = bcrypt.hashpw(_senha_bytes(senha), bcrypt.gensalt(rounds=12))
    return digest.decode("ascii")


def verificar_senha(senha: str, senha_hash: str) -> bool:
    if not senha or not senha_hash:
        return False
    try:
        return bcrypt.checkpw(_senha_bytes(senha), senha_hash.encode("ascii"))
    except (ValueError, TypeError):
        return False


def gerar_senha_temporaria(tamanho: int = 12) -> str:
    """Senha aleatória para redefinição com envio por e-mail."""
    n = max(8, min(int(tamanho), 64))
    return "".join(secrets.choice(_ALFABETO_TEMP) for _ in range(n))

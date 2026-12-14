"""Configuração de e-mail lida em tempo de execução.

Segredos ficam só no ambiente. O remetente padrão é o da instalação.
"""

from __future__ import annotations

import os

FROM_ADDRESS_PADRAO = "diogo.moura@triggerti.com"
FROM_NAME_PADRAO = "Observatório Social Brasil"
PUBLIC_ACCESS_URL_PADRAO = "https://licitacoes.osbrasiluberlandia.org/"


def _env(chave: str, padrao: str = "") -> str:
    return (os.environ.get(chave) or padrao).strip()


def mailer() -> str:
    valor = _env("MAIL_MAILER", "smtp").lower()
    if valor in {"smtp", "log", "memoria"}:
        return valor
    return "smtp"


def host() -> str:
    return _env("MAIL_HOST", "smtp.gmail.com")


def port() -> int:
    try:
        return int(_env("MAIL_PORT", "587") or "587")
    except ValueError:
        return 587


def username() -> str:
    return _env("MAIL_USERNAME")


def password() -> str:
    # Senhas de aplicativo do Gmail costumam ser anotadas com espaços.
    return _env("MAIL_PASSWORD").replace(" ", "")


def from_address() -> str:
    return _env("MAIL_FROM_ADDRESS", FROM_ADDRESS_PADRAO) or FROM_ADDRESS_PADRAO


def from_name() -> str:
    return _env("MAIL_FROM_NAME", FROM_NAME_PADRAO) or FROM_NAME_PADRAO


def starttls() -> bool:
    return _env("MAIL_STARTTLS", "1").lower() in {"1", "true", "yes", "on"}


def timeout_sec() -> float:
    try:
        return float(_env("MAIL_TIMEOUT_SEC", "20") or "20")
    except ValueError:
        return 20.0


def smtp_pronto() -> bool:
    return bool(host() and username() and password() and from_address())


def public_access_url() -> str:
    """Endereço que o destinatário usa para entrar no sistema."""
    valor = _env("APP_PUBLIC_URL", PUBLIC_ACCESS_URL_PADRAO) or PUBLIC_ACCESS_URL_PADRAO
    return valor.rstrip("/") + "/"

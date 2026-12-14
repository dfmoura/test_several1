"""Motor único de envio. Falha de e-mail não deve derrubar a operação chamadora."""

from __future__ import annotations

import logging
import re
import smtplib
import ssl
from dataclasses import dataclass, field
from email.message import EmailMessage
from email.utils import formataddr, parseaddr

from app.mail import config

logger = logging.getLogger("app.mail")

_EMAIL_RE = re.compile(r"^[a-z0-9._%+\-]+@[a-z0-9.\-]+\.[a-z]{2,}$")

# Caixa em memória para testes e para o mailer ``memoria``.
CAIXA_MEMORIA: list[dict] = []


@dataclass
class ResultadoEnvio:
    enviado: bool
    destino: str | None
    motivo: str | None
    assunto: str | None = None
    remetente: str | None = None
    extras: dict = field(default_factory=dict)

    def como_dict(self) -> dict:
        return {
            "enviado": self.enviado,
            "destino": self.destino,
            "motivo": self.motivo,
            "assunto": self.assunto,
            "remetente": self.remetente,
        }


def email_valido(valor: str | None) -> str | None:
    email = (valor or "").strip().lower()
    if not email or len(email) > 254 or not _EMAIL_RE.fullmatch(email):
        return None
    return email


def status_envio() -> dict:
    """Estado operacional sem expor senha nem usuário completo."""
    modo = config.mailer()
    pronto = modo in {"log", "memoria"} or (modo == "smtp" and config.smtp_pronto())
    return {
        "mailer": modo,
        "pronto": pronto,
        "smtp_pronto": config.smtp_pronto(),
        "remetente": config.from_address(),
        "remetente_nome": config.from_name(),
        "host": config.host() if modo == "smtp" else None,
        "porta": config.port() if modo == "smtp" else None,
    }


def _montar_mensagem(
    *,
    destino: str,
    assunto: str,
    texto: str,
    html: str | None,
    reply_to: str | None,
) -> EmailMessage:
    msg = EmailMessage()
    msg["Subject"] = assunto
    msg["From"] = formataddr((config.from_name(), config.from_address()))
    msg["To"] = destino
    if reply_to:
        msg["Reply-To"] = reply_to
    msg.set_content(texto)
    if html:
        msg.add_alternative(html, subtype="html")
    return msg


def _enviar_smtp(msg: EmailMessage) -> None:
    contexto = ssl.create_default_context()
    with smtplib.SMTP(config.host(), config.port(), timeout=config.timeout_sec()) as smtp:
        smtp.ehlo()
        if config.starttls():
            smtp.starttls(context=contexto)
            smtp.ehlo()
        if config.username():
            smtp.login(config.username(), config.password())
        smtp.send_message(msg)


def enviar_email(
    *,
    destino: str,
    assunto: str,
    texto: str,
    html: str | None = None,
    reply_to: str | None = None,
) -> ResultadoEnvio:
    """Envia um e-mail pelo motor da instalação.

    Retorna sempre um resultado. Não levanta exceção de transporte para o chamador.
    """
    dest = email_valido(destino)
    assunto_limpo = " ".join((assunto or "").split())
    corpo = (texto or "").strip()
    remetente = config.from_address()

    if dest is None:
        return ResultadoEnvio(False, None, "destino_invalido", assunto_limpo or None, remetente)
    if not assunto_limpo:
        return ResultadoEnvio(False, dest, "assunto_vazio", None, remetente)
    if not corpo:
        return ResultadoEnvio(False, dest, "corpo_vazio", assunto_limpo, remetente)

    reply = email_valido(reply_to) if reply_to else None
    if reply_to and reply is None:
        return ResultadoEnvio(False, dest, "reply_to_invalido", assunto_limpo, remetente)

    msg = _montar_mensagem(
        destino=dest,
        assunto=assunto_limpo,
        texto=corpo,
        html=(html or "").strip() or None,
        reply_to=reply,
    )
    modo = config.mailer()

    try:
        if modo == "memoria":
            CAIXA_MEMORIA.append(
                {
                    "destino": dest,
                    "assunto": assunto_limpo,
                    "texto": corpo,
                    "html": html,
                    "remetente": remetente,
                    "reply_to": reply,
                }
            )
        elif modo == "log":
            logger.info("mail.log destino=%s assunto=%s remetente=%s", dest, assunto_limpo, remetente)
        else:
            if not config.smtp_pronto():
                return ResultadoEnvio(False, dest, "smtp_nao_configurado", assunto_limpo, remetente)
            _enviar_smtp(msg)
    except Exception as exc:  # noqa: BLE001 — falha de envio vira resultado
        logger.warning("mail.falha destino=%s assunto=%s erro=%s", dest, assunto_limpo, exc)
        return ResultadoEnvio(False, dest, "falha_envio", assunto_limpo, remetente)

    return ResultadoEnvio(True, dest, None, assunto_limpo, remetente)


def remetente_exibido() -> str:
    nome, endereco = parseaddr(formataddr((config.from_name(), config.from_address())))
    return formataddr((nome, endereco))

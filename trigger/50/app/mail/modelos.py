"""Catálogo de modelos. Novas frentes registram o próprio modelo aqui."""

from __future__ import annotations

from collections.abc import Callable
from html import escape

from app.mail import config as mail_config
from app.mail.envio import ResultadoEnvio, enviar_email

Modelo = Callable[[dict], tuple[str, str, str | None]]

_MODELOS: dict[str, Modelo] = {}


def registrar_modelo(nome: str, montar: Modelo) -> None:
    chave = (nome or "").strip().lower()
    if not chave:
        raise ValueError("Nome do modelo de e-mail é obrigatório.")
    _MODELOS[chave] = montar


def _texto_html(texto: str) -> str:
    paragrafos = [escape(linha) for linha in texto.splitlines()]
    corpo = "<br>\n".join(paragrafos) if paragrafos else ""
    return (
        "<div style=\"font-family:Arial,sans-serif;font-size:14px;color:#1f2933\">"
        f"{corpo}"
        "</div>"
    )


def _modelo_teste(ctx: dict) -> tuple[str, str, str | None]:
    detalhe = str(ctx.get("detalhe") or "Verificação do envio de e-mail.").strip()
    assunto = "Observatório Social Brasil — teste de envio"
    texto = (
        "Este é um teste do envio de e-mail do Observatório Social Brasil.\n\n"
        f"{detalhe}\n\n"
        "Se você recebeu esta mensagem, o remetente da instalação está operacional."
    )
    return assunto, texto, _texto_html(texto)


def _modelo_aviso(ctx: dict) -> tuple[str, str, str | None]:
    assunto = str(ctx.get("assunto") or "Observatório Social Brasil").strip()
    texto = str(ctx.get("texto") or "").strip()
    html = ctx.get("html")
    return assunto, texto, str(html) if html else _texto_html(texto)


def _modelo_acesso_senha_definida(ctx: dict) -> tuple[str, str, str | None]:
    """Credencial só pode ser enviada quando o sistema acabou de defini-la.

    A senha atual não é recuperável: o cadastro guarda apenas o hash.
    O destinatário não altera e-mail nem senha sozinho — o texto não pede isso.
    """
    nome = str(ctx.get("nome") or ctx.get("username") or "usuário").strip()
    username = str(ctx.get("username") or "").strip()
    senha = str(ctx.get("senha") or "").strip()
    if not username or not senha:
        raise ValueError("Modelo de acesso exige usuário e senha recém-definida.")
    acesso = mail_config.public_access_url()
    assunto = (
        "Sistema de análise de compras públicas (base PNCP) — dados de acesso"
    )
    texto = (
        f"Olá, {nome}.\n\n"
        "Sua conta no sistema de análise de compras públicas (base PNCP) "
        "do Observatório Social Brasil foi disponibilizada. "
        "Acesse pelo endereço abaixo e entre com os dados indicados:\n\n"
        f"{acesso}\n"
        f"Usuário: {username}\n"
        f"Senha: {senha}\n\n"
        "Guarde estas informações em local seguro e não as compartilhe. "
        "Se você não esperava esta mensagem, fale com o administrador da sua unidade.\n\n"
        "Atenciosamente,\n"
        "Observatório Social Brasil"
    )
    return assunto, texto, _texto_html(texto)


registrar_modelo("teste", _modelo_teste)
registrar_modelo("aviso", _modelo_aviso)
registrar_modelo("acesso_senha_definida", _modelo_acesso_senha_definida)


def enviar_modelo(
    nome: str,
    destino: str,
    contexto: dict | None = None,
    *,
    reply_to: str | None = None,
) -> ResultadoEnvio:
    chave = (nome or "").strip().lower()
    montar = _MODELOS.get(chave)
    if montar is None:
        return ResultadoEnvio(False, destino, "modelo_desconhecido")
    try:
        assunto, texto, html = montar(contexto or {})
    except ValueError:
        return ResultadoEnvio(False, destino, "modelo_incompleto")
    return enviar_email(
        destino=destino,
        assunto=assunto,
        texto=texto,
        html=html,
        reply_to=reply_to,
    )

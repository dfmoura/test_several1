"""Notificação de acesso recém-definido (senha em memória → modelo de e-mail).

A senha persistida é só hash: este módulo só dispara quando o chamador
ainda tem a senha em claro neste request. Falha de e-mail não propaga.
"""

from __future__ import annotations

from app.database import Usuario
from app.mail.modelos import enviar_modelo


def notificar_acesso_senha_definida(user: Usuario, senha_plana: str) -> dict:
    """Envia ``acesso_senha_definida`` para o e-mail do usuário.

    Retorna um dicionário seguro para a API (sem a senha).
    """
    destino = (user.email or "").strip() or None
    if not destino:
        return {
            "solicitado": True,
            "enviado": False,
            "destino": None,
            "motivo": "email_ausente",
        }
    if not user.ativo:
        return {
            "solicitado": True,
            "enviado": False,
            "destino": destino,
            "motivo": "conta_inativa",
        }
    senha = (senha_plana or "").strip()
    if not senha:
        return {
            "solicitado": True,
            "enviado": False,
            "destino": destino,
            "motivo": "senha_ausente",
        }

    resultado = enviar_modelo(
        "acesso_senha_definida",
        destino,
        {
            "nome": (user.nome or user.username or "").strip(),
            "username": user.username,
            "senha": senha,
        },
    )
    return {
        "solicitado": True,
        "enviado": bool(resultado.enviado),
        "destino": resultado.destino or destino,
        "motivo": resultado.motivo,
    }

"""Envio de e-mail da instalação.

O transporte fica centralizado. Cada frente futura (acesso, alertas, etc.)
monta assunto e corpo e chama ``enviar_email`` ou ``enviar_modelo``.
"""

from app.mail.envio import ResultadoEnvio, enviar_email, status_envio
from app.mail.modelos import enviar_modelo, registrar_modelo

__all__ = [
    "ResultadoEnvio",
    "enviar_email",
    "enviar_modelo",
    "registrar_modelo",
    "status_envio",
]

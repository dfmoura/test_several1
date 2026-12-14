"""Motor de e-mail: modelos, validação e disparo administrativo."""

from __future__ import annotations

import uuid

from app.mail.envio import CAIXA_MEMORIA, enviar_email
from app.mail.modelos import enviar_modelo


def _uid(prefix: str = "u") -> str:
    return f"{prefix}_{uuid.uuid4().hex[:10]}"


def test_enviar_email_memoria_registra_remetente_padrao(monkeypatch):
    monkeypatch.setenv("MAIL_MAILER", "memoria")
    monkeypatch.setenv("MAIL_FROM_ADDRESS", "diogo.moura@triggerti.com")
    CAIXA_MEMORIA.clear()
    resultado = enviar_email(
        destino="Destino@Example.com",
        assunto="Aviso simples",
        texto="Mensagem de teste.",
    )
    assert resultado.enviado is True
    assert resultado.destino == "destino@example.com"
    assert resultado.remetente == "diogo.moura@triggerti.com"
    assert CAIXA_MEMORIA[-1]["assunto"] == "Aviso simples"


def test_enviar_email_recusa_destino_invalido(monkeypatch):
    monkeypatch.setenv("MAIL_MAILER", "memoria")
    resultado = enviar_email(destino="sem-arroba", assunto="Aviso", texto="Corpo")
    assert resultado.enviado is False
    assert resultado.motivo == "destino_invalido"


def test_modelo_acesso_exige_senha_recém_definida(monkeypatch):
    monkeypatch.setenv("MAIL_MAILER", "memoria")
    CAIXA_MEMORIA.clear()
    falha = enviar_modelo("acesso_senha_definida", "pessoa@example.com", {"username": "ana"})
    assert falha.enviado is False
    assert falha.motivo == "modelo_incompleto"

    ok = enviar_modelo(
        "acesso_senha_definida",
        "pessoa@example.com",
        {"username": "ana.souza", "nome": "Ana Souza", "senha": "temporaria"},
    )
    assert ok.enviado is True
    mensagem = CAIXA_MEMORIA[-1]
    texto = mensagem["texto"]
    html = mensagem.get("html") or ""
    assert mensagem["assunto"] == (
        "Sistema de análise de compras públicas (base PNCP) — dados de acesso"
    )
    assert "Usuário: ana.souza" in texto
    assert "Senha: temporaria" in texto
    assert "Ana Souza" in texto
    assert "disponibilizada" in texto
    assert "sistema de análise de compras públicas (base PNCP)" in texto
    assert "https://licitacoes.osbrasiluberlandia.org/" in texto
    assert "https://licitacoes.osbrasiluberlandia.org/" in html
    assert "Atenciosamente" in texto
    assert "ana.souza" in html
    assert "temporaria" in html
    baixo = (texto + html).lower()
    assert "altere" not in baixo
    assert "troque" not in baixo
    assert "trocar" not in baixo
    assert "alterar o e-mail" not in baixo
    assert "alterar a senha" not in baixo


def test_status_e_teste_exigem_admin(client):
    admin = _uid("adm")
    assert (
        client.post(
            "/api/auth/bootstrap",
            json={"username": admin, "password": "admin123"},
        ).status_code
        == 200
    )
    status = client.get("/api/mail/status")
    assert status.status_code == 200
    body = status.json()
    assert body["remetente"] == "diogo.moura@triggerti.com"
    assert "password" not in body
    assert "MAIL_PASSWORD" not in str(body)

    CAIXA_MEMORIA.clear()
    enviado = client.post("/api/mail/teste", json={"destino": "destino@example.com"})
    assert enviado.status_code == 200, enviado.text
    assert enviado.json()["enviado"] is True
    assert enviado.json()["destino"] == "destino@example.com"

    client.post("/api/auth/logout")
    assert client.get("/api/mail/status").status_code == 401

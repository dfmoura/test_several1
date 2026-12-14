"""Auth, bootstrap, sessão e proteção de API — Fase 0."""

from __future__ import annotations

import uuid

from app.auth.passwords import gerar_senha_temporaria, hash_senha, verificar_senha
from app.mail.envio import CAIXA_MEMORIA
from tests.conftest import cpf_valido_de, usuario_create_payload


def _uid(prefix: str = "u") -> str:
    return f"{prefix}_{uuid.uuid4().hex[:10]}"


def test_hash_senha_nao_armazena_texto_plano():
    senha = "segredo123"
    h = hash_senha(senha)
    assert h != senha
    assert h.startswith("$2")
    assert verificar_senha(senha, h) is True
    assert verificar_senha("outra", h) is False


def test_cookie_secure_auto_respeita_scheme(monkeypatch):
    import app.config as cfg

    monkeypatch.setattr(cfg, "AUTH_COOKIE_SECURE", "auto")
    assert cfg.cookie_secure_for_request("https") is True
    assert cfg.cookie_secure_for_request("http") is False
    monkeypatch.setattr(cfg, "AUTH_COOKIE_SECURE", "1")
    assert cfg.cookie_secure_for_request("http") is True
    monkeypatch.setattr(cfg, "AUTH_COOKIE_SECURE", "0")
    assert cfg.cookie_secure_for_request("https") is False


def test_rota_protegida_sem_login(client):
    r = client.get("/api/auth/me")
    assert r.status_code == 401
    assert client.get("/api/health").status_code == 200


def test_bootstrap_cria_admin_e_bloqueia_segundo(client):
    st = client.get("/api/auth/bootstrap-status")
    assert st.status_code == 200
    assert st.json()["precisa_bootstrap"] is True

    user = _uid("admin")
    r = client.post(
        "/api/auth/bootstrap",
        json={"username": user, "password": "admin123"},
    )
    assert r.status_code == 200
    body = r.json()
    assert body["papel"] == "admin"
    assert body["username"] == user

    me = client.get("/api/auth/me")
    assert me.status_code == 200
    assert me.json()["username"] == user

    r2 = client.post(
        "/api/auth/bootstrap",
        json={"username": _uid("admin2"), "password": "admin123"},
    )
    assert r2.status_code == 409


def test_login_logout_ciclo(client):
    user = _uid("admin")
    assert (
        client.post(
            "/api/auth/bootstrap",
            json={"username": user, "password": "admin123"},
        ).status_code
        == 200
    )
    client.post("/api/auth/logout")

    bad = client.post(
        "/api/auth/login",
        json={"username": user, "password": "errada999"},
    )
    assert bad.status_code == 401

    ok = client.post(
        "/api/auth/login",
        json={"username": user, "password": "admin123"},
    )
    assert ok.status_code == 200
    assert client.get("/api/auth/me").status_code == 200

    # Segunda sessão sem takeover → 409
    other = client.post(
        "/api/auth/login",
        json={"username": user, "password": "admin123"},
    )
    # Mesmo cookie renova; limpa cookie para simular outro cliente
    client.cookies.clear()
    other = client.post(
        "/api/auth/login",
        json={"username": user, "password": "admin123"},
    )
    assert other.status_code == 409

    takeover = client.post(
        "/api/auth/login",
        json={
            "username": user,
            "password": "admin123",
            "encerrar_sessao_anterior": True,
        },
    )
    assert takeover.status_code == 200


def test_admin_cria_consulta(client):
    admin = _uid("adm")
    assert (
        client.post(
            "/api/auth/bootstrap",
            json={"username": admin, "password": "admin123"},
        ).status_code
        == 200
    )
    consulta = _uid("cons")
    r = client.post(
        "/api/auth/usuarios",
        json=usuario_create_payload(consulta),
    )
    assert r.status_code == 201
    body = r.json()
    assert body["papel"] == "consulta"
    assert body["nome"]
    assert body["email"]
    assert body["cpf"] == cpf_valido_de(consulta)
    assert body["telefone"] == "11987654321"
    assert body["data_nascimento"] == "1990-05-15"

    lista = client.get("/api/auth/usuarios")
    assert lista.status_code == 200
    nomes = {u["username"] for u in lista.json()}
    assert admin in nomes and consulta in nomes


def test_permissoes_paginas_admin_vs_consulta(client):
    """Admin vê menu completo; consulta só Análise (sem Alertas)."""
    admin = _uid("adm")
    assert (
        client.post(
            "/api/auth/bootstrap",
            json={"username": admin, "password": "admin123"},
        ).status_code
        == 200
    )
    me_adm = client.get("/api/auth/me").json()
    pag_adm = me_adm["permissoes"]["paginas"]
    assert me_adm["permissoes"]["admin"] is True
    assert pag_adm["inicio"] is True
    assert pag_adm["alertas"] is True
    assert pag_adm["coleta"] is True
    assert pag_adm["usuarios"] is True
    assert pag_adm["backlog"] is True

    consulta = _uid("cons")
    assert (
        client.post(
            "/api/auth/usuarios",
            json=usuario_create_payload(consulta),
        ).status_code
        == 201
    )
    client.post("/api/auth/logout", json={})
    assert (
        client.post(
            "/api/auth/login",
            json={"username": consulta, "password": "consulta1"},
        ).status_code
        == 200
    )
    me_c = client.get("/api/auth/me").json()
    pag = me_c["permissoes"]["paginas"]
    assert me_c["permissoes"]["admin"] is False
    assert pag["inicio"] is True
    assert pag["compras"] is True
    assert pag["propostas"] is True
    assert pag["vencedores"] is True
    assert pag["alertas"] is False
    assert pag["coleta"] is False
    assert pag["enriquecimento"] is False
    assert pag["operacao"] is False
    assert pag["organizacao"] is False
    assert pag["territorio"] is False
    assert pag["configuracao"] is False
    assert pag["usuarios"] is False
    assert pag["backlog"] is False

    assert client.get("/api/alertas/regras").status_code == 403
    assert client.get("/api/coleta/plano").status_code == 403
    assert client.get("/api/ops/info").status_code == 403
    # Análise permanece acessível (não 403 por papel)
    ind = client.get("/api/consultas/indicadores")
    assert ind.status_code != 403


def test_admin_edita_desativa_e_libera_sessao_usuario(client):
    """PATCH papel/ativo/senha + liberar sessão — sem exclusão hard (protege último admin)."""
    admin = _uid("adm")
    assert (
        client.post(
            "/api/auth/bootstrap",
            json={"username": admin, "password": "admin123"},
        ).status_code
        == 200
    )
    me = client.get("/api/auth/me").json()
    admin_id = me["id"]

    consulta = _uid("cons")
    criado = client.post(
        "/api/auth/usuarios",
        json=usuario_create_payload(consulta),
    )
    assert criado.status_code == 201
    uid = criado.json()["id"]

    # promoção a admin bloqueada pelo teto (máx. 1)
    teto = client.patch(
        f"/api/auth/usuarios/{uid}",
        json={"papel": "admin"},
    )
    assert teto.status_code == 409

    # redefinir senha mantém papel consulta
    patched = client.patch(
        f"/api/auth/usuarios/{uid}",
        json={"password": "consulta2"},
    )
    assert patched.status_code == 200, patched.text
    assert patched.json()["papel"] == "consulta"
    assert patched.json()["ativo"] is True

    # único admin ativo não pode ser desativado
    bloqueado = client.patch(
        f"/api/auth/usuarios/{admin_id}",
        json={"ativo": False},
    )
    assert bloqueado.status_code == 409

    soft = client.patch(
        f"/api/auth/usuarios/{uid}",
        json={"ativo": False},
    )
    assert soft.status_code == 200
    assert soft.json()["ativo"] is False

    reativado = client.patch(
        f"/api/auth/usuarios/{uid}",
        json={"ativo": True},
    )
    assert reativado.status_code == 200
    assert reativado.json()["ativo"] is True

    # sessão ativa do consulta em "outro cliente"; admin retoma com takeover
    client.cookies.clear()
    assert (
        client.post(
            "/api/auth/login",
            json={"username": consulta, "password": "consulta2"},
        ).status_code
        == 200
    )
    client.cookies.clear()
    assert (
        client.post(
            "/api/auth/login",
            json={
                "username": admin,
                "password": "admin123",
                "encerrar_sessao_anterior": True,
            },
        ).status_code
        == 200
    )
    liberar = client.post(f"/api/auth/usuarios/{uid}/liberar-sessao")
    assert liberar.status_code == 200
    assert liberar.json()["ok"] is True
    assert liberar.json()["sessoes_encerradas"] >= 1


def test_cadastro_usuario_exige_perfil_e_rejeita_cpf_email_duplicados(client):
    admin = _uid("adm")
    assert (
        client.post(
            "/api/auth/bootstrap",
            json={"username": admin, "password": "admin123"},
        ).status_code
        == 200
    )

    incompleto = client.post(
        "/api/auth/usuarios",
        json={"username": _uid("sem"), "password": "consulta1", "papel": "consulta"},
    )
    assert incompleto.status_code == 422

    u1 = _uid("p1")
    ok = client.post("/api/auth/usuarios", json=usuario_create_payload(u1))
    assert ok.status_code == 201, ok.text

    cpf_ruim = client.post(
        "/api/auth/usuarios",
        json=usuario_create_payload(_uid("p2"), cpf="11111111111"),
    )
    assert cpf_ruim.status_code == 400

    dup_email = client.post(
        "/api/auth/usuarios",
        json=usuario_create_payload(
            _uid("p3"),
            email=ok.json()["email"],
        ),
    )
    assert dup_email.status_code == 409

    dup_cpf = client.post(
        "/api/auth/usuarios",
        json=usuario_create_payload(
            _uid("p4"),
            cpf=ok.json()["cpf"],
        ),
    )
    assert dup_cpf.status_code == 409

    patch = client.patch(
        f"/api/auth/usuarios/{ok.json()['id']}",
        json={"nome": "Nome Atualizado Completo", "telefone": "2133334444"},
    )
    assert patch.status_code == 200, patch.text
    assert patch.json()["nome"] == "Nome Atualizado Completo"
    assert patch.json()["telefone"] == "2133334444"


def test_edicao_usuario_salva_perfil_e_recusa_cpf_invalido(client):
    """PATCH de perfil grava CPF/nascimento; CPF inválido não altera o cadastro."""
    admin = _uid("adm")
    assert (
        client.post(
            "/api/auth/bootstrap",
            json={"username": admin, "password": "admin123"},
        ).status_code
        == 200
    )
    username = _uid("edit")
    criado = client.post("/api/auth/usuarios", json=usuario_create_payload(username))
    assert criado.status_code == 201, criado.text
    uid = criado.json()["id"]
    novo_cpf = cpf_valido_de(username + "-novo")

    invalido = client.patch(
        f"/api/auth/usuarios/{uid}",
        json={
            "nome": "Nome Que Nao Deve Gravar",
            "cpf": "12312151515",
            "data_nascimento": "1981-01-01",
            "email": criado.json()["email"],
            "telefone": "4199886946",
        },
    )
    assert invalido.status_code == 400
    assert invalido.json()["detail"] == "CPF inválido."

    lista = client.get("/api/auth/usuarios").json()
    atual = next(u for u in lista if u["id"] == uid)
    assert atual["nome"] == criado.json()["nome"]
    assert atual["cpf"] == criado.json()["cpf"]
    assert atual["data_nascimento"] == criado.json()["data_nascimento"]

    salvo = client.patch(
        f"/api/auth/usuarios/{uid}",
        json={
            "nome": "Nome Perfil Atualizado",
            "cpf": novo_cpf,
            "data_nascimento": "1981-01-01",
            "email": criado.json()["email"],
            "telefone": "4199886946",
        },
    )
    assert salvo.status_code == 200, salvo.text
    assert salvo.json()["nome"] == "Nome Perfil Atualizado"
    assert salvo.json()["cpf"] == novo_cpf
    assert salvo.json()["data_nascimento"] == "1981-01-01"
    assert salvo.json()["telefone"] == "4199886946"


def test_gerar_senha_temporaria_atende_minimo():
    senha = gerar_senha_temporaria()
    assert len(senha) >= 8
    assert hash_senha(senha).startswith("$2")


def test_criar_usuario_com_enviar_acesso_dispara_email(client):
    admin = _uid("adm")
    assert (
        client.post(
            "/api/auth/bootstrap",
            json={"username": admin, "password": "admin123"},
        ).status_code
        == 200
    )
    consulta = _uid("mail")
    CAIXA_MEMORIA.clear()
    payload = usuario_create_payload(consulta, password="senhaIni1", enviar_acesso=True)
    criado = client.post("/api/auth/usuarios", json=payload)
    assert criado.status_code == 201, criado.text
    envio = criado.json()["envio_acesso"]
    assert envio["solicitado"] is True
    assert envio["enviado"] is True
    assert envio["destino"] == payload["email"].lower()
    assert consulta in CAIXA_MEMORIA[-1]["texto"]
    assert "senhaIni1" in CAIXA_MEMORIA[-1]["texto"]
    # senha nunca volta no JSON da API
    assert "senhaIni1" not in criado.text


def test_criar_usuario_sem_enviar_acesso_nao_dispara_email(client):
    admin = _uid("adm")
    assert (
        client.post(
            "/api/auth/bootstrap",
            json={"username": admin, "password": "admin123"},
        ).status_code
        == 200
    )
    CAIXA_MEMORIA.clear()
    criado = client.post(
        "/api/auth/usuarios",
        json=usuario_create_payload(_uid("quiet"), enviar_acesso=False),
    )
    assert criado.status_code == 201
    assert criado.json().get("envio_acesso") is None
    assert CAIXA_MEMORIA == []


def test_patch_enviar_acesso_exige_nova_senha(client):
    admin = _uid("adm")
    assert (
        client.post(
            "/api/auth/bootstrap",
            json={"username": admin, "password": "admin123"},
        ).status_code
        == 200
    )
    uid = client.post(
        "/api/auth/usuarios",
        json=usuario_create_payload(_uid("need")),
    ).json()["id"]
    sem = client.patch(
        f"/api/auth/usuarios/{uid}",
        json={"enviar_acesso": True},
    )
    assert sem.status_code == 400

    CAIXA_MEMORIA.clear()
    ok = client.patch(
        f"/api/auth/usuarios/{uid}",
        json={"password": "novaSenha9", "enviar_acesso": True},
    )
    assert ok.status_code == 200, ok.text
    assert ok.json()["envio_acesso"]["enviado"] is True
    assert "novaSenha9" in CAIXA_MEMORIA[-1]["texto"]


def test_enviar_acesso_redefine_senha_e_permite_login(client):
    admin = _uid("adm")
    assert (
        client.post(
            "/api/auth/bootstrap",
            json={"username": admin, "password": "admin123"},
        ).status_code
        == 200
    )
    consulta = _uid("reset")
    criado = client.post(
        "/api/auth/usuarios",
        json=usuario_create_payload(consulta, password="antiga99"),
    )
    assert criado.status_code == 201
    uid = criado.json()["id"]
    email = criado.json()["email"]

    CAIXA_MEMORIA.clear()
    env = client.post(f"/api/auth/usuarios/{uid}/enviar-acesso")
    assert env.status_code == 200, env.text
    body = env.json()
    assert body["ok"] is True
    assert body["username"] == consulta
    assert body["envio_acesso"]["enviado"] is True
    assert body["envio_acesso"]["destino"] == email
    assert "senha" not in body
    assert "password" not in body

    texto = CAIXA_MEMORIA[-1]["texto"]
    assert consulta in texto
    # extrai a senha do corpo do e-mail (linha "Senha: …")
    senha_linha = next(line for line in texto.splitlines() if line.startswith("Senha: "))
    senha_nova = senha_linha.split(":", 1)[1].strip()
    assert len(senha_nova) >= 8

    client.post("/api/auth/logout")
    assert (
        client.post(
            "/api/auth/login",
            json={"username": consulta, "password": "antiga99"},
        ).status_code
        == 401
    )
    assert (
        client.post(
            "/api/auth/login",
            json={"username": consulta, "password": senha_nova},
        ).status_code
        == 200
    )


def test_enviar_acesso_recusa_conta_inativa(client):
    admin = _uid("adm")
    assert (
        client.post(
            "/api/auth/bootstrap",
            json={"username": admin, "password": "admin123"},
        ).status_code
        == 200
    )
    uid = client.post(
        "/api/auth/usuarios",
        json=usuario_create_payload(_uid("off")),
    ).json()["id"]
    assert client.patch(f"/api/auth/usuarios/{uid}", json={"ativo": False}).status_code == 200
    negado = client.post(f"/api/auth/usuarios/{uid}/enviar-acesso")
    assert negado.status_code == 409

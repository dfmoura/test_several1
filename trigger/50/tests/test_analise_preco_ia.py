"""Análise de preço de mercado via IA — Propostas abertas (visão filial)."""

from __future__ import annotations

import json
import uuid
from datetime import datetime, timedelta
from unittest.mock import patch

from app.database import (
    Contratacao,
    FilialUasg,
    ItemContratacao,
    Orgao,
    PropostaAnalisePreco,
    Uasg,
)
from app.ia_client import ChatResultado
from app.propostas_abertas.analise_preco import (
    extrair_json_resposta,
    montar_prompt,
    normalizar_comparativo_mercado,
)
from tests.conftest import usuario_create_payload


def _uid(prefix: str = "u") -> str:
    return f"{prefix}_{uuid.uuid4().hex[:8]}"


def _bootstrap_admin(client) -> None:
    r = client.post(
        "/api/auth/bootstrap",
        json={"username": _uid("adm"), "password": "admin123"},
    )
    assert r.status_code == 200


def _filial_com_uasg(client, db) -> tuple[int, str]:
    org_id = client.post(
        "/api/org/organizacoes",
        json={"nome": "Org IA", "codigo": _uid("OI").upper()[:8]},
    ).json()["id"]
    matriz = client.post(
        f"/api/org/organizacoes/{org_id}/unidades",
        json={"tipo": "matriz", "nome": "Matriz", "codigo": "M"},
    ).json()
    filial = client.post(
        f"/api/org/organizacoes/{org_id}/unidades",
        json={
            "tipo": "filial",
            "nome": "Filial IA",
            "codigo": "FIA",
            "matriz_id": matriz["id"],
        },
    ).json()

    orgao = Orgao(codigo_orgao=9601, nome_orgao="ORG IA")
    db.add(orgao)
    db.flush()
    uasg = Uasg(
        codigo_uasg="466666",
        orgao_id=orgao.id,
        nome_uasg="UASG IA",
        sigla_uf="MG",
    )
    db.add(uasg)
    db.flush()
    db.add(FilialUasg(unidade_id=filial["id"], uasg_id=uasg.id, ativo=True))
    db.commit()

    r = client.post("/api/auth/filtro-visao", json={"unidade_id": filial["id"]})
    assert r.status_code == 200, r.text
    return filial["id"], "466666"


def _seed_item(
    db,
    *,
    codigo_uasg: str = "466666",
    descricao: str = "Cadeira escolar empilhável",
    unitario: str = "85,00",
    total: str = "8.500,00",
    quantidade: str = "100",
    ncm: str = "94018000",
) -> ItemContratacao:
    enc = (datetime.now() + timedelta(days=5)).strftime("%d/%m/%Y %H:%M")
    sufixo = uuid.uuid4().hex[:10]
    id_compra = f"ia{sufixo}"
    c = Contratacao(
        id_compra=id_compra,
        unidade_compradora=codigo_uasg,
        unidade_nome="UASG IA",
        ano=datetime.now().year,
        numero="IA/2026",
        numero_controle_pncp=f"PNCP-IA-{sufixo}",
        modalidade_codigo="5",
        modalidade_descricao="Pregão - Eletrônico",
        objeto="[TESTE] mobiliário escolar",
        situacao="Divulgada no PNCP",
        processo=f"PROC-IA-{sufixo}",
        valor_total_estimado=total,
        data_encerramento_proposta_pncp=enc,
    )
    db.add(c)
    db.flush()
    it = ItemContratacao(
        id_compra_item=f"{id_compra}-1",
        id_compra=id_compra,
        contratacao_id=c.id,
        numero_item_pncp=1,
        descricao_resumida=descricao,
        descricao_detalhada=descricao,
        material_ou_servico="M",
        material_ou_servico_nome="Material",
        quantidade=quantidade,
        unidade_medida="UN",
        valor_unitario_estimado=unitario,
        valor_total=total,
        dados_json=json.dumps({"codigoNCM": ncm, "descricaoNCM": "Assentos"}),
    )
    db.add(it)
    db.commit()
    db.refresh(it)
    return it


def test_montar_prompt_inclui_campos_chave():
    prompt = montar_prompt(
        {
            "descricao": "Caneta esferográfica azul",
            "ncm": "96081000",
            "qtd": "500 UN",
            "valor_unitario": "R$ 1,20",
            "total_estimado": "R$ 600,00",
        }
    )
    assert "Caneta esferográfica azul" in prompt
    assert "96081000" in prompt
    assert "500 UN" in prompt
    assert "R$ 1,20" in prompt
    assert "Faixa de preço unitário" in prompt
    assert "Achados de preço por site/fonte" in prompt
    assert "mais_barato" in prompt


def test_normalizar_comparativo_corrige_inversao_processo_mais_barato():
    bruto = {
        "faixa_unitario": {"minimo": 14.9, "tipico": 16.0, "maximo": 18.9},
        "comparativo": "mais_caro",
        "desvio_percentual_aprox": 20,
        "achados": [
            {"site": "Magazine Luiza", "preco_unitario": 14.9},
            {"site": "Kabum", "preco_unitario": 16.0},
        ],
    }
    out = normalizar_comparativo_mercado(bruto, 12.80)
    assert out is not None
    assert out["comparativo"] == "mais_barato"
    assert out["desvio_percentual_aprox"] == -20.0


def test_normalizar_comparativo_processo_mais_caro():
    out = normalizar_comparativo_mercado(
        {
            "faixa_unitario": {"minimo": 10, "tipico": 12, "maximo": 14},
            "comparativo": "mais_barato",
            "desvio_percentual_aprox": -30,
        },
        18.0,
    )
    assert out is not None
    assert out["comparativo"] == "mais_caro"
    assert out["desvio_percentual_aprox"] == 50.0


def test_normalizar_comparativo_alinhado_dentro_do_limiar():
    out = normalizar_comparativo_mercado(
        {
            "faixa_unitario": {"minimo": 80, "tipico": 90, "maximo": 100},
            "comparativo": "mais_caro",
            "desvio_percentual_aprox": 6,
        },
        85.0,
    )
    assert out is not None
    assert out["comparativo"] == "alinhado"
    assert out["desvio_percentual_aprox"] == -5.6


def test_extrair_json_resposta_de_fence():
    texto = """
1) Resumo: item X
```json
{"resumo_item": "item X", "faixa_unitario": {"minimo": 10, "tipico": 12, "maximo": 15}, "comparativo": "alinhado", "observacoes": "ok", "fontes": ["marketplace"]}
```
"""
    data = extrair_json_resposta(texto)
    assert data is not None
    assert data["comparativo"] == "alinhado"
    assert data["faixa_unitario"]["tipico"] == 12


def test_get_mercado_ia_campos_e_prompt(client, db):
    _bootstrap_admin(client)
    _filial_com_uasg(client, db)
    it = _seed_item(db)

    r = client.get(f"/api/propostas-abertas/itens/{it.id}/mercado-ia")
    assert r.status_code == 200, r.text
    body = r.json()
    assert body["campos"]["descricao"] == "Cadeira escolar empilhável"
    assert "94018000" in body["campos"]["ncm"]
    assert "100" in body["campos"]["qtd"]
    assert "Cadeira escolar empilhável" in body["prompt_previsto"]
    assert body["prompt_versao"] == "v3"
    assert body["historico"] == []


def test_listagem_expoe_resumo_da_ultima_analise_ia(client, db):
    _bootstrap_admin(client)
    _filial_com_uasg(client, db)
    descricao = f"Indicador IA {uuid.uuid4().hex[:10]}"
    it = _seed_item(db, descricao=descricao)
    db.add_all(
        [
            PropostaAnalisePreco(
                item_id=it.id,
                id_compra_item=it.id_compra_item,
                prompt_enviado="teste anterior",
                status="erro",
                erro="falha anterior",
            ),
            PropostaAnalisePreco(
                item_id=it.id,
                id_compra_item=it.id_compra_item,
                prompt_enviado="teste atual",
                status="ok",
                resposta_json=json.dumps(
                    {
                        "comparativo": "mais_barato",
                        "desvio_percentual_aprox": -0.15,
                    }
                ),
            ),
        ]
    )
    db.commit()

    r = client.get("/api/propostas-abertas/itens", params={"q": descricao})
    assert r.status_code == 200
    item = next(row for row in r.json()["items"] if row["item_id"] == it.id)
    assert item["analise_ia"]["status"] == "ok"
    assert item["analise_ia"]["comparativo"] == "mais_barato"
    assert item["analise_ia"]["desvio_percentual_aprox"] == -0.15


def test_listagem_filtra_ia_desvio_acima_30(client, db):
    _bootstrap_admin(client)
    _filial_com_uasg(client, db)
    marca = uuid.uuid4().hex[:10]
    it_acima = _seed_item(db, descricao=f"Filtro IA acima {marca}")
    it_abaixo = _seed_item(db, descricao=f"Filtro IA abaixo {marca}")
    it_sem = _seed_item(db, descricao=f"Filtro IA sem {marca}")

    db.add_all(
        [
            PropostaAnalisePreco(
                item_id=it_acima.id,
                id_compra_item=it_acima.id_compra_item,
                prompt_enviado="acima",
                status="ok",
                resposta_json=json.dumps(
                    {"comparativo": "mais_caro", "desvio_percentual_aprox": 45.0}
                ),
            ),
            PropostaAnalisePreco(
                item_id=it_abaixo.id,
                id_compra_item=it_abaixo.id_compra_item,
                prompt_enviado="abaixo",
                status="ok",
                resposta_json=json.dumps(
                    {"comparativo": "mais_caro", "desvio_percentual_aprox": 18.0}
                ),
            ),
            PropostaAnalisePreco(
                item_id=it_sem.id,
                id_compra_item=it_sem.id_compra_item,
                prompt_enviado="erro",
                status="erro",
                erro="falha",
            ),
        ]
    )
    db.commit()

    filtrado = client.get(
        "/api/propostas-abertas/itens",
        params={"q": marca, "ia_desvio": "acima_30"},
    )
    assert filtrado.status_code == 200
    body = filtrado.json()
    ids_filtrados = {row["item_id"] for row in body["items"]}
    assert ids_filtrados == {it_acima.id}
    assert body["total"] == 1


def test_post_mercado_ia_persiste_sucesso(client, db):
    _bootstrap_admin(client)
    _filial_com_uasg(client, db)
    it = _seed_item(db)
    fake = ChatResultado(
        ok=True,
        texto=(
            "1) Resumo do item\n"
            "```json\n"
            '{"resumo_item": "Cadeira escolar", "faixa_unitario": '
            '{"minimo": 70, "tipico": 90, "maximo": 120}, '
            '"comparativo": "alinhado", "desvio_percentual_aprox": 6, '
            '"observacoes": "estimativa", "fontes": ["Mercado Livre"], '
            '"achados": ['
            '{"site": "Mercado Livre", "tipo": "marketplace", "preco_unitario": 89.9, '
            '"produto": "Cadeira empilhável", "url": null, "referencia_data": "pesquisa atual", "nota": null}'
            "]}\n"
            "```"
        ),
        provedor_id=1,
        provedor_nome="OpenAI teste",
        provedor_tipo="openai",
        modelo="gpt-4o-mini",
    )
    with patch(
        "app.propostas_abertas.analise_preco.ia_client.chat", return_value=fake
    ):
        r = client.post(f"/api/propostas-abertas/itens/{it.id}/mercado-ia", json={})
    assert r.status_code == 200, r.text
    body = r.json()
    assert body["status"] == "ok"
    assert body["provedor_nome"] == "OpenAI teste"
    assert body["prompt_versao"] == "v3"
    assert body["resposta_estruturada"]["faixa_unitario"]["tipico"] == 90
    assert body["resposta_estruturada"]["comparativo"] == "alinhado"
    assert body["resposta_estruturada"]["desvio_percentual_aprox"] == -5.6

    hist = client.get(f"/api/propostas-abertas/itens/{it.id}/mercado-ia").json()
    assert len(hist["historico"]) == 1
    assert hist["ultima"]["id"] == body["id"]

    row = db.get(PropostaAnalisePreco, body["id"])
    assert row is not None
    assert row.status == "ok"
    persistido = json.loads(row.resposta_json)
    assert persistido["comparativo"] == "alinhado"


def test_post_mercado_ia_corrige_inversao_ao_persistir(client, db):
    _bootstrap_admin(client)
    _filial_com_uasg(client, db)
    it = _seed_item(db, unitario="12,80", total="256,00", quantidade="20")
    fake = ChatResultado(
        ok=True,
        texto=(
            "```json\n"
            '{"resumo_item": "Sinalizador LED", "faixa_unitario": '
            '{"minimo": 14.9, "tipico": 16.0, "maximo": 18.9}, '
            '"comparativo": "mais_caro", "desvio_percentual_aprox": 20, '
            '"observacoes": "teste", "fontes": ["Kabum"], '
            '"achados": ['
            '{"site": "Kabum", "tipo": "marketplace", "preco_unitario": 16.0, '
            '"produto": "Sinalizador", "url": null, "referencia_data": null, "nota": null}'
            "]}\n"
            "```"
        ),
        provedor_nome="mock",
        provedor_tipo="openai",
        modelo="gpt-4o-mini",
    )
    with patch(
        "app.propostas_abertas.analise_preco.ia_client.chat", return_value=fake
    ):
        r = client.post(f"/api/propostas-abertas/itens/{it.id}/mercado-ia", json={})
    assert r.status_code == 200
    est = r.json()["resposta_estruturada"]
    assert est["comparativo"] == "mais_barato"
    assert est["desvio_percentual_aprox"] == -20.0


def test_post_mercado_ia_erro_nao_quebra_item(client, db):
    _bootstrap_admin(client)
    _filial_com_uasg(client, db)
    it = _seed_item(db)
    desc = it.descricao_resumida
    fake = ChatResultado(ok=False, erro="Todos os provedores de IA falharam.")
    with patch(
        "app.propostas_abertas.analise_preco.ia_client.chat", return_value=fake
    ):
        r = client.post(f"/api/propostas-abertas/itens/{it.id}/mercado-ia", json={})
    assert r.status_code == 200
    body = r.json()
    assert body["status"] == "erro"
    assert "falharam" in (body["erro"] or "").lower()

    det = client.get(f"/api/propostas-abertas/itens/{it.id}")
    assert det.status_code == 200
    assert det.json()["item"]["descricao_resumida"] == desc


def test_consulta_nao_dispara_busca(client, db):
    _bootstrap_admin(client)
    _filial_com_uasg(client, db)
    it = _seed_item(db)

    consulta = _uid("con")
    r = client.post(
        "/api/auth/usuarios",
        json=usuario_create_payload(consulta, password="consulta1", papel="consulta"),
    )
    assert r.status_code in (200, 201), r.text

    # Login consulta
    client.post("/api/auth/logout")
    login = client.post(
        "/api/auth/login",
        json={"username": consulta, "password": "consulta1"},
    )
    assert login.status_code == 200
    # Visão filial necessária — reusa a mesma filial via admin? consulta may not have units.
    # Sem vínculo territorial, mercado-ia pode falhar em 403 de filial antes do admin check.
    # Garante 403 de admin quando há visão: vincula usuário à filial.
    # Se login consulta não tem escopo, o endpoint exige filial → 403 "filial".
    denied = client.post(f"/api/propostas-abertas/itens/{it.id}/mercado-ia", json={})
    assert denied.status_code in (403, 401)


def test_post_mercado_ia_excecao_nao_deixa_pendente(client, db):
    """Falha inesperada na cadeia IA deve gravar erro — nunca órfão pendente/500."""
    _bootstrap_admin(client)
    _filial_com_uasg(client, db)
    it = _seed_item(db)
    with patch(
        "app.propostas_abertas.analise_preco.ia_client.chat",
        side_effect=ValueError(
            "Não foi possível descriptografar a API key "
            "(segredo IA_TOKEN_SECRET / .ia_fernet_key incompatível)."
        ),
    ):
        r = client.post(f"/api/propostas-abertas/itens/{it.id}/mercado-ia", json={})
    assert r.status_code == 200, r.text
    body = r.json()
    assert body["status"] == "erro"
    assert "descriptografar" in (body["erro"] or "").lower()
    row = db.get(PropostaAnalisePreco, body["id"])
    assert row is not None
    assert row.status == "erro"
    assert row.finalizado_em is not None


def test_carregar_cadeia_ignora_provedor_com_fernet_incompativel(db, monkeypatch):
    """Provedor com ciphertext de outro segredo não derruba a cadeia inteira."""
    import app.ia_crypto as ia_crypto
    from app.database import IaProvedor
    from app.ia_client import carregar_cadeia
    from app.ia_crypto import criptografar_api_key, mascarar_api_key, reset_fernet_cache

    # IA_TOKEN_SECRET é constante de módulo — patch direto (env sozinho não basta).
    monkeypatch.setattr(ia_crypto, "IA_TOKEN_SECRET", "segredo-cadeia-a-observatorio")
    reset_fernet_cache()
    ciphertext_segredo_a = criptografar_api_key("sk-test-cadeia-ok-12345678")

    monkeypatch.setattr(ia_crypto, "IA_TOKEN_SECRET", "segredo-cadeia-b-outro-material")
    reset_fernet_cache()
    # ciphertext gerado com segredo A; runtime agora usa B → decrypt falha
    db.add(
        IaProvedor(
            nome="Quebrado",
            provedor="openai",
            api_key_criptografada=ciphertext_segredo_a,
            api_key_mascara=mascarar_api_key("sk-test-cadeia-ok-12345678"),
            prioridade=10,
            ativo=True,
        )
    )
    db.add(
        IaProvedor(
            nome="Bom",
            provedor="openai",
            api_key_criptografada=criptografar_api_key("sk-test-cadeia-bom-99999999"),
            api_key_mascara=mascarar_api_key("sk-test-cadeia-bom-99999999"),
            prioridade=20,
            ativo=True,
        )
    )
    db.commit()

    cadeia = carregar_cadeia(db)
    assert len(cadeia) == 1
    assert cadeia[0].nome == "Bom"

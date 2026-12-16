"""Evolução e filtro de porte — homologadas (Início matriz/filial)."""

from __future__ import annotations

import uuid
from datetime import date

from app.compras.sync_contratacoes import sincronizar_contratacoes_uasg
from app.database import FilialUasg, Orgao, Uasg
from tests.conftest import usuario_create_payload


def _uid(prefix: str = "u") -> str:
    return f"{prefix}_{uuid.uuid4().hex[:8]}"


def _bootstrap_admin(client) -> None:
    r = client.post(
        "/api/auth/bootstrap",
        json={"username": _uid("adm"), "password": "admin123"},
    )
    assert r.status_code == 200


def _setup_rede(client, db) -> tuple[int, int, int, str, str]:
    org = client.post(
        "/api/org/organizacoes",
        json={"nome": "Org Porte", "codigo": _uid("OP").upper()[:8]},
    )
    assert org.status_code == 201, org.text
    org_id = org.json()["id"]
    matriz = client.post(
        f"/api/org/organizacoes/{org_id}/unidades",
        json={"tipo": "matriz", "nome": "Matriz", "codigo": "M"},
    ).json()
    fa = client.post(
        f"/api/org/organizacoes/{org_id}/unidades",
        json={
            "tipo": "filial",
            "nome": "Filial A",
            "codigo": "FA",
            "matriz_id": matriz["id"],
        },
    ).json()
    fb = client.post(
        f"/api/org/organizacoes/{org_id}/unidades",
        json={
            "tipo": "filial",
            "nome": "Filial B",
            "codigo": "FB",
            "matriz_id": matriz["id"],
        },
    ).json()

    orgao = Orgao(codigo_orgao=9401, nome_orgao="ORG PORTE")
    db.add(orgao)
    db.flush()
    ua = Uasg(codigo_uasg="311111", orgao_id=orgao.id, nome_uasg="UASG A")
    ub = Uasg(codigo_uasg="322222", orgao_id=orgao.id, nome_uasg="UASG B")
    db.add(ua)
    db.add(ub)
    db.flush()
    db.add(FilialUasg(unidade_id=fa["id"], uasg_id=ua.id, ativo=True))
    db.add(FilialUasg(unidade_id=fb["id"], uasg_id=ub.id, ativo=True))
    db.commit()
    return matriz["id"], fa["id"], fb["id"], "311111", "322222"


def _seed(db, cod_a: str, cod_b: str) -> None:
    sincronizar_contratacoes_uasg(
        db,
        codigo_uasg=cod_a,
        data_inicial=date(2026, 1, 1),
        data_final=date(2026, 12, 31),
        contratacoes=[
            {
                "idCompra": "compra-porte-a",
                "unidadeOrgaoCodigoUnidade": cod_a,
                "unidadeOrgaoNomeUnidade": "UASG A",
                "anoCompraPncp": 2026,
                "objetoCompra": "Obj A ME",
                "situacaoCompraNomePncp": "Homologada",
                "numeroControlePNCP": "PA-1",
                "codigoModalidade": 5,
                "modalidadeNome": "Pregão - Eletrônico",
                "valorTotalEstimado": 1000.0,
                "valorTotalHomologado": 900.0,
                "dataPublicacaoPncp": "2026-02-15T10:00:00",
            }
        ],
        itens=[
            {
                "idCompraItem": "item-porte-a",
                "idCompra": "compra-porte-a",
                "numeroItemPncp": 1,
                "descricaoResumida": "Item A",
                "temResultado": True,
            }
        ],
        resultados=[
            {
                "idCompraItem": "item-porte-a",
                "idCompra": "compra-porte-a",
                "sequencialResultado": 1,
                "niFornecedor": "11111111000191",
                "nomeRazaoSocialFornecedor": "FORN ME",
                "situacaoCompraItemResultadoNome": "Homologado",
                "porteFornecedorNome": "ME",
                "valorTotalHomologado": 900.0,
            }
        ],
        incluir_itens=True,
        incluir_resultados=True,
    )
    sincronizar_contratacoes_uasg(
        db,
        codigo_uasg=cod_b,
        data_inicial=date(2026, 1, 1),
        data_final=date(2026, 12, 31),
        contratacoes=[
            {
                "idCompra": "compra-porte-b",
                "unidadeOrgaoCodigoUnidade": cod_b,
                "unidadeOrgaoNomeUnidade": "UASG B",
                "anoCompraPncp": 2026,
                "objetoCompra": "Obj B EPP",
                "situacaoCompraNomePncp": "Homologada",
                "numeroControlePNCP": "PB-1",
                "codigoModalidade": 5,
                "modalidadeNome": "Pregão - Eletrônico",
                "valorTotalEstimado": 2000.0,
                "valorTotalHomologado": 1800.0,
                "dataPublicacaoPncp": "2026-05-20T10:00:00",
            }
        ],
        itens=[
            {
                "idCompraItem": "item-porte-b",
                "idCompra": "compra-porte-b",
                "numeroItemPncp": 1,
                "descricaoResumida": "Item B",
                "temResultado": True,
            }
        ],
        resultados=[
            {
                "idCompraItem": "item-porte-b",
                "idCompra": "compra-porte-b",
                "sequencialResultado": 1,
                "niFornecedor": "22222222000100",
                "nomeRazaoSocialFornecedor": "FORN EPP",
                "situacaoCompraItemResultadoNome": "Homologado",
                "porteFornecedorNome": "EPP",
                "valorTotalHomologado": 1800.0,
            }
        ],
        incluir_itens=True,
        incluir_resultados=True,
    )


def test_evolucao_porte_e_filtro_comparativos(client, db):
    _bootstrap_admin(client)
    matriz_id, fa_id, _fb_id, cod_a, cod_b = _setup_rede(client, db)
    _seed(db, cod_a, cod_b)

    user_m = _uid("mtx")
    user_f = _uid("fil")
    um = client.post(
        "/api/auth/usuarios",
        json=usuario_create_payload(user_m),
    ).json()
    uf = client.post(
        "/api/auth/usuarios",
        json=usuario_create_payload(user_f),
    ).json()
    assert (
        client.post(
            f"/api/org/unidades/{matriz_id}/usuarios",
            json={"usuario_id": um["id"], "papel": "gestor_matriz"},
        ).status_code
        == 201
    )
    assert (
        client.post(
            f"/api/org/unidades/{fa_id}/usuarios",
            json={"usuario_id": uf["id"], "papel": "analista_filial"},
        ).status_code
        == 201
    )

    client.post("/api/auth/logout")
    assert (
        client.post(
            "/api/auth/login",
            json={"username": user_m, "password": "consulta1"},
        ).status_code
        == 200
    )

    evo = client.get(
        "/api/consultas/evolucao-porte",
        params={"periodo": "ano_atual"},
    )
    assert evo.status_code == 200, evo.text
    body = evo.json()
    assert body["granularidade"] == "mes"
    assert body["granularidade_default"] == "mes"
    assert body["serie"] == "homologado"
    assert body["totais"]["ME"]["total"] == 1
    assert body["totais"]["EPP"]["total"] == 1
    assert body["totais"]["ME"]["valor"] == 900.0
    assert body["totais"]["EPP"]["valor"] == 1800.0
    por_chave = {p["chave"]: p for p in body["pontos"]}
    assert por_chave["2026-02"]["series"]["ME"]["total"] == 1
    assert por_chave["2026-05"]["series"]["EPP"]["total"] == 1

    evo_q = client.get(
        "/api/consultas/evolucao-porte",
        params={"periodo": "ano_atual", "granularidade": "quadrimestre"},
    )
    assert evo_q.status_code == 200, evo_q.text
    body_q = evo_q.json()
    assert body_q["granularidade"] == "quadrimestre"
    por_q = {p["chave"]: p for p in body_q["pontos"]}
    assert por_q["2026-Q1"]["series"]["ME"]["total"] == 1
    assert por_q["2026-Q2"]["series"]["EPP"]["total"] == 1

    evo_ano = client.get(
        "/api/consultas/evolucao-porte",
        params={"periodo": "ano_atual", "granularidade": "ano"},
    ).json()
    assert evo_ano["granularidade"] == "ano"
    por_ano = {p["chave"]: p for p in evo_ano["pontos"]}
    assert por_ano["2026"]["series"]["ME"]["total"] == 1
    assert por_ano["2026"]["series"]["EPP"]["total"] == 1

    evo_tudo = client.get(
        "/api/consultas/evolucao-porte",
        params={"periodo": "tudo"},
    ).json()
    assert evo_tudo["granularidade"] == "quadrimestre"
    assert evo_tudo["granularidade_default"] == "quadrimestre"

    evo_me = client.get(
        "/api/consultas/evolucao-porte",
        params={"periodo": "ano_atual", "porte": "ME"},
    ).json()
    assert evo_me["porte_filtro"] == "ME"
    assert evo_me["portes"] == ["ME"]
    assert evo_me["totais"]["ME"]["total"] == 1

    comp = client.get(
        "/api/consultas/comparativos",
        params={"periodo": "ano_atual", "porte": "ME"},
    ).json()
    assert comp["porte_filtro"] == "ME"
    portes = {r["porte"]: r for r in comp["por_porte"]}
    assert set(portes) == {"ME"}
    assert portes["ME"]["valor"] == 900.0
    por_filial = {r["filial_nome"]: r for r in comp["por_filial"]}
    assert por_filial["Filial A"]["homologadas"] == 1
    assert por_filial["Filial B"]["homologadas"] == 0

    comp_all = client.get(
        "/api/consultas/comparativos",
        params={"periodo": "ano_atual"},
    ).json()
    assert comp_all.get("porte_filtro") in (None, "")
    assert sum(r["total"] for r in comp_all["por_porte"]) == 2

    client.post("/api/auth/logout")
    assert (
        client.post(
            "/api/auth/login",
            json={"username": user_f, "password": "consulta1"},
        ).status_code
        == 200
    )
    evo_f = client.get(
        "/api/consultas/evolucao-porte",
        params={"periodo": "ano_atual"},
    ).json()
    assert evo_f["totais"]["ME"]["total"] == 1
    assert evo_f["totais"].get("EPP", {}).get("total", 0) == 0

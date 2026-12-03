"""Questionamento ao órgão — ciclo enviado→respondido (visão filial)."""

from __future__ import annotations

import uuid
from datetime import date

from app.compras.sync_contratacoes import sincronizar_contratacoes_uasg
from app.database import FilialUasg, Orgao, Uasg


def _uid(prefix: str = "u") -> str:
    return f"{prefix}_{uuid.uuid4().hex[:8]}"


def _bootstrap_admin(client) -> None:
    r = client.post(
        "/api/auth/bootstrap",
        json={"username": _uid("adm"), "password": "admin123"},
    )
    assert r.status_code == 200


def _org_matriz_filial(client, db) -> dict:
    org_id = client.post(
        "/api/org/organizacoes",
        json={"nome": "Org Quest", "codigo": _uid("OQ").upper()[:8]},
    ).json()["id"]
    matriz = client.post(
        f"/api/org/organizacoes/{org_id}/unidades",
        json={"tipo": "matriz", "nome": "Matriz Q", "codigo": "MQ"},
    ).json()
    filial = client.post(
        f"/api/org/organizacoes/{org_id}/unidades",
        json={
            "tipo": "filial",
            "nome": "Filial Quest",
            "codigo": "FQ",
            "matriz_id": matriz["id"],
        },
    ).json()

    orgao = Orgao(codigo_orgao=9201, nome_orgao="ORGAO QUEST")
    db.add(orgao)
    db.flush()
    uasg = Uasg(
        codigo_uasg="822222",
        orgao_id=orgao.id,
        nome_uasg="UASG QUEST",
        sigla_uf="SP",
        codigo_municipio_ibge=3550308,
    )
    db.add(uasg)
    db.flush()
    db.add(FilialUasg(unidade_id=filial["id"], uasg_id=uasg.id, ativo=True))
    db.commit()

    contratacao = {
        "idCompra": "compra-quest-001",
        "unidadeOrgaoCodigoUnidade": "822222",
        "unidadeOrgaoNomeUnidade": "UASG QUEST",
        "anoCompraPncp": 2024,
        "numeroCompra": "2/2024",
        "codigoModalidade": 5,
        "modalidadeNome": "Pregão - Eletrônico",
        "objetoCompra": "Material de teste questionamento",
        "situacaoCompraNomePncp": "Divulgada no PNCP",
        "numeroControlePNCP": "00000000000191-1-000002/2024",
        "processo": "QUEST-1",
        "valorTotalEstimado": 2000.0,
        "valorTotalHomologado": 1800.0,
        "dataPublicacaoPncp": "2024-04-01T10:00:00",
        "orgaoEntidadeCnpj": "00000000000191",
        "sequencialCompraPncp": 2,
        "existeResultado": True,
    }
    sincronizar_contratacoes_uasg(
        db,
        codigo_uasg="822222",
        data_inicial=date(2024, 1, 1),
        data_final=date(2024, 12, 31),
        contratacoes=[contratacao],
        itens=[],
        resultados=[],
        incluir_itens=False,
        incluir_resultados=False,
    )
    return {"matriz": matriz, "filial": filial, "codigo_uasg": "822222"}


def test_questionamento_exige_filial_e_responsavel(client, db):
    _bootstrap_admin(client)
    ctx = _org_matriz_filial(client, db)

    # Sem visão filial
    assert client.post("/api/questionamento/contratacoes/1").status_code == 403

    assert (
        client.post(
            "/api/auth/filtro-visao", json={"unidade_id": ctx["filial"]["id"]}
        ).status_code
        == 200
    )
    cid = client.get("/api/compras/contratacoes?periodo=tudo").json()["items"][0]["id"]

    # Sem responsável → 400
    r = client.post(f"/api/questionamento/contratacoes/{cid}")
    assert r.status_code == 400, r.text
    assert "responsável" in r.json()["detail"].lower()


def test_ciclo_enviado_respondido_e_indicadores(client, db):
    _bootstrap_admin(client)
    ctx = _org_matriz_filial(client, db)
    filial_id = ctx["filial"]["id"]

    assert (
        client.post("/api/auth/filtro-visao", json={"unidade_id": filial_id}).status_code
        == 200
    )
    cid = client.get("/api/compras/contratacoes?periodo=tudo").json()["items"][0]["id"]

    assert client.post(f"/api/acompanhamento/contratacoes/{cid}").status_code == 200

    reg = client.post(f"/api/questionamento/contratacoes/{cid}")
    assert reg.status_code == 200, reg.text
    assert reg.json()["status"] == "enviado"
    assert reg.json()["ativo"] is True

    # Duplicata ativa → 409
    assert client.post(f"/api/questionamento/contratacoes/{cid}").status_code == 409

    det = client.get(f"/api/compras/contratacoes/{cid}")
    assert det.status_code == 200
    assert det.json()["questionamento"]["status"] == "enviado"

    enviados = client.get(
        "/api/compras/contratacoes?periodo=tudo&questionamento=enviado"
    )
    assert enviados.status_code == 200
    assert enviados.json()["total"] == 1

    ind = client.get("/api/consultas/indicadores?periodo=tudo")
    assert ind.status_code == 200
    body = ind.json()
    assert body["contratacoes_com_questionamento"] == 1
    assert body["contratacoes_questionamento_respondido"] == 0
    assert body["contratacoes_questionamento_pendente"] == 1

    resp = client.post(f"/api/questionamento/contratacoes/{cid}/responder")
    assert resp.status_code == 200, resp.text
    assert resp.json()["status"] == "respondido"
    assert resp.json()["respondido_em"]

    ind2 = client.get("/api/consultas/indicadores?periodo=tudo")
    assert ind2.json()["contratacoes_questionamento_respondido"] == 1
    assert ind2.json()["contratacoes_questionamento_pendente"] == 0

    # Matriz: breakdown por filial
    assert (
        client.post(
            "/api/auth/filtro-visao", json={"unidade_id": ctx["matriz"]["id"]}
        ).status_code
        == 200
    )
    comp = client.get("/api/consultas/comparativos?periodo=tudo")
    assert comp.status_code == 200
    por = {r["filial_id"]: r for r in comp.json()["por_filial"]}
    assert filial_id in por
    assert por[filial_id]["com_questionamento"] == 1
    assert por[filial_id]["questionamento_respondido"] == 1
    assert por[filial_id]["questionamento_pendente"] == 0

    # Retira
    assert (
        client.post("/api/auth/filtro-visao", json={"unidade_id": filial_id}).status_code
        == 200
    )
    rem = client.delete(f"/api/questionamento/contratacoes/{cid}")
    assert rem.status_code == 200
    assert rem.json()["ativo"] is False

    ind3 = client.get("/api/consultas/indicadores?periodo=tudo")
    assert ind3.json()["contratacoes_com_questionamento"] == 0

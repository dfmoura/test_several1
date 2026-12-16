"""Atualização pontual de contratação (Compras.gov · visão filial)."""

from __future__ import annotations

import uuid
from datetime import date

from app.compras.sync_contratacoes import (
    AtualizacaoRecenteError,
    sincronizar_contratacao_por_id,
    sincronizar_contratacoes_uasg,
)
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


def _filial_com_uasg(client, db) -> tuple[int, str]:
    org_id = client.post(
        "/api/org/organizacoes",
        json={"nome": "Org Atualizar", "codigo": _uid("OA").upper()[:8]},
    ).json()["id"]
    matriz = client.post(
        f"/api/org/organizacoes/{org_id}/unidades",
        json={"tipo": "matriz", "nome": "Matriz", "codigo": "M"},
    ).json()
    filial = client.post(
        f"/api/org/organizacoes/{org_id}/unidades",
        json={
            "tipo": "filial",
            "nome": "Filial Atualizar",
            "codigo": "FAT",
            "matriz_id": matriz["id"],
        },
    ).json()

    orgao = Orgao(codigo_orgao=9101, nome_orgao="ORG ATUALIZAR")
    db.add(orgao)
    db.flush()
    uasg = Uasg(
        codigo_uasg="933333",
        orgao_id=orgao.id,
        nome_uasg="UASG ATUALIZAR",
    )
    db.add(uasg)
    db.flush()
    db.add(FilialUasg(unidade_id=filial["id"], uasg_id=uasg.id, ativo=True))
    db.commit()

    r = client.post("/api/auth/filtro-visao", json={"unidade_id": filial["id"]})
    assert r.status_code == 200, r.text
    return filial["id"], "933333"


_CONTRATACAO = {
    "idCompra": "compra-atualizar-001",
    "unidadeOrgaoCodigoUnidade": "933333",
    "unidadeOrgaoNomeUnidade": "UASG ATUALIZAR",
    "anoCompraPncp": 2024,
    "numeroCompra": "20/2024",
    "codigoModalidade": 5,
    "modalidadeNome": "Pregão - Eletrônico",
    "objetoCompra": "Objeto original",
    "situacaoCompraNomePncp": "Divulgada no PNCP",
    "numeroControlePNCP": "93333300000100-1-000020/2024",
    "processo": "999",
    "valorTotalEstimado": 1000.0,
    "valorTotalHomologado": 900.0,
    "dataPublicacaoPncp": "2024-06-10T10:00:00",
    "existeResultado": True,
}

_ITENS = [
    {
        "idCompraItem": "item-atualizar-001",
        "idCompra": "compra-atualizar-001",
        "numeroItemPncp": 1,
        "descricaoResumida": "Item A",
        "materialOuServico": "M",
        "materialOuServicoNome": "Material",
        "quantidade": 10,
        "valorUnitarioEstimado": 90.0,
        "valorTotal": 900.0,
        "situacaoCompraItemNome": "Homologado",
        "temResultado": True,
    }
]

_RESULTADOS = [
    {
        "idCompraItem": "item-atualizar-001",
        "idCompra": "compra-atualizar-001",
        "sequencialResultado": 1,
        "niFornecedor": "11.111.111/0001-11",
        "nomeRazaoSocialFornecedor": "FORN ATUALIZAR",
        "quantidadeHomologada": 10,
        "valorUnitarioHomologado": 90.0,
        "valorTotalHomologado": 900.0,
        "situacaoCompraItemResultadoNome": "Homologado",
        "porteFornecedorNome": "ME",
        "dataResultadoPncp": "2024-06-20",
    }
]


def test_sincronizar_contratacao_por_id_mock(db, client):
    _bootstrap_admin(client)
    _, codigo = _filial_com_uasg(client, db)

    seed = sincronizar_contratacoes_uasg(
        db,
        codigo_uasg=codigo,
        data_inicial=date(2024, 1, 1),
        data_final=date(2024, 12, 31),
        contratacoes=[_CONTRATACAO],
        itens=_ITENS,
        resultados=_RESULTADOS,
    )
    assert seed["contratacoes"] == 1

    atualizada = {
        **_CONTRATACAO,
        "objetoCompra": "Objeto atualizado via API",
        "situacaoCompraNomePncp": "Homologada",
        "valorTotalHomologado": 880.0,
    }
    out = sincronizar_contratacao_por_id(
        db,
        id_compra="compra-atualizar-001",
        contratacoes=[atualizada],
        itens=_ITENS,
        resultados=_RESULTADOS,
        forcar=True,
    )
    assert out["ok"] is True
    assert out["contratacoes"] == 1
    assert out["itens"] == 1
    assert out["resultados"] == 1
    assert out["contratacoes_novas"] == 0

    det = client.get(
        f"/api/compras/contratacoes/{out['contratacao_id']}"
    ).json()
    assert det["objeto"] == "Objeto atualizado via API"
    assert det["situacao"] == "Homologada"
    assert det["coletado_em"]


def test_atualizar_endpoint_filial_e_cooldown(client, db, monkeypatch):
    _bootstrap_admin(client)
    _, codigo = _filial_com_uasg(client, db)
    sincronizar_contratacoes_uasg(
        db,
        codigo_uasg=codigo,
        data_inicial=date(2024, 1, 1),
        data_final=date(2024, 12, 31),
        contratacoes=[_CONTRATACAO],
        itens=_ITENS,
        resultados=_RESULTADOS,
    )
    cid = client.get("/api/compras/contratacoes").json()["items"][0]["id"]

    # Sem forçar: cooldown após o seed (coletado_em recente).
    r429 = client.post(f"/api/compras/contratacoes/{cid}/atualizar", json={})
    assert r429.status_code == 429, r429.text

    try:
        sincronizar_contratacao_por_id(
            db,
            id_compra="compra-atualizar-001",
            contratacoes=[
                {
                    **_CONTRATACAO,
                    "situacaoCompraNomePncp": "Homologada",
                }
            ],
            itens=_ITENS,
            resultados=_RESULTADOS,
            forcar=False,
            cooldown_sec=45,
        )
        assert False, "esperava AtualizacaoRecenteError"
    except AtualizacaoRecenteError:
        pass

    # Endpoint feliz com mock — não bate na API real.
    def _fake_sync(db_sess, **kwargs):
        assert kwargs.get("forcar") is True
        assert kwargs.get("id_compra") == "compra-atualizar-001"
        return sincronizar_contratacao_por_id(
            db_sess,
            id_compra="compra-atualizar-001",
            contratacoes=[
                {
                    **_CONTRATACAO,
                    "situacaoCompraNomePncp": "Homologada",
                    "objetoCompra": "Via endpoint",
                }
            ],
            itens=_ITENS,
            resultados=_RESULTADOS,
            forcar=True,
        )

    monkeypatch.setattr(
        "app.compras.router.sincronizar_contratacao_por_id",
        _fake_sync,
    )
    ok = client.post(
        f"/api/compras/contratacoes/{cid}/atualizar",
        json={"forcar": True},
    )
    assert ok.status_code == 200, ok.text
    body = ok.json()
    assert body["ok"] is True
    assert body["detalhe"]["situacao"] == "Homologada"
    assert body["detalhe"]["objeto"] == "Via endpoint"
    assert body["sync"]["itens"] == 1


def test_atualizar_exige_visao_filial(client, db):
    _bootstrap_admin(client)
    _, codigo = _filial_com_uasg(client, db)
    sincronizar_contratacoes_uasg(
        db,
        codigo_uasg=codigo,
        data_inicial=date(2024, 1, 1),
        data_final=date(2024, 12, 31),
        contratacoes=[_CONTRATACAO],
        itens=[],
        resultados=[],
        incluir_itens=False,
        incluir_resultados=False,
    )
    cid = client.get("/api/compras/contratacoes").json()["items"][0]["id"]

    # Limpa filtro → modo plataforma
    limpar = client.post("/api/auth/filtro-visao", json={"unidade_id": None})
    assert limpar.status_code == 200, limpar.text
    neg = client.post(
        f"/api/compras/contratacoes/{cid}/atualizar",
        json={"forcar": True},
    )
    assert neg.status_code == 403
    assert "filial" in (neg.json().get("detail") or "").lower()


def test_atualizar_fora_do_escopo(client, db):
    _bootstrap_admin(client)
    filial_id, codigo = _filial_com_uasg(client, db)
    sincronizar_contratacoes_uasg(
        db,
        codigo_uasg=codigo,
        data_inicial=date(2024, 1, 1),
        data_final=date(2024, 12, 31),
        contratacoes=[_CONTRATACAO],
        itens=[],
        resultados=[],
        incluir_itens=False,
        incluir_resultados=False,
    )
    cid = client.get("/api/compras/contratacoes").json()["items"][0]["id"]

    # Usuário de outra filial
    org_id = client.post(
        "/api/org/organizacoes",
        json={"nome": "Outra Org", "codigo": _uid("OO").upper()[:8]},
    ).json()["id"]
    matriz = client.post(
        f"/api/org/organizacoes/{org_id}/unidades",
        json={"tipo": "matriz", "nome": "M2", "codigo": "M2"},
    ).json()
    outra = client.post(
        f"/api/org/organizacoes/{org_id}/unidades",
        json={
            "tipo": "filial",
            "nome": "Outra Filial",
            "codigo": "OF",
            "matriz_id": matriz["id"],
        },
    ).json()
    user = client.post(
        "/api/auth/usuarios",
        json=usuario_create_payload(_uid("fil")),
    ).json()
    assert (
        client.post(
            f"/api/org/unidades/{outra['id']}/usuarios",
            json={"usuario_id": user["id"], "papel": "analista_filial"},
        ).status_code
        == 201
    )
    client.post("/api/auth/logout")
    assert (
        client.post(
            "/api/auth/login",
            json={"username": user["username"], "password": "consulta1"},
        ).status_code
        == 200
    )
    # Força visão na outra filial (sem a UASG da contratação)
    client.post("/api/auth/filtro-visao", json={"unidade_id": outra["id"]})
    neg = client.post(
        f"/api/compras/contratacoes/{cid}/atualizar",
        json={"forcar": True},
    )
    assert neg.status_code in (403, 404), neg.text
    _ = filial_id  # fixture usado no bootstrap

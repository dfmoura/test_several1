"""KPI vencedores no município × fora — Início (filial e matriz)."""

from __future__ import annotations

import uuid
from datetime import date, datetime

from sqlalchemy import select

from app.compras.sync_contratacoes import sincronizar_contratacoes_uasg
from app.database import (
    FilialMunicipio,
    FilialUasg,
    Fornecedor,
    Municipio,
    Orgao,
    Uasg,
)


def _uid(prefix: str = "u") -> str:
    return f"{prefix}_{uuid.uuid4().hex[:8]}"


def _bootstrap_admin(client) -> None:
    r = client.post(
        "/api/auth/bootstrap",
        json={"username": _uid("adm"), "password": "admin123"},
    )
    assert r.status_code == 200


def _seed_org_duas_filiais(client, db):
    org_id = client.post(
        "/api/org/organizacoes",
        json={"nome": "Org VM", "codigo": _uid("OV").upper()[:8]},
    ).json()["id"]
    matriz = client.post(
        f"/api/org/organizacoes/{org_id}/unidades",
        json={"tipo": "matriz", "nome": "Matriz VM", "codigo": "M"},
    ).json()
    fa = client.post(
        f"/api/org/organizacoes/{org_id}/unidades",
        json={
            "tipo": "filial",
            "nome": "Filial Uberlândia",
            "codigo": "FU",
            "matriz_id": matriz["id"],
        },
    ).json()
    fb = client.post(
        f"/api/org/organizacoes/{org_id}/unidades",
        json={
            "tipo": "filial",
            "nome": "Filial SP",
            "codigo": "FS",
            "matriz_id": matriz["id"],
        },
    ).json()

    db.add(Municipio(codigo_ibge=3170206, nome="Uberlândia", uf="MG"))
    db.add(Municipio(codigo_ibge=3550308, nome="São Paulo", uf="SP"))
    db.flush()

    orgao = Orgao(codigo_orgao=9501, nome_orgao="ORG VM")
    db.add(orgao)
    db.flush()
    ua = Uasg(
        codigo_uasg="555551",
        orgao_id=orgao.id,
        nome_uasg="UASG UDI",
        sigla_uf="MG",
    )
    ub = Uasg(
        codigo_uasg="555552",
        orgao_id=orgao.id,
        nome_uasg="UASG SP",
        sigla_uf="SP",
    )
    db.add(ua)
    db.add(ub)
    db.flush()
    db.add(FilialUasg(unidade_id=fa["id"], uasg_id=ua.id, ativo=True))
    db.add(FilialUasg(unidade_id=fb["id"], uasg_id=ub.id, ativo=True))
    db.add(
        FilialMunicipio(
            unidade_id=fa["id"],
            codigo_municipio_ibge=3170206,
            ativo=True,
        )
    )
    db.add(
        FilialMunicipio(
            unidade_id=fb["id"],
            codigo_municipio_ibge=3550308,
            ativo=True,
        )
    )
    db.commit()
    return matriz, fa, fb


_CONTR_A = [
    {
        "idCompra": "compra-vm-a",
        "unidadeOrgaoCodigoUnidade": "555551",
        "unidadeOrgaoNomeUnidade": "UASG UDI",
        "anoCompraPncp": 2026,
        "numeroCompra": "100/2026",
        "codigoModalidade": 5,
        "modalidadeNome": "Pregão - Eletrônico",
        "objetoCompra": "Objeto A",
        "situacaoCompraNomePncp": "Homologada",
        "numeroControlePNCP": "VM-A",
        "processo": "PROC-VM-A",
        "valorTotalEstimado": 1000.0,
        "valorTotalHomologado": 900.0,
        "dataPublicacaoPncp": "2026-03-10T10:00:00",
        "existeResultado": True,
    }
]

_ITENS_A = [
    {
        "idCompraItem": "compra-vm-a-1",
        "idCompra": "compra-vm-a",
        "numeroItemPncp": 1,
        "descricaoResumida": "Item A",
        "materialOuServico": "M",
        "materialOuServicoNome": "Material",
        "quantidade": 1,
        "valorUnitarioEstimado": 900.0,
        "valorTotal": 900.0,
        "situacaoCompraItemNome": "Homologado",
        "temResultado": True,
    }
]

# Dois vencedores na mesma compra: um local (UDI), um de fora (BH).
_RES_A = [
    {
        "idCompraItem": "compra-vm-a-1",
        "idCompra": "compra-vm-a",
        "sequencialResultado": 1,
        "niFornecedor": "11.111.111/0001-11",
        "nomeRazaoSocialFornecedor": "LOCAL UDI LTDA",
        "quantidadeHomologada": 1,
        "valorUnitarioHomologado": 400.0,
        "valorTotalHomologado": 400.0,
        "situacaoCompraItemResultadoNome": "Homologado",
        "porteFornecedorNome": "ME",
        "dataResultadoPncp": "2026-03-15",
    },
    {
        "idCompraItem": "compra-vm-a-1",
        "idCompra": "compra-vm-a",
        "sequencialResultado": 2,
        "niFornecedor": "22.222.222/0001-22",
        "nomeRazaoSocialFornecedor": "FORA BH LTDA",
        "quantidadeHomologada": 1,
        "valorUnitarioHomologado": 500.0,
        "valorTotalHomologado": 500.0,
        "situacaoCompraItemResultadoNome": "Homologado",
        "porteFornecedorNome": "EPP",
        "dataResultadoPncp": "2026-03-15",
    },
]

_CONTR_B = [
    {
        "idCompra": "compra-vm-b",
        "unidadeOrgaoCodigoUnidade": "555552",
        "unidadeOrgaoNomeUnidade": "UASG SP",
        "anoCompraPncp": 2026,
        "numeroCompra": "200/2026",
        "codigoModalidade": 5,
        "modalidadeNome": "Pregão - Eletrônico",
        "objetoCompra": "Objeto B",
        "situacaoCompraNomePncp": "Homologada",
        "numeroControlePNCP": "VM-B",
        "processo": "PROC-VM-B",
        "valorTotalEstimado": 2000.0,
        "valorTotalHomologado": 1800.0,
        "dataPublicacaoPncp": "2026-04-10T10:00:00",
        "existeResultado": True,
    }
]

_ITENS_B = [
    {
        "idCompraItem": "compra-vm-b-1",
        "idCompra": "compra-vm-b",
        "numeroItemPncp": 1,
        "descricaoResumida": "Item B",
        "materialOuServico": "M",
        "materialOuServicoNome": "Material",
        "quantidade": 1,
        "valorUnitarioEstimado": 1800.0,
        "valorTotal": 1800.0,
        "situacaoCompraItemNome": "Homologado",
        "temResultado": True,
    }
]

_RES_B = [
    {
        "idCompraItem": "compra-vm-b-1",
        "idCompra": "compra-vm-b",
        "sequencialResultado": 1,
        "niFornecedor": "33.333.333/0001-33",
        "nomeRazaoSocialFornecedor": "LOCAL SP LTDA",
        "quantidadeHomologada": 1,
        "valorUnitarioHomologado": 1800.0,
        "valorTotalHomologado": 1800.0,
        "situacaoCompraItemResultadoNome": "Homologado",
        "porteFornecedorNome": "ME",
        "dataResultadoPncp": "2026-04-15",
    }
]


def _enriquecer(db, ni: str, *, uf: str, mun: str, ibge: int) -> None:
    forn = db.scalar(select(Fornecedor).where(Fornecedor.ni == ni))
    assert forn is not None, ni
    forn.uf = uf
    forn.municipio = mun
    forn.codigo_municipio_ibge = ibge
    forn.cnpj_pendente = False
    forn.cnpj_enriquecido_em = datetime.utcnow()


def test_kpi_vencedores_municipio_filial_e_matriz(client, db):
    _bootstrap_admin(client)
    matriz, fa, fb = _seed_org_duas_filiais(client, db)

    ra = sincronizar_contratacoes_uasg(
        db,
        codigo_uasg="555551",
        data_inicial=date(2026, 1, 1),
        data_final=date(2026, 12, 31),
        contratacoes=_CONTR_A,
        itens=_ITENS_A,
        resultados=_RES_A,
    )
    assert ra["ok"] is True
    rb = sincronizar_contratacoes_uasg(
        db,
        codigo_uasg="555552",
        data_inicial=date(2026, 1, 1),
        data_final=date(2026, 12, 31),
        contratacoes=_CONTR_B,
        itens=_ITENS_B,
        resultados=_RES_B,
    )
    assert rb["ok"] is True

    _enriquecer(db, "11111111000111", uf="MG", mun="Uberlândia", ibge=3170206)
    _enriquecer(db, "22222222000122", uf="MG", mun="Belo Horizonte", ibge=3106200)
    _enriquecer(db, "33333333000133", uf="SP", mun="São Paulo", ibge=3550308)
    db.commit()

    # —— Filial Uberlândia: 1 no município + 1 fora ——
    r = client.post("/api/auth/filtro-visao", json={"unidade_id": fa["id"]})
    assert r.status_code == 200, r.text
    ind = client.get("/api/consultas/indicadores?periodo=tudo")
    assert ind.status_code == 200, ind.text
    body = ind.json()
    assert body["lente"] == "unidade"
    vm = body["vencedores_municipio"]
    assert vm["tem_referencia"] is True
    assert vm["municipios_referencia"] == 1
    assert vm["no_municipio"] == 1
    assert vm["fora"] == 1
    assert vm["total"] == 2
    assert vm["classificados"] == 2
    assert vm["taxa_local"] == 50.0

    # —— Matriz: união UDI+SP → 2 locais (UDI e SP) + 1 fora (BH) ——
    r = client.post("/api/auth/filtro-visao", json={"unidade_id": matriz["id"]})
    assert r.status_code == 200, r.text
    ind_m = client.get("/api/consultas/indicadores?periodo=tudo")
    assert ind_m.status_code == 200, ind_m.text
    body_m = ind_m.json()
    assert body_m["lente"] == "rede"
    vm_m = body_m["vencedores_municipio"]
    assert vm_m["tem_referencia"] is True
    assert vm_m["municipios_referencia"] == 2
    assert vm_m["no_municipio"] == 2
    assert vm_m["fora"] == 1
    assert vm_m["total"] == 3
    assert vm_m["taxa_local"] == 66.7

    # —— Consolidado por filial (comparativos): local × fora por linha ——
    # UDI: 1 local (UDI) + 1 fora (BH); SP: 1 local (SP) + 0 fora
    comp = client.get("/api/consultas/comparativos?periodo=tudo")
    assert comp.status_code == 200, comp.text
    por = {row["filial_id"]: row for row in comp.json()["por_filial"]}
    assert fa["id"] in por and fb["id"] in por
    assert por[fa["id"]]["vencedores_tem_referencia"] is True
    assert por[fa["id"]]["vencedores_total"] == 2
    assert por[fa["id"]]["vencedores_local"] == 1
    assert por[fa["id"]]["vencedores_fora"] == 1
    assert por[fb["id"]]["vencedores_tem_referencia"] is True
    assert por[fb["id"]]["vencedores_total"] == 1
    assert por[fb["id"]]["vencedores_local"] == 1
    assert por[fb["id"]]["vencedores_fora"] == 0


def test_kpi_vencedores_sem_municipio_referencia(client, db):
    """Filial sem FilialMunicipio → não inventa classificação fora."""
    _bootstrap_admin(client)
    org_id = client.post(
        "/api/org/organizacoes",
        json={"nome": "Org Vazio", "codigo": _uid("OZ").upper()[:8]},
    ).json()["id"]
    matriz = client.post(
        f"/api/org/organizacoes/{org_id}/unidades",
        json={"tipo": "matriz", "nome": "Matriz", "codigo": "M"},
    ).json()
    filial = client.post(
        f"/api/org/organizacoes/{org_id}/unidades",
        json={
            "tipo": "filial",
            "nome": "Filial Sem Mun",
            "codigo": "FZ",
            "matriz_id": matriz["id"],
        },
    ).json()
    orgao = Orgao(codigo_orgao=9502, nome_orgao="ORG Z")
    db.add(orgao)
    db.flush()
    uasg = Uasg(codigo_uasg="555559", orgao_id=orgao.id, nome_uasg="UASG Z")
    db.add(uasg)
    db.flush()
    db.add(FilialUasg(unidade_id=filial["id"], uasg_id=uasg.id, ativo=True))
    db.commit()

    sincronizar_contratacoes_uasg(
        db,
        codigo_uasg="555559",
        data_inicial=date(2026, 1, 1),
        data_final=date(2026, 12, 31),
        contratacoes=[
            {
                **_CONTR_A[0],
                "idCompra": "compra-vm-z",
                "unidadeOrgaoCodigoUnidade": "555559",
                "numeroControlePNCP": "VM-Z",
                "processo": "PROC-VM-Z",
            }
        ],
        itens=[
            {
                **_ITENS_A[0],
                "idCompraItem": "compra-vm-z-1",
                "idCompra": "compra-vm-z",
            }
        ],
        resultados=[
            {
                **_RES_A[0],
                "idCompraItem": "compra-vm-z-1",
                "idCompra": "compra-vm-z",
                "niFornecedor": "44.444.444/0001-44",
                "nomeRazaoSocialFornecedor": "QUALQUER LTDA",
            }
        ],
    )
    _enriquecer(db, "44444444000144", uf="MG", mun="Uberlândia", ibge=3170206)
    db.commit()

    assert (
        client.post(
            "/api/auth/filtro-visao", json={"unidade_id": filial["id"]}
        ).status_code
        == 200
    )
    body = client.get("/api/consultas/indicadores?periodo=tudo").json()
    vm = body["vencedores_municipio"]
    assert vm["tem_referencia"] is False
    assert vm["no_municipio"] == 0
    assert vm["fora"] == 0
    assert vm["total"] == 1
    assert vm["taxa_local"] is None

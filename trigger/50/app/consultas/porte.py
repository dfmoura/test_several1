"""Homologadas por porte — filtro canônico e evolução temporal.

Universo = mesmo do KPI de homologadas (``existe_resultado`` OU item 07.3).
Porte = predominante por valor dos itens (mesma regra de ``por_porte``).
Não altera KPIs do Início; serve mapa/análise e a série temporal.
"""

from __future__ import annotations

from calendar import month_abbr
from decimal import Decimal, InvalidOperation
from typing import Any

from sqlalchemy import exists, or_, select
from sqlalchemy.orm import Session

from app.consultas.periodo import (
    PERIODO_ANO_ANTERIOR,
    PERIODO_ANO_ATUAL,
    PERIODO_INTERVALO,
    PERIODO_QUADRIMESTRE,
    PERIODO_QUADRIMESTRE_ATUAL,
    PERIODO_TUDO,
    PeriodoAplicado,
    parse_data_publicacao,
    periodo_tudo,
    valor_campo_data,
)
from app.database import Contratacao, ResultadoItem

# Rótulos estáveis — fonte única para Início, Evolução e CNPJs vencedores.
PORTES_ORDEM = ("ME", "EPP", "Demais", "Não informado")
_PORTE_CANONICO = {
    "me": "ME",
    "microempresa": "ME",
    "micro empresa": "ME",
    "micro-empresa": "ME",
    "epp": "EPP",
    "empresa de pequeno porte": "EPP",
    "empresa pequeno porte": "EPP",
    "pequeno porte": "EPP",
    "demais": "Demais",
    "demais empresas": "Demais",
    "não informado": "Não informado",
    "nao informado": "Não informado",
    "ni": "Não informado",
    "_vazio_": "Não informado",
}
_MES_ABREV = {
    1: "jan",
    2: "fev",
    3: "mar",
    4: "abr",
    5: "mai",
    6: "jun",
    7: "jul",
    8: "ago",
    9: "set",
    10: "out",
    11: "nov",
    12: "dez",
}


def norm_porte(nome: str | None) -> str:
    """Rótulo estável — unifica caixa de portes conhecidos e «Não informado»."""
    s = (nome or "").strip()
    if not s:
        return "Não informado"
    return _PORTE_CANONICO.get(s.casefold(), s)


def normalizar_filtro_porte(porte: str | None) -> str | None:
    """``None`` = todos; senão rótulo canônico. Valores vazios/todos ignorados."""
    if porte is None:
        return None
    raw = str(porte).strip()
    if not raw or raw.casefold() in {"todos", "all", "*"}:
        return None
    return norm_porte(raw)


def portes_faceta(_brutos: set[str] | list[str] | None = None) -> list[str]:
    """Opções estáveis do filtro (ME|EPP|Demais|Não informado) — UX previsível."""
    return list(PORTES_ORDEM)


def _porte_dominante(itens: list[tuple[str, Decimal]]) -> str:
    """Porte predominante: maior valor de item; empate → mais itens → rótulo."""
    if not itens:
        return "Não informado"
    soma_valor: dict[str, Decimal] = {}
    soma_qtd: dict[str, int] = {}
    for porte, valor in itens:
        soma_valor[porte] = soma_valor.get(porte, Decimal("0")) + valor
        soma_qtd[porte] = soma_qtd.get(porte, 0) + 1
    if any(v > 0 for v in soma_valor.values()):
        return max(
            soma_valor.keys(),
            key=lambda p: (soma_valor[p], soma_qtd[p], p),
        )
    return max(soma_qtd.keys(), key=lambda p: (soma_qtd[p], p))


def _parse_valor_br(v: str | None) -> Decimal | None:
    if v is None:
        return None
    s = str(v).strip().replace("R$", "").strip()
    if not s:
        return None
    if "," in s:
        s = s.replace(".", "").replace(",", ".")
    try:
        return Decimal(s)
    except (InvalidOperation, ValueError):
        return None


def porte_por_homologada(
    db: Session,
    *,
    escopo_uasgs: list[str] | None,
    ids_periodo: set[str] | None = None,
) -> dict[str, str]:
    """``id_compra`` → porte predominante (só homologadas do escopo/período)."""
    if escopo_uasgs is not None and not escopo_uasgs:
        return {}
    if ids_periodo is not None and not ids_periodo:
        return {}

    tem_resultado = exists(
        select(ResultadoItem.id).where(
            ResultadoItem.id_compra == Contratacao.id_compra
        )
    )
    stmt = select(Contratacao.id_compra).where(
        or_(Contratacao.existe_resultado.is_(True), tem_resultado)
    )
    if escopo_uasgs is not None:
        stmt = stmt.where(Contratacao.unidade_compradora.in_(escopo_uasgs))
    if ids_periodo is not None:
        stmt = stmt.where(Contratacao.id_compra.in_(list(ids_periodo)))

    ids = [r for r in db.scalars(stmt).all() if r]
    if not ids:
        return {}

    itens_por_compra: dict[str, list[tuple[str, Decimal]]] = {}
    for id_compra, porte_nome, valor_item in db.execute(
        select(
            ResultadoItem.id_compra,
            ResultadoItem.porte_fornecedor_nome,
            ResultadoItem.valor_total_homologado,
        ).where(ResultadoItem.id_compra.in_(ids))
    ).all():
        if not id_compra:
            continue
        key = str(id_compra)
        itens_por_compra.setdefault(key, []).append(
            (
                norm_porte(porte_nome),
                _parse_valor_br(valor_item) or Decimal("0"),
            )
        )

    out: dict[str, str] = {}
    for id_compra in ids:
        key = str(id_compra)
        itens = itens_por_compra.get(key) or []
        out[key] = _porte_dominante(itens) if itens else "Não informado"
    return out


def restringir_ids_por_porte(
    db: Session,
    *,
    escopo_uasgs: list[str] | None,
    ids_periodo: set[str] | None,
    porte: str | None,
) -> set[str] | None:
    """Interseção período × homologadas do porte. ``porte=None`` → inalterado.

    Com porte ativo, o recorte passa a ser só homologadas daquele porte
    (porte não se aplica a não-homologadas).
    """
    porte_f = normalizar_filtro_porte(porte)
    if porte_f is None:
        return ids_periodo

    mapa = porte_por_homologada(
        db, escopo_uasgs=escopo_uasgs, ids_periodo=ids_periodo
    )
    matching = {cid for cid, p in mapa.items() if p == porte_f}
    if ids_periodo is None:
        return matching
    return ids_periodo & matching


GRANULARIDADES_VALIDAS = frozenset({"mes", "quadrimestre", "ano"})
_QUAD_ROTULO = {1: "Q1", 2: "Q2", 3: "Q3"}


def _quad_de_mes(month: int) -> int:
    return (int(month) - 1) // 4 + 1


def granularidade_default(periodo: PeriodoAplicado) -> str:
    """Default de produto: mês em recortes curtos; Tudo → quadrimestre."""
    if periodo.modo in (
        PERIODO_ANO_ATUAL,
        PERIODO_ANO_ANTERIOR,
        PERIODO_QUADRIMESTRE,
        PERIODO_QUADRIMESTRE_ATUAL,
    ):
        return "mes"
    if periodo.modo == PERIODO_INTERVALO and periodo.data_inicio and periodo.data_fim:
        months = (
            (periodo.data_fim.year - periodo.data_inicio.year) * 12
            + (periodo.data_fim.month - periodo.data_inicio.month)
            + 1
        )
        return "mes" if months <= 24 else "quadrimestre"
    if periodo.modo == PERIODO_TUDO:
        return "quadrimestre"
    return "mes"


def normalizar_granularidade(
    valor: str | None,
    *,
    periodo: PeriodoAplicado,
) -> str:
    """Valida pedida pela UI; vazio → default do período."""
    raw = (valor or "").strip().lower()
    if not raw:
        return granularidade_default(periodo)
    if raw not in GRANULARIDADES_VALIDAS:
        return granularidade_default(periodo)
    return raw


# Alias histórico (testes / callers internos).
def _granularidade(periodo: PeriodoAplicado) -> str:
    return granularidade_default(periodo)


def _bucket_temporal(
    *,
    ano: int | None,
    data_eixo: str | None,
    granularidade: str,
    permitir_fallback_ano: bool = True,
) -> tuple[str, str] | None:
    """Retorna ``(chave_ordem, rotulo)`` ou ``None`` se impossível datar."""
    dt = parse_data_publicacao(data_eixo)
    gran = granularidade if granularidade in GRANULARIDADES_VALIDAS else "mes"

    if gran == "mes":
        if dt is not None:
            chave = f"{dt.year:04d}-{dt.month:02d}"
            rotulo = f"{_MES_ABREV.get(dt.month, month_abbr[dt.month])}/{dt.year}"
            return chave, rotulo
        y = int(ano or 0)
        if not permitir_fallback_ano or y <= 0:
            return None
        # Sem data no eixo: concentra no exercício (jan) — transparente na UI.
        return f"{y:04d}-01", f"jan/{y}*"

    if gran == "quadrimestre":
        if dt is not None:
            q = _quad_de_mes(dt.month)
            return f"{dt.year:04d}-Q{q}", f"{_QUAD_ROTULO[q]}/{dt.year}"
        y = int(ano or 0)
        if not permitir_fallback_ano or y <= 0:
            return None
        return f"{y:04d}-Q1", f"Q1/{y}*"

    # ano
    y = dt.year if dt is not None else (int(ano or 0) if permitir_fallback_ano else 0)
    if y <= 0:
        return None
    return f"{y:04d}", str(y)


def _meses_no_periodo(periodo: PeriodoAplicado) -> list[tuple[str, str]]:
    """Eixo completo de meses do período (mesmo sem dados)."""
    if periodo.data_inicio is None or periodo.data_fim is None:
        return []
    out: list[tuple[str, str]] = []
    y, m = periodo.data_inicio.year, periodo.data_inicio.month
    y1, m1 = periodo.data_fim.year, periodo.data_fim.month
    while (y, m) <= (y1, m1):
        chave = f"{y:04d}-{m:02d}"
        rotulo = f"{_MES_ABREV.get(m, month_abbr[m])}/{y}"
        out.append((chave, rotulo))
        if m == 12:
            y, m = y + 1, 1
        else:
            m += 1
    return out


def _quads_no_periodo(periodo: PeriodoAplicado) -> list[tuple[str, str]]:
    """Eixo completo de quadrimestres civis no recorte com datas."""
    if periodo.data_inicio is None or periodo.data_fim is None:
        return []
    out: list[tuple[str, str]] = []
    y, q = periodo.data_inicio.year, _quad_de_mes(periodo.data_inicio.month)
    y1, q1 = periodo.data_fim.year, _quad_de_mes(periodo.data_fim.month)
    while (y, q) <= (y1, q1):
        out.append((f"{y:04d}-Q{q}", f"{_QUAD_ROTULO[q]}/{y}"))
        if q == 3:
            y, q = y + 1, 1
        else:
            q += 1
    return out


def _anos_no_periodo(periodo: PeriodoAplicado) -> list[tuple[str, str]]:
    """Eixo completo de anos civis no recorte com datas."""
    if periodo.data_inicio is None or periodo.data_fim is None:
        return []
    out: list[tuple[str, str]] = []
    for y in range(periodo.data_inicio.year, periodo.data_fim.year + 1):
        out.append((f"{y:04d}", str(y)))
    return out


def evolucao_porte(
    db: Session,
    *,
    escopo_uasgs: list[str] | None,
    periodo: PeriodoAplicado | None = None,
    porte: str | None = None,
    granularidade: str | None = None,
) -> dict[str, Any]:
    """Série temporal de homologadas por porte predominante.

    ``quantidade`` = nº de contratações; ``valor`` = soma
    ``Contratacao.valor_total_homologado`` (não soma de itens).
    """
    from app.consultas.service import _ids_compra_no_periodo

    periodo = periodo or periodo_tudo()
    porte_f = normalizar_filtro_porte(porte)
    gran = normalizar_granularidade(granularidade, periodo=periodo)
    gran_rotulo = {"mes": "mês", "quadrimestre": "quadrimestre", "ano": "ano"}[gran]

    empty = {
        "periodo_aplicado": periodo.to_dict(),
        "porte_filtro": porte_f,
        "granularidade": gran,
        "granularidade_default": granularidade_default(periodo),
        "portes": list(PORTES_ORDEM) if porte_f is None else [porte_f],
        "pontos": [],
        "totais": {
            p: {"total": 0, "valor": 0.0}
            for p in (PORTES_ORDEM if porte_f is None else (porte_f,))
        },
        "unidade": "contratacao",
        "serie": "homologado",
        "fonte": "sqlite_nativo",
        "interpretacao": {
            "eixo": f"{periodo.campo_data_rotulo} · buckets por {gran_rotulo}",
            "campo_data": periodo.campo_data,
            "campo_data_rotulo": periodo.campo_data_rotulo,
            "granularidade": gran,
            "porte": (
                "Predominante por valor dos itens 07.3; "
                "homologada sem 07.3 → Não informado"
            ),
            "quantidade": "Contratações homologadas no bucket",
            "valor": "Soma do valor_total_homologado da contratação",
        },
    }

    if escopo_uasgs is not None and not escopo_uasgs:
        return empty

    ids_periodo = _ids_compra_no_periodo(
        db, escopo_uasgs=escopo_uasgs, periodo=periodo
    )
    if ids_periodo is not None and not ids_periodo:
        return empty

    tem_resultado = exists(
        select(ResultadoItem.id).where(
            ResultadoItem.id_compra == Contratacao.id_compra
        )
    )
    stmt = select(
        Contratacao.id_compra,
        Contratacao.ano,
        Contratacao.data_publicacao_pncp,
        Contratacao.data_abertura_proposta_pncp,
        Contratacao.data_encerramento_proposta_pncp,
        Contratacao.valor_total_homologado,
    ).where(or_(Contratacao.existe_resultado.is_(True), tem_resultado))
    if escopo_uasgs is not None:
        stmt = stmt.where(Contratacao.unidade_compradora.in_(escopo_uasgs))
    if ids_periodo is not None:
        stmt = stmt.where(Contratacao.id_compra.in_(list(ids_periodo)))

    rows = db.execute(stmt).all()
    if not rows:
        return empty

    mapa_porte = porte_por_homologada(
        db,
        escopo_uasgs=escopo_uasgs,
        ids_periodo={str(r[0]) for r in rows if r[0]},
    )

    portes_ativos = list(PORTES_ORDEM) if porte_f is None else [porte_f]
    acc: dict[str, dict[str, dict[str, float | int]]] = {}
    rotulos: dict[str, str] = {}
    totais = {p: {"total": 0, "valor": 0.0} for p in portes_ativos}
    # Séries mensais acompanham o eixo do filtro; ano_* usa publicação + fallback exercício.
    eixo_bucket = (
        periodo.campo_data if periodo.usa_eixo_data_pncp else "publicacao"
    )
    fallback_ano = eixo_bucket == "publicacao"

    for id_compra, ano, data_pub, data_ab, data_enc, valor_ctr in rows:
        if not id_compra:
            continue
        key_c = str(id_compra)
        p = mapa_porte.get(key_c, "Não informado")
        if porte_f is not None and p != porte_f:
            continue
        if p not in portes_ativos:
            # Porte fora do canônico (rótulo cru) — inclui se filtro Todos.
            if porte_f is None:
                portes_ativos.append(p)
                totais[p] = {"total": 0, "valor": 0.0}
            else:
                continue

        data_eixo = valor_campo_data(
            eixo_bucket,
            data_publicacao_pncp=data_pub,
            data_abertura_proposta_pncp=data_ab,
            data_encerramento_proposta_pncp=data_enc,
        )
        bucket = _bucket_temporal(
            ano=int(ano or 0) if ano is not None else None,
            data_eixo=data_eixo,
            granularidade=gran,
            permitir_fallback_ano=fallback_ano,
        )
        if bucket is None:
            continue
        chave, rotulo = bucket
        rotulos[chave] = rotulo
        if chave not in acc:
            acc[chave] = {
                pp: {"total": 0, "valor": 0.0} for pp in portes_ativos
            }
        if p not in acc[chave]:
            acc[chave][p] = {"total": 0, "valor": 0.0}
        acc[chave][p]["total"] = int(acc[chave][p]["total"]) + 1
        vh = _parse_valor_br(valor_ctr)
        if vh is not None:
            acc[chave][p]["valor"] = float(
                (Decimal(str(acc[chave][p]["valor"])) + vh).quantize(
                    Decimal("0.01")
                )
            )
            totais[p]["valor"] = float(
                (Decimal(str(totais[p]["valor"])) + vh).quantize(Decimal("0.01"))
            )
        totais[p]["total"] = int(totais[p]["total"]) + 1

    # Eixo: preenche buckets vazios no recorte com datas; senão só buckets com dado.
    if gran == "mes" and periodo.data_inicio and periodo.data_fim:
        eixo = _meses_no_periodo(periodo)
        for chave, rotulo in eixo:
            rotulos.setdefault(chave, rotulo)
            acc.setdefault(
                chave, {pp: {"total": 0, "valor": 0.0} for pp in portes_ativos}
            )
        chaves = [c for c, _ in eixo]
    elif gran == "quadrimestre" and periodo.data_inicio and periodo.data_fim:
        eixo = _quads_no_periodo(periodo)
        for chave, rotulo in eixo:
            rotulos.setdefault(chave, rotulo)
            acc.setdefault(
                chave, {pp: {"total": 0, "valor": 0.0} for pp in portes_ativos}
            )
        chaves = [c for c, _ in eixo]
    elif gran == "ano" and periodo.data_inicio and periodo.data_fim:
        eixo = _anos_no_periodo(periodo)
        for chave, rotulo in eixo:
            rotulos.setdefault(chave, rotulo)
            acc.setdefault(
                chave, {pp: {"total": 0, "valor": 0.0} for pp in portes_ativos}
            )
        chaves = [c for c, _ in eixo]
    else:
        chaves = sorted(acc.keys())

    pontos: list[dict[str, Any]] = []
    for chave in chaves:
        series = {}
        for p in portes_ativos:
            cell = (acc.get(chave) or {}).get(p) or {"total": 0, "valor": 0.0}
            series[p] = {
                "total": int(cell["total"]),
                "valor": float(cell["valor"]),
            }
        pontos.append(
            {
                "chave": chave,
                "rotulo": rotulos.get(chave, chave),
                "series": series,
            }
        )

    empty["portes"] = portes_ativos
    empty["pontos"] = pontos
    empty["totais"] = {
        p: {"total": int(totais[p]["total"]), "valor": float(totais[p]["valor"])}
        for p in portes_ativos
    }
    return empty

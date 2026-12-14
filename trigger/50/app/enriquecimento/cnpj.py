"""Cadeia CNPJ público: BrasilAPI → Minha Receita → CNPJá → Pública CNPJ.ws."""

from __future__ import annotations

import json
import re
from datetime import datetime, timezone
from typing import Any, Callable

import httpx

from app.compras.normalizers import normalizar_ni
from app.config import (
    CNPJ_PUBLICO_BRASILAPI_URL,
    CNPJ_PUBLICO_CNPJA_URL,
    CNPJ_PUBLICO_HTTP_TIMEOUT_SEC,
    CNPJ_PUBLICO_MINHARECEITA_URL,
    CNPJ_PUBLICO_PUBLICA_URL,
    USER_AGENT,
)

Fetcher = Callable[[str], dict[str, Any]]

TIPO_CNAE_PRINCIPAL = "principal"
TIPO_CNAE_SECUNDARIO = "secundario"


def _utcnow() -> datetime:
    return datetime.now(timezone.utc).replace(tzinfo=None)


def _int_or_none(val: Any) -> int | None:
    if val is None or val == "":
        return None
    try:
        return int(val)
    except (TypeError, ValueError):
        digits = re.sub(r"\D", "", str(val))
        if digits:
            try:
                return int(digits)
            except ValueError:
                return None
        return None


def _texto(val: Any) -> str | None:
    if val is None:
        return None
    if isinstance(val, dict):
        for k in ("text", "descricao", "nome", "name", "description"):
            if val.get(k):
                return str(val[k]).strip() or None
        return None
    s = str(val).strip()
    return s or None


def _data_iso(val: Any) -> str | None:
    """Normaliza data para YYYY-MM-DD quando possível; senão texto curto."""
    t = _texto(val)
    if not t:
        return None
    if len(t) >= 10 and t[4] == "-" and t[7] == "-":
        return t[:10]
    return t[:40]


def _codigo_cnae_item(item: Any) -> int | None:
    if not isinstance(item, dict):
        return _int_or_none(item)
    return _int_or_none(
        item.get("codigo")
        or item.get("id")
        or item.get("code")
        or item.get("cnae")
    )


def _descricao_cnae_item(item: Any) -> str | None:
    if not isinstance(item, dict):
        return None
    return _texto(
        item.get("descricao")
        or item.get("text")
        or item.get("description")
        or item.get("nome")
        or item.get("name")
    )


def _lista_cnaes_secundarios_bruta(src: dict[str, Any]) -> list[Any]:
    """Aceita shapes BrasilAPI / Minha Receita / CNPJá / Pública / nested estabelecimento."""
    for key in (
        "cnaes_secundarios",
        "sideActivities",
        "side_activities",
        "atividades_secundarias",
        "secondary_activities",
    ):
        val = src.get(key)
        if isinstance(val, list):
            return val
    est = src.get("estabelecimento")
    if isinstance(est, dict):
        for key in ("atividades_secundarias", "cnaes_secundarios"):
            val = est.get(key)
            if isinstance(val, list):
                return val
    return []


def _lista_qsa_bruta(src: dict[str, Any], *, fonte: str = "") -> list[Any]:
    if fonte == "cnpja" or "members" in src:
        bruto = src.get("members") or src.get("qsa") or []
    elif fonte == "publicacnpj" or "socios" in src:
        bruto = src.get("socios") or src.get("qsa") or []
    else:
        bruto = src.get("qsa") or src.get("socios") or src.get("members") or []
    return bruto if isinstance(bruto, list) else []


def normalizar_cnaes(
    *,
    codigo_principal: int | None,
    nome_principal: str | None,
    secundarios_brutos: list[Any] | None,
) -> list[dict[str, Any]]:
    """Contrato canônico: lista ordenada principal + secundários (sem duplicar código)."""
    out: list[dict[str, Any]] = []
    seen: set[int] = set()
    if codigo_principal is not None:
        out.append(
            {
                "codigo": codigo_principal,
                "descricao": nome_principal,
                "tipo": TIPO_CNAE_PRINCIPAL,
                "ordem": 0,
            }
        )
        seen.add(codigo_principal)

    ordem = 1
    for item in secundarios_brutos or []:
        codigo = _codigo_cnae_item(item)
        if codigo is None or codigo in seen:
            continue
        seen.add(codigo)
        out.append(
            {
                "codigo": codigo,
                "descricao": _descricao_cnae_item(item),
                "tipo": TIPO_CNAE_SECUNDARIO,
                "ordem": ordem,
            }
        )
        ordem += 1
    return out


def normalizar_qsa(bruto: list[Any] | None) -> list[dict[str, Any]]:
    """Contrato canônico de sócio/administrador (campos aditivos; nome obrigatório)."""
    out: list[dict[str, Any]] = []
    if not isinstance(bruto, list):
        return out
    ordem = 0
    for item in bruto:
        if not isinstance(item, dict):
            continue
        nome = (
            item.get("nome_socio")
            or item.get("nome")
            or item.get("name")
        )
        if not nome and isinstance(item.get("person"), dict):
            nome = item["person"].get("name")
        nome_t = _texto(nome)
        if not nome_t:
            continue

        qual = (
            item.get("qualificacao_socio")
            or item.get("qualificacao")
            or item.get("role")
            or item.get("qualification")
        )
        if isinstance(qual, dict):
            qual = qual.get("text") or qual.get("descricao") or qual.get("name")

        documento = (
            item.get("cnpj_cpf_do_socio")
            or item.get("cpf_cnpj_socio")
            or item.get("tax_id")
            or item.get("taxId")
            or item.get("cpf")
            or item.get("cnpj")
        )
        if not documento and isinstance(item.get("person"), dict):
            documento = item["person"].get("taxId") or item["person"].get("tax_id")

        faixa = item.get("faixa_etaria") or item.get("age") or item.get("ageGroup")
        if isinstance(faixa, dict):
            faixa = faixa.get("text") or faixa.get("descricao")

        pais = item.get("pais") or item.get("country")
        if isinstance(pais, dict):
            pais = pais.get("name") or pais.get("nome") or pais.get("text")

        out.append(
            {
                "nome": nome_t,
                "qualificacao": _texto(qual),
                "documento": _texto(documento),
                "data_entrada": _data_iso(
                    item.get("data_entrada_sociedade")
                    or item.get("data_entrada")
                    or item.get("since")
                    or item.get("entry_date")
                ),
                "faixa_etaria": _texto(faixa),
                "pais": _texto(pais),
                "identificador_socio": _int_or_none(
                    item.get("identificador_de_socio")
                    or item.get("identificador_socio")
                    or item.get("type")
                ),
                "representante_nome": _texto(
                    item.get("nome_representante_legal")
                    or item.get("representante_nome")
                ),
                "representante_documento": _texto(
                    item.get("cpf_representante_legal")
                    or item.get("representante_documento")
                ),
                "representante_qualificacao": _texto(
                    item.get("qualificacao_representante_legal")
                    or item.get("representante_qualificacao")
                ),
                "ordem": ordem,
            }
        )
        ordem += 1
    return out


def extrair_desdobramento_de_payload(
    raw: dict[str, Any],
    *,
    fonte: str,
    codigo_cnae: int | None = None,
    nome_cnae: str | None = None,
) -> dict[str, list[dict[str, Any]]]:
    """Extrai CNAEs + QSA canônicos a partir do payload bruto (qualquer fonte)."""
    adapted = raw
    if fonte == "cnpja":
        adapted = _adaptar_cnpja(raw)
    elif fonte == "publicacnpj":
        adapted = _adaptar_publica(raw)

    cod = codigo_cnae if codigo_cnae is not None else _int_or_none(adapted.get("cnae_fiscal"))
    nome = nome_cnae if nome_cnae is not None else _texto(adapted.get("cnae_fiscal_descricao"))
    # Secundários: preferir adapted (adapters), senão raw / nested.
    sec = adapted.get("cnaes_secundarios")
    if not isinstance(sec, list):
        sec = _lista_cnaes_secundarios_bruta(raw)
    if not isinstance(sec, list):
        sec = _lista_cnaes_secundarios_bruta(adapted)

    qsa_bruto = adapted.get("qsa")
    if not isinstance(qsa_bruto, list):
        qsa_bruto = _lista_qsa_bruta(raw, fonte=fonte)

    return {
        "cnaes": normalizar_cnaes(
            codigo_principal=cod,
            nome_principal=nome,
            secundarios_brutos=sec,
        ),
        "qsa": normalizar_qsa(qsa_bruto),
    }


def extrair_desdobramento_de_json(
    cnpj_dados_json: str | None,
    *,
    codigo_cnae: int | None = None,
    nome_cnae: str | None = None,
) -> dict[str, list[dict[str, Any]]]:
    """Backfill / fallback: lê ``cnpj_dados_json`` já persistido."""
    if not cnpj_dados_json:
        return {"cnaes": [], "qsa": []}
    try:
        data = json.loads(cnpj_dados_json)
    except (TypeError, ValueError, json.JSONDecodeError):
        return {"cnaes": [], "qsa": []}
    if not isinstance(data, dict):
        return {"cnaes": [], "qsa": []}
    fonte = str(data.get("fonte") or "")
    payload = data.get("payload")
    raw = payload if isinstance(payload, dict) else data
    if not isinstance(raw, dict):
        return {"cnaes": [], "qsa": []}
    return extrair_desdobramento_de_payload(
        raw,
        fonte=fonte,
        codigo_cnae=codigo_cnae,
        nome_cnae=nome_cnae,
    )


def _adaptar_cnpja(raw: dict[str, Any]) -> dict[str, Any]:
    company = raw.get("company") if isinstance(raw.get("company"), dict) else {}
    address = raw.get("address") if isinstance(raw.get("address"), dict) else {}
    main = raw.get("mainActivity") if isinstance(raw.get("mainActivity"), dict) else {}
    status = raw.get("status") if isinstance(raw.get("status"), dict) else {}
    size = company.get("size") if isinstance(company.get("size"), dict) else {}
    nature = company.get("nature") if isinstance(company.get("nature"), dict) else {}
    return {
        "cnpj": raw.get("taxId") or raw.get("cnpj"),
        "razao_social": company.get("name") or raw.get("alias"),
        "nome_fantasia": raw.get("alias"),
        "cnae_fiscal": main.get("id"),
        "cnae_fiscal_descricao": main.get("text"),
        "cnaes_secundarios": raw.get("sideActivities") or raw.get("side_activities") or [],
        "descricao_situacao_cadastral": status.get("text"),
        "municipio": address.get("city"),
        "uf": address.get("state"),
        "codigo_municipio_ibge": address.get("municipality"),
        "cep": address.get("zip"),
        "logradouro": address.get("street"),
        "numero": address.get("number"),
        "bairro": address.get("district"),
        "porte": size.get("text"),
        "natureza_juridica": nature.get("text"),
        "qsa": raw.get("members") or [],
    }


def _adaptar_publica(raw: dict[str, Any]) -> dict[str, Any]:
    est = raw.get("estabelecimento") if isinstance(raw.get("estabelecimento"), dict) else {}
    cidade = est.get("cidade") if isinstance(est.get("cidade"), dict) else {}
    estado = est.get("estado") if isinstance(est.get("estado"), dict) else {}
    atividade = (
        est.get("atividade_principal")
        if isinstance(est.get("atividade_principal"), dict)
        else {}
    )
    natureza = (
        raw.get("natureza_juridica")
        if isinstance(raw.get("natureza_juridica"), dict)
        else {}
    )
    porte = raw.get("porte") if isinstance(raw.get("porte"), dict) else {}
    secundarias = (
        est.get("atividades_secundarias")
        or raw.get("atividades_secundarias")
        or est.get("cnaes_secundarios")
        or []
    )
    return {
        "cnpj": est.get("cnpj") or raw.get("cnpj"),
        "razao_social": raw.get("razao_social"),
        "nome_fantasia": est.get("nome_fantasia"),
        "cnae_fiscal": atividade.get("id"),
        "cnae_fiscal_descricao": atividade.get("descricao"),
        "cnaes_secundarios": secundarias if isinstance(secundarias, list) else [],
        "descricao_situacao_cadastral": est.get("situacao_cadastral"),
        "municipio": cidade.get("nome"),
        "uf": estado.get("sigla"),
        "codigo_municipio_ibge": cidade.get("ibge_id"),
        "cep": est.get("cep"),
        "logradouro": est.get("logradouro"),
        "numero": est.get("numero"),
        "bairro": est.get("bairro"),
        "natureza_juridica": natureza.get("descricao"),
        "porte": porte.get("descricao"),
        "qsa": raw.get("socios") or [],
    }


def mapear_payload_cnpj(raw: dict[str, Any], *, fonte: str, ni_fallback: str | None = None) -> dict[str, Any]:
    adapted = raw
    if fonte == "cnpja":
        adapted = _adaptar_cnpja(raw)
    elif fonte == "publicacnpj":
        adapted = _adaptar_publica(raw)

    ni = normalizar_ni(adapted.get("cnpj") or adapted.get("ni") or ni_fallback)
    if not ni or len(ni) != 14:
        raise ValueError("Payload CNPJ sem identificador válido")

    cep_digits = re.sub(r"\D", "", str(adapted.get("cep") or ""))
    codigo_cnae = _int_or_none(adapted.get("cnae_fiscal"))
    nome_cnae = _texto(adapted.get("cnae_fiscal_descricao"))
    desdobramento = extrair_desdobramento_de_payload(
        raw,
        fonte=fonte,
        codigo_cnae=codigo_cnae,
        nome_cnae=nome_cnae,
    )
    return {
        "ni": ni,
        "razao_social": _texto(adapted.get("razao_social")),
        "nome_fantasia": _texto(adapted.get("nome_fantasia")),
        "porte": _texto(adapted.get("porte")),
        "situacao_cadastral": _texto(
            adapted.get("descricao_situacao_cadastral")
            or adapted.get("situacao_cadastral")
        ),
        "natureza_juridica": _texto(adapted.get("natureza_juridica")),
        "codigo_cnae": codigo_cnae,
        "nome_cnae": nome_cnae,
        "uf": (_texto(adapted.get("uf")) or "").upper()[:2] or None,
        "municipio": _texto(adapted.get("municipio")),
        "codigo_municipio_ibge": _int_or_none(adapted.get("codigo_municipio_ibge")),
        "cep": cep_digits.zfill(8) if len(cep_digits) >= 7 else (cep_digits or None),
        "logradouro": _texto(adapted.get("logradouro")),
        "numero": _texto(adapted.get("numero")),
        "bairro": _texto(adapted.get("bairro")),
        "fonte_cnpj": fonte,
        "cnpj_dados_json": json.dumps(
            {"fonte": fonte, "payload": raw}, ensure_ascii=False, default=str
        ),
        "cnpj_enriquecido_em": _utcnow(),
        "cnpj_pendente": False,
        "cnpj_ultimo_erro": None,
        "cnaes": desdobramento["cnaes"],
        "qsa": desdobramento["qsa"],
    }


def _http_get_json(url: str) -> dict[str, Any]:
    with httpx.Client(
        timeout=CNPJ_PUBLICO_HTTP_TIMEOUT_SEC,
        follow_redirects=True,
        headers={"Accept": "application/json", "User-Agent": USER_AGENT},
    ) as client:
        resp = client.get(url)
        if resp.status_code == 404:
            raise LookupError("CNPJ não encontrado")
        if resp.status_code >= 400:
            raise RuntimeError(f"HTTP {resp.status_code}")
        data = resp.json()
        if not isinstance(data, dict):
            raise ValueError("Resposta inválida")
        return data


def fontes_cnpj(ni: str) -> list[tuple[str, str]]:
    return [
        ("brasilapi", f"{CNPJ_PUBLICO_BRASILAPI_URL.rstrip('/')}/{ni}"),
        ("minhareceita", f"{CNPJ_PUBLICO_MINHARECEITA_URL.rstrip('/')}/{ni}"),
        ("cnpja", f"{CNPJ_PUBLICO_CNPJA_URL.rstrip('/')}/{ni}"),
        ("publicacnpj", f"{CNPJ_PUBLICO_PUBLICA_URL.rstrip('/')}/{ni}"),
    ]


def _cadeia_http(ni: str) -> list[tuple[str, Fetcher]]:
    out: list[tuple[str, Fetcher]] = []
    for nome, url in fontes_cnpj(ni):
        out.append((nome, lambda _ni, u=url: _http_get_json(u)))
    return out


def consultar_cnpj_publico(
    cnpj: str,
    *,
    fetchers: list[tuple[str, Fetcher]] | None = None,
) -> dict[str, Any]:
    """Percorre a cadeia. LookupError se não encontrado; RuntimeError se todas falham."""
    ni = normalizar_ni(cnpj)
    if not ni or len(ni) != 14:
        raise ValueError("Informe um CNPJ válido (14 dígitos)")

    cadeia = fetchers if fetchers is not None else _cadeia_http(ni)
    erros: list[str] = []
    for fonte, fetch in cadeia:
        try:
            raw = fetch(ni)
            return mapear_payload_cnpj(raw, fonte=fonte, ni_fallback=ni)
        except LookupError:
            raise
        except Exception as exc:  # noqa: BLE001 — tenta próxima fonte
            erros.append(f"{fonte}: {exc}")

    raise RuntimeError(
        "Falha ao consultar CNPJ (todas as fontes indisponíveis) — " + "; ".join(erros)
    )

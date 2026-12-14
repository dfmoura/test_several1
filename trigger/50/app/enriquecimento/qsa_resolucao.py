"""Resolução QSA PJ (raiz 8 + nome) → CNPJ 14 via IA → validação API free → enrich.

Lightsail: resolução unitária sob demanda; lote (fase 3) é job próprio —
nunca mistura com coleta 07 nem com o lote CNPJ da fase 2.
API free só é chamada com CNPJ de 14 dígitos.
"""

from __future__ import annotations

import json
import re
import time
import unicodedata
from datetime import datetime, timezone
from typing import Any, Callable

from sqlalchemy import select
from sqlalchemy.orm import Session

from app import config as app_config
from app.compras.normalizers import normalizar_ni
from app.database import CnpjResolucaoQsa, CnpjResolucaoQsaOrigem, Fornecedor
from app.enriquecimento.cnpj import consultar_cnpj_publico
from app.enriquecimento.service import enriquecer_cnpj
from app.ia_client import ChatMessage, carregar_cadeia, ia_client

STATUS_PENDENTE = "pendente"
STATUS_VALIDADO = "validado"
STATUS_ENRIQUECIDO = "enriquecido"
STATUS_FALHA = "falha"
STATUS_AMBIGUO = "ambiguo"

METODO_IA = "ia"
METODO_MANUAL = "manual"


def _utcnow() -> datetime:
    return datetime.now(timezone.utc).replace(tzinfo=None)


def normalizar_nome_empresa(nome: str | None) -> str:
    raw = (nome or "").strip().upper()
    if not raw:
        return ""
    # Remove acentos para match estável.
    nfkd = unicodedata.normalize("NFKD", raw)
    sem_acento = "".join(c for c in nfkd if not unicodedata.combining(c))
    return re.sub(r"\s+", " ", sem_acento).strip()


def documento_raiz_pj(documento: str | None) -> str | None:
    """Retorna raiz 8 se o documento for CNPJ-raiz de sócio PJ; senão None."""
    if not documento:
        return None
    digits = re.sub(r"\D", "", str(documento))
    if len(digits) == 8:
        return digits
    return None


def _dv_cnpj(digitos: str, pesos: list[int]) -> str:
    total = sum(int(d) * p for d, p in zip(digitos, pesos, strict=True))
    resto = total % 11
    return "0" if resto < 2 else str(11 - resto)


def calcular_cnpj_com_dv(base12: str) -> str | None:
    """Completa dígitos verificadores oficiais a partir dos 12 primeiros."""
    base = re.sub(r"\D", "", str(base12 or ""))
    if len(base) != 12 or not base.isdigit():
        return None
    d1 = _dv_cnpj(base, [5, 4, 3, 2, 9, 8, 7, 6, 5, 4, 3, 2])
    d2 = _dv_cnpj(base + d1, [6, 5, 4, 3, 2, 9, 8, 7, 6, 5, 4, 3, 2])
    return base + d1 + d2


def cnpj_dv_valido(ni: str | None) -> bool:
    digits = re.sub(r"\D", "", str(ni or ""))
    if len(digits) != 14 or not digits.isdigit():
        return False
    return calcular_cnpj_com_dv(digits[:12]) == digits


def normalizar_candidato_cnpj14(ni: str | None, *, raiz: str) -> str | None:
    """Garante 14 dígitos com raiz correta e DV oficial.

    A IA às vezes erra só o DV (ex.: ...000100). Recalcular o DV a partir
    da base de 12 dígitos não é busca por 8 — é correção matemática antes
    da API free (que rejeita CNPJ inválido com HTTP 400).
    """
    digits = re.sub(r"\D", "", str(ni or ""))
    if len(digits) != 14 or not digits.isdigit():
        return None
    if not digits.startswith(raiz):
        return None
    if cnpj_dv_valido(digits):
        return digits
    return calcular_cnpj_com_dv(digits[:12])


def classificar_qsa_item(item: dict[str, Any]) -> str:
    doc = item.get("documento")
    if documento_raiz_pj(doc):
        return "pj"
    if doc and "***" in str(doc):
        return "pf"
    digits = re.sub(r"\D", "", str(doc or ""))
    if len(digits) == 14:
        return "pj_completo"
    if len(digits) == 11:
        return "pf"
    return "outro"


def _nomes_compativeis(nome_fila: str, razao: str | None) -> bool:
    a = normalizar_nome_empresa(nome_fila)
    b = normalizar_nome_empresa(razao)
    if not a or not b:
        return False
    if a == b:
        return True
    if a in b or b in a:
        return True
    # Tokens significativos (≥4) — overlap mínimo.
    ta = {t for t in a.split() if len(t) >= 4}
    tb = {t for t in b.split() if len(t) >= 4}
    if not ta or not tb:
        return False
    inter = ta & tb
    return len(inter) >= max(1, min(2, len(ta), len(tb)))


def _extrair_cnpj_da_resposta_ia(texto: str | None) -> str | None:
    if not texto:
        return None
    raw = texto.strip()
    # Tenta JSON puro ou bloco com cnpj.
    try:
        # Remove fences markdown comuns.
        if "```" in raw:
            raw = re.sub(r"```(?:json)?", "", raw).replace("```", "").strip()
        data = json.loads(raw)
        if isinstance(data, dict):
            cand = data.get("cnpj") or data.get("ni") or data.get("cnpj_completo")
            ni = normalizar_ni(cand)
            if ni and len(ni) == 14:
                return ni
    except (TypeError, ValueError, json.JSONDecodeError):
        pass
    # Fallback: primeiro bloco de 14 dígitos no texto.
    digits = re.sub(r"\D", "", raw)
    # Procura sequência de 14.
    for m in re.finditer(r"\d{14}", digits):
        return m.group(0)
    # Texto com pontuação: junta e tenta achar 14 consecutivos no original limpo.
    only = re.findall(r"\d+", raw)
    joined = "".join(only)
    if len(joined) >= 14:
        return joined[:14]
    return None


def resolucao_para_api(row: CnpjResolucaoQsa | None) -> dict[str, Any] | None:
    if row is None:
        return None
    return {
        "id": row.id,
        "raiz": row.raiz,
        "nome": row.nome,
        "ni": row.ni_14,
        "status": row.status,
        "metodo": row.metodo,
        "fonte_validacao": row.fonte_validacao,
        "ultimo_erro": row.ultimo_erro,
        "enriquecido_em": row.enriquecido_em.isoformat() if row.enriquecido_em else None,
    }


def obter_resolucao(
    db: Session,
    *,
    raiz: str,
    nome: str,
) -> CnpjResolucaoQsa | None:
    nn = normalizar_nome_empresa(nome)
    if not raiz or not nn:
        return None
    return db.scalar(
        select(CnpjResolucaoQsa).where(
            CnpjResolucaoQsa.raiz == raiz,
            CnpjResolucaoQsa.nome_normalizado == nn,
        )
    )


def enfileirar_socio_pj(
    db: Session,
    *,
    raiz: str,
    nome: str,
    qualificacao: str | None = None,
    fornecedor_origem_id: int | None = None,
    commit: bool = False,
) -> CnpjResolucaoQsa | None:
    """Upsert leve na fila — sem IA e sem API free."""
    raiz_ok = documento_raiz_pj(raiz) or (raiz if len(raiz or "") == 8 and raiz.isdigit() else None)
    nome_t = (nome or "").strip()
    nn = normalizar_nome_empresa(nome_t)
    if not raiz_ok or not nn:
        return None

    row = obter_resolucao(db, raiz=raiz_ok, nome=nome_t)
    if row is None:
        row = CnpjResolucaoQsa(
            raiz=raiz_ok,
            nome=nome_t[:200],
            nome_normalizado=nn[:200],
            qualificacao=(qualificacao or None),
            status=STATUS_PENDENTE,
        )
        db.add(row)
        db.flush()
    else:
        if qualificacao and not row.qualificacao:
            row.qualificacao = qualificacao[:120]

    if fornecedor_origem_id is not None:
        existe = db.scalar(
            select(CnpjResolucaoQsaOrigem).where(
                CnpjResolucaoQsaOrigem.resolucao_id == row.id,
                CnpjResolucaoQsaOrigem.fornecedor_id == fornecedor_origem_id,
            )
        )
        if existe is None:
            db.add(
                CnpjResolucaoQsaOrigem(
                    resolucao_id=row.id,
                    fornecedor_id=fornecedor_origem_id,
                )
            )
    if commit:
        db.commit()
        db.refresh(row)
    else:
        db.flush()
    return row


def enfileirar_qsa_do_fornecedor(
    db: Session,
    fornecedor: Fornecedor,
    *,
    qsa_items: list[dict[str, Any]] | None = None,
    commit: bool = False,
) -> int:
    """Enfileira sócios PJ a partir da lista canônica ou das linhas já persistidas."""
    n = 0
    items = qsa_items
    if items is None:
        items = [
            {
                "nome": r.nome,
                "documento": r.documento,
                "qualificacao": r.qualificacao,
            }
            for r in (fornecedor.qsa or [])
        ]
    for item in items or []:
        raiz = documento_raiz_pj(item.get("documento"))
        if not raiz:
            continue
        row = enfileirar_socio_pj(
            db,
            raiz=raiz,
            nome=str(item.get("nome") or ""),
            qualificacao=item.get("qualificacao"),
            fornecedor_origem_id=fornecedor.id,
            commit=False,
        )
        if row:
            n += 1
    if commit and n:
        db.commit()
    return n


def anexar_resolucao_aos_qsa(
    db: Session,
    qsa: list[dict[str, Any]],
) -> list[dict[str, Any]]:
    """Enriquece itens QSA da API com tipo_pessoa / raiz / resolucao (aditivo)."""
    out: list[dict[str, Any]] = []
    for item in qsa:
        row = dict(item)
        tipo = classificar_qsa_item(row)
        row["tipo_pessoa"] = tipo
        raiz = documento_raiz_pj(row.get("documento"))
        row["raiz_cnpj"] = raiz
        if raiz and row.get("nome"):
            res = obter_resolucao(db, raiz=raiz, nome=str(row["nome"]))
            row["resolucao"] = resolucao_para_api(res)
            row["pode_resolver"] = True
        else:
            row["resolucao"] = None
            row["pode_resolver"] = False
        out.append(row)
    return out


def _pedir_cnpj_ia(
    db: Session,
    *,
    nome: str,
    raiz: str,
    qualificacao: str | None,
) -> tuple[str | None, dict[str, Any]]:
    prompt = (
        "Complete o CNPJ brasileiro (14 dígitos) da empresa abaixo.\n"
        "Regras obrigatórias:\n"
        "1) Responda APENAS JSON válido, sem markdown.\n"
        '2) Formato: {"cnpj":"14digitos","razao_social":"..."}\n'
        "3) cnpj sem pontuação, exatamente 14 dígitos.\n"
        f"4) cnpj DEVE começar com a raiz {raiz}.\n"
        "5) Os 2 últimos dígitos DEVEM ser os dígitos verificadores corretos do CNPJ "
        "(não invente 00; calcule o DV oficial).\n"
        "6) Prefira o estabelecimento matriz (ordem 0001) se houver dúvida.\n"
        f"raiz: {raiz}\n"
        f"nome: {nome}\n"
        f"qualificacao: {qualificacao or ''}\n"
    )
    result = ia_client.chat(
        [
            ChatMessage(
                role="system",
                content=(
                    "Você é especialista em cadastro CNPJ da Receita Federal. "
                    "Nunca devolva CNPJ com dígito verificador inválido. Só JSON."
                ),
            ),
            ChatMessage(role="user", content=prompt),
        ],
        purpose="qsa_cnpj_raiz",
        db=db,
    )
    meta = {
        "ok": result.ok,
        "provedor_id": result.provedor_id,
        "provedor_nome": result.provedor_nome,
        "erro": result.erro,
        "texto": (result.texto or "")[:500],
    }
    if not result.ok:
        return None, meta
    ni = _extrair_cnpj_da_resposta_ia(result.texto)
    return ni, meta


def resolver_socio_pj(
    db: Session,
    *,
    raiz: str,
    nome: str,
    qualificacao: str | None = None,
    fornecedor_origem_id: int | None = None,
    forcar: bool = False,
) -> dict[str, Any]:
    """IA → API free (14) → enrich. Sob demanda."""
    row = enfileirar_socio_pj(
        db,
        raiz=raiz,
        nome=nome,
        qualificacao=qualificacao,
        fornecedor_origem_id=fornecedor_origem_id,
        commit=False,
    )
    if row is None:
        raise ValueError("Informe raiz (8 dígitos) e nome do sócio PJ.")

    if (
        not forcar
        and row.status == STATUS_ENRIQUECIDO
        and row.ni_14
        and len(row.ni_14) == 14
    ):
        return {
            "ok": True,
            "cache": True,
            "resolucao": resolucao_para_api(row),
            "ni": row.ni_14,
        }

    # 1) IA completa 14
    ni_ia, meta_ia = _pedir_cnpj_ia(
        db,
        nome=row.nome,
        raiz=row.raiz,
        qualificacao=row.qualificacao,
    )
    if not ni_ia or len(ni_ia) != 14:
        row.status = STATUS_FALHA
        row.ultimo_erro = (
            meta_ia.get("erro")
            or "IA não retornou CNPJ de 14 dígitos."
        )[:2000]
        row.provedor_ia_id = meta_ia.get("provedor_id")
        row.provedor_ia_nome = meta_ia.get("provedor_nome")
        db.commit()
        return {
            "ok": False,
            "erro": row.ultimo_erro,
            "resolucao": resolucao_para_api(row),
        }

    ni_norm = normalizar_candidato_cnpj14(ni_ia, raiz=row.raiz)
    if not ni_norm:
        row.status = STATUS_AMBIGUO
        row.ni_14 = ni_ia
        row.metodo = METODO_IA
        row.provedor_ia_id = meta_ia.get("provedor_id")
        row.provedor_ia_nome = meta_ia.get("provedor_nome")
        row.ultimo_erro = (
            "CNPJ da IA inválido ou não inicia com a raiz do QSA "
            f"(recebido: {ni_ia})."
        )
        row.resolvido_em = _utcnow()
        db.commit()
        return {
            "ok": False,
            "erro": row.ultimo_erro,
            "resolucao": resolucao_para_api(row),
        }

    ni_ia = ni_norm

    # 2) API free só com 14 (já com DV válido)
    try:
        mapped = consultar_cnpj_publico(ni_ia)
    except Exception as exc:  # noqa: BLE001
        row.status = STATUS_FALHA
        row.ni_14 = ni_ia
        row.metodo = METODO_IA
        row.provedor_ia_id = meta_ia.get("provedor_id")
        row.provedor_ia_nome = meta_ia.get("provedor_nome")
        row.ultimo_erro = f"Falha na API free: {exc}"[:2000]
        row.resolvido_em = _utcnow()
        db.commit()
        return {
            "ok": False,
            "erro": row.ultimo_erro,
            "resolucao": resolucao_para_api(row),
        }

    razao = mapped.get("razao_social")
    if not _nomes_compativeis(row.nome, razao):
        row.status = STATUS_AMBIGUO
        row.ni_14 = ni_ia
        row.metodo = METODO_IA
        row.fonte_validacao = mapped.get("fonte_cnpj")
        row.provedor_ia_id = meta_ia.get("provedor_id")
        row.provedor_ia_nome = meta_ia.get("provedor_nome")
        row.ultimo_erro = (
            f"Razão social da API ({razao or '—'}) não confere com o nome do QSA."
        )[:2000]
        row.resolvido_em = _utcnow()
        row.validado_em = None
        db.commit()
        return {
            "ok": False,
            "erro": row.ultimo_erro,
            "resolucao": resolucao_para_api(row),
            "razao_api": razao,
        }

    # 3) Enrich (pipeline existente) — commit próprio; reanexa a linha da fila.
    rid = row.id
    try:
        enriquecer_cnpj(db, ni_ia, forcar=False)
    except Exception as exc:  # noqa: BLE001
        row = db.get(CnpjResolucaoQsa, rid)
        if row is None:
            raise
        row.status = STATUS_VALIDADO
        row.ni_14 = ni_ia
        row.metodo = METODO_IA
        row.fonte_validacao = mapped.get("fonte_cnpj")
        row.provedor_ia_id = meta_ia.get("provedor_id")
        row.provedor_ia_nome = meta_ia.get("provedor_nome")
        row.resolvido_em = _utcnow()
        row.validado_em = _utcnow()
        row.ultimo_erro = f"Validado, mas enrich falhou: {exc}"[:2000]
        db.commit()
        return {
            "ok": False,
            "erro": row.ultimo_erro,
            "resolucao": resolucao_para_api(row),
            "ni": ni_ia,
        }

    row = db.get(CnpjResolucaoQsa, rid)
    if row is None:
        raise RuntimeError("Resolução QSA sumiu após enrich.")
    row.status = STATUS_ENRIQUECIDO
    row.ni_14 = ni_ia
    row.metodo = METODO_IA
    row.fonte_validacao = mapped.get("fonte_cnpj")
    row.provedor_ia_id = meta_ia.get("provedor_id")
    row.provedor_ia_nome = meta_ia.get("provedor_nome")
    row.resolvido_em = _utcnow()
    row.validado_em = _utcnow()
    row.enriquecido_em = _utcnow()
    row.ultimo_erro = None
    db.commit()
    db.refresh(row)
    return {
        "ok": True,
        "cache": False,
        "ni": ni_ia,
        "razao_social": razao,
        "resolucao": resolucao_para_api(row),
    }


def resumo_fila_resolucao(db: Session) -> dict[str, Any]:
    from sqlalchemy import func

    rows = db.execute(
        select(CnpjResolucaoQsa.status, func.count())
        .group_by(CnpjResolucaoQsa.status)
    ).all()
    por_status = {str(s): int(c) for s, c in rows}
    total = sum(por_status.values())
    return {"total": total, "por_status": por_status}


def ia_pronta_para_qsa(db: Session) -> bool:
    """True se há cadeia de IA (provedores ativos ou fallback env)."""
    try:
        return bool(carregar_cadeia(db))
    except Exception:  # noqa: BLE001
        return False


def orcamento_job_qsa() -> dict[str, Any]:
    """Orçamento efetivo da fase 3 (hook automático + defaults manuais)."""
    lim = max(0, int(getattr(app_config, "QSA_CNPJ_JOB_LIMIT", 0) or 0))
    return {
        "habilitado": lim > 0,
        "limit": lim,
        "max_sec": max(0.0, float(getattr(app_config, "QSA_CNPJ_JOB_MAX_SEC", 0) or 0)),
        "intervalo_sec": max(
            0.0, float(getattr(app_config, "QSA_CNPJ_JOB_INTERVALO_SEC", 0) or 0)
        ),
        "backoff_sec": max(
            0.0, float(getattr(app_config, "QSA_CNPJ_JOB_BACKOFF_SEC", 0) or 0)
        ),
        "manual_default_limit": max(
            1,
            int(getattr(app_config, "QSA_CNPJ_JOB_MANUAL_DEFAULT_LIMIT", 20) or 20),
        ),
    }


def listar_pendentes_resolucao(
    db: Session, *, limit: int = 20
) -> list[CnpjResolucaoQsa]:
    """Fila automática: só ``pendente`` (falha/ambíguo ficam para a UI)."""
    lim = max(1, min(int(limit), 100))
    return list(
        db.scalars(
            select(CnpjResolucaoQsa)
            .where(CnpjResolucaoQsa.status == STATUS_PENDENTE)
            .order_by(CnpjResolucaoQsa.id.asc())
            .limit(lim)
        ).all()
    )


def processar_pendentes_qsa(
    db: Session,
    *,
    limit: int = 20,
    intervalo_sec: float | None = None,
    backoff_sec: float | None = None,
    max_sec: float | None = None,
    on_item: Callable[[str, bool, str | None], None] | None = None,
    exigir_ia: bool = True,
) -> dict[str, Any]:
    """Processa lote da fila QSA→CNPJ. Falhas individuais não interrompem o lote.

    Não mistura com coleta 07 nem fase 2: caller deve garantir mutex/orçamento.
    """
    lim = max(0, min(int(limit), 100))
    if lim <= 0:
        return {
            "ok": True,
            "total": 0,
            "ok_count": 0,
            "erros": 0,
            "detalhes": [],
            "motivo_parada": "pulado",
            "processados": 0,
            "pulado": True,
        }

    if exigir_ia and not ia_pronta_para_qsa(db):
        return {
            "ok": False,
            "total": 0,
            "ok_count": 0,
            "erros": 0,
            "detalhes": [],
            "motivo_parada": "sem_ia",
            "processados": 0,
            "pulado": True,
            "erro": "Nenhum provedor de IA ativo (Setup) e sem fallback env.",
        }

    fila = listar_pendentes_resolucao(db, limit=lim)
    if not fila:
        return {
            "ok": True,
            "total": 0,
            "ok_count": 0,
            "erros": 0,
            "detalhes": [],
            "motivo_parada": "fila_vazia",
            "processados": 0,
        }

    intervalo = (
        float(app_config.QSA_CNPJ_JOB_INTERVALO_SEC)
        if intervalo_sec is None
        else float(intervalo_sec)
    )
    backoff = (
        float(app_config.QSA_CNPJ_JOB_BACKOFF_SEC)
        if backoff_sec is None
        else float(backoff_sec)
    )
    teto = None if max_sec is None or max_sec <= 0 else float(max_sec)
    t0 = time.monotonic()
    ok = erros = 0
    detalhes: list[dict[str, Any]] = []
    ultimo_ok: bool | None = None
    motivo_parada = "lote"
    processados = 0

    for i, row in enumerate(fila):
        if teto is not None and (time.monotonic() - t0) >= teto:
            motivo_parada = "tempo"
            break
        if i > 0 and ultimo_ok is not None:
            espera = intervalo if ultimo_ok else max(intervalo, backoff)
            if espera > 0:
                if teto is not None and (time.monotonic() - t0 + espera) >= teto:
                    motivo_parada = "tempo"
                    break
                time.sleep(espera)

        rotulo = f"{row.raiz}:{row.nome_normalizado[:40]}"
        try:
            out = resolver_socio_pj(
                db,
                raiz=row.raiz,
                nome=row.nome,
                qualificacao=row.qualificacao,
                forcar=False,
            )
            if out.get("ok"):
                ok += 1
                ultimo_ok = True
                detalhes.append(
                    {
                        "id": row.id,
                        "raiz": row.raiz,
                        "ok": True,
                        "ni": out.get("ni"),
                        "cache": bool(out.get("cache")),
                    }
                )
                if on_item:
                    on_item(rotulo, True, None)
            else:
                erros += 1
                ultimo_ok = False
                err = str(out.get("erro") or "falha")[:300]
                detalhes.append(
                    {"id": row.id, "raiz": row.raiz, "ok": False, "erro": err}
                )
                if on_item:
                    on_item(rotulo, False, err)
        except Exception as exc:  # noqa: BLE001 — um item não derruba o lote
            erros += 1
            ultimo_ok = False
            err = str(exc)[:300]
            detalhes.append(
                {"id": row.id, "raiz": row.raiz, "ok": False, "erro": err}
            )
            if on_item:
                on_item(rotulo, False, err)
        processados += 1
    else:
        motivo_parada = "lote" if len(fila) >= lim else "fila_vazia"

    return {
        "ok": True,
        "total": processados,
        "ok_count": ok,
        "erros": erros,
        "detalhes": detalhes,
        "motivo_parada": motivo_parada,
        "processados": processados,
        "fila_oferecida": len(fila),
    }


def tentar_resolver_qsa_pos_fase2(
    db: Session,
    *,
    limit: int | None = None,
    max_sec: float | None = None,
) -> dict[str, Any]:
    """Hook fase 3 após fase 2 — nunca levanta; LIMIT=0 = desligado.

    Usa o job QSA (mutex próprio) para não concorrer com o job CNPJ manual.
    ``db`` é só para checagem de IA / orçamento; o job abre sessão própria.
    """
    _ = db
    lim = (
        int(limit)
        if limit is not None
        else max(0, int(getattr(app_config, "QSA_CNPJ_JOB_LIMIT", 0) or 0))
    )
    if lim <= 0:
        return {
            "ok": True,
            "pulado": True,
            "motivo_parada": "pulado",
            "total": 0,
            "ok_count": 0,
            "erros": 0,
        }
    teto = (
        float(max_sec)
        if max_sec is not None
        else float(getattr(app_config, "QSA_CNPJ_JOB_MAX_SEC", 0) or 0)
    )
    try:
        from app.enriquecimento import job as job_cnpj
        from app.enriquecimento import job_qsa

        if job_cnpj.status.get("running"):
            return {
                "ok": True,
                "pulado": True,
                "motivo_parada": "job_cnpj_ocupado",
                "total": 0,
                "ok_count": 0,
                "erros": 0,
            }
        result = job_qsa.iniciar_e_executar(limit=lim, max_sec=teto or None)
        return {**result, "pulado": bool(result.get("pulado"))}
    except RuntimeError as exc:
        return {
            "ok": True,
            "pulado": True,
            "motivo_parada": "ocupado",
            "erro": str(exc)[:300],
            "total": 0,
            "ok_count": 0,
            "erros": 0,
        }
    except Exception as exc:  # noqa: BLE001 — fase 3 nunca derruba 07/fase 2
        return {
            "ok": False,
            "pulado": True,
            "motivo_parada": "erro",
            "erro": str(exc)[:300],
            "total": 0,
            "ok_count": 0,
            "erros": 0,
        }

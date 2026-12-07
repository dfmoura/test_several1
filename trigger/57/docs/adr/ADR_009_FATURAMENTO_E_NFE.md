# ADR-009 — Faturamento e NF-e de saída

**Status:** Aceito  
**Data:** 2026-11-13  
**Módulo:** Faturamento · Fiscal saída  
**Mapa:** [`../mapas/MAPA_FATURAMENTO.md`](../mapas/MAPA_FATURAMENTO.md)

---

## Contexto

Faturar = transformar venda confirmada em documento comercial (`FAT-`) + cobrança (`TIT`/`COB`) + plano fiscal (`DFS` NF-e), sem inventar numeração SEFAZ e sem misturar eixos.

## Decisão

```
VEN CONFIRMADA
  → preview (humano)
  → FAT CONFIRMADO
       ├─ TIT origem=FATURA (1..N pela condição)
       └─ DFS NFE PLANEJADO
  → POST emitir (após commit)
       ├─ local stub/prévia
       └─ homolog/prod SEFAZ + A1
  → DFS AUTORIZADO oficial → MOV SAIDA_VENDA
```

| Escolha | Motivo |
|---------|--------|
| FAT não espera SEFAZ | Cobrança não pode travar por instabilidade do fisco |
| Numeração só na resposta | ERP nunca inventa NF oficial |
| Estoque na autorização oficial | Prévia/stub não baixam |
| CFOP / NCM / CRT da empresa | Payload montado a partir de cadastros |
| 1 FAT vigente : 1 VEN (fase 1) | Simplicidade; parcial = ADR futura |
| Estorno comercial | Só enquanto NF não oficial |

### Eixos (não misturar)

| Eixo | Objeto | Fecha |
|------|--------|-------|
| Comercial/financeiro | FAT → TIT → BX | dinheiro |
| Fiscal | DFS | autorização oficial |
| Estoque | MOV SAIDA_VENDA | autorização oficial |

### Natureza gerencial (lite)

Receita de revenda: folha sugerida `1.01.02` (parametrizável). Compra estoque no pagar: grupo não-resultado de fornecedor estoque (ex. `5.06` conceitual) — catálogo mínimo na BL de financeiro.

## Proibido

1. Gravar chave/número inventados como oficiais.
2. Baixar estoque no commit do FAT.
3. Apagar FAT (usar ESTORNADO).
4. Emitir sem A1 apto em homolog/prod.

## Aceite

- [x] FAT cria TIT mesmo se emissão falhar _(TIT no commit do FAT; DFS PLANEJADO)_
- [x] Stub não move estoque
- [x] AUTORIZADO (lab local) move estoque 1× (idempotente)
- [ ] AUTORIZADO SEFAZ homolog _(BL-020)_

### Emenda 2026-12-01 — BL-024 eco rolos/caixas na NF

- AUTORIZADO: além de `SAIDA_VENDA`, volumes da venda → `BAIXADO`.
- XML: `infAdProd` com composição de rolos; `transp/vol` com `n_caixas` da venda (espécie CAIXA).
- Estorno/cancelamento oficial: volumes voltam a `DISPONIVEL` com o ESTORNO_SAIDA_VENDA.

### Emenda 2026-12-06 — pré-recebimento libera FAT (ADR-018)

- Gate opcional de produto: com `CHECKOUT_REQUIRE_PAGAMENTO=true`, **Confirmar faturamento** exige `venda.cobranca_status` ∈ {`PAGA`,`DISPENSADA`}.
- `DISPENSADA` = legado / opt-out — não exige bolepix.
- Cobrança Inter fica na VEN (pré-FAT); FAT continua sem esperar SEFAZ.
- Detalhe: ADR_018.

### Emenda 2026-12-07 — TIT liquida com pré-recebimento (BL-042)

- No commit do FAT: se VEN `PAGA` → TIT nasce `BAIXADO` (`baixa_origem=PRE_RECEBIMENTO`); se `DISPENSADA` → TIT `ABERTO` (baixa manual BL-013).
- Eixo fiscal intacto (DFS/SEFAZ/estoque). Estorno comercial cancela o espelho TIT.
- Detalhe: ADR_018 emenda BL-042.

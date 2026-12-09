# ADR — Cancelamento de PED (cascata inversa v1)

**Status:** Aceito  
**Data:** 2026-12-09  
**Norma:** `../32` — `GERACAO_PEDIDO.txt` · estudo 32 (primeiro encerra/estorna OP, depois o PED)  
**Relacionados:** [`ADR_PRODUCAO_PED_OP_ESTOQUE.md`](ADR_PRODUCAO_PED_OP_ESTOQUE.md) · [`MAPA_FLUXO_POS_ORC.md`](MAPA_FLUXO_POS_ORC.md) · [`ADR_FATURAMENTO_COBRANCA.md`](ADR_FATURAMENTO_COBRANCA.md) · [`ADR_ENTREGA_EXPEDICAO.md`](ADR_ENTREGA_EXPEDICAO.md)

---

## Contexto

A OP aberta **sem** MOV já pode voltar ao pedido (`devolver-ao-pedido` → OP `CANCELADA`, PED `LIBERADO`). O status `Pedido::STATUS_CANCELADO` existia no modelo e nas guardas de leitura (faturar, expedir, caixa), mas **nenhum fluxo o gravava**. Faltava o segundo degrau comercial: encerrar o PED quando a operação não for mais necessária.

## Decisão

```
OP ABERTA sem MOV
  → devolver-ao-pedido (já existente)
  → PED LIBERADO
  → POST /pedidos/{id}/cancelar (motivo ≥ 3)
  → PED CANCELADO + itens CANCELADO
  → ORC intacto · sinal intacto · sem MOV · OP histórica preservada
```

| Escolha | Motivo |
|---------|--------|
| **Só `LIBERADO` na v1** | Estado canônico após devolver OP. Evita estorno de estoque, FAT e ENT nesta entrega. |
| **Sem cascata automática OP→PED** | Humano devolve a OP; depois cancela o PED. Dois atos auditáveis. |
| **Permissão `orcamento.escrever`** | Cancelar contrato é decisão comercial (COMERCIAL/ADMIN), não do chão (`producao.escrever`). |
| **Soft-cancel + auditoria em colunas** | Espelho ENT/OP: `motivo_cancelamento`, `cancelado_em`, `cancelado_por`. Não apaga; não `SoftDeletes`. |
| **Itens → `CANCELADO`** | Leitores (FAT, NF, caixa, OP) já ignoram. Primeiro writer. |
| **ORC intacto** | Unique `(empresa_id, orcamento_id)` permanece. Recomeço = duplicar ORC (linhagem). |
| **Sinal quitado permanece** | Sem fluxo de devolução/compensação nesta v1. Preview/histórico avisam. |

### Gates (`bloqueiosCancelar`)

1. Já `CANCELADO` → idempotente (estilo ENT).  
2. Status ≠ `LIBERADO` → bloqueio com mensagem clara (`EM_PRODUCAO` → “devolva a ordem ao pedido antes”).  
3. Qualquer OP em `ABERTA` / `EM_ANDAMENTO` / `CONCLUIDA`.  
4. Qualquer OS em `ABERTA` / `EM_ANDAMENTO` / `CONCLUIDA` (devolver OS fora de escopo).  
5. Defesa: FAT `CONFIRMADO`; ENT vigente ou `ENTREGUE`; MOV de produção ligado às OPs do PED.

### API / UX

- `POST /api/v1/pedidos/{pedido}/cancelar` com `motivo` (required, 3–255).  
- `show` / `toOut`: `pode_cancelar`, auditoria, `cancelado_por`.  
- Ficha do PED: card cancelar (padrão devolver OP / estornar FAT); banner quando cancelado.  
- Lista: aba `CANCELADO` habilitada.  
- Ficha do ORC (card Continuidade): com PED `CANCELADO`, texto claro + CTA **Duplicar para novo pedido** (mesmo `POST /orcamentos/{id}/duplicar` / linhagem). Sem segundo PED no mesmo ORC.

## Fora de escopo (v1)

- Estorno / reabertura de OP **com** MOV  
- Devolver / cancelar OS  
- Cancelar PED `PRODUZIDO`, `FATURADO`, `EM_ENTREGA`, `ENTREGUE`, `ENCERRADO`  
- Cascata automática num único POST  
- Devolução ou compensação de sinal quitado  
- Reabrir ORC ou criar segundo PED no mesmo ORC  

## Proibido

1. Apagar PED, OP, FAT, MOV ou ORC.  
2. Alterar `estoque_saldos` fora do writer / MOV.  
3. Cancelar sem `empresa_id` do contexto / sem `hasEmpresaAccess`.  
4. Usar `producao.escrever` como única permissão de cancelamento comercial.

Alterar esta ADR exige alinhamento explícito ao estudo 32 e a `ADR_PRODUCAO_PED_OP_ESTOQUE.md`.

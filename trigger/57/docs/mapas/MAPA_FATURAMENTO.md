# Mapa de faturamento — LITERP

**Status:** Canônico (especificação)  
**ADR:** ADR_009

## Ideia central

Faturar = `VEN` apta → `FAT` + `TIT/COB` + plano `DFS` NF-e.  
NF autorizada ≠ dinheiro no caixa. FAT confirmado ≠ NF do fisco. BX ≠ entrega.

```
VEN CONFIRMADA
  → preview humano
  → FAT CONFIRMADO
       ├─ TIT (condição) → COB? → BX
       └─ DFS NFE
            ├─ local: stub/prévia · lab → AUTORIZADO + SAIDA_VENDA
            └─ homolog/prod: SEFAZ+A1
                 → AUTORIZADO oficial → MOV SAIDA_VENDA
                 → cancel 110111 (≤24h) → CANCELADO + ESTORNO_SAIDA_VENDA
                 → CC-e 110110 (sem estoque/FAT)
                 → (opcional) estorno comercial FAT
```

## Catálogo rápido

| Código | Papel |
|--------|-------|
| VEN- | Venda |
| FAT- | Faturamento comercial |
| DFS- | Documento fiscal saída |
| TIT- | Título |
| COB- | Cobrança |
| BX- | Baixa |
| MOV- | Estoque |

## Não misturar com o 43

Sem ORC, PED de produção, OP, comissão, expedição ENT- no MVP. Se precisar de entrega, ADR futura — não bloquear faturamento.

# Mapa de faturamento — LITERP

**Status:** Canônico (especificação)  
**ADR:** ADR_009

## Ideia central

Faturar = `VEN` apta → `FAT` + `TIT` (+ liquidação) + plano `DFS` NF-e.  
NF autorizada ≠ dinheiro no caixa. FAT confirmado ≠ NF do fisco. Pré-pago ≠ recebível aberto.

```
VEN CONFIRMADA (cobrança PAGA | DISPENSADA)
  → preview humano
  → FAT CONFIRMADO
       ├─ TIT
       │    ├─ PAGA → BAIXADO (PRE_RECEBIMENTO)
       │    └─ DISPENSADA → ABERTO → baixa manual (BX)
       └─ DFS NFE
            ├─ local: stub/prévia · lab → AUTORIZADO + SAIDA_VENDA
            └─ homolog/prod: SEFAZ+A1
                 → AUTORIZADO oficial → MOV SAIDA_VENDA
                 → cancel 110111 (≤24h) → CANCELADO + ESTORNO_SAIDA_VENDA
                 → CC-e 110110 (sem estoque/FAT)
                 → (opcional) estorno comercial FAT (TIT → CANCELADO)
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

Sem ORC, PED de produção, OP, comissão, expedição ENT- no MVP.  
Entrega lite (ADR_017): tipo na VEN; frete terceiros via SuperFrete **ou** manual (valor+transportador); etiqueta SuperFrete **depois** da NF (só cotação).  
Pré-recebimento (ADR_018 / BL-042): Bolepix Inter na VEN libera FAT (`PAGA`/`DISPENSADA`); `PAGA` liquida TIT no commit; `DISPENSADA` deixa recebível aberto.

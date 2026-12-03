# Mapa de entrada XML / DF-e — LITERP

**Status:** Canônico  
**ADRs:** ADR_003 · ADR_004 · ADR_005 · ADR_006 · ADR_010

```
                    ┌─ Upload XML
Origem ─────────────┤
                    └─ Sync DF-e (A1 → AN) ──► caixa local
                              │
                              ▼
                         Preview / espelho
                              │
              ┌───────────────┴───────────────┐
              │ NF-e                          │ NFS-e
              ▼                               ▼
     Fornecedor + Produtos              Prestador (PAR)
     estoqueavel? ──sim──► MOV          (sem MOV mercadoria)
              │
              ▼
         TIT a pagar (recomendado)
              │
              ▼
         status LANCADO
```

## Regras

- Humano confirma.
- Chave 44 única.
- Dest ≠ CNPJ empresa → warning/bloqueio prod.
- Idempotência na confirmação.

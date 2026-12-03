# Domínio — Faturamento

**ADR:** ADR_009 · mapa [`../mapas/MAPA_FATURAMENTO.md`](../mapas/MAPA_FATURAMENTO.md)

## Objetivo

Converter venda confirmada em FAT + títulos, mantendo o fiscal em trilho paralelo (`DFS`).

## Regras

1. Humano confirma preview.
2. FAT ≠ NF.
3. TIT nasce com o FAT; não espera SEFAZ.
4. Estorno comercial só sem NF oficial.
5. Natureza de receita de revenda parametrizada.

## Condição de pagamento (fase 1)

À vista · N dias · parcelas simples (parser leve). Sem catálogo complexo de condições.

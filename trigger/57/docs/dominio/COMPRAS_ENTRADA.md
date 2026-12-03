# Domínio — Compras / entrada fiscal

**ADRs:** ADR_003 · ADR_004 · ADR_005 · ADR_006 · ADR_010

## Objetivo

Transformar NF-e/NFS-e recebidas no CNPJ em cadastros + (quando couber) estoque e título a pagar.

## Diferença consciente vs FLEXOERP 43

| 43 | LITERP |
|----|--------|
| OC obrigatória antes do estoque | NF-e confirmada é a âncora (lite revenda) |
| Assist XML amarra a OC | Conferência direta no documento |
| Multi-EMP | Single-tenant |

## Fluxo

Caixa/Upload → preview → fornecedor/produtos → confirmar → MOV/TIT → espelho LANCADO.

## Humano no loop

Sempre. Warnings não são erros silenciosos.

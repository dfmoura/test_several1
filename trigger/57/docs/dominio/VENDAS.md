# Domínio — Vendas

**ADR:** ADR_008

## Objetivo

Registrar a intenção comercial de revenda a partir do estoque disponível.

## Ciclo

`RASCUNHO` → `CONFIRMADA` → `FATURADA` (via FAT) · `CANCELADA` (sem FAT oficial)

## Regras

1. Itens = SKUs estoqueáveis.
2. Qtde ≤ disponível (etiquetas).
3. Preço na linha = R$/etiqueta (sem motor ORC).
4. Confirmar venda **não** baixa estoque; com rolos → status `RESERVADO`.
5. Cliente obrigatório; apto exigido no faturar.
6. Modo picking: `volume_ids` → qtde = Σ etiquetas; caixas em `n_caixas` (frete NF).
7. Venda flat (só qtde) permanece válida.

## Fora

Orçamento gráfico, comissão, força de vendas mobile (P3).

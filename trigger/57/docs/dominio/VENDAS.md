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
8. Entrega (`tipo_entrega`): `RETIRAR` | `PROPRIA` | `TERCEIROS` (ADR_017). Só TERCEIROS adiciona frete ao total e ecoa na NF; default `RETIRAR` = comportamento histórico. Simular frete (CEP + rolos) é estimativa: não cria VEN.
9. Cobrança (ADR_018 / BL-038): no rascunho, escolher **Pix (`PAGA`)** ou **Seguir sem cobrança (`DISPENSADA`)** antes de Confirmar. `NENHUMA` bloqueia. TERCEIROS: frete (ERP ou link) antes de confirmar.
10. Tela: a Lista ocupa a mesa. O registro aberto fica na aba **Venda**, no mesmo padrão de Receber NF → Conferir. Salvar rascunho segue nessa aba. Sem divisão da lista com o detalhe.

## Fora

Orçamento gráfico, comissão, força de vendas mobile (P3). Expedição ENT- / WMS (P3).

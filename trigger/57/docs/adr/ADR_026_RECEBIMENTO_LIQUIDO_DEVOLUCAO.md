# ADR-026 — Recebimento líquido com devolução na venda

**Status:** Aceito  
**Data:** 2026-12-31  
**Módulo:** Vendas · Financeiro · Conciliação  
**Depende de:** ADR_018 · ADR_023 · ADR_025

## Contexto

O cliente pode pagar a mais e receber de volta parte do valor antes da NF-e. A venda já recebida (ADR-023) só listava entradas e exigia soma absoluta igual ao total. A devolução não aparecia e o líquido não fechava.

## Decisão

1. Na venda, a busca de recebimento lista entradas pendentes e, quando fizer sentido, saídas pendentes do mesmo cliente, da busca ou já reservadas.
2. A reserva aceita entrada e devolução juntas. O líquido (soma com sinal) precisa ser maior que zero e, para confirmar ou faturar, igual ao total da venda.
3. Vínculo comum de título continua sem misturar entrada e saída. Só a venda já recebida quita o título a receber pelo líquido.  
   *Emenda 2026-12-31:* o item 3 foi substituído pela [ADR-027](ADR_027_BAIXA_TITULO_RECEBIMENTO_LIQUIDO.md). A baixa de conta a receber também aceita o líquido.
4. No Resultado, o vínculo grava o valor com sinal, para a receita ficar no líquido.
5. Lançamentos, vendas e notas já existentes não são alterados. O operador escolhe o par na tela.

## Proibido

1. Fechar venda com valor diferente do líquido do banco.
2. Inventar lançamento, alterar valor do extrato ou classificar o par só para emitir a nota.

# ADR-027 — Baixa de título a receber pelo líquido do extrato

**Status:** Aceito  
**Data:** 2026-12-31  
**Módulo:** Financeiro · Conciliação · Emitir NF  
**Depende de:** ADR_023 · ADR_026

## Contexto

O cliente pode pagar a mais e receber de volta parte do valor. A venda já lista a devolução (ADR-026), mas **Baixar título** só mostrava entradas. Depois do faturamento, o operador não conseguia quitar o título pelo líquido do banco.

A ADR-026 item 3 restringia essa mistura ao caminho da venda. Esta ADR substitui esse ponto.

## Decisão

1. Na baixa ou no vínculo de conta a receber, a busca lista entradas pendentes e, quando fizer sentido, saídas pendentes do mesmo parceiro ou da busca.
2. O vínculo aceita entrada e devolução juntas. É obrigatória ao menos uma entrada. O líquido precisa ser maior que zero e igual ao valor do título.
3. Conta a pagar continua só com saídas. Não mistura entrada e saída.
4. No Resultado, o vínculo grava o valor com sinal, para a receita ficar no líquido.
5. Lançamentos, títulos, vendas e notas já existentes não são alterados. O operador escolhe o par na tela.

## Proibido

1. Fechar título com valor diferente do líquido do banco.
2. Inventar lançamento, alterar valor do extrato ou classificar o par só para baixar o título.

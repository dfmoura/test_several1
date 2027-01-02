# ADR-025 — Ajuste de centavos no total da venda

**Status:** Aceito  
**Data:** 2026-12-30  
**Módulo:** Vendas · Checkout · Fiscal  
**Depende de:** ADR_008 · ADR_009 · ADR_013 · ADR_017 · ADR_018

## Decisão

1. O rascunho pode gravar `vendas.ajuste`, de −0,99 a 0,99. O padrão das vendas existentes é 0,00.
2. `venda.total` = itens + frete de terceiros + ajuste.
3. O ajuste só muda em rascunho sem cobrança `PENDENTE` ou `PAGA`. Com recebimento do extrato, o total continua tendo de fechar com o banco.
4. Preço, quantidade e total de cada item permanecem os da venda.
5. Na NF-e, ajuste positivo vai para `vOutro` e ajuste negativo vai para `vDesc`, rateados nos itens. `vNF` e o pagamento seguem o total da venda.
6. Cobrança, faturamento, título, conferência do extrato e DANFE usam `venda.total`.

## Proibido

1. Trocar só o número da tela sem gravar o ajuste.
2. Alterar o total de venda já confirmada ou faturada por este caminho.

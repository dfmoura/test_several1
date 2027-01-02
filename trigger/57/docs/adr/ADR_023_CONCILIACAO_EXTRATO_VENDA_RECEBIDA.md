# ADR-023 — Conciliação do extrato e venda já recebida

- **Status:** Aceito
- **Data:** 2026-12-29

## Contexto

Recebimentos chegam ao banco antes da emissão da NF-e. A sugestão anterior só aceitava valor exato em ±5 dias e não havia vínculo manual.

## Decisão

- `ConciliacaoService` concentra o vínculo entre `financeiro_movimentos` e `titulos`.
- Formatos aceitos: 1 lançamento → N títulos ou N lançamentos → 1 título. A soma fecha exatamente, a direção é a mesma e cada título tem um único grupo de vínculo.
- Sugestão: cobrança Inter; valor + CPF/CNPJ ou nome em até 90 dias; soma de lançamentos do mesmo parceiro no mesmo dia; valor + data em ±5 dias.
- Vínculo manual com busca, sem limite de data.
- Baixa feita pelo vínculo usa `baixa_origem = CONCILIACAO`, a data do banco e `baixa_forma` PIX ou BANCO. Baixas manuais anteriores são preservadas.
- Desfazer reabre apenas títulos baixados pelo próprio vínculo (`baixou_titulo`) e desfaz o grupo inteiro.
- Venda já recebida: `financeiro_movimentos.venda_id` reserva a entrada para a venda, que fica com cobrança DISPENSADA e não aceita emissão de cobrança enquanto reservada. Confirmar e faturar exigem soma igual ao total. O faturamento liquida e vincula o título na mesma transação. Cancelar a venda libera a reserva; estornar o FAT devolve a reserva à venda.
- Resultado usa a data do banco para títulos vinculados.
- NF-e nova de título vinculado a Pix direto informa `tPag = 20` (PIX estático). Os demais casos mantêm 15.
- Conciliar, classificar, ignorar, desfazer e reservar são auditados.

## Consequências

Vínculos e NF-e já emitidos não são alterados. A regularização de títulos antigos é feita pelo operador na tela.

# Domínio — Estoque

**ADR:** ADR_006 · ADR_008 · ADR_009 · ADR_015

## Objetivo

Saldo confiável de mercadorias estoqueáveis para revenda.

## Regras de ouro

1. Só MOV altera saldo.
2. ENTRADA_COMPRA na confirmação da NF-e (linhas estoqueáveis).
3. AJUSTE de entrada manual pode declarar a mesma composição de rolos (opcional); flat sem composição permanece válido.
4. SAIDA_VENDA na autorização oficial da NF-e de saída.
5. Custo médio móvel half-up.
6. Saldo na unidade interna (tipicamente UN / etiquetas).
7. Rolo físico = `estoque_volumes` com qtde variável; Σ volumes disponíveis **eco** do saldo — não segundo saldo.
8. Fator do SKU só para conversão **fixa**; nunca “1 rolo = 1000” quando a NF prova variação.

## Proibido

UPDATE direto · auto-entrada no upload · baixa no stub/prévia · saldo negativo no MVP · saldo oficial em RL com conteúdo variável.

# Domínio — Produtos (SKU)

**ADR:** ADR_005 · ADR_028

## Objetivo

Catálogo interno de mercadorias para estoque e revenda, alinhado a NCM/unidade/origem, com de-para para cProd do fornecedor.

## Regras

1. Código interno único.
2. cProd vive só no de-para por fornecedor.
3. `estoqueavel` controla geração de MOV na entrada.
4. NCM obrigatório para emitir NF-e de saída do item.
5. Tributação de saída vazia usa o setup fiscal da empresa; o SKU só grava exceção. Alíquota CBS vazia usa a tabela legal do ano, sem gravar 0,9% em silêncio.
5. Custo médio só via MOV.

## Famílias (lite)

Fase 1: mercadoria de revenda. Uso e consumo / serviço = não estoqueável ou NFS-e.

## Fora

BOM, ficheiro técnico, variantes ilimitadas, e-commerce attributes.

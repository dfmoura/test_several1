/**
 * Copy canônica do total comercial do PED.
 *
 * O pedido trava PrecoTravadoPedido (etiqueta + matriz). Faca nova e artes
 * cotadas da proposta ORC entram de novo no faturamento — não no rodapé do PED.
 * Frete continua informativo (ADR_ORC_FRETE_ESTIMADO).
 */

export const PED_TOTAL_LABEL = 'Total do pedido';

/** Base do valor travado no item — eco curto ao lado do rótulo. */
export const PED_TOTAL_BASE_NOTA = 'etiquetas + matriz';

/** Soma bruta das linhas da tabela de itens (antes do desconto do documento). */
export const PED_ITENS_SOMA_LABEL = 'Soma dos itens';

export const PED_ITENS_SOMA_NOTA = 'sem desconto · sem faca/artes';

/** Uma linha — tela do PED (resumo / itens). */
export const PED_TOTAL_PROPOSTA_HINT =
  'Ferramental e artes da proposta entram no faturamento — o cobrado alinha ao ORC aprovado.';

/** Eco na OP / separação quando a ficha do item mostra preço do contrato. */
export const PED_OP_CONTRATO_HINT =
  'Valores do pedido (contrato). Não é o total da proposta ORC.';

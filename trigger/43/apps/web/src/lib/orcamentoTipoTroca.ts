/** Default comercial do job novo — independente da ordem do catálogo de troca. */
export const TIPO_TROCA_PRODUTO_DEFAULT = 'SEM PARADA';

export function tipoTrocaProdutoOuDefault(raw: unknown): string {
  const v = raw == null ? '' : String(raw).trim();
  return v !== '' ? v : TIPO_TROCA_PRODUTO_DEFAULT;
}

/** Opções do select: ativos do catálogo + valor atual se o tipo saiu da lista. */
export function opcoesTipoTrocaProduto(
  tiposCatalogo: string[] | null | undefined,
  atual: string,
): string[] {
  const base =
    tiposCatalogo && tiposCatalogo.length > 0
      ? tiposCatalogo
      : [TIPO_TROCA_PRODUTO_DEFAULT];
  const valor = atual.trim();
  if (valor !== '' && !base.includes(valor)) {
    return [valor, ...base];
  }
  return base;
}

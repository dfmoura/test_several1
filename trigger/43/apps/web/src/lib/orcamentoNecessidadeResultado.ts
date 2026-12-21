/**
 * Necessidade por posição do resultado ORC.
 * Sem deps de formulário — testável (espelha a regra da ficha/proposta: só-revenda = todas REV).
 */

export type OrcNecessidadeItem = {
  necessidade?: string | null;
  result?: { necessidade?: string | null } | null;
};

/** Necessidade da posição: input do job manda; result da revenda reforça. */
export function necessidadeItemOrc(
  result?: { necessidade?: string | null } | null,
  input?: Record<string, unknown> | null,
  explicita?: string | null,
): string | null {
  const candidatos = [explicita, input?.necessidade, result?.necessidade];
  for (const raw of candidatos) {
    const n = String(raw ?? '')
      .trim()
      .toUpperCase();
    if (n === 'REVENDA' || n === 'SERVICO' || n === 'PRODUCAO') return n;
  }
  return null;
}

export function itemResultadoEhRevenda(
  item: OrcNecessidadeItem | null | undefined,
): boolean {
  if (!item) return false;
  if (String(item.necessidade ?? '').toUpperCase() === 'REVENDA') return true;
  return String(item.result?.necessidade ?? '').toUpperCase() === 'REVENDA';
}

/**
 * Documento só-revenda: todas as posições são REV.
 * Misto (REV + etiqueta) permanece venda de produto com item de fábrica.
 */
export function documentoSomenteRevenda(itens: OrcNecessidadeItem[]): boolean {
  return itens.length > 0 && itens.every((it) => itemResultadoEhRevenda(it));
}

/** Misto: há fábrica e há revenda — ADR_ORC_ITEM_REVENDA (guias só de etiqueta + guia REV). */
export function documentoMistoRevendaFabrica(itens: OrcNecessidadeItem[]): boolean {
  if (itens.length < 2) return false;
  let temRev = false;
  let temFabrica = false;
  for (const it of itens) {
    if (itemResultadoEhRevenda(it)) temRev = true;
    else temFabrica = true;
    if (temRev && temFabrica) return true;
  }
  return false;
}

/** Índice da primeira etiqueta (fábrica); -1 se não houver. */
export function indicePrimeiraFabrica(itens: OrcNecessidadeItem[]): number {
  return itens.findIndex((it) => !itemResultadoEhRevenda(it));
}

/** Índice da primeira revenda; -1 se não houver. */
export function indicePrimeiraRevenda(itens: OrcNecessidadeItem[]): number {
  return itens.findIndex((it) => itemResultadoEhRevenda(it));
}

/** Atalho para snapshots persistidos (ficha / detalhe). */
export function snapsSomenteRevenda(
  snaps: Array<Record<string, unknown> | null | undefined>,
): boolean {
  return (
    snaps.length > 0 &&
    snaps.every((snap) => String(snap?.necessidade ?? '').toUpperCase() === 'REVENDA')
  );
}

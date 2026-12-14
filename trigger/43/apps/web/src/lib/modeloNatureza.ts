/**
 * Natureza comercial de cada modelo/arte na composição.
 * Independente da linhagem do documento ORC (ADR_ORC_LINHAGEM_COMERCIAL).
 */

export type ModeloNatureza = 'NOVO' | 'REPETICAO' | 'REPETICAO_ALTERADA';

export const MODELO_NATUREZA_OPCOES: ReadonlyArray<{
  value: ModeloNatureza;
  label: string;
}> = [
  { value: 'NOVO', label: 'Novo' },
  { value: 'REPETICAO', label: 'Repetição' },
  { value: 'REPETICAO_ALTERADA', label: 'Repetição c/ alteração' },
];

export function normalizeModeloNatureza(raw?: string | null): ModeloNatureza {
  const v = String(raw ?? '').trim().toUpperCase();
  if (v === 'REPETICAO' || v === 'REPETICAO_ALTERADA') {
    return v;
  }
  return 'NOVO';
}

export function modeloNaturezaLabel(raw?: string | null): string {
  const v = normalizeModeloNatureza(raw);
  return MODELO_NATUREZA_OPCOES.find((o) => o.value === v)?.label ?? 'Novo';
}

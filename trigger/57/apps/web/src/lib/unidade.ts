/** ADR_015 — espelho de App\Support\UnidadeEtiqueta. */
const UNIDADES_ROLO = new Set(['RL', 'RLO', 'ROL', 'ROLO', 'ROLOS', 'BOB', 'BOBINA', 'BOBINAS'])

export function ehUnidadeRolo(unidade?: string | null): boolean {
  return UNIDADES_ROLO.has(String(unidade ?? '').replace(/[^A-Za-z]/g, '').toUpperCase())
}

export function formatarQtde(valor: string | number | null | undefined): string {
  const n = Number(String(valor ?? '0').replace(',', '.'))
  if (!Number.isFinite(n)) return String(valor ?? '')
  return n.toLocaleString('pt-BR', { maximumFractionDigits: 4 })
}

/** Quantidade com rótulo legível: UN de produto em rolos vira "etiquetas". */
export function qtdeComUnidade(
  valor: string | number | null | undefined,
  unidade?: string | null,
  emEtiquetas = false,
): string {
  const u = String(unidade ?? '').trim()
  if (emEtiquetas && (u === '' || u.toUpperCase() === 'UN')) {
    return `${formatarQtde(valor)} etiquetas`
  }
  return u ? `${formatarQtde(valor)} ${u}` : formatarQtde(valor)
}

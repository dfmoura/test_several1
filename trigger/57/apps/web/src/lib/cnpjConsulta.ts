import type { CnaeSecundario, SocioQsa } from './api'

/** Normaliza lista de CNAEs secundários vindos da API free / cadastro. */
export function normalizeCnaesSecundarios(raw: unknown): CnaeSecundario[] {
  if (!Array.isArray(raw)) return []
  const out: CnaeSecundario[] = []
  for (const item of raw) {
    if (!item || typeof item !== 'object') continue
    const row = item as Record<string, unknown>
    const codigo = String(row.codigo ?? '').replace(/\D+/g, '')
    if (!codigo) continue
    const desc = row.descricao == null ? null : String(row.descricao).trim()
    out.push({ codigo, descricao: desc || null })
  }
  return out
}

export function normalizeQsa(raw: unknown): SocioQsa[] {
  if (!Array.isArray(raw)) return []
  return raw.filter((s) => s && typeof s === 'object') as SocioQsa[]
}

export function formatCnaeCodigo(codigo: string | null | undefined): string {
  const d = String(codigo ?? '').replace(/\D+/g, '')
  if (d.length < 7) return d
  // 0000-0/00
  return `${d.slice(0, 4)}-${d.slice(4, 5)}/${d.slice(5, 7)}`
}

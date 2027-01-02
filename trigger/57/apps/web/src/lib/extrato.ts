export type MovResumo = {
  id: number
  conta?: string | null
  data: string
  valor: string
  valor_assinado?: string
  sentido?: 'ENTRADA' | 'SAIDA'
  descricao?: string | null
  motivo?: string | null
}

export function brl(v: string | number): string {
  return Number(v).toLocaleString('pt-BR', { style: 'currency', currency: 'BRL' })
}

export function diaBr(iso?: string | null): string {
  if (!iso) return '—'
  const [a, m, d] = iso.slice(0, 10).split('-')
  return d && m && a ? `${d}/${m}/${a}` : iso
}

export function centavos(v: string | number): number {
  return Math.round(Math.abs(Number(v)) * 100)
}

export function somaMovs(movs: MovResumo[]): number {
  return movs.reduce((acc, m) => acc + centavos(m.valor), 0) / 100
}

export function valorAssinado(m: MovResumo): number {
  if (m.valor_assinado != null && m.valor_assinado !== '') return Number(m.valor_assinado)
  return m.sentido === 'SAIDA' ? -Math.abs(Number(m.valor)) : Number(m.valor)
}

export function somaLiquida(movs: MovResumo[]): number {
  return movs.reduce((acc, m) => acc + Math.round(valorAssinado(m) * 100), 0) / 100
}

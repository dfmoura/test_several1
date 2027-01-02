export type StatusTone = 'ok' | 'warn' | 'danger' | 'muted' | 'info'

export function hojeIso(): string {
  const d = new Date()
  return `${d.getFullYear()}-${String(d.getMonth() + 1).padStart(2, '0')}-${String(d.getDate()).padStart(2, '0')}`
}

export function situacaoTitulo(status: string): string {
  if (status === 'ABERTO') return 'Em aberto'
  if (status === 'BAIXADO') return 'Baixado'
  if (status === 'QUITADO') return 'Quitado'
  if (status === 'CANCELADO') return 'Cancelado'
  if (status === 'ESTORNADO') return 'Estornado'
  return status
}

export function tomTitulo(status: string, vencimento?: string | null): 'ok' | 'warn' | 'danger' | 'muted' {
  if (status === 'BAIXADO' || status === 'QUITADO') return 'ok'
  if (status === 'ABERTO' && vencimento && vencimento.slice(0, 10) < hojeIso()) return 'danger'
  if (status === 'ABERTO') return 'warn'
  return 'muted'
}

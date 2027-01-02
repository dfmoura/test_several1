type Props = {
  status: string
  tone?: 'ok' | 'warn' | 'danger' | 'muted' | 'info'
}

const MAP: Record<string, Props['tone']> = {
  NA_CAIXA: 'warn',
  EM_CONFERENCIA: 'info',
  IGNORADO: 'muted',
  LANCADO: 'ok',
  AUTORIZADO: 'ok',
  PLANEJADO: 'info',
  STUB: 'muted',
  REJEITADO: 'danger',
  ERRO: 'danger',
  PROCESSANDO: 'warn',
  CONFIRMADO: 'ok',
  CONFIRMADA: 'ok',
  ABERTO: 'warn',
  BAIXADO: 'ok',
  QUITADO: 'ok',
  ESTORNADO: 'muted',
  CANCELADA: 'muted',
  CANCELADO: 'muted',
  RASCUNHO: 'muted',
  FATURADA: 'ok',
  CONCLUIDO: 'ok',
}

export function StatusPill({ status, tone }: Props) {
  const t = tone ?? MAP[status] ?? 'muted'
  return (
    <span className="pill" data-tone={t}>
      {status}
    </span>
  )
}

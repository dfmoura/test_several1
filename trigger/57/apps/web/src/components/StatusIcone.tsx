import type { StatusTone } from '../lib/status'

const TONE_PATH: Record<StatusTone, string> = {
  ok: 'M12 2a10 10 0 1 0 0 20 10 10 0 0 0 0-20zm-1.1 14.2-3.6-3.6 1.4-1.4 2.2 2.2 5-5 1.4 1.4-6.4 6.4z',
  warn: 'M12 2a10 10 0 1 0 0 20 10 10 0 0 0 0-20zm1 11H7v-2h4V6h2v7z',
  danger: 'M12 2 2 21h20L12 2zm1 14h-2v2h2v-2zm0-7h-2v5h2V9z',
  info: 'M7 7h7l-2-2 1.4-1.4L18.8 8 13.4 13.4 12 12l2-2H7V7zm10 10H10l2 2-1.4 1.4L5.2 16l5.4-5.4L12 12l-2 2h7v3z',
  muted: 'M12 2a10 10 0 1 0 0 20 10 10 0 0 0 0-20zm4 11H8v-2h8v2z',
}

/** Assunto do status quando vários aparecem lado a lado. */
const KIND_PATH = {
  documento: 'M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8zm0 2.5L17.5 8H14zM8 13h8v2H8zm0 4h5v2H8z',
  pagamento:
    'M12 2a10 10 0 1 0 0 20 10 10 0 0 0 0-20zm1 15.9V19h-2v-1.1c-1.6-.3-2.8-1.3-3-3h2c.2.8 1 1.3 2.1 1.3 1.2 0 2-.6 2-1.4 0-.8-.6-1.2-2.2-1.6-2.2-.5-3.6-1.3-3.6-3.2 0-1.6 1.1-2.7 2.7-3V6h2v1.1c1.5.3 2.6 1.3 2.8 2.9h-2c-.2-.8-.9-1.3-1.9-1.3-1.1 0-1.8.5-1.8 1.3s.7 1.1 2.2 1.5c2.3.6 3.6 1.4 3.6 3.3 0 1.7-1.2 2.8-2.9 3.1z',
} as const

const KIND_MARK: Record<StatusTone, string> = {
  ...TONE_PATH,
  info: 'M12 2a10 10 0 1 0 0 20 10 10 0 0 0 0-20zm1 15h-2v-6h2zm0-8h-2V7h2z',
}

type StatusKind = keyof typeof KIND_PATH

type Props = {
  label: string
  tone: StatusTone
  kind?: StatusKind
}

export function StatusIcone({ label, tone, kind }: Props) {
  return (
    <span className={`fin-status-ico is-${tone}${kind ? ' has-kind' : ''}`} title={label} aria-label={label} role="img">
      <svg viewBox="0 0 24 24" width="15" height="15" aria-hidden>
        <path fill="currentColor" d={kind ? KIND_PATH[kind] : TONE_PATH[tone]} />
      </svg>
      {kind ? (
        <svg className="fin-status-marca" viewBox="0 0 24 24" width="11" height="11" aria-hidden>
          <path fill="currentColor" d={KIND_MARK[tone]} />
        </svg>
      ) : null}
    </span>
  )
}

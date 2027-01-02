import { useEffect, useRef, useState } from 'react'
import { Link } from 'react-router-dom'
import type { Aptidao } from '../lib/api'
import { StatusPill } from './StatusPill'

const PROXIMO_ROTULO: Record<string, string> = {
  cadastrar_empresa: 'Cadastrar empresa',
  completar_empresa: 'Completar cadastro',
  completar_setup_fiscal: 'Completar setup fiscal',
  certificado_a1: 'Enviar certificado A1',
  operar: 'Pronta para operar',
}

function IconHelp() {
  return (
    <svg viewBox="0 0 24 24" width="16" height="16" aria-hidden>
      <path
        fill="currentColor"
        d="M12 2a10 10 0 1 0 0 20 10 10 0 0 0 0-20zm0 15.2a1.1 1.1 0 1 1 0-2.2 1.1 1.1 0 0 1 0 2.2zm1.3-4.35c-.55.32-.8.55-.8 1.05v.3h-1.5v-.4c0-1.05.55-1.6 1.2-1.98.58-.34.9-.55.9-1.07 0-.58-.47-1-1.1-1-.72 0-1.18.4-1.35 1.02l-1.45-.4C9.5 8.6 10.55 7.5 12 7.5c1.55 0 2.7 1 2.7 2.4 0 .95-.55 1.55-1.4 2.05z"
      />
    </svg>
  )
}

function rotuloAptidao(aptidao: Aptidao): { texto: string; tone: 'ok' | 'warn' } {
  if (aptidao.apto) {
    return { texto: 'Pronta para operar', tone: 'ok' }
  }
  const proximo = PROXIMO_ROTULO[aptidao.proximo] ?? 'Completar cadastro'
  return { texto: proximo, tone: 'warn' }
}

export function EmpresaAptidaoCabecalho({ aptidao }: { aptidao: Aptidao }) {
  const [aberto, setAberto] = useState(false)
  const wrapRef = useRef<HTMLSpanElement | null>(null)
  const { texto, tone } = rotuloAptidao(aptidao)
  const faltaA1 = aptidao.proximo === 'certificado_a1'

  useEffect(() => {
    if (!aberto) return
    function fecharFora(ev: MouseEvent) {
      if (!wrapRef.current?.contains(ev.target as Node)) setAberto(false)
    }
    function fecharEsc(ev: KeyboardEvent) {
      if (ev.key === 'Escape') setAberto(false)
    }
    document.addEventListener('mousedown', fecharFora)
    document.addEventListener('keydown', fecharEsc)
    return () => {
      document.removeEventListener('mousedown', fecharFora)
      document.removeEventListener('keydown', fecharEsc)
    }
  }, [aberto])

  return (
    <div className="empresa-aptidao-head">
      <StatusPill status={texto} tone={tone} />
      {faltaA1 ? (
        <Link to="/certificado-a1" className="empresa-aptidao-a1">
          Certificado A1
        </Link>
      ) : null}
      <span className="nf-ajuda-wrap" ref={wrapRef}>
        <button
          type="button"
          className="nf-icon-btn nfse-hint-btn"
          title="O que significa a aptidão"
          aria-label="O que significa a aptidão"
          aria-expanded={aberto}
          aria-controls="empresa-ajuda-aptidao"
          onClick={() => setAberto((v) => !v)}
        >
          <IconHelp />
        </button>
        {aberto ? (
          <span
            id="empresa-ajuda-aptidao"
            className="nf-ajuda-popover is-right empresa-ajuda-popover"
            role="dialog"
            aria-label="O que significa a aptidão"
          >
            <span className="nf-ajuda-title">
              <strong>Aptidão da empresa</strong>
            </span>
            <span className="muted">
              Diz se esta instalação está pronta para emitir NF-e. A ficha mínima pede CNPJ, razão
              social, CRT, IE, endereço, IBGE, e-mail, telefone, série e setup fiscal.
            </span>
            <span className="muted">
              O certificado A1 entra à parte: sem ele a operação local segue; a SEFAZ exige o
              certificado. O checklist completo continua no Painel.
            </span>
          </span>
        ) : null}
      </span>
    </div>
  )
}

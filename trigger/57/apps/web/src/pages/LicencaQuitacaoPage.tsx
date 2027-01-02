import { useCallback, useEffect, useState } from 'react'
import { Link } from 'react-router-dom'
import QRCode from 'qrcode'
import { CobrancaPrazoNota } from '../components/CobrancaPrazoNota'
import { PageHeader } from '../components/PageHeader'
import { TriggerByline } from '../components/TriggerAttribution'
import { api, type User } from '../lib/api'
import { BRAND } from '../lib/brand'

export type LicencaSnap = {
  enforce?: boolean
  status?: string
  dias_restantes?: number | null
  mensagem?: string | null
  cobranca_driver?: string
  fatura?: LicencaFatura | null
}

export type LicencaFatura = {
  id: number
  codigo: string
  competencia?: string | null
  vencimento?: string | null
  status: string
  total: string
  inclui_implantacao?: boolean
  vencida?: boolean
  pix_copia_cola?: string | null
  linha_digitavel?: string | null
  qr_url?: string | null
  pix_qr_base64?: string | null
  tem_boleto_pdf?: boolean
  inter_oficial?: boolean
  itens?: Array<{ tipo: string; descricao: string; valor: string }>
}

type Props = {
  user: User
  licenca: LicencaSnap
  onLicenca: (snap: LicencaSnap) => void
  onLogout: () => void
  /** bloqueio = tela cheia (após vencimento). aviso = página no app (padrão 43 /conta/mensalidade). */
  variant?: 'bloqueio' | 'aviso'
}

function formatMoney(v: string | number): string {
  return Number(v).toLocaleString('pt-BR', { minimumFractionDigits: 2 })
}

function formatVenc(iso?: string | null): string {
  if (!iso) return '—'
  const m = /^(\d{4})-(\d{2})-(\d{2})/.exec(iso)
  if (m) return `${m[3]}/${m[2]}/${m[1]}`
  return iso
}

export function LicencaQuitacaoPage({
  user,
  licenca,
  onLicenca,
  onLogout,
  variant = 'bloqueio',
}: Props) {
  const [fatura, setFatura] = useState<LicencaFatura | null>(licenca.fatura ?? null)
  const [busy, setBusy] = useState(false)
  const [pdfBusy, setPdfBusy] = useState(false)
  const [error, setError] = useState<string | null>(null)
  const [okMsg, setOkMsg] = useState<string | null>(null)
  const [qrUrl, setQrUrl] = useState<string | null>(null)
  const [copiado, setCopiado] = useState(false)
  const pendente = variant === 'aviso'

  const carregar = useCallback(async () => {
    setError(null)
    try {
      const res = await api<{ fatura: LicencaFatura | null; licenca: LicencaSnap }>(
        '/api/v1/licenca/fatura',
      )
      setFatura(res.fatura)
      onLicenca(res.licenca)
      if (!pendente && res.licenca.status !== 'bloqueado') {
        setOkMsg('Pagamento confirmado. Liberando o sistema…')
      }
    } catch (err) {
      setError(err instanceof Error ? err.message : 'Falha ao carregar cobrança')
    }
  }, [onLicenca, pendente])

  useEffect(() => {
    void carregar()
    const t = window.setInterval(() => void carregar(), 8000)
    return () => window.clearInterval(t)
  }, [carregar])

  const pix = (fatura?.pix_copia_cola ?? '').trim()
  const qrBase64 = fatura?.pix_qr_base64

  useEffect(() => {
    let cancelled = false
    ;(async () => {
      if (!pix) {
        setQrUrl(null)
        return
      }
      if (qrBase64 && qrBase64.length > 40) {
        setQrUrl(qrBase64.startsWith('data:') ? qrBase64 : `data:image/png;base64,${qrBase64}`)
        return
      }
      if (fatura?.qr_url) {
        setQrUrl(fatura.qr_url)
        return
      }
      try {
        const url = await QRCode.toDataURL(pix, {
          errorCorrectionLevel: 'M',
          margin: 2,
          width: 220,
          color: { dark: '#111111', light: '#ffffff' },
        })
        if (!cancelled) setQrUrl(url)
      } catch {
        if (!cancelled) setQrUrl(null)
      }
    })()
    return () => {
      cancelled = true
    }
  }, [pix, qrBase64, fatura?.qr_url])

  async function sincronizar() {
    setBusy(true)
    setError(null)
    try {
      const res = await api<{ fatura: LicencaFatura; licenca: LicencaSnap }>(
        '/api/v1/licenca/sincronizar',
        { method: 'POST' },
      )
      setFatura(res.fatura)
      onLicenca(res.licenca)
      if (res.licenca.status === 'ok' || res.licenca.status === 'aviso') {
        setOkMsg(
          res.licenca.status === 'ok'
            ? 'Pagamento confirmado. Uso liberado.'
            : 'Situação atualizada.',
        )
      } else {
        setOkMsg('Ainda não consta pagamento na Inter. Se já pagou, aguarde 1–2 min e tente de novo.')
      }
    } catch (err) {
      setError(err instanceof Error ? err.message : 'Falha ao sincronizar')
    } finally {
      setBusy(false)
    }
  }

  async function simular() {
    setBusy(true)
    setError(null)
    try {
      const res = await api<{ fatura: LicencaFatura; licenca: LicencaSnap }>(
        '/api/v1/licenca/simular-pagamento',
        { method: 'POST' },
      )
      setFatura(res.fatura)
      onLicenca(res.licenca)
      setOkMsg('Pagamento simulado (lab).')
    } catch (err) {
      setError(err instanceof Error ? err.message : 'Falha ao simular')
    } finally {
      setBusy(false)
    }
  }

  async function copiarPix() {
    if (!pix) return
    try {
      await navigator.clipboard.writeText(pix)
      setCopiado(true)
      setOkMsg('Pix copia e cola copiado.')
      window.setTimeout(() => setCopiado(false), 2000)
    } catch {
      setError('Não foi possível copiar automaticamente. Selecione o código e copie (Ctrl+C).')
    }
  }

  async function baixarBoleto() {
    setPdfBusy(true)
    setError(null)
    try {
      const res = await fetch('/api/v1/licenca/boleto.pdf', {
        method: 'GET',
        credentials: 'same-origin',
        headers: { Accept: 'application/pdf' },
      })
      if (!res.ok) {
        let msg = `Falha ao baixar boleto (HTTP ${res.status}).`
        try {
          const j = (await res.json()) as { message?: string; fatura?: string[]; cobranca?: string[] }
          msg =
            j.message ||
            j.fatura?.[0] ||
            j.cobranca?.[0] ||
            msg
        } catch {
          /* ignore */
        }
        throw new Error(msg)
      }
      const blob = await res.blob()
      const url = URL.createObjectURL(blob)
      const a = document.createElement('a')
      a.href = url
      a.download = `${fatura?.codigo ?? 'licenca'}-boleto.pdf`
      document.body.appendChild(a)
      a.click()
      a.remove()
      URL.revokeObjectURL(url)
      setOkMsg('Boleto PDF baixado.')
    } catch (err) {
      setError(err instanceof Error ? err.message : 'Falha ao baixar boleto')
    } finally {
      setPdfBusy(false)
    }
  }

  const itens = fatura?.itens ?? licenca.fatura?.itens ?? []
  const driver = (licenca.cobranca_driver ?? 'fake').toLowerCase()
  const oficial = driver === 'production' || driver === 'sandbox'
  const podePdf = Boolean(fatura?.tem_boleto_pdf ?? fatura?.inter_oficial) && oficial
  const temBoleto = Boolean(fatura?.linha_digitavel || podePdf)

  const pagamento = fatura ? (
    <section
      className="panel licenca-pay-panel"
      aria-label="Pagamento da mensalidade"
    >
      <div className="licenca-pay-head">
        <div>
          <p className="subhead" style={{ margin: 0 }}>
            {fatura.codigo}
            {fatura.vencimento ? ` · vence ${formatVenc(fatura.vencimento)}` : ''}
          </p>
          <p className="licenca-pay-total">
            R$ {formatMoney(fatura.total)}
          </p>
        </div>
      </div>

      {itens.length > 0 ? (
        <table className="itens licenca-itens">
          <thead>
            <tr>
              <th>Discriminação</th>
              <th>Valor</th>
            </tr>
          </thead>
          <tbody>
            {itens.map((i, idx) => (
              <tr key={`${i.tipo}-${idx}`}>
                <td>
                  {i.descricao}
                  <span className="muted tiny"> · {i.tipo}</span>
                </td>
                <td>R$ {formatMoney(i.valor)}</td>
              </tr>
            ))}
          </tbody>
        </table>
      ) : null}

      {pix ? (
        <div
          className="licenca-pix licenca-pix--preferido"
          role="region"
          aria-labelledby="licenca-pix-titulo"
        >
          <div className="licenca-pix-lead">
            <p id="licenca-pix-titulo" className="licenca-pix-titulo">
              Pague com Pix
            </p>
            <p className="licenca-pix-hint">Libera o acesso na hora.</p>
          </div>
          <div className="licenca-pix-grid">
            <div className="licenca-qr">
              {qrUrl ? (
                <img src={qrUrl} alt="QR Code Pix da mensalidade" width={200} height={200} />
              ) : (
                <p className="muted tiny">Gerando QR…</p>
              )}
              <p className="muted tiny" style={{ textAlign: 'center', marginTop: '0.4rem' }}>
                Escaneie no app do banco
              </p>
            </div>
            <div className="licenca-pix-copy">
              <p className="subhead" style={{ marginTop: 0 }}>
                Pix copia e cola
              </p>
              <textarea
                className="licenca-pix-emv"
                readOnly
                value={pix}
                rows={4}
                spellCheck={false}
                aria-label="Código Pix copia e cola"
                onFocus={(e) => e.currentTarget.select()}
              />
              <div className="licenca-pix-actions">
                <button type="button" className="btn" onClick={() => void copiarPix()}>
                  {copiado ? 'Copiado' : 'Copiar Pix'}
                </button>
                <button
                  type="button"
                  className="btn secondary"
                  disabled={busy}
                  onClick={() => void sincronizar()}
                >
                  {busy ? 'Verificando…' : 'Já paguei — verificar'}
                </button>
              </div>
            </div>
          </div>
        </div>
      ) : (
        <p className="muted">Aguardando emissão do Pix…</p>
      )}

      {temBoleto ? (
        <div className="licenca-boleto" role="region" aria-label="Pagamento por boleto">
          <p className="subhead licenca-boleto-titulo">Boleto</p>
          {fatura.linha_digitavel ? (
            <p className="muted tiny licenca-linha">
              Linha digitável: <span className="mono">{fatura.linha_digitavel}</span>
            </p>
          ) : null}
          {podePdf ? (
            <button
              type="button"
              className="btn secondary"
              disabled={pdfBusy || busy}
              onClick={() => void baixarBoleto()}
            >
              {pdfBusy ? 'Baixando…' : 'Baixar boleto PDF'}
            </button>
          ) : null}
        </div>
      ) : null}

      {pix || temBoleto ? (
        <CobrancaPrazoNota showBoleto={temBoleto} />
      ) : null}

      <div className="licenca-pay-foot">
        {!oficial ? (
          <button type="button" className="linkish" disabled={busy} onClick={() => void simular()}>
            Simular pagamento (lab)
          </button>
        ) : (
          <p className="muted tiny" style={{ margin: 0 }}>
            Após pagar, use “Já paguei — verificar”.
          </p>
        )}
        {pendente ? (
          <Link to="/" className="linkish">
            Voltar ao painel
          </Link>
        ) : (
          <button type="button" className="linkish" onClick={onLogout}>
            Sair
          </button>
        )}
      </div>
    </section>
  ) : (
    <p className="muted">Nenhuma fatura em aberto encontrada. Contate o suporte.</p>
  )

  if (pendente) {
    return (
      <div className="page desk-page desk-scroll">
        <PageHeader
          title="Mensalidade"
          description="Cobrança de uso do LITERP (TRIGGER). Quite para manter o acesso após o vencimento."
        />
        {licenca.mensagem ? <p className="warn">{licenca.mensagem}</p> : null}
        {okMsg ? <p className="ok">{okMsg}</p> : null}
        {error ? <p className="err">{error}</p> : null}
        {pagamento}
      </div>
    )
  }

  return (
    <div className="login-wrap">
      <div className="login-stack licenca-bloqueio-stack">
        <div className="login-card login-card--enroll licenca-bloqueio-card">
          <p className="brand">{BRAND.product.name}</p>
          <TriggerByline className="login-product-byline" />
          <h1>Mensalidade vencida</h1>
          <p className="muted">
            Olá, {user.name}. O acesso está bloqueado até a quitação
            {oficial ? ' (Bolepix Inter)' : ''}.
          </p>
          {licenca.mensagem ? <p className="warn">{licenca.mensagem}</p> : null}
          {okMsg ? <p className="ok">{okMsg}</p> : null}
          {error ? <p className="err">{error}</p> : null}
          {pagamento}
        </div>
      </div>
    </div>
  )
}

import { useCallback, useEffect, useState } from 'react'
import { api, type User } from '../lib/api'
import { BRAND } from '../lib/brand'
import { TriggerByline } from '../components/TriggerAttribution'

export type LicencaSnap = {
  enforce?: boolean
  status?: string
  dias_restantes?: number | null
  mensagem?: string | null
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
  itens?: Array<{ tipo: string; descricao: string; valor: string }>
}

type Props = {
  user: User
  licenca: LicencaSnap
  onLicenca: (snap: LicencaSnap) => void
  onLogout: () => void
}

export function LicencaQuitacaoPage({ user, licenca, onLicenca, onLogout }: Props) {
  const [fatura, setFatura] = useState<LicencaFatura | null>(licenca.fatura ?? null)
  const [busy, setBusy] = useState(false)
  const [error, setError] = useState<string | null>(null)
  const [okMsg, setOkMsg] = useState<string | null>(null)

  const carregar = useCallback(async () => {
    setError(null)
    try {
      const res = await api<{ fatura: LicencaFatura | null; licenca: LicencaSnap }>(
        '/api/v1/licenca/fatura',
      )
      setFatura(res.fatura)
      onLicenca(res.licenca)
      if (res.licenca.status !== 'bloqueado') {
        setOkMsg('Pagamento confirmado. Liberando o sistema…')
      }
    } catch (err) {
      setError(err instanceof Error ? err.message : 'Falha ao carregar cobrança')
    }
  }, [onLicenca])

  useEffect(() => {
    void carregar()
    const t = window.setInterval(() => void carregar(), 8000)
    return () => window.clearInterval(t)
  }, [carregar])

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
    if (!fatura?.pix_copia_cola) return
    try {
      await navigator.clipboard.writeText(fatura.pix_copia_cola)
      setOkMsg('Pix copia e cola copiado.')
    } catch {
      setError('Não foi possível copiar. Selecione o texto manualmente.')
    }
  }

  const itens = fatura?.itens ?? licenca.fatura?.itens ?? []

  return (
    <div className="login-wrap">
      <div className="login-stack">
        <div className="login-card login-card--enroll">
          <p className="brand">{BRAND.product.name}</p>
          <TriggerByline className="login-product-byline" />
          <h1>Mensalidade vencida</h1>
          <p className="muted">
            Olá, {user.name}. O acesso ao sistema está bloqueado até a quitação da cobrança
            discriminada abaixo.
          </p>

          {licenca.mensagem ? <p className="warn">{licenca.mensagem}</p> : null}
          {okMsg ? <p className="ok">{okMsg}</p> : null}
          {error ? <p className="err">{error}</p> : null}

          {fatura ? (
            <>
              <p className="subhead">
                {fatura.codigo}
                {fatura.vencimento ? ` · vence ${fatura.vencimento}` : ''}
                {' · '}
                <strong>R$ {Number(fatura.total).toLocaleString('pt-BR', { minimumFractionDigits: 2 })}</strong>
              </p>

              <table className="itens">
                <thead>
                  <tr>
                    <th>Discriminação</th>
                    <th>Tipo</th>
                    <th>Valor</th>
                  </tr>
                </thead>
                <tbody>
                  {itens.map((i, idx) => (
                    <tr key={`${i.tipo}-${idx}`}>
                      <td>{i.descricao}</td>
                      <td className="muted tiny">{i.tipo}</td>
                      <td>
                        R${' '}
                        {Number(i.valor).toLocaleString('pt-BR', { minimumFractionDigits: 2 })}
                      </td>
                    </tr>
                  ))}
                </tbody>
              </table>

              {fatura.pix_copia_cola ? (
                <div className="mfa-stack" style={{ marginTop: '1rem' }}>
                  <p className="subhead">Pix copia e cola</p>
                  <code className="mfa-secret" style={{ display: 'block', whiteSpace: 'pre-wrap' }}>
                    {fatura.pix_copia_cola}
                  </code>
                  <div className="mfa-actions">
                    <button type="button" className="secondary" onClick={() => void copiarPix()}>
                      Copiar Pix
                    </button>
                    <button type="button" disabled={busy} onClick={() => void sincronizar()}>
                      {busy ? 'Verificando…' : 'Já paguei — verificar'}
                    </button>
                  </div>
                  {fatura.linha_digitavel ? (
                    <p className="muted tiny">Linha digitável: {fatura.linha_digitavel}</p>
                  ) : null}
                </div>
              ) : (
                <p className="muted">Aguardando emissão do Pix…</p>
              )}

              <div className="mfa-login-actions" style={{ marginTop: '1rem' }}>
                <button type="button" className="linkish" disabled={busy} onClick={() => void simular()}>
                  Simular pagamento (lab)
                </button>
                <button type="button" className="linkish" onClick={onLogout}>
                  Sair
                </button>
              </div>
            </>
          ) : (
            <p className="muted">Nenhuma fatura em aberto encontrada. Contate o suporte.</p>
          )}
        </div>
      </div>
    </div>
  )
}

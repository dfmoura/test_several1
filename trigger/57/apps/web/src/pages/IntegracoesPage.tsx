import { useEffect, useState, type FormEvent } from 'react'
import { Link } from 'react-router-dom'
import { PageHeader } from '../components/PageHeader'
import { StatusPill } from '../components/StatusPill'
import { api } from '../lib/api'

type SuperfreteMeta = {
  driver: string
  implantado: boolean
  fonte: string
  configurado: boolean
  has_token_sandbox: boolean
  has_token_production: boolean
  token_sandbox_hint?: string | null
  token_production_hint?: string | null
  base_url?: string
  updated_at?: string | null
}

type CobrancaMeta = {
  driver: string
  implantado: boolean
  fonte: string
  configurado: boolean
  /** ADR-021: false se Client ID = Inter da mensalidade TRIGGER */
  separado_da_plataforma?: boolean
  has_client_id: boolean
  has_client_secret: boolean
  has_conta_corrente: boolean
  has_cert: boolean
  has_key: boolean
  client_id_hint?: string | null
  conta_corrente_hint?: string | null
  base_url?: string
  updated_at?: string | null
}

type Status = {
  superfrete: SuperfreteMeta
  cobranca: CobrancaMeta
}

function toneDriver(driver: string, implantado: boolean): 'ok' | 'warn' | 'muted' | 'info' {
  if (!implantado) return 'warn'
  if (driver === 'production') return 'ok'
  if (driver === 'sandbox') return 'info'
  return 'muted'
}

function labelStatus(driver: string, implantado: boolean, configurado: boolean): string {
  if (!implantado) return 'NÃO IMPLANTADO'
  if (!configurado) return 'CREDENCIAIS PENDENTES'
  return driver.toUpperCase()
}

function simNao(v: boolean): string {
  return v ? 'Sim' : 'Não'
}

export function IntegracoesPage() {
  const [status, setStatus] = useState<Status | null>(null)
  const [busySf, setBusySf] = useState(false)
  const [busyCb, setBusyCb] = useState(false)
  const [sfMsg, setSfMsg] = useState<string | null>(null)
  const [sfError, setSfError] = useState<string | null>(null)
  const [cbMsg, setCbMsg] = useState<string | null>(null)
  const [cbError, setCbError] = useState<string | null>(null)
  const [loadError, setLoadError] = useState<string | null>(null)

  const [sfDriver, setSfDriver] = useState('sandbox')
  const [sfTokenSandbox, setSfTokenSandbox] = useState('')
  const [sfTokenProd, setSfTokenProd] = useState('')
  const [sfImplantado, setSfImplantado] = useState(false)
  const [sfExportStatus, setSfExportStatus] = useState('')
  const [busySfExport, setBusySfExport] = useState(false)

  const [cbDriver, setCbDriver] = useState('fake')
  const [cbClientId, setCbClientId] = useState('')
  const [cbClientSecret, setCbClientSecret] = useState('')
  const [cbConta, setCbConta] = useState('')
  const [cbCertPem, setCbCertPem] = useState('')
  const [cbKeyPem, setCbKeyPem] = useState('')
  const [cbCertFile, setCbCertFile] = useState<File | null>(null)
  const [cbKeyFile, setCbKeyFile] = useState<File | null>(null)
  const [cbImplantado, setCbImplantado] = useState(false)

  async function load() {
    const res = await api<Status>('/api/v1/empresa/integracoes')
    setStatus(res)
    setSfDriver(res.superfrete.driver || 'sandbox')
    setSfImplantado(Boolean(res.superfrete.implantado))
    setCbDriver(res.cobranca.driver || 'fake')
    setCbImplantado(Boolean(res.cobranca.implantado))
  }

  useEffect(() => {
    load().catch((err) => setLoadError(err instanceof Error ? err.message : 'Erro ao carregar'))
  }, [])

  async function salvarSuperfrete(e: FormEvent) {
    e.preventDefault()
    setBusySf(true)
    setSfError(null)
    setSfMsg(null)
    try {
      await api<{ superfrete: SuperfreteMeta }>('/api/v1/empresa/integracoes/superfrete', {
        method: 'PUT',
        body: JSON.stringify({
          driver: sfDriver,
          token_sandbox: sfTokenSandbox,
          token_production: sfTokenProd,
          implantado: sfImplantado,
        }),
      })
      setSfTokenSandbox('')
      setSfTokenProd('')
      setSfMsg('SuperFrete salvo no cofre (segredos não são reexibidos).')
      await load()
    } catch (err) {
      const anyErr = err as Error & { data?: { errors?: Record<string, string[]> } }
      if (anyErr.data?.errors) {
        setSfError(Object.values(anyErr.data.errors).flat().join(' · '))
      } else {
        setSfError(anyErr.message || 'Falha ao salvar SuperFrete')
      }
    } finally {
      setBusySf(false)
    }
  }

  async function exportarPedidosTxt() {
    setBusySfExport(true)
    setSfError(null)
    setSfMsg(null)
    try {
      const qs = sfExportStatus ? `?status=${encodeURIComponent(sfExportStatus)}` : ''
      const res = await fetch(`/api/v1/empresa/integracoes/superfrete/pedidos.txt${qs}`, {
        method: 'GET',
        credentials: 'same-origin',
        headers: { Accept: 'text/plain' },
      })
      if (!res.ok) {
        let msg = `Falha ao exportar pedidos (HTTP ${res.status}).`
        try {
          const j = (await res.json()) as { message?: string; frete?: string[] }
          msg = j.message || j.frete?.[0] || msg
        } catch {
          /* ignore */
        }
        throw new Error(msg)
      }
      const blob = await res.blob()
      const cd = res.headers.get('Content-Disposition') || ''
      const match = /filename="([^"]+)"/i.exec(cd)
      const filename = match?.[1] ?? 'superfrete-pedidos.txt'
      const total = res.headers.get('X-Total-Count')
      const url = URL.createObjectURL(blob)
      const a = document.createElement('a')
      a.href = url
      a.download = filename
      document.body.appendChild(a)
      a.click()
      a.remove()
      URL.revokeObjectURL(url)
      setSfMsg(
        total
          ? `TXT baixado (${total} pedido${total === '1' ? '' : 's'}).`
          : 'TXT baixado.',
      )
    } catch (err) {
      setSfError(err instanceof Error ? err.message : 'Falha ao exportar pedidos')
    } finally {
      setBusySfExport(false)
    }
  }

  async function salvarCobranca(e: FormEvent) {
    e.preventDefault()
    setBusyCb(true)
    setCbError(null)
    setCbMsg(null)
    try {
      const certFromFile = cbCertFile ? await cbCertFile.text() : ''
      const keyFromFile = cbKeyFile ? await cbKeyFile.text() : ''
      await api<{ cobranca: CobrancaMeta }>('/api/v1/empresa/integracoes/cobranca', {
        method: 'PUT',
        body: JSON.stringify({
          driver: cbDriver,
          client_id: cbClientId,
          client_secret: cbClientSecret,
          conta_corrente: cbConta,
          cert_pem: certFromFile || cbCertPem,
          key_pem: keyFromFile || cbKeyPem,
          implantado: cbImplantado,
        }),
      })
      setCbClientId('')
      setCbClientSecret('')
      setCbConta('')
      setCbCertPem('')
      setCbKeyPem('')
      setCbCertFile(null)
      setCbKeyFile(null)
      setCbMsg('API Cobrança salva no cofre (segredos não são reexibidos).')
      await load()
    } catch (err) {
      const anyErr = err as Error & { data?: { errors?: Record<string, string[]> } }
      if (anyErr.data?.errors) {
        setCbError(Object.values(anyErr.data.errors).flat().join(' · '))
      } else {
        setCbError(anyErr.message || 'Falha ao salvar cobrança')
      }
    } finally {
      setBusyCb(false)
    }
  }

  const sf = status?.superfrete
  const cb = status?.cobranca
  const tlsOpen = cbDriver !== 'fake'

  return (
    <div className="page desk-page">
      <PageHeader
        title="Integrações"
        description="Cofre de SuperFrete e API Cobrança (Boleto com Pix). Segredos não voltam na API · fallback .env preservado."
        actions={
          <Link className="btn secondary" to="/vendas">
            Ir para Vendas
          </Link>
        }
      />

      {loadError && <p className="err">{loadError}</p>}

      <div className="integracoes-panels">
        <section className="panel">
          <div className="panel-title">
            <h2>SuperFrete</h2>
            {sf && (
              <StatusPill
                status={labelStatus(sf.driver, sf.implantado, sf.configurado)}
                tone={toneDriver(sf.driver, sf.implantado)}
              />
            )}
          </div>
          <p className="muted form-hint">
            Opere em sandbox. Produção só após marcar implantado e trocar o driver.
          </p>

          {sf && (
            <dl className="meta integracoes-meta">
              <div>
                <dt>Driver</dt>
                <dd className="mono">{sf.driver}</dd>
              </div>
              <div>
                <dt>Fonte</dt>
                <dd>{sf.fonte}</dd>
              </div>
              <div>
                <dt>Configurado</dt>
                <dd data-ok={sf.configurado || undefined}>{simNao(sf.configurado)}</dd>
              </div>
              <div>
                <dt>Implantado</dt>
                <dd data-ok={sf.implantado || undefined}>{simNao(sf.implantado)}</dd>
              </div>
              {sf.base_url ? (
                <div>
                  <dt>URL</dt>
                  <dd className="mono">{sf.base_url}</dd>
                </div>
              ) : null}
            </dl>
          )}

          <form className="form-grid" onSubmit={salvarSuperfrete}>
            <label>
              Ambiente (driver)
              <select value={sfDriver} onChange={(e) => setSfDriver(e.target.value)}>
                <option value="fake">fake (lab sem rede)</option>
                <option value="sandbox">sandbox</option>
                <option value="production">production</option>
              </select>
            </label>
            <label className="integracoes-check">
              Implantado
              <span className="integracoes-check-row">
                <input
                  type="checkbox"
                  checked={sfImplantado}
                  onChange={(e) => setSfImplantado(e.target.checked)}
                />
                <span className="form-hint">Remove o aviso na venda</span>
              </span>
            </label>
            <label>
              Token sandbox
              <input
                type="password"
                autoComplete="off"
                value={sfTokenSandbox}
                placeholder={
                  sf?.has_token_sandbox
                    ? `Já existe${sf.token_sandbox_hint ? ` (${sf.token_sandbox_hint})` : ''} — só para alterar`
                    : 'Cole o token do painel sandbox'
                }
                onChange={(e) => setSfTokenSandbox(e.target.value)}
              />
            </label>
            <label>
              Token produção
              <input
                type="password"
                autoComplete="off"
                value={sfTokenProd}
                placeholder={
                  sf?.has_token_production
                    ? `Já existe${sf.token_production_hint ? ` (${sf.token_production_hint})` : ''} — só para alterar`
                    : 'Opcional até a implantação'
                }
                onChange={(e) => setSfTokenProd(e.target.value)}
              />
            </label>
            {sfMsg && <p className="ok">{sfMsg}</p>}
            {sfError && <p className="err">{sfError}</p>}
            <div className="fat-actions">
              <button type="submit" className="btn" disabled={busySf}>
                {busySf ? 'Salvando…' : 'Salvar SuperFrete'}
              </button>
            </div>
          </form>

          <div className="integracoes-export" style={{ marginTop: '1rem' }}>
            <p className="muted form-hint">
              Exporta a listagem oficial da conta SuperFrete (API <code>/me/orders</code>) em TXT —
              destinatário completo, sem gravar no banco. Usa o token/driver ativos acima.
            </p>
            <div className="fat-actions">
              <label>
                Status
                <select
                  value={sfExportStatus}
                  onChange={(e) => setSfExportStatus(e.target.value)}
                  disabled={busySfExport}
                >
                  <option value="">Todos</option>
                  <option value="pending">pending</option>
                  <option value="released">released</option>
                  <option value="posted">posted</option>
                  <option value="delivered">delivered</option>
                  <option value="canceled">canceled</option>
                </select>
              </label>
              <button
                type="button"
                className="btn secondary"
                disabled={busySfExport || !sf?.configurado}
                onClick={() => void exportarPedidosTxt()}
              >
                {busySfExport ? 'Gerando…' : 'Baixar pedidos TXT'}
              </button>
            </div>
          </div>
        </section>

        <section className="panel">
          <div className="panel-title">
            <h2>API Cobrança (Boleto com Pix)</h2>
            {cb && (
              <StatusPill
                status={labelStatus(cb.driver, cb.implantado, cb.configurado)}
                tone={toneDriver(cb.driver, cb.implantado)}
              />
            )}
          </div>
          <p className="muted form-hint">
            Inter Bolepix da Conta PJ da empresa (vendas) · OAuth + mTLS. Tem de ser outra Conta
            — não outro app da Conta da mensalidade TRIGGER. Habilite Gestão de Cobranças no
            Internet Banking PJ. Lab em fake; sandbox/prod exige client + certificado.
          </p>
          {cb && cb.separado_da_plataforma === false && (
            <p className="form-error" role="alert">
              Este Client ID é o Inter da plataforma. Cadastre o Inter da empresa — trilhos
              separados (ADR-021).
            </p>
          )}

          {cb && (
            <dl className="meta integracoes-meta">
              <div>
                <dt>Driver</dt>
                <dd className="mono">{cb.driver}</dd>
              </div>
              <div>
                <dt>Fonte</dt>
                <dd>{cb.fonte}</dd>
              </div>
              <div>
                <dt>Configurado</dt>
                <dd data-ok={cb.configurado || undefined}>{simNao(cb.configurado)}</dd>
              </div>
              <div>
                <dt>Implantado</dt>
                <dd data-ok={cb.implantado || undefined}>{simNao(cb.implantado)}</dd>
              </div>
              <div>
                <dt>Client / TLS</dt>
                <dd>
                  ID {simNao(cb.has_client_id)}
                  {cb.client_id_hint ? ` (${cb.client_id_hint})` : ''} · Secret{' '}
                  {simNao(cb.has_client_secret)} · Cert {simNao(cb.has_cert)} · Key{' '}
                  {simNao(cb.has_key)}
                </dd>
              </div>
              {cb.base_url ? (
                <div>
                  <dt>URL</dt>
                  <dd className="mono">{cb.base_url}</dd>
                </div>
              ) : null}
            </dl>
          )}

          <form className="form-grid" onSubmit={salvarCobranca}>
            <label>
              Ambiente (driver)
              <select value={cbDriver} onChange={(e) => setCbDriver(e.target.value)}>
                <option value="fake">fake (lab — simular pagamento)</option>
                <option value="sandbox">sandbox</option>
                <option value="production">production</option>
              </select>
            </label>
            <label className="integracoes-check">
              Implantado
              <span className="integracoes-check-row">
                <input
                  type="checkbox"
                  checked={cbImplantado}
                  onChange={(e) => setCbImplantado(e.target.checked)}
                />
                <span className="form-hint">Remove o aviso na venda</span>
              </span>
            </label>
            <label>
              Client ID
              <input
                type="text"
                autoComplete="off"
                value={cbClientId}
                placeholder={
                  cb?.has_client_id
                    ? `Já existe${cb.client_id_hint ? ` (${cb.client_id_hint})` : ''} — só para alterar`
                    : 'Client ID do Internet Banking'
                }
                onChange={(e) => setCbClientId(e.target.value)}
              />
            </label>
            <label>
              Client Secret
              <input
                type="password"
                autoComplete="off"
                value={cbClientSecret}
                placeholder={
                  cb?.has_client_secret
                    ? 'Já existe (criptografado) — só para alterar'
                    : 'Exibido uma única vez no banco'
                }
                onChange={(e) => setCbClientSecret(e.target.value)}
              />
            </label>
            <label>
              Conta corrente
              <input
                value={cbConta}
                placeholder={
                  cb?.has_conta_corrente
                    ? `Já existe${cb.conta_corrente_hint ? ` (${cb.conta_corrente_hint})` : ''}`
                    : 'Opcional (x-conta-corrente)'
                }
                onChange={(e) => setCbConta(e.target.value)}
              />
            </label>

            <details className="integracoes-tls" open={tlsOpen}>
              <summary>
                Certificado mTLS (PEM)
                <span className="form-hint">
                  {cb?.has_cert && cb?.has_key
                    ? 'Já no cofre — abra só para substituir'
                    : tlsOpen
                      ? 'Obrigatório fora do lab'
                      : 'Só necessário em sandbox/produção'}
                </span>
              </summary>
              <div className="form-grid">
                <label>
                  Certificado PEM
                  <textarea
                    rows={3}
                    value={cbCertPem}
                    placeholder={
                      cb?.has_cert ? 'Já existe — cole só para substituir' : '-----BEGIN CERTIFICATE-----'
                    }
                    onChange={(e) => setCbCertPem(e.target.value)}
                  />
                  <input
                    type="file"
                    accept=".crt,.pem,.cer,text/plain"
                    onChange={(e) => setCbCertFile(e.target.files?.[0] ?? null)}
                  />
                </label>
                <label>
                  Chave privada PEM
                  <textarea
                    rows={3}
                    value={cbKeyPem}
                    placeholder={
                      cb?.has_key ? 'Já existe — cole só para substituir' : '-----BEGIN PRIVATE KEY-----'
                    }
                    onChange={(e) => setCbKeyPem(e.target.value)}
                  />
                  <input
                    type="file"
                    accept=".key,.pem,text/plain"
                    onChange={(e) => setCbKeyFile(e.target.files?.[0] ?? null)}
                  />
                </label>
              </div>
            </details>

            {cbMsg && <p className="ok">{cbMsg}</p>}
            {cbError && <p className="err">{cbError}</p>}
            <button type="submit" className="btn" disabled={busyCb}>
              {busyCb ? 'Salvando…' : 'Salvar API Cobrança'}
            </button>
          </form>
        </section>
      </div>
    </div>
  )
}

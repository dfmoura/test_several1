import { useCallback, useEffect, useState, type FormEvent } from 'react'
import { PageHeader } from '../components/PageHeader'
import { api, can, type User } from '../lib/api'
import type { LicencaFatura } from './LicencaQuitacaoPage'

type Catalogo = {
  valor_mensalidade: string
  valor_implantacao: string
  descricao_mensalidade: string
  descricao_implantacao: string
  implantacao_cobrada: boolean
  ciclo: string
}

type Verba = { id: number; descricao: string; valor: string }
type InterStatus = {
  configurado: boolean
  ambiente: string
  conta_corrente?: string | null
  ativo: boolean
  tem_cert: boolean
}

type Props = { user: User }

export function PlataformaLicencaPage({ user }: Props) {
  const podeBilling = can(user, 'plataforma.billing.gerir')
  const podeInter = can(user, 'plataforma.integracoes.gerir')
  const [catalogo, setCatalogo] = useState<Catalogo | null>(null)
  const [verbas, setVerbas] = useState<Verba[]>([])
  const [faturas, setFaturas] = useState<LicencaFatura[]>([])
  const [inter, setInter] = useState<InterStatus | null>(null)
  const [mensalidade, setMensalidade] = useState('200.00')
  const [implantacao, setImplantacao] = useState('500.00')
  const [verbaDesc, setVerbaDesc] = useState('')
  const [verbaValor, setVerbaValor] = useState('')
  const [clientId, setClientId] = useState('')
  const [clientSecret, setClientSecret] = useState('')
  const [certPem, setCertPem] = useState('')
  const [keyPem, setKeyPem] = useState('')
  const [conta, setConta] = useState('')
  const [ambiente, setAmbiente] = useState('SANDBOX')
  const [error, setError] = useState<string | null>(null)
  const [okMsg, setOkMsg] = useState<string | null>(null)
  const [busy, setBusy] = useState(false)

  const carregar = useCallback(async () => {
    try {
      const res = await api<{
        catalogo: Catalogo
        verbas_pendentes: Verba[]
        faturas: LicencaFatura[]
        inter: InterStatus
      }>('/api/v1/plataforma/licenca')
      setCatalogo(res.catalogo)
      setMensalidade(res.catalogo.valor_mensalidade)
      setImplantacao(res.catalogo.valor_implantacao)
      setVerbas(res.verbas_pendentes)
      setFaturas(res.faturas)
      setInter(res.inter)
      setConta(res.inter.conta_corrente ?? '')
      setAmbiente(res.inter.ambiente || 'SANDBOX')
    } catch (err) {
      setError(err instanceof Error ? err.message : 'Falha ao carregar')
    }
  }, [])

  useEffect(() => {
    void carregar()
  }, [carregar])

  async function salvarCatalogo(e: FormEvent) {
    e.preventDefault()
    if (!podeBilling) return
    setBusy(true)
    setError(null)
    try {
      const res = await api<{ catalogo: Catalogo }>('/api/v1/plataforma/licenca/catalogo', {
        method: 'PUT',
        body: JSON.stringify({
          valor_mensalidade: mensalidade,
          valor_implantacao: implantacao,
        }),
      })
      setCatalogo(res.catalogo)
      setOkMsg('Catálogo atualizado.')
    } catch (err) {
      setError(err instanceof Error ? err.message : 'Falha ao salvar catálogo')
    } finally {
      setBusy(false)
    }
  }

  async function addVerba(e: FormEvent) {
    e.preventDefault()
    if (!podeBilling) return
    setBusy(true)
    setError(null)
    try {
      await api('/api/v1/plataforma/licenca/verbas', {
        method: 'POST',
        body: JSON.stringify({ descricao: verbaDesc, valor: verbaValor }),
      })
      setVerbaDesc('')
      setVerbaValor('')
      setOkMsg('Verba adicionada à próxima cobrança.')
      await carregar()
    } catch (err) {
      setError(err instanceof Error ? err.message : 'Falha ao adicionar verba')
    } finally {
      setBusy(false)
    }
  }

  async function emitir() {
    if (!podeBilling) return
    if (!window.confirm('Emitir nova fatura (mensalidade + implantação se pendente + verbas)?')) {
      return
    }
    setBusy(true)
    setError(null)
    try {
      await api('/api/v1/plataforma/licenca/faturas', {
        method: 'POST',
        body: JSON.stringify({ incluir_verbas: true }),
      })
      setOkMsg('Fatura emitida com Pix.')
      await carregar()
    } catch (err) {
      setError(err instanceof Error ? err.message : 'Falha ao emitir')
    } finally {
      setBusy(false)
    }
  }

  async function salvarInter(e: FormEvent) {
    e.preventDefault()
    if (!podeInter) return
    setBusy(true)
    setError(null)
    try {
      const body: Record<string, unknown> = {
        conta_corrente: conta || null,
        ambiente,
        ativo: true,
      }
      if (clientId.trim()) body.client_id = clientId.trim()
      if (clientSecret.trim()) body.client_secret = clientSecret.trim()
      if (certPem.trim()) body.cert_pem = certPem
      if (keyPem.trim()) body.key_pem = keyPem
      const res = await api<{ inter: InterStatus }>('/api/v1/plataforma/licenca/inter', {
        method: 'PUT',
        body: JSON.stringify(body),
      })
      setInter(res.inter)
      setClientId('')
      setClientSecret('')
      setCertPem('')
      setKeyPem('')
      setOkMsg('Credenciais Inter (dono) salvas cifradas.')
    } catch (err) {
      setError(err instanceof Error ? err.message : 'Falha ao salvar Inter')
    } finally {
      setBusy(false)
    }
  }

  return (
    <div className="page">
      <PageHeader
        title="Licença da instalação"
        description="Mensalidade, implantação, verbas e Inter TRIGGER — exclusivo do dono (ADR-021)."
      />

      {okMsg ? <p className="ok">{okMsg}</p> : null}
      {error ? <p className="err">{error}</p> : null}

      {podeBilling && catalogo ? (
        <section className="panel">
          <h2>Catálogo</h2>
          <p className="muted">
            Implantação {catalogo.implantacao_cobrada ? 'já cobrada' : 'entra só na 1ª fatura'}.
          </p>
          <form className="mfa-stack" onSubmit={salvarCatalogo}>
            <label>
              Mensalidade (R$)
              <input value={mensalidade} onChange={(e) => setMensalidade(e.target.value)} required />
            </label>
            <label>
              Implantação (R$)
              <input value={implantacao} onChange={(e) => setImplantacao(e.target.value)} required />
            </label>
            <button type="submit" disabled={busy}>
              Salvar valores
            </button>
          </form>
        </section>
      ) : null}

      {podeBilling ? (
        <section className="panel">
          <h2>Verbas (próxima cobrança)</h2>
          <form className="mfa-stack" onSubmit={addVerba}>
            <label>
              Descrição
              <input
                value={verbaDesc}
                onChange={(e) => setVerbaDesc(e.target.value)}
                placeholder="Ex.: 50 funcionalidades"
                required
              />
            </label>
            <label>
              Valor (R$)
              <input
                value={verbaValor}
                onChange={(e) => setVerbaValor(e.target.value)}
                placeholder="50.00"
                required
              />
            </label>
            <button type="submit" disabled={busy}>
              Incluir verba
            </button>
          </form>
          {verbas.length === 0 ? (
            <p className="muted">Nenhuma verba pendente.</p>
          ) : (
            <ul className="mfa-recovery-list">
              {verbas.map((v) => (
                <li key={v.id}>
                  {v.descricao} — R${' '}
                  {Number(v.valor).toLocaleString('pt-BR', { minimumFractionDigits: 2 })}
                </li>
              ))}
            </ul>
          )}
          <div className="mfa-actions" style={{ marginTop: '1rem' }}>
            <button type="button" disabled={busy} onClick={() => void emitir()}>
              Emitir cobrança agora
            </button>
          </div>
        </section>
      ) : null}

      {podeInter ? (
        <section className="panel">
          <h2>Inter (mensalidade TRIGGER)</h2>
          <p className="muted">
            Separado do Inter de vendas. Status:{' '}
            {inter?.configurado ? 'credenciais ok' : 'pendente'} · {inter?.ambiente} · cert{' '}
            {inter?.tem_cert ? 'ok' : 'ausente'}
          </p>
          <p className="muted tiny">
            Refs:{' '}
            <a href="https://developers.inter.co/references/cobranca-bolepix" target="_blank" rel="noreferrer">
              Cobrança Bolepix
            </a>{' '}
            ·{' '}
            <a href="https://developers.inter.co/references/banking" target="_blank" rel="noreferrer">
              Banking
            </a>
          </p>
          <form className="mfa-stack" onSubmit={salvarInter}>
            <label>
              Conta corrente
              <input value={conta} onChange={(e) => setConta(e.target.value)} />
            </label>
            <label>
              Ambiente
              <select value={ambiente} onChange={(e) => setAmbiente(e.target.value)}>
                <option value="SANDBOX">SANDBOX</option>
                <option value="PROD">PROD</option>
              </select>
            </label>
            <label>
              Client ID (write-only)
              <input value={clientId} onChange={(e) => setClientId(e.target.value)} autoComplete="off" />
            </label>
            <label>
              Client Secret (write-only)
              <input
                type="password"
                value={clientSecret}
                onChange={(e) => setClientSecret(e.target.value)}
                autoComplete="new-password"
              />
            </label>
            <label>
              Certificado PEM
              <textarea rows={4} value={certPem} onChange={(e) => setCertPem(e.target.value)} />
            </label>
            <label>
              Chave PEM
              <textarea rows={4} value={keyPem} onChange={(e) => setKeyPem(e.target.value)} />
            </label>
            <button type="submit" disabled={busy}>
              Salvar Inter dono
            </button>
          </form>
        </section>
      ) : null}

      <section className="panel">
        <h2>Faturas</h2>
        {faturas.length === 0 ? (
          <p className="muted">Nenhuma fatura ainda.</p>
        ) : (
          <table className="itens">
            <thead>
              <tr>
                <th>Código</th>
                <th>Vencimento</th>
                <th>Status</th>
                <th>Total</th>
                <th>Itens</th>
              </tr>
            </thead>
            <tbody>
              {faturas.map((f) => (
                <tr key={f.id}>
                  <td>{f.codigo}</td>
                  <td>{f.vencimento ?? '—'}</td>
                  <td>{f.status}</td>
                  <td>R$ {Number(f.total).toLocaleString('pt-BR', { minimumFractionDigits: 2 })}</td>
                  <td className="muted tiny">
                    {(f.itens ?? []).map((i) => i.descricao).join(' · ') || '—'}
                  </td>
                </tr>
              ))}
            </tbody>
          </table>
        )}
      </section>
    </div>
  )
}

import { useEffect, useState, type FormEvent } from 'react'
import { PageHeader } from '../components/PageHeader'
import { api, can, type User } from '../lib/api'

type Nota = {
  id: number
  codigo: string
  numero?: string | null
  emitido_em?: string | null
  prestador_nome?: string | null
  prestador_documento?: string | null
  valor_total?: string | null
  status: string
}

type Natureza = { id: number; nome: string; grupo: string; codigo: string }

export function NfsePage({ user }: { user?: User | null }) {
  const pode = can(user, 'entradas.conferir', 'financeiro.escrever')
  const [notas, setNotas] = useState<Nota[]>([])
  const [naturezas, setNaturezas] = useState<Natureza[]>([])
  const [naturezaId, setNaturezaId] = useState('')
  const [vencimento, setVencimento] = useState('')
  const [error, setError] = useState<string | null>(null)
  const [msg, setMsg] = useState<string | null>(null)
  const [busy, setBusy] = useState(false)

  async function refresh() {
    const [n, nat] = await Promise.all([
      api<{ notas: Nota[] }>('/api/v1/nfse-tomadas'),
      api<{ naturezas: Natureza[] }>('/api/v1/financeiro/naturezas'),
    ])
    setNotas(n.notas)
    const desp = nat.naturezas.filter((x) => x.grupo === 'DESPESA')
    setNaturezas(desp)
    const serv = desp.find((x) => x.codigo === 'DESP-SERV')
    if (!naturezaId && serv) setNaturezaId(String(serv.id))
  }

  useEffect(() => {
    refresh().catch((err) => setError(err instanceof Error ? err.message : 'Erro'))
  }, [])

  async function onUpload(e: FormEvent<HTMLFormElement>) {
    e.preventDefault()
    const form = e.currentTarget
    const input = form.elements.namedItem('arquivo') as HTMLInputElement
    if (!input.files?.[0]) return
    setBusy(true)
    setError(null)
    setMsg(null)
    try {
      const body = new FormData()
      body.append('arquivo', input.files[0])
      await api('/api/v1/nfse-tomadas/upload', { method: 'POST', body })
      form.reset()
      setMsg('NFS-e na caixa. Confira e lance o contas a pagar.')
      await refresh()
    } catch (err) {
      setError(err instanceof Error ? err.message : 'Falha no upload')
    } finally {
      setBusy(false)
    }
  }

  async function lancar(id: number) {
    setBusy(true)
    setError(null)
    try {
      await api(`/api/v1/nfse-tomadas/${id}/lancar`, {
        method: 'POST',
        body: JSON.stringify({
          natureza_id: Number(naturezaId),
          vencimento: vencimento || undefined,
        }),
      })
      setMsg('Contas a pagar gerado. A nota não entra no estoque.')
      await refresh()
    } catch (err) {
      setError(err instanceof Error ? err.message : 'Falha ao lançar')
    } finally {
      setBusy(false)
    }
  }

  async function acao(id: number, path: 'ignorar' | 'desfazer') {
    setBusy(true)
    setError(null)
    try {
      await api(`/api/v1/nfse-tomadas/${id}/${path}`, { method: 'POST' })
      await refresh()
    } catch (err) {
      setError(err instanceof Error ? err.message : 'Falha')
    } finally {
      setBusy(false)
    }
  }

  return (
    <div className="page">
      <PageHeader
        title="Receber NFS-e"
        description="XML da NFS-e tomada. Conferência gera contas a pagar, sem estoque."
      />
      {error && <p className="err">{error}</p>}
      {msg && <p className="ok">{msg}</p>}

      {pode ? (
        <section className="panel">
          <form className="form-grid" onSubmit={onUpload}>
            <label>
              XML da NFS-e
              <input name="arquivo" type="file" accept=".xml,text/xml" required disabled={busy} />
            </label>
            <button type="submit" className="btn" disabled={busy}>
              Enviar para a caixa
            </button>
          </form>
          <div className="row" style={{ marginTop: '0.75rem' }}>
            <label>
              Natureza do lançamento
              <select value={naturezaId} onChange={(e) => setNaturezaId(e.target.value)}>
                {naturezas.map((n) => (
                  <option key={n.id} value={n.id}>
                    {n.nome}
                  </option>
                ))}
              </select>
            </label>
            <label>
              Vencimento
              <input type="date" value={vencimento} onChange={(e) => setVencimento(e.target.value)} />
            </label>
          </div>
        </section>
      ) : null}

      <section className="panel nf-lista-panel">
        <h2>Caixa</h2>
        {notas.length === 0 ? (
          <p className="muted">Nenhuma NFS-e recebida.</p>
        ) : (
          <div className="nf-lista-scroll">
            <table className="itens nf-lista-table">
              <thead>
                <tr>
                  <th>Código</th>
                  <th>Prestador</th>
                  <th>Emissão</th>
                  <th className="num">Valor</th>
                  <th>Status</th>
                  <th></th>
                </tr>
              </thead>
              <tbody>
                {notas.map((n) => (
                  <tr key={n.id}>
                    <td className="mono">{n.codigo}</td>
                    <td>
                      {n.prestador_nome || '—'}
                      {n.prestador_documento ? <div className="muted tiny">{n.prestador_documento}</div> : null}
                    </td>
                    <td>{n.emitido_em || '—'}</td>
                    <td className="num">{n.valor_total || '—'}</td>
                    <td>{n.status}</td>
                    <td>
                      {pode && n.status === 'CAIXA' ? (
                        <>
                          <button type="button" className="btn secondary" disabled={busy || !naturezaId} onClick={() => void lancar(n.id)}>
                            Lançar
                          </button>{' '}
                          <button type="button" className="btn secondary" disabled={busy} onClick={() => void acao(n.id, 'ignorar')}>
                            Sem interesse
                          </button>
                        </>
                      ) : null}
                      {pode && n.status === 'VINCULADA' ? (
                        <button type="button" className="btn secondary" disabled={busy} onClick={() => void acao(n.id, 'desfazer')}>
                          Desfazer
                        </button>
                      ) : null}
                    </td>
                  </tr>
                ))}
              </tbody>
            </table>
          </div>
        )}
      </section>
    </div>
  )
}

import { useEffect, useState, type FormEvent } from 'react'
import { CadastroTabs } from '../components/CadastroTabs'
import { PageHeader } from '../components/PageHeader'
import { api, can, type User } from '../lib/api'

type Titulo = {
  id: number
  codigo: string
  tipo: string
  status: string
  origem: string
  descricao?: string | null
  valor: string
  vencimento?: string | null
  parceiro?: string | null
  natureza?: string | null
  faturamento?: string | null
  baixa_origem?: string | null
}

type Natureza = { id: number; codigo: string; nome: string; grupo: string }
type Conta = { id: number; nome: string; banco?: string | null; origem: string; saldo: string }
type Mov = {
  id: number
  conta?: string | null
  data: string
  valor: string
  descricao?: string | null
  origem: string
  status: string
}
type NfePend = { id: number; codigo: string; numero?: string | null; emitente_nome?: string | null; valor_total: string }
type Sugestao = { titulo_id: number; codigo: string; parceiro?: string | null; valor: string; motivo: string }
type Resultado = {
  receitas: string
  despesas: string
  resultado: string
  por_natureza: Array<{ natureza: string; grupo: string; valor: string }>
  fluxo: { previsto_receber: string; previsto_pagar: string; previsto_liquido: string; realizado_conciliado: string }
}

const TABS = ['Receber', 'Pagar', 'Bancos', 'Conciliar', 'Resultado']

export function FinanceiroPage({ user }: { user?: User | null }) {
  const escreve = can(user, 'financeiro.escrever')
  const [tab, setTab] = useState('Receber')
  const [titulos, setTitulos] = useState<Titulo[]>([])
  const [resumo, setResumo] = useState({ receber_aberto: '0.00', pagar_aberto: '0.00' })
  const [naturezas, setNaturezas] = useState<Natureza[]>([])
  const [contas, setContas] = useState<Conta[]>([])
  const [movs, setMovs] = useState<Mov[]>([])
  const [nfes, setNfes] = useState<NfePend[]>([])
  const [resultado, setResultado] = useState<Resultado | null>(null)
  const [sugestoes, setSugestoes] = useState<Record<number, Sugestao[]>>({})
  const [error, setError] = useState<string | null>(null)
  const [msg, setMsg] = useState<string | null>(null)
  const [busy, setBusy] = useState(false)

  const [tipoAvulso, setTipoAvulso] = useState<'RECEBER' | 'PAGAR'>('PAGAR')
  const [naturezaId, setNaturezaId] = useState('')
  const [valor, setValor] = useState('')
  const [vencimento, setVencimento] = useState('')
  const [descricao, setDescricao] = useState('')
  const [contaNome, setContaNome] = useState('')
  const [contaOrigem, setContaOrigem] = useState('INTER')
  const [contaId, setContaId] = useState('')
  const [de, setDe] = useState(() => new Date().toISOString().slice(0, 8) + '01')
  const [ate, setAte] = useState(() => new Date().toISOString().slice(0, 10))

  async function refresh() {
    const [t, n, c, m, nf] = await Promise.all([
      api<{ titulos: Titulo[]; resumo: { receber_aberto: string; pagar_aberto: string } }>('/api/v1/financeiro/titulos'),
      api<{ naturezas: Natureza[] }>('/api/v1/financeiro/naturezas'),
      api<{ contas: Conta[] }>('/api/v1/financeiro/contas'),
      api<{ movimentos: Mov[] }>('/api/v1/financeiro/movimentos'),
      api<{ documentos: NfePend[] }>('/api/v1/financeiro/nfe-pendentes'),
    ])
    setTitulos(t.titulos)
    setResumo(t.resumo)
    setNaturezas(n.naturezas)
    setContas(c.contas)
    setMovs(m.movimentos)
    setNfes(nf.documentos)
    if (!naturezaId && n.naturezas[0]) setNaturezaId(String(n.naturezas[0].id))
    if (!contaId && c.contas[0]) setContaId(String(c.contas[0].id))
  }

  useEffect(() => {
    refresh().catch((err) => setError(err instanceof Error ? err.message : 'Erro'))
  }, [])

  async function baixar(id: number) {
    setBusy(true)
    setError(null)
    try {
      await api(`/api/v1/financeiro/titulos/${id}/baixar`, { method: 'POST', body: '{}' })
      await refresh()
    } catch (err) {
      setError(err instanceof Error ? err.message : 'Falha ao baixar')
    } finally {
      setBusy(false)
    }
  }

  async function criarAvulso(e: FormEvent) {
    e.preventDefault()
    setBusy(true)
    setError(null)
    try {
      await api('/api/v1/financeiro/titulos', {
        method: 'POST',
        body: JSON.stringify({
          tipo: tipoAvulso,
          natureza_id: Number(naturezaId),
          valor,
          vencimento,
          descricao: descricao || null,
        }),
      })
      setValor('')
      setDescricao('')
      setMsg('Lançamento incluído.')
      await refresh()
    } catch (err) {
      setError(err instanceof Error ? err.message : 'Falha ao lançar')
    } finally {
      setBusy(false)
    }
  }

  async function pagarNfe(id: number) {
    setBusy(true)
    setError(null)
    try {
      await api(`/api/v1/financeiro/nfe/${id}/pagar`, { method: 'POST', body: JSON.stringify({}) })
      setMsg('Contas a pagar da NF-e gerado.')
      await refresh()
    } catch (err) {
      setError(err instanceof Error ? err.message : 'Falha')
    } finally {
      setBusy(false)
    }
  }

  async function criarConta(e: FormEvent) {
    e.preventDefault()
    setBusy(true)
    try {
      await api('/api/v1/financeiro/contas', {
        method: 'POST',
        body: JSON.stringify({ nome: contaNome, origem: contaOrigem, banco: contaOrigem === 'INTER' ? 'Inter' : contaNome }),
      })
      setContaNome('')
      await refresh()
    } catch (err) {
      setError(err instanceof Error ? err.message : 'Falha ao criar conta')
    } finally {
      setBusy(false)
    }
  }

  async function importarOfx(e: FormEvent<HTMLFormElement>) {
    e.preventDefault()
    if (!contaId) return
    const input = e.currentTarget.elements.namedItem('ofx') as HTMLInputElement
    if (!input.files?.[0]) return
    setBusy(true)
    setError(null)
    try {
      const body = new FormData()
      body.append('arquivo', input.files[0])
      const res = await api<{ importados: number; repetidos: number }>(`/api/v1/financeiro/contas/${contaId}/ofx`, {
        method: 'POST',
        body,
      })
      setMsg(`${res.importados} lançamento(s) · ${res.repetidos} já existiam`)
      await refresh()
    } catch (err) {
      setError(err instanceof Error ? err.message : 'Falha no OFX')
    } finally {
      setBusy(false)
    }
  }

  async function puxarInter() {
    if (!contaId) return
    setBusy(true)
    setError(null)
    try {
      const res = await api<{ importados: number; repetidos: number }>(`/api/v1/financeiro/contas/${contaId}/extrato-inter`, {
        method: 'POST',
        body: JSON.stringify({ de, ate }),
      })
      setMsg(`Inter: ${res.importados} novo(s) · ${res.repetidos} repetido(s)`)
      await refresh()
    } catch (err) {
      setError(err instanceof Error ? err.message : 'Falha no extrato Inter')
    } finally {
      setBusy(false)
    }
  }

  async function verSugestoes(id: number) {
    const res = await api<{ sugestoes: Sugestao[] }>(`/api/v1/financeiro/movimentos/${id}/sugestoes`)
    setSugestoes((prev) => ({ ...prev, [id]: res.sugestoes }))
  }

  async function conciliar(movId: number, tituloId?: number) {
    setBusy(true)
    setError(null)
    try {
      await api(`/api/v1/financeiro/movimentos/${movId}/conciliar`, {
        method: 'POST',
        body: JSON.stringify({ titulo_ids: tituloId ? [tituloId] : [] , natureza_id: tituloId ? null : Number(naturezaId) || null }),
      })
      await refresh()
    } catch (err) {
      setError(err instanceof Error ? err.message : 'Falha ao conciliar')
    } finally {
      setBusy(false)
    }
  }

  async function carregarResultado() {
    setBusy(true)
    try {
      const res = await api<Resultado>(`/api/v1/financeiro/resultado?de=${de}&ate=${ate}`)
      setResultado(res)
    } catch (err) {
      setError(err instanceof Error ? err.message : 'Falha no resultado')
    } finally {
      setBusy(false)
    }
  }

  const lista = titulos.filter((t) => (tab === 'Pagar' ? t.tipo === 'PAGAR' : t.tipo !== 'PAGAR'))

  return (
    <div className="page">
      <PageHeader
        title="Financeiro"
        description={`Receber em aberto R$ ${resumo.receber_aberto} · Pagar em aberto R$ ${resumo.pagar_aberto}`}
      />
      {error && <p className="err">{error}</p>}
      {msg && <p className="ok">{msg}</p>}
      <CadastroTabs tabs={TABS} active={tab} onChange={setTab} />

      {(tab === 'Receber' || tab === 'Pagar') && (
        <>
          {escreve ? (
            <section className="panel">
              <h2>Lançamento avulso</h2>
              <form className="form-grid" onSubmit={criarAvulso}>
                <label>
                  Tipo
                  <select value={tipoAvulso} onChange={(e) => setTipoAvulso(e.target.value as 'RECEBER' | 'PAGAR')}>
                    <option value="PAGAR">Pagar</option>
                    <option value="RECEBER">Receber</option>
                  </select>
                </label>
                <label>
                  Natureza
                  <select value={naturezaId} onChange={(e) => setNaturezaId(e.target.value)} required>
                    {naturezas.map((n) => (
                      <option key={n.id} value={n.id}>
                        {n.nome}
                      </option>
                    ))}
                  </select>
                </label>
                <label>
                  Valor
                  <input value={valor} onChange={(e) => setValor(e.target.value)} required />
                </label>
                <label>
                  Vencimento
                  <input type="date" value={vencimento} onChange={(e) => setVencimento(e.target.value)} required />
                </label>
                <label>
                  Descrição
                  <input value={descricao} onChange={(e) => setDescricao(e.target.value)} />
                </label>
                <button className="btn" type="submit" disabled={busy}>
                  Incluir
                </button>
              </form>
            </section>
          ) : null}

          {tab === 'Pagar' && nfes.length > 0 ? (
            <section className="panel">
              <h2>NF-e lançadas sem contas a pagar</h2>
              <ul>
                {nfes.map((d) => (
                  <li key={d.id}>
                    {d.codigo} · {d.emitente_nome} · R$ {d.valor_total}{' '}
                    {escreve ? (
                      <button type="button" className="btn secondary" disabled={busy} onClick={() => void pagarNfe(d.id)}>
                        Gerar a pagar
                      </button>
                    ) : null}
                  </li>
                ))}
              </ul>
            </section>
          ) : null}

          <section className="panel nf-lista-panel">
            <div className="nf-lista-scroll">
              <table className="itens nf-lista-table">
                <thead>
                  <tr>
                    <th>Código</th>
                    <th>Parceiro</th>
                    <th>Natureza</th>
                    <th>Origem</th>
                    <th>Vencimento</th>
                    <th className="num">Valor</th>
                    <th>Status</th>
                    <th></th>
                  </tr>
                </thead>
                <tbody>
                  {lista.map((t) => (
                    <tr key={t.id}>
                      <td className="mono">{t.codigo}</td>
                      <td>{t.parceiro || t.descricao || '—'}</td>
                      <td>{t.natureza || '—'}</td>
                      <td>
                        {t.origem}
                        {t.faturamento ? ` · ${t.faturamento}` : ''}
                        {t.baixa_origem === 'PRE_RECEBIMENTO' ? ' · Inter' : ''}
                      </td>
                      <td>{t.vencimento || '—'}</td>
                      <td className="num">{t.valor}</td>
                      <td>{t.status}</td>
                      <td>
                        {escreve && t.status === 'ABERTO' ? (
                          <button type="button" className="btn secondary" disabled={busy} onClick={() => void baixar(t.id)}>
                            Baixar
                          </button>
                        ) : null}
                      </td>
                    </tr>
                  ))}
                </tbody>
              </table>
            </div>
          </section>
        </>
      )}

      {tab === 'Bancos' && (
        <section className="panel">
          {escreve ? (
            <form className="form-grid" onSubmit={criarConta}>
              <label>
                Nome da conta
                <input value={contaNome} onChange={(e) => setContaNome(e.target.value)} required />
              </label>
              <label>
                Origem
                <select value={contaOrigem} onChange={(e) => setContaOrigem(e.target.value)}>
                  <option value="INTER">Inter (API)</option>
                  <option value="OFX">Outro banco (OFX)</option>
                  <option value="MANUAL">Manual</option>
                </select>
              </label>
              <button className="btn" type="submit" disabled={busy}>
                Adicionar conta
              </button>
            </form>
          ) : null}
          <table className="itens">
            <thead>
              <tr>
                <th>Conta</th>
                <th>Origem</th>
                <th className="num">Saldo</th>
              </tr>
            </thead>
            <tbody>
              {contas.map((c) => (
                <tr key={c.id}>
                  <td>{c.nome}</td>
                  <td>{c.origem}</td>
                  <td className="num">{c.saldo}</td>
                </tr>
              ))}
            </tbody>
          </table>
          {escreve ? (
            <div style={{ marginTop: '1rem', display: 'grid', gap: '0.6rem' }}>
              <label>
                Conta do extrato
                <select value={contaId} onChange={(e) => setContaId(e.target.value)}>
                  {contas.map((c) => (
                    <option key={c.id} value={c.id}>
                      {c.nome}
                    </option>
                  ))}
                </select>
              </label>
              <div className="row">
                <label>
                  De
                  <input type="date" value={de} onChange={(e) => setDe(e.target.value)} />
                </label>
                <label>
                  Até
                  <input type="date" value={ate} onChange={(e) => setAte(e.target.value)} />
                </label>
                <button type="button" className="btn secondary" disabled={busy || !contaId} onClick={() => void puxarInter()}>
                  Puxar extrato Inter
                </button>
              </div>
              <form onSubmit={importarOfx}>
                <label>
                  Arquivo OFX
                  <input name="ofx" type="file" accept=".ofx,.OFX,text/plain" />
                </label>
                <button className="btn secondary" type="submit" disabled={busy || !contaId}>
                  Importar OFX
                </button>
              </form>
            </div>
          ) : null}
        </section>
      )}

      {tab === 'Conciliar' && (
        <section className="panel">
          <p className="muted tiny">Sugestão por valor e data. Cobrança Inter casa pelo código quando aparece no extrato. Confirme antes de baixar.</p>
          <table className="itens">
            <thead>
              <tr>
                <th>Data</th>
                <th>Conta</th>
                <th>Descrição</th>
                <th className="num">Valor</th>
                <th>Status</th>
                <th></th>
              </tr>
            </thead>
            <tbody>
              {movs.map((m) => (
                <tr key={m.id}>
                  <td>{m.data}</td>
                  <td>{m.conta}</td>
                  <td>{m.descricao || m.origem}</td>
                  <td className="num">{m.valor}</td>
                  <td>{m.status}</td>
                  <td>
                    {escreve && m.status === 'PENDENTE' ? (
                      <>
                        <button type="button" className="btn secondary" onClick={() => void verSugestoes(m.id)}>
                          Sugerir
                        </button>
                        {(sugestoes[m.id] ?? []).map((s) => (
                          <button
                            key={s.titulo_id}
                            type="button"
                            className="btn secondary"
                            disabled={busy}
                            onClick={() => void conciliar(m.id, s.titulo_id)}
                          >
                            {s.codigo} · {s.motivo}
                          </button>
                        ))}
                        <button type="button" className="btn secondary" disabled={busy} onClick={() => void conciliar(m.id)}>
                          Só natureza
                        </button>
                      </>
                    ) : null}
                  </td>
                </tr>
              ))}
            </tbody>
          </table>
        </section>
      )}

      {tab === 'Resultado' && (
        <section className="panel">
          <div className="row">
            <label>
              De
              <input type="date" value={de} onChange={(e) => setDe(e.target.value)} />
            </label>
            <label>
              Até
              <input type="date" value={ate} onChange={(e) => setAte(e.target.value)} />
            </label>
            <button type="button" className="btn" disabled={busy} onClick={() => void carregarResultado()}>
              Atualizar
            </button>
          </div>
          {resultado ? (
            <>
              <p>
                Receitas R$ {resultado.receitas} · Despesas R$ {resultado.despesas} · Resultado R$ {resultado.resultado}
              </p>
              <p className="muted">
                Previsto a receber R$ {resultado.fluxo.previsto_receber} · a pagar R$ {resultado.fluxo.previsto_pagar} ·
                líquido R$ {resultado.fluxo.previsto_liquido} · conciliado R$ {resultado.fluxo.realizado_conciliado}
              </p>
              <table className="itens">
                <thead>
                  <tr>
                    <th>Natureza</th>
                    <th>Grupo</th>
                    <th className="num">Valor</th>
                  </tr>
                </thead>
                <tbody>
                  {resultado.por_natureza.map((r) => (
                    <tr key={r.natureza}>
                      <td>{r.natureza}</td>
                      <td>{r.grupo}</td>
                      <td className="num">{r.valor}</td>
                    </tr>
                  ))}
                </tbody>
              </table>
            </>
          ) : (
            <p className="muted">Escolha o período e atualize.</p>
          )}
        </section>
      )}
    </div>
  )
}

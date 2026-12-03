import { useEffect, useMemo, useState, type FormEvent } from 'react'
import { Link } from 'react-router-dom'
import { PageHeader } from '../components/PageHeader'
import { api, can, type User } from '../lib/api'

type Saldo = {
  produto_id: number
  produto_codigo?: string
  descricao?: string
  unidade?: string
  qtde: string
  custo_medio: string
  volumes_disponiveis?: number
  qtde_volumes?: string | null
}

type Volume = {
  id: number
  codigo: string
  produto_codigo?: string
  descricao?: string
  unidade?: string
  qtde: string
  status: string
  n_item?: number | null
  observacao?: string | null
}

type Mov = {
  codigo: string
  tipo: string
  produto_codigo?: string
  descricao?: string
  qtde: string
  custo_unitario: string
  observacao?: string | null
  created_at?: string
}

type ProdutoOpt = {
  id: number
  codigo: string
  descricao: string
  unidade_interna: string
  estoqueavel: boolean
  ativo: boolean
}

type ComposicaoRolo = { rolos: string; etiquetas_por_rolo: string }
type QcomSignifica = 'ETIQUETAS' | 'ROLOS'

type Props = { user?: User | null }

function apiErrorMessage(err: unknown, fallback: string): string {
  if (!(err instanceof Error)) return fallback
  const data = (err as Error & { data?: { message?: string; errors?: Record<string, string[]> } }).data
  if (data?.errors) {
    const first = Object.values(data.errors).flat()[0]
    if (first) return first
  }
  if (typeof data?.message === 'string' && data.message) return data.message
  return err.message || fallback
}

/** Mesma heurística do Receber NF (ADR_015). */
function sugerirComposicao(qCom: string, modo: QcomSignifica = 'ETIQUETAS'): ComposicaoRolo[] {
  const n = Number(String(qCom).replace(',', '.'))
  if (!Number.isFinite(n) || n <= 0) return [{ rolos: '1', etiquetas_por_rolo: '1000' }]
  if (modo === 'ROLOS') {
    return [{ rolos: String(Math.round(n)), etiquetas_por_rolo: '1000' }]
  }
  if (n % 1000 === 0) return [{ rolos: String(n / 1000), etiquetas_por_rolo: '1000' }]
  const cheios = Math.floor(n / 1000)
  const resto = n - cheios * 1000
  const rows: ComposicaoRolo[] = []
  if (cheios > 0) rows.push({ rolos: String(cheios), etiquetas_por_rolo: '1000' })
  if (resto > 0) rows.push({ rolos: '1', etiquetas_por_rolo: String(resto) })
  return rows.length ? rows : [{ rolos: '1', etiquetas_por_rolo: String(n) }]
}

function somaComposicao(rows: ComposicaoRolo[]): number {
  return rows.reduce((acc, r) => {
    const rolos = Number(r.rolos) || 0
    const por = Number(String(r.etiquetas_por_rolo).replace(',', '.')) || 0
    return acc + rolos * por
  }, 0)
}

function contarRolos(rows: ComposicaoRolo[]): number {
  return rows.reduce((acc, r) => acc + (Number(r.rolos) || 0), 0)
}

export function EstoquePage({ user }: Props = {}) {
  const [saldos, setSaldos] = useState<Saldo[]>([])
  const [volumes, setVolumes] = useState<Volume[]>([])
  const [movs, setMovs] = useState<Mov[]>([])
  const [produtos, setProdutos] = useState<ProdutoOpt[]>([])
  const [produtoId, setProdutoId] = useState('')
  const [sentido, setSentido] = useState<'entrada' | 'saida'>('entrada')
  const [qtde, setQtde] = useState('1')
  const [custo, setCusto] = useState('0')
  const [motivo, setMotivo] = useState('SALDO_INICIAL')
  const [observacao, setObservacao] = useState('')
  const [declararRolos, setDeclararRolos] = useState(false)
  const [qcomSignifica, setQcomSignifica] = useState<QcomSignifica>('ETIQUETAS')
  const [composicao, setComposicao] = useState<ComposicaoRolo[]>([{ rolos: '1', etiquetas_por_rolo: '1000' }])
  const [error, setError] = useState<string | null>(null)
  const [msg, setMsg] = useState<string | null>(null)
  const [busy, setBusy] = useState(false)
  const canAjuste = can(user, 'estoque.escrever')

  const somaEtq = useMemo(() => somaComposicao(composicao), [composicao])
  const nRolos = useMemo(() => contarRolos(composicao), [composicao])
  const qtdeNum = Number(String(qtde).replace(',', '.'))
  const somaOk =
    !declararRolos ||
    !Number.isFinite(qtdeNum) ||
    qtdeNum <= 0 ||
    (qcomSignifica === 'ROLOS' ? nRolos === Math.round(qtdeNum) : somaEtq === qtdeNum)

  async function refresh() {
    const [s, v, m, p] = await Promise.all([
      api<{ saldos: Saldo[] }>('/api/v1/estoque/saldos'),
      api<{ volumes: Volume[] }>('/api/v1/estoque/volumes?status=DISPONIVEL').catch(() => ({
        volumes: [] as Volume[],
      })),
      api<{ movimentos: Mov[] }>('/api/v1/estoque/movimentos'),
      api<{ produtos: ProdutoOpt[] }>('/api/v1/produtos?ativos=1').catch(() => ({ produtos: [] })),
    ])
    setSaldos(s.saldos)
    setVolumes(v.volumes)
    setMovs(m.movimentos)
    setProdutos(p.produtos.filter((x) => x.estoqueavel && x.ativo))
  }

  useEffect(() => {
    refresh().catch((err) => setError(err instanceof Error ? err.message : 'Erro'))
  }, [])

  async function onAjuste(e: FormEvent) {
    e.preventDefault()
    if (!canAjuste) return
    setBusy(true)
    setError(null)
    setMsg(null)
    try {
      const body: Record<string, unknown> = {
        produto_id: Number(produtoId),
        sentido,
        qtde,
        custo_unitario: sentido === 'entrada' ? custo : undefined,
        motivo,
        observacao: observacao.trim() || null,
      }
      if (
        sentido === 'entrada' &&
        declararRolos &&
        composicao.some((c) => Number(c.rolos) > 0)
      ) {
        body.qcom_significa = qcomSignifica
        body.composicao = composicao
          .filter(
            (c) =>
              Number(c.rolos) > 0 &&
              Number(String(c.etiquetas_por_rolo).replace(',', '.')) > 0,
          )
          .map((c) => ({
            rolos: Number(c.rolos),
            etiquetas_por_rolo: Number(String(c.etiquetas_por_rolo).replace(',', '.')),
          }))
      }

      const res = await api<{
        movimento: { codigo: string; qtde: string }
        saldo: { qtde: string; produto_codigo?: string }
        volumes_qtde?: number
      }>('/api/v1/estoque/ajustes', {
        method: 'POST',
        body: JSON.stringify(body),
      })
      const volMsg =
        res.volumes_qtde && res.volumes_qtde > 0 ? ` · ${res.volumes_qtde} rolo(s)` : ''
      setMsg(
        `${res.movimento.codigo} · ${sentido} ${res.movimento.qtde} → saldo ${res.saldo.produto_codigo ?? ''} = ${res.saldo.qtde}${volMsg}`,
      )
      setQtde('1')
      setObservacao('')
      setDeclararRolos(false)
      setQcomSignifica('ETIQUETAS')
      setComposicao([{ rolos: '1', etiquetas_por_rolo: '1000' }])
      await refresh()
    } catch (err) {
      setError(apiErrorMessage(err, 'Falha no ajuste'))
    } finally {
      setBusy(false)
    }
  }

  return (
    <div className="page">
      <PageHeader
        title="Estoque"
        description="Saldo em UN via MOV. Rolos (volumes) são físicos com qtde variável — eco do saldo, não segundo estoque."
        actions={
          <>
            <Link className="btn secondary" to="/produtos">
              Produtos
            </Link>
            <Link className="btn secondary" to="/entradas">
              Receber NF
            </Link>
          </>
        }
      />
      {error && <p className="err">{error}</p>}
      {msg && <p className="ok">{msg}</p>}

      {canAjuste && (
        <section className="panel">
          <h2>Entrada / saída manual</h2>
          <p className="muted">
            Gera movimento <code>AJUSTE</code>. Entrada pode declarar rolos (mesmo padrão do Receber
            NF). Sem composição = saldo flat, como antes.
          </p>
          {produtos.length === 0 ? (
            <p className="muted">
              Cadastre um produto estoqueável em <Link to="/produtos">Produtos</Link> antes.
            </p>
          ) : (
            <form className="form-grid single" onSubmit={onAjuste}>
              <div className="row">
                <label>
                  Produto
                  <select
                    required
                    value={produtoId}
                    disabled={busy}
                    onChange={(e) => setProdutoId(e.target.value)}
                  >
                    <option value="">Selecione…</option>
                    {produtos.map((p) => (
                      <option key={p.id} value={p.id}>
                        {p.codigo} — {p.descricao}
                      </option>
                    ))}
                  </select>
                </label>
                <label>
                  Sentido
                  <select
                    value={sentido}
                    disabled={busy}
                    onChange={(e) => {
                      const next = e.target.value as 'entrada' | 'saida'
                      setSentido(next)
                      if (next === 'saida') setDeclararRolos(false)
                    }}
                  >
                    <option value="entrada">Entrada</option>
                    <option value="saida">Saída</option>
                  </select>
                </label>
              </div>
              <div className="row">
                <label>
                  Quantidade
                  <input
                    required
                    value={qtde}
                    disabled={busy}
                    onChange={(e) => {
                      const v = e.target.value
                      setQtde(v)
                      if (declararRolos) setComposicao(sugerirComposicao(v, qcomSignifica))
                    }}
                  />
                </label>
                {sentido === 'entrada' ? (
                  <label>
                    {declararRolos && qcomSignifica === 'ROLOS'
                      ? 'Custo por rolo'
                      : 'Custo unitário'}
                    <input value={custo} disabled={busy} onChange={(e) => setCusto(e.target.value)} />
                  </label>
                ) : null}
                <label>
                  Motivo
                  <select value={motivo} disabled={busy} onChange={(e) => setMotivo(e.target.value)}>
                    <option value="SALDO_INICIAL">Saldo inicial</option>
                    <option value="ENTRADA_MANUAL">Entrada manual</option>
                    <option value="SAIDA_MANUAL">Saída manual</option>
                    <option value="CONTAGEM">Contagem / correção</option>
                    <option value="OUTRO">Outro</option>
                  </select>
                </label>
              </div>
              <label>
                Observação
                <input
                  value={observacao}
                  disabled={busy}
                  onChange={(e) => setObservacao(e.target.value)}
                  placeholder="Opcional"
                />
              </label>

              {sentido === 'entrada' ? (
                <div style={{ display: 'grid', gap: '0.5rem' }}>
                  <label className="muted" style={{ display: 'flex', gap: '0.35rem', alignItems: 'center' }}>
                    <input
                      type="checkbox"
                      checked={declararRolos}
                      disabled={busy}
                      onChange={(e) => {
                        const on = e.target.checked
                        setDeclararRolos(on)
                        if (on) setComposicao(sugerirComposicao(qtde, qcomSignifica))
                      }}
                    />
                    Declarar rolos (opcional · ADR_015)
                  </label>

                  {declararRolos ? (
                    <div style={{ display: 'grid', gap: '0.5rem' }}>
                      <label>
                        A quantidade informada ({qtde}) significa
                        <select
                          value={qcomSignifica}
                          disabled={busy}
                          onChange={(e) => {
                            const m = e.target.value as QcomSignifica
                            setQcomSignifica(m)
                            setComposicao(sugerirComposicao(qtde, m))
                          }}
                        >
                          <option value="ETIQUETAS">Etiquetas (ex.: 10.000 UN)</option>
                          <option value="ROLOS">Rolos (ex.: 53 UN = 53 rolos)</option>
                        </select>
                      </label>
                      <p className="muted" style={{ margin: 0 }}>
                        {qcomSignifica === 'ROLOS'
                          ? `Σ rolos deve fechar ${qtde}. Saldo entra em etiquetas (Σ conteúdo). Custo = R$/rolo.`
                          : `Σ etiquetas deve fechar ${qtde}. Cada rolo pode ter qtde diferente.`}
                      </p>
                      {composicao.map((linha, idx) => (
                        <div className="row" key={`c-${idx}`} style={{ gap: '0.5rem' }}>
                          <label>
                            Rolos
                            <input
                              value={linha.rolos}
                              disabled={busy}
                              onChange={(e) =>
                                setComposicao((prev) =>
                                  prev.map((c, i) =>
                                    i === idx ? { ...c, rolos: e.target.value } : c,
                                  ),
                                )
                              }
                            />
                          </label>
                          <label>
                            Etiquetas / rolo
                            <input
                              value={linha.etiquetas_por_rolo}
                              disabled={busy}
                              onChange={(e) =>
                                setComposicao((prev) =>
                                  prev.map((c, i) =>
                                    i === idx
                                      ? { ...c, etiquetas_por_rolo: e.target.value }
                                      : c,
                                  ),
                                )
                              }
                            />
                          </label>
                          <button
                            type="button"
                            className="btn secondary"
                            disabled={busy || composicao.length <= 1}
                            onClick={() =>
                              setComposicao((prev) => prev.filter((_, i) => i !== idx))
                            }
                          >
                            Remover
                          </button>
                        </div>
                      ))}
                      <div className="fat-actions">
                        <button
                          type="button"
                          className="btn secondary"
                          disabled={busy}
                          onClick={() =>
                            setComposicao((prev) => [
                              ...prev,
                              { rolos: '1', etiquetas_por_rolo: '1000' },
                            ])
                          }
                        >
                          + faixa de rolos
                        </button>
                        <span className={somaOk ? 'ok' : 'err'}>
                          {qcomSignifica === 'ROLOS'
                            ? `${nRolos} rolo(s) · ${somaEtq} etiquetas`
                            : `Soma ${somaEtq} etiquetas`}
                          {somaOk
                            ? ' · fecha a quantidade'
                            : qcomSignifica === 'ROLOS'
                              ? ` · falta fechar ${qtde} rolos`
                              : ` · falta fechar ${qtde}`}
                        </span>
                      </div>
                    </div>
                  ) : null}
                </div>
              ) : null}

              <button
                type="submit"
                className="btn"
                disabled={busy || !produtoId || (sentido === 'entrada' && declararRolos && !somaOk)}
              >
                Registrar {sentido}
              </button>
            </form>
          )}
        </section>
      )}

      <section className="panel">
        <h2>Saldos</h2>
        {saldos.length === 0 ? (
          <p className="muted">
            Sem saldo. Confirme uma NF em <Link to="/entradas">Receber NF</Link> ou use entrada
            manual acima.
          </p>
        ) : (
          <table className="itens">
            <thead>
              <tr>
                <th>SKU</th>
                <th>Descrição</th>
                <th>Qtde</th>
                <th>Rolos</th>
                <th>Custo médio</th>
              </tr>
            </thead>
            <tbody>
              {saldos.map((s) => (
                <tr key={s.produto_id}>
                  <td className="mono">{s.produto_codigo}</td>
                  <td>{s.descricao}</td>
                  <td>
                    {s.qtde} {s.unidade}
                  </td>
                  <td>
                    {(s.volumes_disponiveis ?? 0) > 0
                      ? `${s.volumes_disponiveis} rolo(s)`
                      : '—'}
                  </td>
                  <td>{s.custo_medio}</td>
                </tr>
              ))}
            </tbody>
          </table>
        )}
      </section>

      {volumes.length > 0 ? (
        <section className="panel">
          <h2>Rolos disponíveis</h2>
          <p className="muted">Cada linha = 1 rolo físico (qtde de etiquetas pode variar).</p>
          <table className="itens">
            <thead>
              <tr>
                <th>Código</th>
                <th>SKU</th>
                <th>Qtde</th>
                <th>Status</th>
                <th>Obs.</th>
              </tr>
            </thead>
            <tbody>
              {volumes.map((v) => (
                <tr key={v.id}>
                  <td className="mono">{v.codigo}</td>
                  <td>{v.produto_codigo}</td>
                  <td>
                    {v.qtde} {v.unidade}
                  </td>
                  <td>{v.status}</td>
                  <td className="muted">{v.observacao}</td>
                </tr>
              ))}
            </tbody>
          </table>
        </section>
      ) : null}

      <section className="panel">
        <h2>Movimentos</h2>
        {movs.length === 0 ? (
          <p className="muted">Nenhum MOV ainda.</p>
        ) : (
          <table className="itens">
            <thead>
              <tr>
                <th>Código</th>
                <th>Tipo</th>
                <th>SKU</th>
                <th>Qtde</th>
                <th>Custo</th>
                <th>Obs.</th>
              </tr>
            </thead>
            <tbody>
              {movs.map((m) => (
                <tr key={m.codigo}>
                  <td className="mono">{m.codigo}</td>
                  <td>{m.tipo}</td>
                  <td>{m.produto_codigo}</td>
                  <td>{m.qtde}</td>
                  <td>{m.custo_unitario}</td>
                  <td className="muted">{m.observacao}</td>
                </tr>
              ))}
            </tbody>
          </table>
        )}
      </section>
    </div>
  )
}

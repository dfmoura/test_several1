import { useEffect, useMemo, useState, type FormEvent } from 'react'
import { Link } from 'react-router-dom'
import { api } from '../lib/api'

type Cliente = { id: number; nome: string; documento: string; aptidao?: { apto: boolean } }
type Saldo = {
  produto_id: number
  produto_codigo?: string
  descricao?: string
  unidade?: string
  qtde: string
  volumes_disponiveis?: number
}
type VolumeOpt = {
  id: number
  codigo: string
  produto_id: number
  produto_codigo?: string
  qtde: string
  status: string
  observacao?: string | null
}
type ItemForm = {
  produto_id: string
  qtde: string
  preco_unitario: string
  modo: 'ETIQUETAS' | 'ROLOS'
  volume_ids: number[]
}
type Venda = {
  id: number
  codigo: string
  status: string
  total: string
  parceiro_id: number
  n_caixas?: number | null
  rolos_por_caixa?: number | null
  especie_volume?: string | null
  n_rolos?: number
  cliente?: { id: number; nome: string; documento: string } | null
  itens: Array<{
    n_item: number
    produto_id: number
    produto_codigo?: string
    descricao?: string
    unidade?: string
    qtde: string
    preco_unitario: string
    total: string
    volumes?: Array<{ id: number; codigo?: string; qtde: string; status?: string }>
    volumes_qtde?: number
    composicao_texto?: string | null
  }>
  avisos?: { estoque?: string }
}

type FatOut = {
  id: number
  codigo: string
  status: string
  dfs?: { codigo: string; status: string } | null
}

export function VendasPage() {
  const [lista, setLista] = useState<Venda[]>([])
  const [clientes, setClientes] = useState<Cliente[]>([])
  const [saldos, setSaldos] = useState<Saldo[]>([])
  const [volumesDisp, setVolumesDisp] = useState<VolumeOpt[]>([])
  const [parceiroId, setParceiroId] = useState('')
  const [itens, setItens] = useState<ItemForm[]>([
    { produto_id: '', qtde: '1', preco_unitario: '0', modo: 'ROLOS', volume_ids: [] },
  ])
  const [rolosPorCaixa, setRolosPorCaixa] = useState('10')
  const [nCaixas, setNCaixas] = useState('')
  const [selecionada, setSelecionada] = useState<Venda | null>(null)
  const [ultimoFat, setUltimoFat] = useState<FatOut | null>(null)
  const [msg, setMsg] = useState<string | null>(null)
  const [error, setError] = useState<string | null>(null)
  const [busy, setBusy] = useState(false)

  async function refresh() {
    const [v, c, s, vol] = await Promise.all([
      api<{ vendas: Venda[] }>('/api/v1/vendas'),
      api<{ clientes: Cliente[] }>('/api/v1/clientes'),
      api<{ saldos: Saldo[] }>('/api/v1/estoque/saldos'),
      api<{ volumes: VolumeOpt[] }>(
        '/api/v1/estoque/volumes?status=DISPONIVEL&livre_picking=1',
      ).catch(() => ({
        volumes: [] as VolumeOpt[],
      })),
    ])
    setLista(v.vendas)
    setClientes(c.clientes)
    setSaldos(s.saldos)
    setVolumesDisp(vol.volumes)
  }

  useEffect(() => {
    refresh().catch((err) => setError(err instanceof Error ? err.message : 'Erro ao carregar'))
  }, [])

  function setItem(i: number, patch: Partial<ItemForm>) {
    setItens((prev) => prev.map((row, idx) => (idx === i ? { ...row, ...patch } : row)))
  }

  const resumoForm = useMemo(() => {
    let rolos = 0
    let etiquetas = 0
    for (const it of itens) {
      if (it.modo === 'ROLOS' && it.volume_ids.length) {
        rolos += it.volume_ids.length
        for (const id of it.volume_ids) {
          const v = volumesDisp.find((x) => x.id === id)
          etiquetas += Number(v?.qtde || 0)
        }
      } else {
        etiquetas += Number(it.qtde || 0)
      }
    }
    const por = Number(rolosPorCaixa) || 10
    const caixasSug = rolos > 0 ? Math.ceil(rolos / por) : 0
    return { rolos, etiquetas, caixasSug, por }
  }, [itens, volumesDisp, rolosPorCaixa])

  async function criar(e: FormEvent) {
    e.preventDefault()
    setBusy(true)
    setError(null)
    setMsg(null)
    try {
      const payloadItens = itens
        .filter((it) => it.produto_id)
        .map((it) => {
          if (it.modo === 'ROLOS' && it.volume_ids.length > 0) {
            return {
              produto_id: Number(it.produto_id),
              preco_unitario: it.preco_unitario,
              volume_ids: it.volume_ids,
            }
          }
          return {
            produto_id: Number(it.produto_id),
            qtde: it.qtde,
            preco_unitario: it.preco_unitario,
          }
        })
      const res = await api<Venda>('/api/v1/vendas', {
        method: 'POST',
        body: JSON.stringify({
          parceiro_id: Number(parceiroId),
          rolos_por_caixa: Number(rolosPorCaixa) || null,
          n_caixas: nCaixas !== '' ? Number(nCaixas) : null,
          especie_volume: 'CAIXA',
          itens: payloadItens,
        }),
      })
      setSelecionada(res)
      setMsg(
        res.n_rolos
          ? `${res.codigo} · ${res.n_rolos} rolo(s) · ${res.itens.reduce((a, i) => a + Number(i.qtde), 0)} etiquetas · ${res.n_caixas ?? 0} caixa(s). Estoque intacto.`
          : `${res.codigo} salva como rascunho. Estoque ainda intacto.`,
      )
      await refresh()
    } catch (err) {
      setError(err instanceof Error ? err.message : 'Falha ao salvar')
    } finally {
      setBusy(false)
    }
  }

  async function confirmar(id: number) {
    setBusy(true)
    setError(null)
    setMsg(null)
    try {
      const res = await api<Venda>(`/api/v1/vendas/${id}/confirmar`, { method: 'POST' })
      setSelecionada(res)
      setMsg(`${res.codigo} confirmada — rolos reservados (se houver). Baixa só na NF-e oficial.`)
      await refresh()
    } catch (err) {
      setError(err instanceof Error ? err.message : 'Falha ao confirmar')
    } finally {
      setBusy(false)
    }
  }

  async function cancelar(id: number) {
    setBusy(true)
    setError(null)
    setMsg(null)
    try {
      const res = await api<Venda>(`/api/v1/vendas/${id}/cancelar`, { method: 'POST' })
      setSelecionada(res)
      setMsg(`${res.codigo} cancelada · rolos liberados.`)
      await refresh()
    } catch (err) {
      setError(err instanceof Error ? err.message : 'Falha ao cancelar')
    } finally {
      setBusy(false)
    }
  }

  async function faturar(id: number) {
    setBusy(true)
    setError(null)
    setMsg(null)
    try {
      const res = await api<FatOut>(`/api/v1/vendas/${id}/faturar`, {
        method: 'POST',
        body: JSON.stringify({ parcelas: 1, dias_primeira: 0 }),
      })
      setUltimoFat(res)
      setMsg(
        `${res.codigo} confirmado · DFS ${res.dfs?.status ?? '—'}. Estoque intacto — emita a NF-e em Emitir NF.`,
      )
      await refresh()
      const updated = await api<Venda>(`/api/v1/vendas/${id}`)
      setSelecionada(updated)
    } catch (err) {
      setError(err instanceof Error ? err.message : 'Falha ao faturar')
    } finally {
      setBusy(false)
    }
  }

  return (
    <div className="page">
      <header className="page-header">
        <div className="page-header-text">
          <h1>Vendas</h1>
          <p className="page-header-desc">
            Venda por rolo (picking) ou por etiquetas. NF: item = etiquetas · texto = rolos · frete =
            caixas. Baixa só na NF autorizada.
          </p>
        </div>
      </header>

      {error && <p className="err">{error}</p>}
      {msg && <p className="ok">{msg}</p>}

      <div className="form-grid">
        <section className="panel">
          <h2>Lista</h2>
          {lista.length === 0 ? (
            <p className="muted">
              Nenhuma venda. Precisa de <Link to="/clientes">cliente apto</Link> e{' '}
              <Link to="/estoque">saldo</Link>.
            </p>
          ) : (
            <ul className="list-plain">
              {lista.map((v) => (
                <li key={v.id}>
                  <button
                    type="button"
                    className="linkish"
                    onClick={() => {
                      setSelecionada(v)
                      setMsg(null)
                      setError(null)
                    }}
                  >
                    {v.codigo}
                  </button>{' '}
                  <span className="muted">
                    {v.status} · {v.cliente?.nome} · R$ {v.total}
                    {v.n_rolos ? ` · ${v.n_rolos} rolo(s)` : ''}
                    {v.n_caixas ? ` · ${v.n_caixas} cx` : ''}
                  </span>
                </li>
              ))}
            </ul>
          )}
        </section>

        <form className="panel form-grid single" onSubmit={criar}>
          <h2>Nova venda (rascunho)</h2>
          <label>
            Cliente
            <select required value={parceiroId} onChange={(e) => setParceiroId(e.target.value)}>
              <option value="">Selecione…</option>
              {clientes.map((c) => (
                <option key={c.id} value={c.id}>
                  {c.nome} ({c.documento})
                  {c.aptidao && !c.aptidao.apto ? ' — incompleto' : ''}
                </option>
              ))}
            </select>
          </label>

          {itens.map((it, i) => {
            const volsSku = volumesDisp.filter((v) => String(v.produto_id) === it.produto_id)
            const somaRolos = it.volume_ids.reduce((acc, id) => {
              const v = volumesDisp.find((x) => x.id === id)
              return acc + Number(v?.qtde || 0)
            }, 0)
            return (
              <div key={i} style={{ display: 'grid', gap: '0.5rem', marginBottom: '0.75rem' }}>
                <div className="row">
                  <label>
                    SKU
                    <select
                      required
                      value={it.produto_id}
                      onChange={(e) =>
                        setItem(i, { produto_id: e.target.value, volume_ids: [], qtde: '1' })
                      }
                    >
                      <option value="">Selecione…</option>
                      {saldos.map((s) => (
                        <option key={s.produto_id} value={s.produto_id}>
                          {s.produto_codigo} — {s.qtde} {s.unidade}
                          {(s.volumes_disponiveis ?? 0) > 0
                            ? ` · ${s.volumes_disponiveis} rolo(s)`
                            : ''}
                        </option>
                      ))}
                    </select>
                  </label>
                  <label>
                    Modo
                    <select
                      value={it.modo}
                      onChange={(e) =>
                        setItem(i, {
                          modo: e.target.value as 'ETIQUETAS' | 'ROLOS',
                          volume_ids: [],
                        })
                      }
                    >
                      <option value="ROLOS">Por rolo (picking)</option>
                      <option value="ETIQUETAS">Por etiquetas</option>
                    </select>
                  </label>
                  <label>
                    Preço / etiqueta
                    <input
                      required
                      value={it.preco_unitario}
                      onChange={(e) => setItem(i, { preco_unitario: e.target.value })}
                    />
                  </label>
                </div>

                {it.modo === 'ETIQUETAS' ? (
                  <label>
                    Qtde etiquetas
                    <input
                      required
                      value={it.qtde}
                      onChange={(e) => setItem(i, { qtde: e.target.value })}
                    />
                  </label>
                ) : (
                  <div>
                    <p className="muted" style={{ margin: '0 0 0.35rem' }}>
                      Marque os rolos. Total etiquetas = soma automática.
                      {it.volume_ids.length > 0
                        ? ` · ${it.volume_ids.length} rolo(s) · ${somaRolos} etiquetas`
                        : ''}
                    </p>
                    {volsSku.length === 0 ? (
                      <p className="muted">
                        Sem rolos disponíveis neste SKU — use modo etiquetas ou{' '}
                        <Link to="/entradas">receba NF com composição</Link>.
                      </p>
                    ) : (
                      <ul className="list-plain">
                        {volsSku.map((v) => {
                          const checked = it.volume_ids.includes(v.id)
                          return (
                            <li key={v.id}>
                              <label style={{ display: 'flex', gap: '0.4rem', alignItems: 'center' }}>
                                <input
                                  type="checkbox"
                                  checked={checked}
                                  onChange={(e) => {
                                    const next = e.target.checked
                                      ? [...it.volume_ids, v.id]
                                      : it.volume_ids.filter((id) => id !== v.id)
                                    setItem(i, { volume_ids: next })
                                  }}
                                />
                                <span className="mono">{v.codigo}</span>
                                <span>
                                  {v.qtde} etiquetas
                                  {v.observacao ? ` · ${v.observacao}` : ''}
                                </span>
                              </label>
                            </li>
                          )
                        })}
                      </ul>
                    )}
                  </div>
                )}
              </div>
            )
          })}

          <button
            type="button"
            className="btn secondary"
            onClick={() =>
              setItens((p) => [
                ...p,
                { produto_id: '', qtde: '1', preco_unitario: '0', modo: 'ROLOS', volume_ids: [] },
              ])
            }
          >
            + item
          </button>

          <div className="row">
            <label>
              Rolos / caixa
              <input value={rolosPorCaixa} onChange={(e) => setRolosPorCaixa(e.target.value)} />
            </label>
            <label>
              Nº caixas (NF frete)
              <input
                value={nCaixas}
                placeholder={resumoForm.caixasSug ? String(resumoForm.caixasSug) : 'auto'}
                onChange={(e) => setNCaixas(e.target.value)}
              />
            </label>
          </div>

          {(resumoForm.rolos > 0 || resumoForm.etiquetas > 0) && (
            <p className="ok" style={{ margin: 0 }}>
              Resumo: {resumoForm.rolos > 0 ? `${resumoForm.rolos} rolo(s) · ` : ''}
              {resumoForm.etiquetas} etiquetas
              {resumoForm.rolos > 0
                ? ` · ${nCaixas !== '' ? nCaixas : resumoForm.caixasSug} caixa(s) sugerida(s)`
                : ''}
            </p>
          )}

          <button className="btn" type="submit" disabled={busy || saldos.length === 0}>
            Salvar rascunho
          </button>
          {saldos.length === 0 && (
            <p className="muted">Sem saldo — confirme uma entrada antes de vender.</p>
          )}
        </form>
      </div>

      {selecionada && (
        <section className="panel">
          <h2>
            {selecionada.codigo} · {selecionada.status}
          </h2>
          <p className="muted">
            {selecionada.cliente?.nome} · total R$ {selecionada.total}
            {selecionada.n_rolos ? ` · ${selecionada.n_rolos} rolo(s)` : ''}
            {selecionada.n_caixas
              ? ` · ${selecionada.n_caixas} ${selecionada.especie_volume || 'CAIXA'}(s)`
              : ''}
          </p>
          <p className="muted">{selecionada.avisos?.estoque}</p>
          <table className="itens">
            <thead>
              <tr>
                <th>#</th>
                <th>SKU</th>
                <th>Etiquetas</th>
                <th>Rolos</th>
                <th>Preço</th>
                <th>Total</th>
              </tr>
            </thead>
            <tbody>
              {selecionada.itens.map((it) => (
                <tr key={it.n_item}>
                  <td>{it.n_item}</td>
                  <td className="mono">
                    {it.produto_codigo} — {it.descricao}
                    {it.composicao_texto ? (
                      <div className="muted">{it.composicao_texto}</div>
                    ) : null}
                  </td>
                  <td>
                    {it.qtde} {it.unidade}
                  </td>
                  <td>{it.volumes_qtde ?? it.volumes?.length ?? '—'}</td>
                  <td>{it.preco_unitario}</td>
                  <td>{it.total}</td>
                </tr>
              ))}
            </tbody>
          </table>
          <div className="row" style={{ marginTop: '1rem', gap: '0.75rem' }}>
            {selecionada.status === 'RASCUNHO' && (
              <button
                type="button"
                className="btn"
                disabled={busy}
                onClick={() => confirmar(selecionada.id)}
              >
                Confirmar venda
              </button>
            )}
            {(selecionada.status === 'RASCUNHO' || selecionada.status === 'CONFIRMADA') && (
              <button
                type="button"
                className="btn secondary"
                disabled={busy}
                onClick={() => cancelar(selecionada.id)}
              >
                Cancelar
              </button>
            )}
          </div>

          {selecionada.status === 'CONFIRMADA' && (
            <div className="confirm-box">
              <h3>Faturar para emitir NF-e</h3>
              <p className="muted">
                NF: qCom = etiquetas · infAdProd = rolos · volumes de transporte = caixas. Estoque
                baixa só na autorização.
              </p>
              <div className="row" style={{ marginTop: '0.75rem' }}>
                <button
                  type="button"
                  className="btn"
                  disabled={busy}
                  onClick={() => faturar(selecionada.id)}
                >
                  Confirmar faturamento
                </button>
                <Link className="btn secondary" to="/titulos">
                  Ir para Emitir NF
                </Link>
              </div>
            </div>
          )}

          {ultimoFat && (
            <p className="ok">
              Último FAT: {ultimoFat.codigo} ({ultimoFat.status}) · DFS {ultimoFat.dfs?.codigo}{' '}
              {ultimoFat.dfs?.status}
            </p>
          )}
        </section>
      )}
    </div>
  )
}

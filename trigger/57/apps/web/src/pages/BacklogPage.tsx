import { useEffect, useMemo, useState } from 'react'
import { CadastroTabs } from '../components/CadastroTabs'
import { GraficoFaturamento } from '../components/GraficoFaturamento'
import { PageHeader } from '../components/PageHeader'
import { StatusPill } from '../components/StatusPill'
import { api } from '../lib/api'

type Aba = 'Registros' | 'Tempo por período'
type Situacao = 'todos' | 'abertos' | 'concluidos'
type Agrupar = 'diario' | 'mensal' | 'quadrimestral' | 'ano'
type TipoGrafico = 'colunas' | 'linhas'

type Item = {
  id: number
  codigo: string
  demanda: string
  situacao: 'ABERTO' | 'CONCLUIDO'
  iniciado_em: string | null
  concluido_em: string | null
  tempo_segundos: number | null
  tempo_rotulo: string | null
  observacao_conclusao: string | null
}

type ListaResposta = {
  itens: Item[]
  resumo: { total: number; abertos: number; concluidos: number }
}

type SeriePonto = {
  periodo: string
  rotulo: string
  concluidas: number
  tempo_segundos: number
  tempo_horas: number
  tempo_rotulo: string
}

type SerieResposta = {
  de: string
  ate: string
  agrupar: Agrupar
  totais: {
    concluidas: number
    tempo_segundos: number
    tempo_horas: number
    tempo_rotulo: string
    tempo_medio_segundos: number
    tempo_medio_rotulo: string
    abertos: number
  }
  serie: SeriePonto[]
}

type FiltrosSerie = {
  de: string
  ate: string
  agrupar: Agrupar
  grafico: TipoGrafico
}

const ABAS: Aba[] = ['Registros', 'Tempo por período']

function hojeSp(): string {
  return new Intl.DateTimeFormat('en-CA', {
    timeZone: 'America/Sao_Paulo',
    year: 'numeric',
    month: '2-digit',
    day: '2-digit',
  }).format(new Date())
}

function addDiasIso(iso: string, dias: number): string {
  const [y, m, d] = iso.split('-').map(Number)
  const dt = new Date(Date.UTC(y, m - 1, d + dias))
  return dt.toISOString().slice(0, 10)
}

function addMesesIso(iso: string, meses: number): string {
  const [y, m] = iso.split('-').map(Number)
  const dt = new Date(Date.UTC(y, m - 1 + meses, 1))
  return `${dt.getUTCFullYear()}-${String(dt.getUTCMonth() + 1).padStart(2, '0')}-01`
}

function janelaPadrao(agrupar: Agrupar): { de: string; ate: string } {
  const hoje = hojeSp()
  const [y, m] = hoje.split('-').map(Number)
  if (agrupar === 'diario') {
    return { de: addDiasIso(hoje, -29), ate: hoje }
  }
  if (agrupar === 'mensal') {
    const inicio = addMesesIso(`${y}-${String(m).padStart(2, '0')}-01`, -11)
    const fim = addMesesIso(`${y}-${String(m).padStart(2, '0')}-01`, 1)
    return { de: inicio, ate: addDiasIso(fim, -1) }
  }
  if (agrupar === 'quadrimestral') {
    const inicioMes = Math.floor((m - 1) / 4) * 4 + 1
    const inicioQuad = `${y}-${String(inicioMes).padStart(2, '0')}-01`
    return { de: addMesesIso(inicioQuad, -28), ate: hoje }
  }
  return { de: `${y - 4}-01-01`, ate: hoje }
}

const SERIE_PADRAO: FiltrosSerie = {
  ...janelaPadrao('mensal'),
  agrupar: 'mensal',
  grafico: 'colunas',
}

function quando(iso: string | null | undefined): string {
  if (!iso) return '—'
  const d = new Date(iso)
  if (Number.isNaN(d.getTime())) return iso
  return d.toLocaleString('pt-BR', { timeZone: 'America/Sao_Paulo' })
}

function formatarHoras(n: number): string {
  return `${n.toLocaleString('pt-BR', { maximumFractionDigits: 2 })} h`
}

function urlLista(q: string, situacao: Situacao): string {
  const p = new URLSearchParams()
  if (q.trim()) p.set('q', q.trim())
  if (situacao !== 'todos') p.set('situacao', situacao)
  const qs = p.toString()
  return `/api/v1/backlog${qs ? `?${qs}` : ''}`
}

function urlSerie(f: FiltrosSerie): string {
  const p = new URLSearchParams()
  p.set('agrupar', f.agrupar)
  if (f.de) p.set('de', f.de)
  if (f.ate) p.set('ate', f.ate)
  return `/api/v1/backlog/serie?${p.toString()}`
}

function IconLimpar() {
  return (
    <svg viewBox="0 0 24 24" width="16" height="16" aria-hidden>
      <path
        fill="currentColor"
        d="M6.4 5.3 12 10.9l5.6-5.6 1.1 1.1L13.1 12l5.6 5.6-1.1 1.1L12 13.1l-5.6 5.6-1.1-1.1L10.9 12 5.3 6.4z"
      />
    </svg>
  )
}

export function BacklogPage() {
  const [aba, setAba] = useState<Aba>('Registros')
  const [q, setQ] = useState('')
  const [qAplicada, setQAplicada] = useState('')
  const [situacao, setSituacao] = useState<Situacao>('todos')
  const [lista, setLista] = useState<ListaResposta | null>(null)
  const [serieFiltros, setSerieFiltros] = useState<FiltrosSerie>(SERIE_PADRAO)
  const [serie, setSerie] = useState<SerieResposta | null>(null)
  const [error, setError] = useState<string | null>(null)
  const [busy, setBusy] = useState(false)

  useEffect(() => {
    if (aba !== 'Registros') return
    let cancelled = false
    setBusy(true)
    api<ListaResposta>(urlLista(qAplicada, situacao))
      .then((res) => {
        if (cancelled) return
        setLista(res)
        setError(null)
      })
      .catch((err) => {
        if (!cancelled) setError(err instanceof Error ? err.message : 'Erro')
      })
      .finally(() => {
        if (!cancelled) setBusy(false)
      })
    return () => {
      cancelled = true
    }
  }, [aba, qAplicada, situacao])

  useEffect(() => {
    if (aba !== 'Tempo por período') return
    let cancelled = false
    setBusy(true)
    api<SerieResposta>(urlSerie(serieFiltros))
      .then((res) => {
        if (cancelled) return
        setSerie(res)
        setError(null)
      })
      .catch((err) => {
        if (!cancelled) setError(err instanceof Error ? err.message : 'Erro')
      })
      .finally(() => {
        if (!cancelled) setBusy(false)
      })
    return () => {
      cancelled = true
    }
  }, [aba, serieFiltros])

  const usaMinutos = Boolean(
    serie && serie.totais.tempo_segundos > 0 && serie.totais.tempo_segundos < 3600,
  )
  const pontos = useMemo(() => {
    if (!serie) return []
    return serie.serie.map((p) => ({
      rotulo: p.rotulo,
      valor: usaMinutos ? p.tempo_segundos / 60 : p.tempo_horas,
    }))
  }, [serie, usaMinutos])

  const vazioSerie = serie != null && serie.totais.concluidas === 0

  function patchSerie(parcial: Partial<FiltrosSerie>) {
    setSerieFiltros((prev) => ({ ...prev, ...parcial }))
  }

  return (
    <div className="page backlog-page desk-page">
      <PageHeader
        title="Backlog"
        description="Consulta das demandas, com início, fim, tempo de realização e observação da conclusão. Esta tela é somente leitura."
      />
      {error && <p className="err">{error}</p>}

      <CadastroTabs
        tabs={ABAS}
        active={aba}
        onChange={(t) => setAba(t as Aba)}
        counts={{
          Registros: lista?.resumo.total ?? 0,
        }}
      />

      {aba === 'Registros' ? (
        <section className="panel nf-lista-panel desk-lista">
          <div className="nf-lista-head">
            <div className="nf-lista-title-row">
              <h2>Registros</h2>
            </div>
            {lista ? (
              <p className="muted nf-lista-meta">
                {lista.resumo.total} demanda(s) · {lista.resumo.abertos} aberta(s) ·{' '}
                {lista.resumo.concluidos} concluída(s)
                {busy ? ' · atualizando' : ''}
              </p>
            ) : null}
          </div>

          <form
            className="fin-filtros fat-filtros"
            onSubmit={(e) => {
              e.preventDefault()
              setQAplicada(q)
            }}
          >
            <label>
              Buscar
              <input
                value={q}
                onChange={(e) => setQ(e.target.value)}
                placeholder="Código BLG, demanda ou observação"
              />
            </label>
            <label>
              Situação
              <select
                value={situacao}
                onChange={(e) => setSituacao(e.target.value as Situacao)}
              >
                <option value="todos">Todos</option>
                <option value="abertos">Abertos</option>
                <option value="concluidos">Concluídos</option>
              </select>
            </label>
            <button type="submit" className="btn btn-primary" disabled={busy}>
              Filtrar
            </button>
            <button
              type="button"
              className="nf-icon-btn"
              title="Limpar filtros"
              aria-label="Limpar filtros"
              onClick={() => {
                setQ('')
                setQAplicada('')
                setSituacao('todos')
              }}
            >
              <IconLimpar />
            </button>
          </form>

          {!lista && busy ? (
            <p className="muted">Carregando…</p>
          ) : (lista?.itens.length ?? 0) === 0 ? (
            <p className="muted">Nenhuma demanda neste filtro.</p>
          ) : (
            <div className="nf-lista-scroll">
              <table className="itens nf-lista-table">
                <thead>
                  <tr>
                    <th>Código</th>
                    <th>Demanda</th>
                    <th>Início</th>
                    <th>Fim</th>
                    <th>Tempo</th>
                    <th>Situação</th>
                  </tr>
                </thead>
                <tbody>
                  {(lista?.itens ?? []).map((item) => (
                    <tr key={item.id}>
                      <td className="mono">{item.codigo}</td>
                      <td>
                        <div>{item.demanda}</div>
                        {item.observacao_conclusao ? (
                          <div className="muted backlog-obs">{item.observacao_conclusao}</div>
                        ) : null}
                      </td>
                      <td className="nf-cell-data">{quando(item.iniciado_em)}</td>
                      <td className="nf-cell-data">{quando(item.concluido_em)}</td>
                      <td>{item.tempo_rotulo ?? 'em andamento'}</td>
                      <td>
                        <StatusPill status={item.situacao} />
                      </td>
                    </tr>
                  ))}
                </tbody>
              </table>
            </div>
          )}
        </section>
      ) : (
        <section className="panel nf-lista-panel desk-lista">
          <div className="nf-lista-head">
            <div className="nf-lista-title-row">
              <h2>Tempo por período</h2>
            </div>
            {serie ? (
              <p className="muted nf-lista-meta">
                {serie.de.split('-').reverse().join('/')} a {serie.ate.split('-').reverse().join('/')}
                {busy ? ' · atualizando' : ''}
              </p>
            ) : null}
          </div>

          <div className="fin-filtros fat-filtros">
            <label>
              Agrupar
              <select
                value={serieFiltros.agrupar}
                onChange={(e) => {
                  const agrupar = e.target.value as Agrupar
                  patchSerie({ agrupar, ...janelaPadrao(agrupar) })
                }}
              >
                <option value="diario">Diário</option>
                <option value="mensal">Mensal</option>
                <option value="quadrimestral">Quadrimestral</option>
                <option value="ano">Ano</option>
              </select>
            </label>
            <label>
              Gráfico
              <select
                value={serieFiltros.grafico}
                onChange={(e) => patchSerie({ grafico: e.target.value as TipoGrafico })}
              >
                <option value="colunas">Colunas</option>
                <option value="linhas">Linhas</option>
              </select>
            </label>
            <label>
              De
              <input
                type="date"
                value={serieFiltros.de}
                onChange={(e) => patchSerie({ de: e.target.value })}
              />
            </label>
            <label>
              Até
              <input
                type="date"
                value={serieFiltros.ate}
                onChange={(e) => patchSerie({ ate: e.target.value })}
              />
            </label>
            <button
              type="button"
              className="nf-icon-btn"
              title="Limpar filtros"
              aria-label="Limpar filtros"
              onClick={() => setSerieFiltros(SERIE_PADRAO)}
            >
              <IconLimpar />
            </button>
          </div>

          {serie ? (
            <div className="fin-kpis fin-kpis-5">
              <div>
                <span>Concluídas</span>
                <strong>{serie.totais.concluidas}</strong>
              </div>
              <div>
                <span>Tempo total</span>
                <strong>{serie.totais.tempo_rotulo}</strong>
              </div>
              <div>
                <span>Tempo médio</span>
                <strong>{serie.totais.tempo_medio_rotulo}</strong>
              </div>
              <div>
                <span>Abertas agora</span>
                <strong>{serie.totais.abertos}</strong>
              </div>
            </div>
          ) : null}

          {vazioSerie ? (
            <p className="muted">Nenhuma demanda concluída neste período.</p>
          ) : serie ? (
            <div className="fat-grafico-wrap">
              <GraficoFaturamento
                pontos={pontos}
                tipo={serieFiltros.grafico}
                formato={
                  usaMinutos
                    ? (n) => `${n.toLocaleString('pt-BR', { maximumFractionDigits: 1 })} min`
                    : formatarHoras
                }
                formatoEixo={(n) => n.toLocaleString('pt-BR', { maximumFractionDigits: 1 })}
                rotuloEixo={
                  usaMinutos
                    ? 'tempo de realização em minutos'
                    : 'tempo de realização em horas'
                }
              />
            </div>
          ) : (
            <p className="muted">{busy ? 'Carregando…' : 'Sem dados.'}</p>
          )}
        </section>
      )}
    </div>
  )
}

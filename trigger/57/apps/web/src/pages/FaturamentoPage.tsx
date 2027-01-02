import { useEffect, useMemo, useState } from 'react'
import { Link } from 'react-router-dom'
import { GraficoFaturamento } from '../components/GraficoFaturamento'
import { PageHeader } from '../components/PageHeader'
import { api } from '../lib/api'
import { brl } from '../lib/extrato'
import { formatarQtde } from '../lib/unidade'

type Agrupar = 'diario' | 'mensal' | 'quadrimestral' | 'ano'
type Metrica = 'valor' | 'quantidade' | 'rolos'
type TipoGrafico = 'colunas' | 'linhas'

type ProdutoOpt = { id: number; codigo: string; descricao: string; unidade: string }

type SeriePonto = {
  periodo: string
  rotulo: string
  fats: number
  quantidade: string | null
  rolos: number
  valor: string
}

type SerieResposta = {
  de: string
  ate: string
  agrupar: Agrupar
  fat: string
  quantidade_comparavel: boolean
  unidade_rotulo: string | null
  eixo_valor: 'fat' | 'linhas'
  totais: {
    fats: number
    quantidade: string | null
    rolos: number
    valor: string
    estornado: string
    ticket_medio: string
  }
  unidades: string[]
  quantidades_por_unidade: Array<{ unidade: string; quantidade: string }>
  produtos: ProdutoOpt[]
  serie: SeriePonto[]
}

type Filtros = {
  de: string
  ate: string
  agrupar: Agrupar
  metrica: Metrica
  grafico: TipoGrafico
  fat: string
  nf: string
  produto_id: string
  unidade: string
}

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

const PADRAO: Filtros = {
  ...janelaPadrao('mensal'),
  agrupar: 'mensal',
  metrica: 'valor',
  grafico: 'colunas',
  fat: 'CONFIRMADO',
  nf: '',
  produto_id: '',
  unidade: '',
}

function urlSerie(f: Filtros): string {
  const p = new URLSearchParams()
  p.set('agrupar', f.agrupar)
  if (f.de) p.set('de', f.de)
  if (f.ate) p.set('ate', f.ate)
  if (f.fat) p.set('fat', f.fat)
  if (f.nf) p.set('nf', f.nf)
  if (f.produto_id) p.set('produto_id', f.produto_id)
  if (f.unidade) p.set('unidade', f.unidade)
  return `/api/v1/faturamentos/serie?${p.toString()}`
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

export function FaturamentoPage() {
  const [filtros, setFiltros] = useState<Filtros>(PADRAO)
  const [dados, setDados] = useState<SerieResposta | null>(null)
  const [error, setError] = useState<string | null>(null)
  const [busy, setBusy] = useState(false)

  useEffect(() => {
    let cancelled = false
    setBusy(true)
    api<SerieResposta>(urlSerie(filtros))
      .then((res) => {
        if (cancelled) return
        setDados(res)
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
  }, [filtros])

  function patch(parcial: Partial<Filtros>) {
    setFiltros((prev) => ({ ...prev, ...parcial }))
  }

  const quantidadeLiberada = Boolean(
    dados?.quantidade_comparavel || filtros.produto_id || filtros.unidade,
  )
  const metricaEfetiva: Metrica =
    filtros.metrica === 'rolos'
      ? 'rolos'
      : filtros.metrica === 'quantidade' && quantidadeLiberada
        ? 'quantidade'
        : 'valor'

  const pontos = useMemo(() => {
    if (!dados) return []
    return dados.serie.map((p) => ({
      rotulo: p.rotulo,
      valor:
        metricaEfetiva === 'rolos'
          ? Number(p.rolos ?? 0)
          : metricaEfetiva === 'quantidade'
            ? Number(p.quantidade ?? 0)
            : Number(p.valor),
    }))
  }, [dados, metricaEfetiva])

  const unidadeLabel = dados?.unidade_rotulo || filtros.unidade || ''
  const formato =
    metricaEfetiva === 'rolos'
      ? (n: number) => `${formatarQtde(n)} ${n === 1 ? 'rolo' : 'rolos'}`
      : metricaEfetiva === 'quantidade'
        ? (n: number) => `${formatarQtde(n)}${unidadeLabel ? ` ${unidadeLabel}` : ''}`
        : (n: number) => brl(n)

  const vazio = (dados?.totais.fats ?? 0) === 0 && (dados?.serie.every((p) => p.fats === 0) ?? false)

  return (
    <div className="page fat-page desk-page">
      <PageHeader
        title="Faturamento"
        description="Valores e mercadoria no tempo. A data é a do faturamento comercial."
      />
      {error && <p className="err">{error}</p>}

      <section className="panel nf-lista-panel desk-lista">
        <div className="nf-lista-head">
          <div className="nf-lista-title-row">
            <h2>Série do período</h2>
          </div>
          {dados ? (
            <p className="muted nf-lista-meta">
              {dados.de.split('-').reverse().join('/')} a {dados.ate.split('-').reverse().join('/')}
              {busy ? ' · atualizando' : ''}
            </p>
          ) : null}
        </div>

        <div className="fin-filtros fat-filtros">
          <label>
            Agrupar
            <select
              value={filtros.agrupar}
              onChange={(e) => {
                const agrupar = e.target.value as Agrupar
                patch({ agrupar, ...janelaPadrao(agrupar) })
              }}
            >
              <option value="diario">Diário</option>
              <option value="mensal">Mensal</option>
              <option value="quadrimestral">Quadrimestral</option>
              <option value="ano">Ano</option>
            </select>
          </label>
          <label>
            Ver
            <select
              value={filtros.metrica}
              onChange={(e) => patch({ metrica: e.target.value as Metrica })}
            >
              <option value="valor">Valores</option>
              <option value="quantidade">Quantidade</option>
              <option value="rolos">Rolos</option>
            </select>
          </label>
          <label>
            Gráfico
            <select
              value={filtros.grafico}
              onChange={(e) => patch({ grafico: e.target.value as TipoGrafico })}
            >
              <option value="colunas">Colunas</option>
              <option value="linhas">Linhas</option>
            </select>
          </label>
          <label>
            Faturamento
            <select value={filtros.fat} onChange={(e) => patch({ fat: e.target.value })}>
              <option value="CONFIRMADO">Confirmado</option>
              <option value="ESTORNADO">Estornado</option>
            </select>
          </label>
          <label>
            NF
            <select value={filtros.nf} onChange={(e) => patch({ nf: e.target.value })}>
              <option value="">Todas</option>
              <option value="PLANEJADO">A emitir</option>
              <option value="AUTORIZADO">Autorizada</option>
              <option value="PROCESSANDO">Em processamento</option>
              <option value="REJEITADO">Rejeitada</option>
              <option value="ERRO">Com erro</option>
              <option value="CANCELADO">Cancelada</option>
              <option value="STUB">Prévia</option>
            </select>
          </label>
          <label className="fat-filtro-produto">
            Produto
            <select
              value={filtros.produto_id}
              onChange={(e) => patch({ produto_id: e.target.value, unidade: '' })}
            >
              <option value="">Todos</option>
              {(dados?.produtos ?? []).map((p) => (
                <option key={p.id} value={String(p.id)}>
                  {p.codigo} · {p.descricao}
                </option>
              ))}
            </select>
          </label>
          <label>
            Unidade
            <select
              value={filtros.unidade}
              onChange={(e) => patch({ unidade: e.target.value, produto_id: '' })}
            >
              <option value="">Todas</option>
              {(dados?.unidades ?? []).map((u) => (
                <option key={u} value={u}>
                  {u}
                </option>
              ))}
            </select>
          </label>
          <label>
            De
            <input type="date" value={filtros.de} onChange={(e) => patch({ de: e.target.value })} />
          </label>
          <label>
            Até
            <input type="date" value={filtros.ate} onChange={(e) => patch({ ate: e.target.value })} />
          </label>
          <button
            type="button"
            className="nf-icon-btn"
            title="Limpar filtros"
            aria-label="Limpar filtros"
            onClick={() => setFiltros(PADRAO)}
          >
            <IconLimpar />
          </button>
        </div>

        {dados ? (
          <div className="fin-kpis fin-kpis-5">
            <div>
              <span>Faturamentos</span>
              <strong>{dados.totais.fats}</strong>
            </div>
            <div>
              <span>Valor</span>
              <strong>{brl(dados.totais.valor)}</strong>
            </div>
            <div>
              <span>Mercadoria</span>
              <strong>
                {dados.totais.quantidade != null
                  ? `${formatarQtde(dados.totais.quantidade)}${dados.unidade_rotulo ? ` ${dados.unidade_rotulo}` : ''}`
                  : 'Por unidade'}
                {(dados.totais.rolos ?? 0) > 0
                  ? ` · ${formatarQtde(dados.totais.rolos)} ${dados.totais.rolos === 1 ? 'rolo' : 'rolos'}`
                  : ''}
              </strong>
            </div>
            <div>
              <span>Ticket médio</span>
              <strong>{brl(dados.totais.ticket_medio)}</strong>
            </div>
            <div>
              <span>Estornado</span>
              <strong>{brl(dados.totais.estornado)}</strong>
            </div>
          </div>
        ) : null}

        {filtros.metrica === 'quantidade' && dados && !quantidadeLiberada ? (
          <p className="muted">
            Há mais de uma unidade neste recorte. Escolha um produto ou uma unidade para ver a
            quantidade de mercadoria. Os rolos continuam disponíveis em Ver.
          </p>
        ) : null}

        {dados?.eixo_valor === 'linhas' ? (
          <p className="muted">No recorte de produto ou unidade, o valor é o das linhas da mercadoria.</p>
        ) : null}

        {vazio ? (
          <p className="muted">
            Nenhum faturamento neste período.{' '}
            <Link to="/vendas">Confirme e fature uma venda</Link>.
          </p>
        ) : dados ? (
          <>
            <div className="fat-grafico-wrap">
              <GraficoFaturamento
                pontos={pontos}
                tipo={filtros.grafico}
                formato={formato}
                formatoEixo={
                  metricaEfetiva === 'valor'
                    ? (n) =>
                        Math.abs(n) >= 1000
                          ? `${(n / 1000).toLocaleString('pt-BR', { maximumFractionDigits: 1 })} mil`
                          : n.toLocaleString('pt-BR', { maximumFractionDigits: 0 })
                    : (n) => formatarQtde(n)
                }
                rotuloEixo={
                  metricaEfetiva === 'rolos'
                    ? 'rolos'
                    : metricaEfetiva === 'quantidade'
                      ? 'quantidade de mercadoria'
                      : 'valores'
                }
              />
            </div>
            {!dados.quantidade_comparavel && dados.quantidades_por_unidade.length > 0 ? (
              <div className="fat-unidades">
                {dados.quantidades_por_unidade.map((u) => (
                  <span key={u.unidade}>
                    {formatarQtde(u.quantidade)} {u.unidade}
                  </span>
                ))}
              </div>
            ) : null}
          </>
        ) : (
          <p className="muted">{busy ? 'Carregando…' : 'Sem dados.'}</p>
        )}
      </section>
    </div>
  )
}

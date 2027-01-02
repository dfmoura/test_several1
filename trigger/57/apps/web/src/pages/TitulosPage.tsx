import { Fragment, useEffect, useMemo, useRef, useState, type ReactNode } from 'react'
import { Link, useSearchParams } from 'react-router-dom'
import { useConfirmacao } from '../components/Confirmacao'
import { PageHeader } from '../components/PageHeader'
import { StatusIcone } from '../components/StatusIcone'
import { StatusPill } from '../components/StatusPill'
import { VincularTituloAoExtrato } from '../components/VinculoExtrato'
import { api, can, type User } from '../lib/api'
import { brl, diaBr } from '../lib/extrato'
import { LIST_FETCH_PER_PAGE, listTruncated, type ListMeta } from '../lib/pagination'
import { situacaoTitulo, tomTitulo, type StatusTone } from '../lib/status'

type ListaSortKey = 'id' | 'codigo' | 'emissao' | 'cliente' | 'total' | 'status' | 'nf'

const LISTA_PAGE_SIZE = 15

type FatResumo = {
  total_geral: number
  qtd: number
  a_emitir: number
  autorizadas: number
  total_faturamento: string
  total_estornado: string
}

type FiltrosLista = {
  q: string
  de: string
  ate: string
  nf: string
  pagamento: string
  fat: string
}

function filtrosAtivos(f: FiltrosLista): boolean {
  return Boolean(f.q || f.de || f.ate || f.nf || f.pagamento || f.fat)
}

function urlFaturamentos(filtros: FiltrosLista, page: number): string {
  const p = new URLSearchParams()
  p.set('page', String(page))
  p.set('per_page', String(LIST_FETCH_PER_PAGE))
  if (filtros.q) p.set('q', filtros.q)
  if (filtros.de) p.set('de', filtros.de)
  if (filtros.ate) p.set('ate', filtros.ate)
  if (filtros.nf) p.set('nf', filtros.nf)
  if (filtros.pagamento) p.set('pagamento', filtros.pagamento)
  if (filtros.fat) p.set('fat', filtros.fat)
  return `/api/v1/faturamentos?${p.toString()}`
}

async function carregarFaturamentos(filtros: FiltrosLista): Promise<{
  faturamentos: Fat[]
  meta: ListMeta | null
  resumo: FatResumo | null
}> {
  const primeira = await api<{ faturamentos: Fat[]; meta?: ListMeta; resumo?: FatResumo }>(
    urlFaturamentos(filtros, 1),
  )
  const itens = [...primeira.faturamentos]
  const meta = primeira.meta ?? null
  const ultima = meta?.last_page ?? 1
  for (let page = 2; page <= ultima; page += 1) {
    const proxima = await api<{ faturamentos: Fat[] }>(urlFaturamentos(filtros, page))
    itens.push(...proxima.faturamentos)
  }
  return { faturamentos: itens, meta, resumo: primeira.resumo ?? null }
}

type Fat = {
  id: number
  codigo: string
  status: string
  total: string
  confirmado_em?: string | null
  cliente?: { nome: string } | null
  venda?: {
    id: number
    codigo: string
    tipo_entrega?: string
    frete_valor?: string
    frete_origem?: string | null
    frete_servico_nome?: string | null
    frete_etiqueta_id?: string | null
    frete_etiqueta_status?: string | null
    frete_tracking?: string | null
    frete_etiqueta_job?: string | null
    frete_etiqueta_erro?: string | null
    frete_etiqueta_pronta?: boolean
    elegivel_etiqueta?: boolean
  } | null
  dfs?: {
    id: number
    codigo: string
    status: string
    chave_acesso?: string | null
    numero?: number | null
    serie?: number | null
    tem_xml?: boolean
    tem_danfe?: boolean
    protocolo?: string | null
    origem?: string | null
    autorizado_em?: string | null
    pode_cancelar?: boolean
    pode_cce?: boolean
  } | null
  titulos?: Array<{
    id: number
    codigo: string
    parcela: number
    parcelas_total: number
    valor: string
    vencimento?: string | null
    status: string
    baixado_em?: string | null
    baixa_origem?: string | null
    extrato_em?: string | null
  }>
}

type FiscalCap = {
  stage: string
  nfe_driver?: string
  tp_amb?: number
  uf_autorizador?: string | null
  sefaz_disponivel: boolean
  pronto_emitir_sefaz?: boolean
  a1_apto: boolean
  lab_disponivel: boolean
  modo_padrao: string
  rotulo_emitir: string
  aviso: string
}

/** Emissão: autorizado_em (NF); senão confirmado_em (FAT). */
function dataEmissaoIso(f: Fat): string | null {
  return f.dfs?.autorizado_em || f.confirmado_em || null
}

function formatDataEmissao(iso?: string | null): string {
  if (!iso) return '—'
  const d = new Date(iso)
  if (Number.isNaN(d.getTime())) {
    const m = /^(\d{4})-(\d{2})-(\d{2})/.exec(iso)
    return m ? `${m[3]}/${m[2]}/${m[1]}` : '—'
  }
  return d.toLocaleDateString('pt-BR')
}

function formatDataEmissaoTitle(f: Fat): string | undefined {
  const iso = dataEmissaoIso(f)
  if (!iso) return undefined
  const d = new Date(iso)
  if (Number.isNaN(d.getTime())) return undefined
  const when = d.toLocaleString('pt-BR')
  return f.dfs?.autorizado_em ? `Emitida em ${when}` : `Faturado em ${when}`
}

function sortValueLista(f: Fat, key: ListaSortKey): string | number {
  switch (key) {
    case 'id':
      return f.id
    case 'codigo':
      return f.codigo
    case 'emissao': {
      const iso = dataEmissaoIso(f)
      if (!iso) return 0
      const t = new Date(iso).getTime()
      return Number.isNaN(t) ? 0 : t
    }
    case 'cliente':
      return f.cliente?.nome ?? ''
    case 'total':
      return Number(f.total) || 0
    case 'status':
      return `${f.status}|${f.dfs?.status ?? ''}`
    case 'nf':
      return f.dfs?.numero ?? 0
  }
}

function IconEmit() {
  return (
    <svg viewBox="0 0 24 24" width="16" height="16" aria-hidden>
      <path
        fill="currentColor"
        d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8zm0 2.5L17.5 8H14zM8 13h8v2H8zm0 4h5v2H8z"
      />
    </svg>
  )
}

function IconPreview() {
  return (
    <svg viewBox="0 0 24 24" width="16" height="16" aria-hidden>
      <path
        fill="currentColor"
        d="M12 5c-7 0-10 7-10 7s3 7 10 7 10-7 10-7-3-7-10-7zm0 12a5 5 0 1 1 0-10 5 5 0 0 1 0 10zm0-8a3 3 0 1 0 0 6 3 3 0 0 0 0-6z"
      />
    </svg>
  )
}

function IconUndo() {
  return (
    <svg viewBox="0 0 24 24" width="16" height="16" aria-hidden>
      <path
        fill="currentColor"
        d="M12.5 8c-2.65 0-5.05 1-6.9 2.6L2 7v9h9l-3.62-3.62A7.46 7.46 0 0 1 12.5 11c3.31 0 6.13 2.13 7.21 5.1l2.28-.76C20.55 11.14 16.89 8 12.5 8z"
      />
    </svg>
  )
}

function IconDanfe() {
  return (
    <svg viewBox="0 0 24 24" width="16" height="16" aria-hidden>
      <path
        fill="currentColor"
        d="M8 2h8a2 2 0 0 1 2 2v16a2 2 0 0 1-2 2H8a2 2 0 0 1-2-2V4a2 2 0 0 1 2-2zm1 4v2h6V6zm0 4v2h6v-2zm0 4v2h4v-2z"
      />
    </svg>
  )
}

function IconDownload() {
  return (
    <svg viewBox="0 0 24 24" width="16" height="16" aria-hidden>
      <path fill="currentColor" d="M12 3v10.2l3.6-3.6L17 11l-5 5-5-5 1.4-1.4 3.6 3.6V3zM5 19h14v2H5z" />
    </svg>
  )
}

function IconTruck() {
  return (
    <svg viewBox="0 0 24 24" width="16" height="16" aria-hidden>
      <path
        fill="currentColor"
        d="M3 5h11v10H3zm13 3h3.5L22 12.5V15h-6zM6.5 18a1.5 1.5 0 1 0 0-3 1.5 1.5 0 0 0 0 3zm11 0a1.5 1.5 0 1 0 0-3 1.5 1.5 0 0 0 0 3z"
      />
    </svg>
  )
}

/** Aguardando liberação do PDF na SuperFrete (~1–2 min). */
function IconHourglass() {
  return (
    <svg className="nf-hourglass-icon" viewBox="0 0 24 24" width="16" height="16" aria-hidden>
      <path
        fill="currentColor"
        d="M6 2h12v3.2c0 1.6-.9 3.1-2.4 3.8L13.2 10l2.4 1c1.5.7 2.4 2.2 2.4 3.8V20H6v-5.2c0-1.6.9-3.1 2.4-3.8l2.4-1-2.4-1C6.9 8.3 6 6.8 6 5.2V2zm2 2v1.2c0 .8.4 1.5 1.1 1.9L12 8.5l2.9-1.4c.7-.4 1.1-1.1 1.1-1.9V4H8zm0 14h8v-1.2c0-.8-.4-1.5-1.1-1.9L12 13.5l-2.9 1.4c-.7.4-1.1 1.1-1.1 1.9V18z"
      />
    </svg>
  )
}

function IconSearch() {
  return (
    <svg viewBox="0 0 24 24" width="16" height="16" aria-hidden>
      <path
        fill="currentColor"
        d="M10 3a7 7 0 0 1 5.47 11.47l4.03 4.03-1.41 1.41-4.03-4.03A7 7 0 1 1 10 3zm0 2a5 5 0 1 0 0 10 5 5 0 0 0 0-10z"
      />
    </svg>
  )
}

function IconEdit() {
  return (
    <svg viewBox="0 0 24 24" width="16" height="16" aria-hidden>
      <path
        fill="currentColor"
        d="M3 17.25V21h3.75L17.81 9.94l-3.75-3.75L3 17.25zM20.71 7.04a1 1 0 0 0 0-1.41l-2.34-2.34a1 1 0 0 0-1.41 0l-1.83 1.83 3.75 3.75 1.83-1.83z"
      />
    </svg>
  )
}

function IconLimpar() {
  return (
    <svg viewBox="0 0 24 24" width="16" height="16" aria-hidden>
      <path fill="currentColor" d="M6.4 5 5 6.4 10.6 12 5 17.6 6.4 19 12 13.4 17.6 19 19 17.6 13.4 12 19 6.4 17.6 5 12 10.6z" />
    </svg>
  )
}

function IconCancel() {
  return (
    <svg viewBox="0 0 24 24" width="16" height="16" aria-hidden>
      <path
        fill="currentColor"
        d="M12 2a10 10 0 1 0 0 20 10 10 0 0 0 0-20zm3.5 13.1L14.1 16.5 12 14.4l-2.1 2.1-1.4-1.4L10.6 13 8.5 10.9l1.4-1.4L12 11.6l2.1-2.1 1.4 1.4L13.4 13l2.1 2.1z"
      />
    </svg>
  )
}

function IconBaixa() {
  return (
    <svg viewBox="0 0 24 24" width="16" height="16" aria-hidden>
      <path
        fill="currentColor"
        d="M12 2a10 10 0 1 0 0 20 10 10 0 0 0 0-20zm-1 14.2-3.7-3.7 1.4-1.4 2.3 2.3 5-5 1.4 1.4L11 16.2z"
      />
    </svg>
  )
}

type StatusInfo = { label: string; tone: StatusTone }
type TituloFat = NonNullable<Fat['titulos']>[number]

const NF_STATUS: Record<string, { texto: string; tone: StatusTone }> = {
  AUTORIZADO: { texto: 'autorizada', tone: 'ok' },
  PLANEJADO: { texto: 'a emitir', tone: 'info' },
  PROCESSANDO: { texto: 'em processamento na SEFAZ', tone: 'warn' },
  REJEITADO: { texto: 'rejeitada pela SEFAZ', tone: 'danger' },
  ERRO: { texto: 'com erro na emissão', tone: 'danger' },
  CANCELADO: { texto: 'cancelada', tone: 'muted' },
  STUB: { texto: 'em prévia', tone: 'muted' },
}

function statusNf(f: Fat): StatusInfo {
  if (!f.dfs) return { label: 'Sem NF-e', tone: 'muted' }
  const nome = f.dfs.numero ? `NF-e ${f.dfs.numero}` : 'NF-e'
  const s = NF_STATUS[f.dfs.status]
  return { label: `${nome} ${s?.texto ?? f.dfs.status}`, tone: s?.tone ?? 'muted' }
}

function situacaoTituloFat(t: TituloFat): string {
  return t.status === 'BAIXADO' && t.baixa_origem === 'PRE_RECEBIMENTO' ? 'QUITADO' : t.status
}

function semExtrato(t: TituloFat): boolean {
  return t.status === 'BAIXADO' && t.extrato_em === null
}

function tomTituloFat(t: TituloFat): StatusTone {
  return semExtrato(t) ? 'warn' : tomTitulo(situacaoTituloFat(t), t.vencimento)
}

function descricaoTitulo(t: TituloFat): string {
  const s = situacaoTituloFat(t)
  let texto = situacaoTitulo(s)
  if (tomTitulo(s, t.vencimento) === 'danger') texto = `Vencido em ${diaBr(t.vencimento)}`
  else if (semExtrato(t)) texto = `${texto} sem extrato`
  else if (t.status === 'BAIXADO' && t.extrato_em) texto = `${texto} · Extrato ${diaBr(t.extrato_em)}`
  return `${t.codigo} · ${brl(t.valor)} · ${texto}`
}

function statusPagamento(titulos: TituloFat[]): StatusInfo | null {
  if (titulos.length === 0) return null
  if (titulos.length === 1) {
    const t = titulos[0]
    return { label: descricaoTitulo(t), tone: tomTituloFat(t) }
  }
  const ativos = titulos.filter((t) => t.status !== 'CANCELADO')
  if (ativos.length === 0) return { label: 'Parcelas canceladas', tone: 'muted' }
  const pagas = ativos.filter((t) => t.status === 'BAIXADO').length
  const vencidas = ativos.filter((t) => tomTitulo(t.status, t.vencimento) === 'danger').length
  const pendentesExtrato = ativos.filter(semExtrato).length
  const resumo = [
    `${pagas} de ${ativos.length} parcelas pagas`,
    vencidas > 0 ? `${vencidas} vencida(s)` : null,
    pendentesExtrato > 0 ? `${pendentesExtrato} sem extrato` : null,
  ]
    .filter(Boolean)
    .join(' · ')
  const label = `${resumo}\n${titulos.map(descricaoTitulo).join('\n')}`
  if (vencidas > 0) return { label, tone: 'danger' }
  return { label, tone: pagas === ativos.length && pendentesExtrato === 0 ? 'ok' : 'warn' }
}

function StatusFaturamento({ f }: { f: Fat }) {
  if (f.status === 'ESTORNADO') {
    return (
      <span className="nf-status-stack">
        <StatusIcone label="Faturamento estornado" tone="muted" />
      </span>
    )
  }
  const nf = statusNf(f)
  const pag = statusPagamento(f.titulos ?? [])
  return (
    <span className="nf-status-stack">
      <StatusIcone kind="documento" label={nf.label} tone={nf.tone} />
      {pag ? <StatusIcone kind="pagamento" label={pag.label} tone={pag.tone} /> : null}
    </span>
  )
}

const LEGENDA_STATUS: Array<{ tone: StatusTone; texto: string }> = [
  { tone: 'ok', texto: 'NF-e autorizada ou pagamento confirmado no extrato' },
  { tone: 'info', texto: 'NF-e a emitir' },
  { tone: 'warn', texto: 'NF-e em processamento, pagamento em aberto ou baixado sem extrato' },
  { tone: 'danger', texto: 'NF-e rejeitada ou com erro, ou pagamento vencido' },
  { tone: 'muted', texto: 'Cancelado, estornado ou prévia' },
]

function LegendaStatus() {
  return (
    <div className="nf-status-legenda">
      <p className="nf-ajuda-title">
        <strong>Status</strong>
      </p>
      <p className="muted nf-status-legenda-item">
        <StatusIcone kind="documento" label="NF-e" tone="ok" /> NF-e
        <StatusIcone kind="pagamento" label="Pagamento" tone="ok" /> Pagamento
      </p>
      {LEGENDA_STATUS.map((l) => (
        <p key={l.tone} className="muted nf-status-legenda-item">
          <span className={`nf-status-ponto is-${l.tone}`} aria-hidden />
          {l.texto}
        </p>
      ))}
    </div>
  )
}

function IconVincular() {
  return (
    <svg viewBox="0 0 24 24" width="16" height="16" aria-hidden>
      <path
        fill="currentColor"
        d="M3.9 12a3.1 3.1 0 0 1 3.1-3.1h4V7H7a5 5 0 0 0 0 10h4v-1.9H7A3.1 3.1 0 0 1 3.9 12zM8 13h8v-2H8v2zm9-6h-4v1.9h4a3.1 3.1 0 0 1 0 6.2h-4V17h4a5 5 0 0 0 0-10z"
      />
    </svg>
  )
}

function IconHelp() {
  return (
    <svg viewBox="0 0 24 24" width="16" height="16" aria-hidden>
      <path
        fill="currentColor"
        d="M12 2a10 10 0 1 0 0 20 10 10 0 0 0 0-20zm0 15.2a1.1 1.1 0 1 1 0-2.2 1.1 1.1 0 0 1 0 2.2zm1.3-4.35c-.55.32-.8.55-.8 1.05v.3h-1.5v-.4c0-1.05.55-1.6 1.2-1.98.58-.34.9-.55.9-1.07 0-.58-.47-1-1.1-1-.72 0-1.18.4-1.35 1.02l-1.45-.4C9.5 8.6 10.55 7.5 12 7.5c1.55 0 2.7 1 2.7 2.4 0 .95-.55 1.55-1.4 2.05z"
      />
    </svg>
  )
}

function ActionIcon({
  label,
  onClick,
  disabled,
  tone = 'default',
  waiting = false,
  children,
}: {
  label: string
  onClick?: () => void
  disabled?: boolean
  tone?: 'default' | 'primary' | 'danger'
  waiting?: boolean
  children: ReactNode
}) {
  return (
    <button
      type="button"
      className={`nf-icon-btn${tone === 'primary' ? ' is-primary' : ''}${tone === 'danger' ? ' is-danger' : ''}${waiting ? ' is-waiting' : ''}`}
      title={label}
      aria-label={label}
      aria-busy={waiting || undefined}
      disabled={disabled}
      onClick={onClick}
    >
      {children}
    </button>
  )
}

function ActionLink({
  label,
  to,
  href,
  tone = 'default',
  children,
}: {
  label: string
  to?: string
  href?: string
  tone?: 'default' | 'primary'
  children: ReactNode
}) {
  const cls = `nf-icon-btn${tone === 'primary' ? ' is-primary' : ''}`
  if (to) {
    return (
      <Link className={cls} to={to} title={label} aria-label={label}>
        {children}
      </Link>
    )
  }
  return (
    <a className={cls} href={href} title={label} aria-label={label}>
      {children}
    </a>
  )
}

type Props = { user?: User | null }

export function TitulosPage({ user }: Props = {}) {
  const pedirConfirmacao = useConfirmacao()
  const [fats, setFats] = useState<Fat[]>([])
  const [fatsMeta, setFatsMeta] = useState<ListMeta | null>(null)
  const [fatsResumo, setFatsResumo] = useState<FatResumo | null>(null)
  const [busca, setBusca] = useState('')
  const [buscaAplicada, setBuscaAplicada] = useState('')
  const [filtroDe, setFiltroDe] = useState('')
  const [filtroAte, setFiltroAte] = useState('')
  const [filtroNf, setFiltroNf] = useState('')
  const [filtroPagamento, setFiltroPagamento] = useState('')
  const [filtroFat, setFiltroFat] = useState('')
  const [cap, setCap] = useState<FiscalCap | null>(null)
  const [error, setError] = useState<string | null>(null)
  const [msg, setMsg] = useState<string | null>(null)
  const [printUrl, setPrintUrl] = useState<string | null>(null)
  const [busy, setBusy] = useState(false)
  const podeBaixar = can(user, 'financeiro.escrever') || !user
  /** Faturamentos com job de etiqueta em andamento (não trava a tela inteira). */
  const [etiquetaGerando, setEtiquetaGerando] = useState<Record<number, true>>({})
  const etiquetaPollRef = useRef<Record<number, number>>({})
  const [tituloBaixa, setTituloBaixa] = useState<{ id: number; codigo: string; valor: string; status: string; parceiro?: string; tipo?: string } | null>(null)
  const [cancelFatId, setCancelFatId] = useState<number | null>(null)
  const [justCancel, setJustCancel] = useState('')
  const [cceFatId, setCceFatId] = useState<number | null>(null)
  const [textoCce, setTextoCce] = useState('')
  const [listaSort, setListaSort] = useState<{ key: ListaSortKey; dir: 'asc' | 'desc' }>({
    key: 'id',
    dir: 'desc',
  })
  const [listaPage, setListaPage] = useState(1)
  const [ajudaEmitirAberta, setAjudaEmitirAberta] = useState(false)
  const ajudaRef = useRef<HTMLDivElement>(null)
  const expandRef = useRef<HTMLTableRowElement>(null)

  const listaOrdenada = useMemo(() => {
    const rows = [...fats]
    const { key, dir } = listaSort
    const mul = dir === 'asc' ? 1 : -1
    rows.sort((a, b) => {
      const va = sortValueLista(a, key)
      const vb = sortValueLista(b, key)
      if (typeof va === 'number' && typeof vb === 'number') return (va - vb) * mul
      return String(va).localeCompare(String(vb), 'pt-BR', { numeric: true }) * mul
    })
    return rows
  }, [fats, listaSort])

  const listaTotalPages = Math.max(1, Math.ceil(listaOrdenada.length / LISTA_PAGE_SIZE) || 1)

  const listaPagina = useMemo(() => {
    const page = Math.min(Math.max(1, listaPage), listaTotalPages)
    const start = (page - 1) * LISTA_PAGE_SIZE
    return listaOrdenada.slice(start, start + LISTA_PAGE_SIZE)
  }, [listaOrdenada, listaPage, listaTotalPages])

  useEffect(() => {
    setListaPage((p) => Math.min(p, listaTotalPages))
  }, [listaTotalPages])

  // Vindo de Vendas: localiza o faturamento mais recente da venda.
  const [params] = useSearchParams()
  const vendaParam = Number(params.get('venda') || 0)
  const fatDestaque = useMemo(() => {
    if (!vendaParam) return null
    let id: number | null = null
    for (const f of fats) {
      if (f.venda?.id === vendaParam && (id === null || f.id > id)) id = f.id
    }
    return id
  }, [fats, vendaParam])
  const destaqueRef = useRef<HTMLTableRowElement>(null)
  const destaqueLocalizado = useRef<number | null>(null)
  const destaqueRolado = useRef<number | null>(null)

  useEffect(() => {
    if (fatDestaque === null || destaqueLocalizado.current === fatDestaque) return
    const idx = listaOrdenada.findIndex((f) => f.id === fatDestaque)
    if (idx < 0) return
    destaqueLocalizado.current = fatDestaque
    setListaPage(Math.floor(idx / LISTA_PAGE_SIZE) + 1)
  }, [fatDestaque, listaOrdenada])

  useEffect(() => {
    if (fatDestaque === null || destaqueRolado.current === fatDestaque || !destaqueRef.current) return
    destaqueRolado.current = fatDestaque
    destaqueRef.current.scrollIntoView({ block: 'center' })
  }, [fatDestaque, listaPagina])

  useEffect(() => {
    if (cancelFatId === null && cceFatId === null) return
    expandRef.current?.scrollIntoView({ block: 'nearest' })
  }, [cancelFatId, cceFatId])

  useEffect(() => {
    if (!ajudaEmitirAberta) return
    function onDoc(e: MouseEvent) {
      if (ajudaRef.current && !ajudaRef.current.contains(e.target as Node)) {
        setAjudaEmitirAberta(false)
      }
    }
    function onKey(e: KeyboardEvent) {
      if (e.key === 'Escape') setAjudaEmitirAberta(false)
    }
    document.addEventListener('mousedown', onDoc)
    document.addEventListener('keydown', onKey)
    return () => {
      document.removeEventListener('mousedown', onDoc)
      document.removeEventListener('keydown', onKey)
    }
  }, [ajudaEmitirAberta])

  function toggleListaSort(key: ListaSortKey) {
    setListaSort((prev) =>
      prev.key === key
        ? { key, dir: prev.dir === 'asc' ? 'desc' : 'asc' }
        : {
            key,
            dir:
              key === 'total' || key === 'id' || key === 'emissao' || key === 'nf'
                ? 'desc'
                : 'asc',
          },
    )
    setListaPage(1)
    setCancelFatId(null)
    setCceFatId(null)
  }

  function sortMark(key: ListaSortKey): string {
    if (listaSort.key !== key) return ''
    return listaSort.dir === 'asc' ? ' ↑' : ' ↓'
  }

  const filtrosLista: FiltrosLista = {
    q: buscaAplicada,
    de: filtroDe,
    ate: filtroAte,
    nf: filtroNf,
    pagamento: filtroPagamento,
    fat: filtroFat,
  }
  const filtrosRef = useRef(filtrosLista)
  filtrosRef.current = filtrosLista

  async function refresh() {
    const [f, c] = await Promise.all([
      carregarFaturamentos(filtrosRef.current),
      api<FiscalCap>('/api/v1/fiscal/status').catch(() => null),
    ])
    setFats(f.faturamentos)
    setFatsMeta(f.meta)
    setFatsResumo(f.resumo)
    if (c) setCap(c)
  }

  useEffect(() => {
    const t = window.setTimeout(() => setBuscaAplicada(busca.trim()), 250)
    return () => window.clearTimeout(t)
  }, [busca])

  useEffect(() => {
    setListaPage(1)
    refresh().catch((err) => setError(err instanceof Error ? err.message : 'Erro'))
    // A lista acompanha o filtro ativo; as ações chamam refresh() com o mesmo recorte.
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [buscaAplicada, filtroDe, filtroAte, filtroNf, filtroPagamento, filtroFat])

  async function estornar(id: number) {
    const fat = fats.find((f) => f.id === id)
    const ok = await pedirConfirmacao({
      titulo: 'Estornar faturamento',
      mensagem: `Estornar ${fat?.codigo || 'este faturamento'}? A venda volta a confirmada.`,
      tom: 'danger',
    })
    if (!ok) return
    setBusy(true)
    setError(null)
    setMsg(null)
    try {
      await api(`/api/v1/faturamentos/${id}/estornar`, {
        method: 'POST',
        body: JSON.stringify({ motivo: 'Estorno lab' }),
      })
      setMsg('Faturamento estornado — venda volta a CONFIRMADA.')
      await refresh()
    } catch (err) {
      setError(err instanceof Error ? err.message : 'Falha ao estornar')
    } finally {
      setBusy(false)
    }
  }

  function abrirVinculo(f: Fat, t: TituloFat) {
    setError(null)
    setMsg(null)
    setTituloBaixa({ id: t.id, codigo: t.codigo, valor: t.valor, status: t.status, parceiro: f.cliente?.nome, tipo: 'RECEBER' })
  }

  async function concluirBaixa(mensagem: string) {
    setTituloBaixa(null)
    setMsg(mensagem)
    try {
      await refresh()
    } catch (err) {
      setError(err instanceof Error ? err.message : 'Falha ao atualizar')
    }
  }

  function pararPollEtiqueta(id: number) {
    const t = etiquetaPollRef.current[id]
    if (t) {
      window.clearInterval(t)
      delete etiquetaPollRef.current[id]
    }
    setEtiquetaGerando((prev) => {
      if (!prev[id]) return prev
      const next = { ...prev }
      delete next[id]
      return next
    })
  }

  function abrirPdfEtiqueta(
    popup: Window | null,
    printUrl: string,
    base: string,
  ) {
    setPrintUrl(printUrl)
    if (popup && !popup.closed) {
      try {
        popup.opener = null
      } catch {
        /* ignore */
      }
      popup.location.replace(printUrl)
      setMsg(base + ' · PDF aberto.')
    } else {
      setMsg(base + ' · use o link Abrir PDF abaixo (popup bloqueado).')
    }
  }

  function iniciarPollEtiqueta(id: number, popup: Window | null) {
    pararPollEtiqueta(id)
    setEtiquetaGerando((prev) => ({ ...prev, [id]: true }))
    setMsg('Aguardando liberação da etiqueta na SuperFrete… costuma levar cerca de 2 min. O ícone volta ao normal quando o PDF liberar.')
    const started = Date.now()
    let inFlight = false
    const tickOnce = async () => {
      if (inFlight) return
      inFlight = true
      try {
        if (Date.now() - started > 5 * 60 * 1000) {
          pararPollEtiqueta(id)
          popup?.close()
          setMsg(null)
          setError('Etiqueta demorou demais. Verifique o status e tente de novo.')
          await refresh()
          return
        }
        const fat = await api<Fat>(`/api/v1/faturamentos/${id}`)
        setFats((prev) => prev.map((f) => (f.id === fat.id ? fat : f)))
        const job = fat.venda?.frete_etiqueta_job
        if (job === 'ERRO') {
          pararPollEtiqueta(id)
          popup?.close()
          setMsg(null)
          setError(fat.venda?.frete_etiqueta_erro || 'Falha ao gerar etiqueta.')
          return
        }
        if (job === 'QUEUED' || job === 'RUNNING') return
        if (!fat.venda?.frete_etiqueta_pronta) return

        pararPollEtiqueta(id)
        const res = await api<{
          etiqueta_id?: string
          status?: string
          tracking?: string | null
          print_url?: string | null
          price?: string | null
          enfileirado?: boolean
        }>(`/api/v1/faturamentos/${id}/frete/etiqueta`, { method: 'POST' })
        const base =
          `Etiqueta ${res.etiqueta_id || ''} · ${res.status || ''}`.trim() +
          (res.tracking ? ` · rastreio ${res.tracking}` : '') +
          (res.price ? ` · R$ ${res.price}` : '')
        if (!res.print_url || res.enfileirado) {
          popup?.close()
          setMsg(null)
          setError(base + ' · PDF ainda não disponível. Tente Reimprimir.')
          await refresh()
          return
        }
        setMsg(null)
        abrirPdfEtiqueta(popup, res.print_url, base)
        await refresh()
      } catch {
        /* polling silencioso — próximo tick */
      } finally {
        inFlight = false
      }
    }
    // 1º tick imediato (falhas rápidas, ex. seguro) + poll curto enquanto espera o PDF.
    void tickOnce()
    const tick = window.setInterval(() => {
      void tickOnce()
    }, 3000)
    etiquetaPollRef.current[id] = tick
  }

  async function etiquetaFrete(id: number) {
    const fat = fats.find((f) => f.id === id)
    const ok = await pedirConfirmacao({
      titulo: fat?.venda?.frete_etiqueta_id ? 'Reimprimir etiqueta' : 'Gerar etiqueta',
      mensagem: fat?.venda?.frete_etiqueta_id
        ? `Reimprimir a etiqueta de ${fat.codigo}?`
        : `Gerar a etiqueta de frete de ${fat?.codigo || 'este faturamento'}?`,
    })
    if (!ok) return
    setError(null)
    setMsg(null)
    setPrintUrl(null)
    // Depois do Sim: se o navegador bloquear a aba, o link Abrir PDF continua disponível.
    const popup = window.open('about:blank', '_blank')
    try {
      const res = await api<{
        etiqueta_id?: string
        status?: string
        tracking?: string | null
        print_url?: string | null
        price?: string | null
        enfileirado?: boolean
        mensagem?: string
        frete_etiqueta_job?: string | null
      }>(`/api/v1/faturamentos/${id}/frete/etiqueta`, { method: 'POST' })

      // 202: job em fila — poll sem travar demais ações da tela.
      if (res.enfileirado || res.frete_etiqueta_job === 'QUEUED' || res.frete_etiqueta_job === 'RUNNING') {
        if (popup && !popup.closed) {
          try {
            popup.document.title = 'Gerando etiqueta…'
            popup.document.body.innerHTML =
              '<p style="font-family:sans-serif;padding:1.5rem">Gerando etiqueta SuperFrete… esta aba abre o PDF automaticamente.</p>'
          } catch {
            /* cross-origin / about:blank ok */
          }
        }
        iniciarPollEtiqueta(id, popup)
        await refresh()
        return
      }

      const base =
        `Etiqueta ${res.etiqueta_id || ''} · ${res.status || ''}`.trim() +
        (res.tracking ? ` · rastreio ${res.tracking}` : '') +
        (res.price ? ` · R$ ${res.price}` : '')
      if (!res.print_url) {
        popup?.close()
        setError(base + ' · PDF não retornado. Tente Reimprimir etiqueta.')
        await refresh()
        return
      }
      abrirPdfEtiqueta(popup, res.print_url, base)
      await refresh()
    } catch (err) {
      popup?.close()
      setError(err instanceof Error ? err.message : 'Falha na etiqueta')
    }
  }

  async function emitir(id: number, modo: 'auto' | 'stub' | 'lab_oficial' | 'sefaz' = 'auto') {
    const fat = fats.find((f) => f.id === id)
    const ok = await pedirConfirmacao({
      titulo: modo === 'stub' ? 'Gerar prévia' : 'Emitir NF-e',
      mensagem:
        modo === 'stub'
          ? `Gerar só a prévia de ${fat?.codigo || 'este faturamento'}?`
          : `Emitir NF-e de ${fat?.codigo || 'este faturamento'}? A autorização baixa o estoque.`,
    })
    if (!ok) return
    setBusy(true)
    setError(null)
    setMsg(null)
    try {
      const res = await api<{
        dfs: { codigo: string; status: string; chave_acesso?: string | null; numero?: number | null }
        movimentos: Array<{ codigo: string; produto_codigo?: string; qtde: string; saldo: string }>
        avisos?: string[]
        modo?: string
      }>(`/api/v1/faturamentos/${id}/emitir-nf`, {
        method: 'POST',
        body: JSON.stringify({ modo }),
      })
      const movHint =
        res.movimentos.length > 0
          ? ` · estoque ${res.movimentos.map((m) => m.codigo).join(', ')}`
          : ''
      setMsg(
        `${res.dfs.codigo} → ${res.dfs.status}${res.dfs.numero ? ` NF ${res.dfs.numero}` : ''}${movHint}. ${(res.avisos ?? []).join(' ')}`,
      )
      await refresh()
    } catch (err) {
      setError(err instanceof Error ? err.message : 'Falha ao emitir')
    } finally {
      setBusy(false)
    }
  }

  async function consultarSefaz(id: number) {
    setBusy(true)
    setError(null)
    setMsg(null)
    try {
      const res = await api<{
        c_stat?: string | null
        status: string
        mensagem: string
        protocolo?: string | null
        chave: string
        autorizado: boolean
        aviso_portal?: string | null
        xml_atualizado?: boolean
      }>(`/api/v1/faturamentos/${id}/consultar-sefaz`, { method: 'POST' })
      setMsg(
        [
          res.autorizado ? 'SEFAZ confirma: AUTORIZADA' : `SEFAZ: ${res.status}`,
          res.c_stat ? `cStat ${res.c_stat}` : null,
          res.mensagem || null,
          res.protocolo ? `protocolo ${res.protocolo}` : null,
          res.xml_atualizado ? 'XML sincronizado com protocolo oficial' : null,
          res.aviso_portal || null,
        ]
          .filter(Boolean)
          .join(' · '),
      )
    } catch (err) {
      setError(err instanceof Error ? err.message : 'Falha ao consultar SEFAZ')
    } finally {
      setBusy(false)
    }
  }

  async function cancelarNf(id: number) {
    setBusy(true)
    setError(null)
    setMsg(null)
    try {
      const res = await api<{
        dfs: { status: string }
        evento?: { protocolo?: string | null; mensagem?: string | null }
        avisos?: string[]
      }>(`/api/v1/faturamentos/${id}/cancelar-nf`, {
        method: 'POST',
        body: JSON.stringify({ justificativa: justCancel.trim() }),
      })
      setMsg(
        [
          res.dfs.status === 'CANCELADO' ? 'NF-e cancelada' : 'Resposta do cancelamento',
          res.evento?.protocolo ? `protocolo ${res.evento.protocolo}` : null,
          ...(res.avisos ?? []),
        ]
          .filter(Boolean)
          .join(' · '),
      )
      setCancelFatId(null)
      setJustCancel('')
      await refresh()
    } catch (err) {
      setError(err instanceof Error ? err.message : 'Falha ao cancelar NF-e')
    } finally {
      setBusy(false)
    }
  }

  async function cartaCorrecao(id: number) {
    setBusy(true)
    setError(null)
    setMsg(null)
    try {
      const res = await api<{
        evento?: { status?: string; protocolo?: string | null; mensagem?: string | null }
        avisos?: string[]
      }>(`/api/v1/faturamentos/${id}/carta-correcao`, {
        method: 'POST',
        body: JSON.stringify({ texto: textoCce.trim() }),
      })
      setMsg(
        [
          res.evento?.status === 'AUTORIZADO' ? 'CC-e registrada' : 'Resposta da CC-e',
          res.evento?.protocolo ? `protocolo ${res.evento.protocolo}` : null,
          ...(res.avisos ?? []),
        ]
          .filter(Boolean)
          .join(' · '),
      )
      setCceFatId(null)
      setTextoCce('')
      await refresh()
    } catch (err) {
      setError(err instanceof Error ? err.message : 'Falha ao enviar CC-e')
    } finally {
      setBusy(false)
    }
  }

  function etiquetaAguardando(f: Fat): boolean {
    return (
      Boolean(etiquetaGerando[f.id]) ||
      ['QUEUED', 'RUNNING'].includes(f.venda?.frete_etiqueta_job || '')
    )
  }

  function etiquetaLabel(f: Fat): string {
    if (etiquetaAguardando(f)) {
      return 'Aguardando liberação da etiqueta… (pode levar ~2 min)'
    }
    if (f.venda?.frete_etiqueta_job === 'ERRO') {
      return 'Tentar etiqueta de novo'
    }
    const st = f.venda?.frete_etiqueta_status || ''
    if (f.venda?.frete_etiqueta_pronta || ['released', 'posted', 'delivered', 'paid'].includes(st)) {
      return 'Reimprimir etiqueta'
    }
    if (f.venda?.frete_etiqueta_id) return 'Imprimir etiqueta'
    return 'Gerar etiqueta frete'
  }

  useEffect(() => {
    return () => {
      Object.values(etiquetaPollRef.current).forEach((t) => window.clearInterval(t))
      etiquetaPollRef.current = {}
    }
  }, [])

  // Retoma poll se a lista já veio com job em andamento (ex.: F5 no meio da geração).
  useEffect(() => {
    for (const f of fats) {
      const job = f.venda?.frete_etiqueta_job
      if (
        (job === 'QUEUED' || job === 'RUNNING') &&
        !etiquetaGerando[f.id] &&
        !etiquetaPollRef.current[f.id]
      ) {
        iniciarPollEtiqueta(f.id, null)
      }
    }
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [fats])

  function renderAcoes(f: Fat) {
    const pendenteEmissao = f.status === 'CONFIRMADO' && f.dfs && f.dfs.status !== 'AUTORIZADO'
    const posEmissao = f.dfs?.status === 'AUTORIZADO' || f.dfs?.status === 'CANCELADO'
    const tituloAberto = (f.titulos ?? []).find((t) => t.status === 'ABERTO')
    const tituloSemExtrato = f.status === 'CONFIRMADO' ? (f.titulos ?? []).find(semExtrato) : undefined

    return (
      <div className="nf-icon-actions">
        {tituloAberto && podeBaixar ? (
          <ActionIcon
            label={`Baixar título ${tituloAberto.codigo}`}
            tone="primary"
            disabled={busy}
            onClick={() => abrirVinculo(f, tituloAberto)}
          >
            <IconBaixa />
          </ActionIcon>
        ) : null}
        {tituloSemExtrato && podeBaixar ? (
          <ActionIcon
            label={`Vincular ${tituloSemExtrato.codigo} ao extrato`}
            disabled={busy}
            onClick={() => abrirVinculo(f, tituloSemExtrato)}
          >
            <IconVincular />
          </ActionIcon>
        ) : null}
        {pendenteEmissao && (
          <>
            <ActionIcon
              label={cap?.rotulo_emitir ?? 'Emitir NF-e'}
              tone="primary"
              disabled={busy}
              onClick={() => emitir(f.id, 'auto')}
            >
              <IconEmit />
            </ActionIcon>
            {cap?.stage === 'local' && (
              <ActionIcon
                label="Só prévia"
                disabled={busy}
                onClick={() => emitir(f.id, 'stub')}
              >
                <IconPreview />
              </ActionIcon>
            )}
            <ActionIcon label="Estornar" disabled={busy} onClick={() => estornar(f.id)}>
              <IconUndo />
            </ActionIcon>
          </>
        )}

        {posEmissao && f.dfs && (
          <>
            {f.dfs.tem_danfe ? (
              <ActionLink label="Ver DANFE" to={`/titulos/${f.id}/danfe`} tone="primary">
                <IconDanfe />
              </ActionLink>
            ) : null}
            {f.dfs.tem_xml ? (
              <ActionLink label="Baixar XML" href={`/api/v1/faturamentos/${f.id}/xml`}>
                <IconDownload />
              </ActionLink>
            ) : null}
            {f.dfs.status === 'AUTORIZADO' &&
            f.venda?.tipo_entrega === 'TERCEIROS' &&
            Number(f.venda.frete_valor || 0) > 0 &&
            f.venda.elegivel_etiqueta !== false &&
            f.venda.frete_origem !== 'MANUAL' ? (
              <ActionIcon
                label={
                  f.venda.frete_etiqueta_erro && f.venda.frete_etiqueta_job === 'ERRO'
                    ? `${etiquetaLabel(f)} · ${f.venda.frete_etiqueta_erro}`
                    : etiquetaAguardando(f)
                      ? etiquetaLabel(f)
                      : f.venda.frete_etiqueta_id
                        ? `${etiquetaLabel(f)}${
                            f.venda.frete_tracking ? ` · ${f.venda.frete_tracking}` : ''
                          }`
                        : etiquetaLabel(f)
                }
                waiting={etiquetaAguardando(f)}
                disabled={busy || etiquetaAguardando(f)}
                onClick={() => etiquetaFrete(f.id)}
              >
                {etiquetaAguardando(f) ? <IconHourglass /> : <IconTruck />}
              </ActionIcon>
            ) : null}
            {f.dfs.status === 'AUTORIZADO' &&
            f.venda?.tipo_entrega === 'TERCEIROS' &&
            f.venda.frete_origem === 'MANUAL' ? (
              <span className="muted" title="Frete informado manualmente — sem etiqueta SuperFrete">
                Frete manual
              </span>
            ) : null}
            {f.dfs.status === 'AUTORIZADO' && f.dfs.chave_acesso ? (
              <ActionIcon
                label="Consultar SEFAZ"
                disabled={busy}
                onClick={() => consultarSefaz(f.id)}
              >
                <IconSearch />
              </ActionIcon>
            ) : null}
            {f.dfs.pode_cce ? (
              <ActionIcon
                label="Carta de correção"
                disabled={busy}
                onClick={() => {
                  setCceFatId((v) => (v === f.id ? null : f.id))
                  setCancelFatId(null)
                }}
              >
                <IconEdit />
              </ActionIcon>
            ) : null}
            {f.dfs.pode_cancelar ? (
              <ActionIcon
                label="Cancelar NF-e"
                tone="danger"
                disabled={busy}
                onClick={() => {
                  setCancelFatId((v) => (v === f.id ? null : f.id))
                  setCceFatId(null)
                }}
              >
                <IconCancel />
              </ActionIcon>
            ) : null}
            {f.status === 'CONFIRMADO' && f.dfs.status === 'CANCELADO' ? (
              <ActionIcon label="Estornar FAT" disabled={busy} onClick={() => estornar(f.id)}>
                <IconUndo />
              </ActionIcon>
            ) : null}
          </>
        )}
      </div>
    )
  }

  return (
    <div className="page nf-page">
      <PageHeader
        title="Emitir NF"
        description="NF-e, títulos e liquidação. Pré-pago já vem quitado."
        actions={
          <Link className="btn secondary" to="/vendas">
            Ir às vendas
          </Link>
        }
      />
      {error && <p className="err">{error}</p>}
      {msg && <p className="ok">{msg}</p>}
      {printUrl && (
        <p className="ok">
          <a href={printUrl} target="_blank" rel="noopener noreferrer">
            Abrir PDF da etiqueta
          </a>
        </p>
      )}

      <section className="panel nf-lista-panel">
        <div className="nf-lista-head">
          <div className="nf-lista-title-row">
            <h2>Notas a emitir</h2>
            {cap ? (
              <div className="nf-ajuda-wrap" ref={ajudaRef}>
                <button
                  type="button"
                  className="nf-icon-btn"
                  title="Como emitir agora"
                  aria-label="Como emitir agora"
                  aria-expanded={ajudaEmitirAberta}
                  aria-controls="nf-ajuda-emitir"
                  onClick={() => setAjudaEmitirAberta((v) => !v)}
                >
                  <IconHelp />
                </button>
                {ajudaEmitirAberta ? (
                  <div
                    id="nf-ajuda-emitir"
                    className="nf-ajuda-popover"
                    role="dialog"
                    aria-label="Como emitir agora"
                  >
                    <p className="nf-ajuda-title">
                      <strong>{cap.rotulo_emitir}</strong>
                      {cap.pronto_emitir_sefaz ? ' · pronto' : ''}
                    </p>
                    <p className="muted">
                      Ambiente <code>{cap.stage}</code>
                      {cap.uf_autorizador ? <> · UF {cap.uf_autorizador}</> : null}
                      {cap.sefaz_disponivel ? ' · SEFAZ ligada' : ' · SEFAZ desligada (local)'}
                      {cap.a1_apto ? ' · A1 ok' : ' · A1 pendente'}
                    </p>
                    <p className="muted">{cap.aviso}</p>
                    {cap.stage === 'homolog' || cap.tp_amb === 2 ? (
                      <p className="muted">
                        Em homologação, use <strong>Consultar SEFAZ</strong>. O portal público pode
                        não listar a nota.
                      </p>
                    ) : null}
                    <LegendaStatus />
                  </div>
                ) : null}
              </div>
            ) : null}
          </div>
          {(fatsResumo?.total_geral ?? fats.length) > 0 && (
            <p className="muted nf-lista-meta">
              {fatsMeta ? `${fatsMeta.total} no filtro · ` : ''}
              {fats.length} carregado(s) · página {Math.min(listaPage, listaTotalPages)} de{' '}
              {listaTotalPages}
              {listTruncated(fatsMeta, fats.length) ? ' · há mais no servidor' : ''}
            </p>
          )}
        </div>

        {cap ? (
          <div className="nf-cap-strip" aria-label="Prontidão fiscal para emitir">
            <span className="nf-cap-item nf-cap-rotulo">
              <strong>{cap.rotulo_emitir}</strong>
              <StatusPill
                status={cap.pronto_emitir_sefaz ? 'PRONTO' : 'PENDENTE'}
                tone={cap.pronto_emitir_sefaz ? 'ok' : 'warn'}
              />
            </span>
            <span className="nf-cap-item">
              <span className="nf-cap-label">Ambiente</span>
              <code>{cap.stage}</code>
              {cap.uf_autorizador ? <span className="muted">· UF {cap.uf_autorizador}</span> : null}
            </span>
            <span className="nf-cap-item">
              <span className="nf-cap-label">SEFAZ</span>
              <StatusPill
                status={cap.sefaz_disponivel ? 'LIGADA' : 'LOCAL'}
                tone={cap.sefaz_disponivel ? 'ok' : 'muted'}
              />
            </span>
            <span className="nf-cap-item">
              <span className="nf-cap-label">A1</span>
              <StatusPill
                status={cap.a1_apto ? 'OK' : 'PENDENTE'}
                tone={cap.a1_apto ? 'ok' : 'warn'}
              />
            </span>
          </div>
        ) : null}
        {(fatsResumo?.total_geral ?? 0) > 0 ? (
          <>
            <div className="fin-filtros">
              <label>
                NF
                <select value={filtroNf} onChange={(e) => setFiltroNf(e.target.value)}>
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
              <label>
                Pagamento
                <select value={filtroPagamento} onChange={(e) => setFiltroPagamento(e.target.value)}>
                  <option value="">Todos</option>
                  <option value="ABERTO">Em aberto</option>
                  <option value="BAIXADO">Baixado</option>
                  <option value="VENCIDO">Vencido</option>
                  <option value="SEM_EXTRATO">Baixado sem extrato</option>
                </select>
              </label>
              <label>
                Faturamento
                <select value={filtroFat} onChange={(e) => setFiltroFat(e.target.value)}>
                  <option value="">Todos</option>
                  <option value="CONFIRMADO">Confirmado</option>
                  <option value="ESTORNADO">Estornado</option>
                </select>
              </label>
              <label>
                De
                <input type="date" value={filtroDe} onChange={(e) => setFiltroDe(e.target.value)} />
              </label>
              <label>
                Até
                <input type="date" value={filtroAte} onChange={(e) => setFiltroAte(e.target.value)} />
              </label>
              <label className="fin-filtro-busca">
                Busca
                <input
                  value={busca}
                  onChange={(e) => setBusca(e.target.value)}
                  placeholder="FAT, cliente, venda ou NF"
                  autoComplete="off"
                />
              </label>
              <button
                type="button"
                className="nf-icon-btn"
                title="Limpar filtros"
                aria-label="Limpar filtros"
                onClick={() => {
                  setBusca('')
                  setBuscaAplicada('')
                  setFiltroDe('')
                  setFiltroAte('')
                  setFiltroNf('')
                  setFiltroPagamento('')
                  setFiltroFat('')
                }}
              >
                <IconLimpar />
              </button>
            </div>
            {fatsResumo ? (
              <div className="fin-kpis fin-kpis-5">
                <div>
                  <span>Faturamentos</span>
                  <strong>{fatsResumo.qtd}</strong>
                </div>
                <div>
                  <span>A emitir</span>
                  <strong>{fatsResumo.a_emitir}</strong>
                </div>
                <div>
                  <span>Autorizadas</span>
                  <strong>{fatsResumo.autorizadas}</strong>
                </div>
                <div>
                  <span>Total faturamento</span>
                  <strong>{brl(fatsResumo.total_faturamento)}</strong>
                </div>
                <div>
                  <span>Estornado</span>
                  <strong>{brl(fatsResumo.total_estornado)}</strong>
                </div>
              </div>
            ) : null}
          </>
        ) : null}
        {fats.length === 0 ? (
          <p className="muted">
            {filtrosAtivos(filtrosLista) || (fatsResumo?.total_geral ?? 0) > 0 ? (
              'Nenhum faturamento neste filtro.'
            ) : (
              <>
                Nenhum faturamento. <Link to="/vendas">Confirme e fature uma venda</Link>.
              </>
            )}
          </p>
        ) : (
          <>
            <div className="nf-lista-scroll">
              <table className="itens nf-lista-table">
                <thead>
                  <tr>
                    <th>
                      <button
                        type="button"
                        className="nf-th-btn"
                        onClick={() => toggleListaSort('codigo')}
                      >
                        FAT{sortMark('codigo')}
                      </button>
                    </th>
                    <th>
                      <button
                        type="button"
                        className="nf-th-btn"
                        onClick={() => toggleListaSort('emissao')}
                      >
                        Emissão{sortMark('emissao')}
                      </button>
                    </th>
                    <th>
                      <button
                        type="button"
                        className="nf-th-btn"
                        onClick={() => toggleListaSort('cliente')}
                      >
                        Cliente{sortMark('cliente')}
                      </button>
                    </th>
                    <th className="num">
                      <button
                        type="button"
                        className="nf-th-btn"
                        onClick={() => toggleListaSort('total')}
                      >
                        Total{sortMark('total')}
                      </button>
                    </th>
                    <th>
                      <button
                        type="button"
                        className="nf-th-btn"
                        onClick={() => toggleListaSort('status')}
                      >
                        Status{sortMark('status')}
                      </button>
                    </th>
                    <th>
                      <button type="button" className="nf-th-btn" onClick={() => toggleListaSort('nf')}>
                        NF{sortMark('nf')}
                      </button>
                    </th>
                    <th className="nf-col-acoes">Ações</th>
                  </tr>
                </thead>
                <tbody>
                  {listaPagina.map((f) => {
                    const dataIso = dataEmissaoIso(f)
                    const expandCancel = cancelFatId === f.id
                    const expandCce = cceFatId === f.id
                    return (
                      <Fragment key={f.id}>
                        <tr
                          ref={f.id === fatDestaque ? destaqueRef : undefined}
                          className={f.id === fatDestaque ? 'is-selected' : undefined}
                          aria-current={f.id === fatDestaque ? 'true' : undefined}
                        >
                          <td className="mono">{f.codigo}</td>
                          <td className="mono nf-cell-data" title={formatDataEmissaoTitle(f)}>
                            {formatDataEmissao(dataIso)}
                          </td>
                          <td className="nf-cell-clip" title={f.cliente?.nome || undefined}>
                            {f.cliente?.nome || '—'}
                          </td>
                          <td className="num mono">R$ {f.total}</td>
                          <td>
                            <StatusFaturamento f={f} />
                          </td>
                          <td className="mono" title={f.dfs?.chave_acesso || undefined}>
                            {f.dfs?.numero ? String(f.dfs.numero) : '—'}
                          </td>
                          <td className="nf-col-acoes">{renderAcoes(f)}</td>
                        </tr>
                        {expandCancel ? (
                          <tr className="nf-expand-row" ref={expandRef}>
                            <td colSpan={7}>
                              <div className="fat-evento">
                                <label className="field">
                                  <span>Justificativa (mín. 15 caracteres · prazo 24h)</span>
                                  <textarea
                                    rows={3}
                                    value={justCancel}
                                    onChange={(e) => setJustCancel(e.target.value)}
                                    disabled={busy}
                                    placeholder="Motivo do cancelamento…"
                                  />
                                </label>
                                <p className="muted">
                                  Cancela a NF-e e estorna o estoque. O faturamento fica até você
                                  estornar.
                                </p>
                                <div className="fat-actions">
                                  <button
                                    type="button"
                                    className="btn"
                                    disabled={busy || justCancel.trim().length < 15}
                                    onClick={() => void cancelarNf(f.id)}
                                  >
                                    Confirmar cancelamento
                                  </button>
                                  <button
                                    type="button"
                                    className="btn secondary"
                                    disabled={busy}
                                    onClick={() => setCancelFatId(null)}
                                  >
                                    Fechar
                                  </button>
                                </div>
                              </div>
                            </td>
                          </tr>
                        ) : null}
                        {expandCce ? (
                          <tr className="nf-expand-row" ref={expandRef}>
                            <td colSpan={7}>
                              <div className="fat-evento">
                                <label className="field">
                                  <span>Texto da carta de correção (mín. 15 caracteres)</span>
                                  <textarea
                                    rows={3}
                                    value={textoCce}
                                    onChange={(e) => setTextoCce(e.target.value)}
                                    disabled={busy}
                                    placeholder="Correção (sem alterar valores ou destinatário)…"
                                  />
                                </label>
                                <div className="fat-actions">
                                  <button
                                    type="button"
                                    className="btn"
                                    disabled={busy || textoCce.trim().length < 15}
                                    onClick={() => void cartaCorrecao(f.id)}
                                  >
                                    Enviar CC-e
                                  </button>
                                  <button
                                    type="button"
                                    className="btn secondary"
                                    disabled={busy}
                                    onClick={() => setCceFatId(null)}
                                  >
                                    Fechar
                                  </button>
                                </div>
                              </div>
                            </td>
                          </tr>
                        ) : null}
                      </Fragment>
                    )
                  })}
                </tbody>
              </table>
            </div>
            <div className="nf-lista-pager">
              <button
                type="button"
                className="btn secondary"
                disabled={listaPage <= 1}
                onClick={() => setListaPage((p) => Math.max(1, p - 1))}
              >
                Anterior
              </button>
              <span className="muted">
                {(listaPage - 1) * LISTA_PAGE_SIZE + 1}–
                {Math.min(listaPage * LISTA_PAGE_SIZE, listaOrdenada.length)} de{' '}
                {listaOrdenada.length}
              </span>
              <button
                type="button"
                className="btn secondary"
                disabled={listaPage >= listaTotalPages}
                onClick={() => setListaPage((p) => Math.min(listaTotalPages, p + 1))}
              >
                Próxima
              </button>
            </div>
          </>
        )}
      </section>
      {tituloBaixa ? (
        <VincularTituloAoExtrato
          titulo={tituloBaixa}
          onFechar={() => setTituloBaixa(null)}
          onConcluir={(m) => void concluirBaixa(m)}
        />
      ) : null}
    </div>
  )
}

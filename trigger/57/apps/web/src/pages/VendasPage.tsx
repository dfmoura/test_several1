import { useEffect, useMemo, useRef, useState, type FormEvent, type ReactNode } from 'react'
import { Link, useSearchParams } from 'react-router-dom'
import { CadastroTabs } from '../components/CadastroTabs'
import { useConfirmacao } from '../components/Confirmacao'
import { ClienteCombobox } from '../components/ClienteCombobox'
import { COBRANCA_PRAZO_OPERADOR } from '../components/CobrancaPrazoNota'
import { EscolherEntrega, NovoEnderecoEntregaDialog } from '../components/EnderecoEntrega'
import { SimularFretePanel } from '../components/SimularFretePanel'
import { StatusPill } from '../components/StatusPill'
import { resumoEndereco, type EnderecoEntrega, type EnderecoResumo } from '../lib/enderecoEntrega'
import { EscolherExtrato } from '../components/VinculoExtrato'
import { diaBr, somaLiquida, valorAssinado, type MovResumo } from '../lib/extrato'
import { api, can, type User } from '../lib/api'
import { LIST_FETCH_PER_PAGE, listTruncated, type ListMeta } from '../lib/pagination'
import { formatarQtde, qtdeComUnidade } from '../lib/unidade'

/** Preço por etiqueta acima deste múltiplo do custo médio costuma ser preço de rolo digitado. */
const FATOR_ALERTA_PRECO = 50

function numeroForm(v: string | number | null | undefined): number {
  const n = Number(String(v ?? '0').replace(',', '.'))
  return Number.isFinite(n) ? n : 0
}

function reais(v: number): string {
  return v.toLocaleString('pt-BR', { style: 'currency', currency: 'BRL' })
}

const AJUSTE_LIMITE = 0.99

type VendaResumo = {
  total_geral: number
  qtd: number
  em_aberto: number
  nf_pendente: number
  total: string
  total_cancelado: string
}

type FiltrosLista = {
  q: string
  de: string
  ate: string
  status: string
  cobranca: string
}

const FILTROS_VAZIOS: FiltrosLista = { q: '', de: '', ate: '', status: '', cobranca: '' }

function filtrosAtivos(f: FiltrosLista): boolean {
  return Boolean(f.q || f.de || f.ate || f.status || f.cobranca)
}

function urlVendas(filtros: FiltrosLista, page: number): string {
  const p = new URLSearchParams()
  p.set('page', String(page))
  p.set('per_page', String(LIST_FETCH_PER_PAGE))
  if (filtros.q) p.set('q', filtros.q)
  if (filtros.de) p.set('de', filtros.de)
  if (filtros.ate) p.set('ate', filtros.ate)
  if (filtros.status) p.set('status', filtros.status)
  if (filtros.cobranca) p.set('cobranca', filtros.cobranca)
  return `/api/v1/vendas?${p.toString()}`
}

async function carregarVendas(filtros: FiltrosLista): Promise<{
  vendas: Venda[]
  meta: ListMeta | null
  resumo: VendaResumo | null
}> {
  const primeira = await api<{ vendas: Venda[]; meta?: ListMeta; resumo?: VendaResumo }>(urlVendas(filtros, 1))
  const itens = [...primeira.vendas]
  const meta = primeira.meta ?? null
  const ultima = meta?.last_page ?? 1
  for (let page = 2; page <= ultima; page += 1) {
    const proxima = await api<{ vendas: Venda[] }>(urlVendas(filtros, page))
    itens.push(...proxima.vendas)
  }
  return { vendas: itens, meta, resumo: primeira.resumo ?? null }
}

function IconLimpar() {
  return (
    <svg viewBox="0 0 24 24" width="16" height="16" aria-hidden>
      <path fill="currentColor" d="M6.4 5 5 6.4 10.6 12 5 17.6 6.4 19 12 13.4 17.6 19 19 17.6 13.4 12 19 6.4 17.6 5 12 10.6z" />
    </svg>
  )
}

function parseReais(raw: string): number | null {
  const t = raw.trim()
  if (!t) return null
  const n = Number(t.includes(',') ? t.replace(/\./g, '').replace(',', '.') : t)
  if (!Number.isFinite(n)) return null
  return Math.round(n * 100) / 100
}

function ajusteDe(calculado: number, desejado: number): number {
  return Math.round((desejado - calculado) * 100) / 100
}

type IntegracaoMeta = {
  driver: string
  implantado: boolean
  configurado: boolean
  fonte?: string
}

type IntegracoesStatus = {
  superfrete?: IntegracaoMeta
  cobranca?: IntegracaoMeta
  driver?: string
  configurado?: boolean
  implantado?: boolean
}

function pillIntegracao(meta: IntegracaoMeta | undefined, fallbackDriver = 'fake'): {
  status: string
  tone: 'ok' | 'warn' | 'muted' | 'info'
} {
  const driver = (meta?.driver || fallbackDriver).toUpperCase()
  if (!meta?.implantado) {
    return { status: 'NÃO IMPLANTADO', tone: 'warn' }
  }
  if (!meta.configurado) {
    return { status: 'CREDENCIAIS PENDENTES', tone: 'warn' }
  }
  if (driver === 'PRODUCTION') return { status: driver, tone: 'ok' }
  if (driver === 'SANDBOX') return { status: driver, tone: 'info' }
  return { status: driver, tone: 'muted' }
}

type Cliente = EnderecoResumo & {
  enderecos_entrega?: EnderecoEntrega[]
  id: number
  nome: string
  documento: string
  codigo?: string | null
  nome_fantasia?: string | null
  aptidao?: { apto: boolean }
}
type Saldo = {
  produto_id: number
  produto_codigo?: string
  descricao?: string
  modelo_id?: number | null
  modelo_nome?: string | null
  unidade?: string
  qtde: string
  custo_medio?: string
  volumes_disponiveis?: number
}
/** Agregado por SKU×modelo a partir dos rolos (mesmo contrato do Estoque). */
type SaldoModelo = {
  produto_id: number
  produto_codigo?: string
  descricao?: string
  modelo_id?: number | null
  modelo_nome?: string | null
  unidade?: string
  qtde: string
  volumes_disponiveis: number
}
type VolumeOpt = {
  id: number
  codigo: string
  produto_id: number
  produto_codigo?: string
  modelo_id?: number | null
  modelo_nome?: string | null
  qtde: string
  status: string
  observacao?: string | null
}
type ItemForm = {
  produto_id: string
  /** Filtro comercial: id do modelo, '' = sem modelo, null = linha ainda sem SKU. */
  modelo_id: number | '' | null
  qtde: string
  preco_unitario: string
  modo: 'ETIQUETAS' | 'ROLOS'
  volume_ids: number[]
}
type TipoEntrega = 'RETIRAR' | 'PROPRIA' | 'TERCEIROS'
type FreteOrigem = 'SUPERFRETE' | 'MANUAL'
type FreteOpcao = {
  servico_id: number
  servico_nome: string
  transportadora: string
  preco: string
  prazo_dias?: number | null
  caixa?: {
    altura: number
    largura: number
    comprimento: number
    peso_kg: number
  } | null
}
type FornecedorOpt = {
  id: number
  nome: string
  documento: string
  ativo?: boolean
}
type Venda = {
  id: number
  codigo: string
  status: string
  status_label?: string
  dfs_status?: string | null
  total: string
  total_itens?: string
  ajuste?: string
  parceiro_id: number
  n_caixas?: number | null
  rolos_por_caixa?: number | null
  especie_volume?: string | null
  tipo_entrega?: TipoEntrega
  endereco_entrega?: EnderecoEntrega | null
  frete?: {
    valor: string
    origem?: FreteOrigem | null
    servico_id?: number | null
    servico_nome?: string | null
    transportadora?: string | null
    transportador_parceiro_id?: number | null
    transportador_cnpj?: string | null
    prazo_dias?: number | null
    etiqueta_id?: string | null
    etiqueta_status?: string | null
    tracking?: string | null
    elegivel_etiqueta?: boolean
  } | null
  cobranca?: {
    status: string
    valor?: string | null
    pix_copia_cola?: string | null
    linha_digitavel?: string | null
    emitida_em?: string | null
    paga_em?: string | null
  }
  checkout?: {
    frete_url?: string | null
    cobranca_url?: string | null
    precisa_escolher_frete?: boolean
    pode_emitir_cobranca?: boolean
    pode_dispensar_cobranca?: boolean
    pode_confirmar?: boolean
    pode_faturar?: boolean
  }
  recebimentos?: MovResumo[]
  n_rolos?: number
  cliente?: { id: number; nome: string; documento: string } | null
  itens: Array<{
    n_item: number
    produto_id: number
    produto_codigo?: string
    descricao?: string
    modelo_nome?: string | null
    unidade?: string
    qtde: string
    preco_unitario: string
    total: string
    volumes?: Array<{ id: number; codigo?: string; qtde: string; status?: string }>
    volumes_qtde?: number
    composicao_texto?: string | null
  }>
  created_at?: string | null
  avisos?: { estoque?: string }
}

function chaveSkuModelo(produtoId: number, modeloId: number | null | undefined): string {
  return modeloId ? `p-${produtoId}-m-${modeloId}` : `p-${produtoId}-sem`
}

function rotuloSkuSaldo(s: Saldo | SaldoModelo): string {
  const base = s.produto_codigo || `SKU #${s.produto_id}`
  const modelo = s.modelo_nome?.trim()
  const mid = modelo ? ` · ${modelo}` : s.modelo_id == null ? '' : ' · Sem modelo'
  const rolos =
    (s.volumes_disponiveis ?? 0) > 0 ? ` · ${s.volumes_disponiveis} rolo(s)` : ''
  const qtde = qtdeComUnidade(s.qtde, s.unidade, (s.volumes_disponiveis ?? 0) > 0)
  return `${base}${mid} — ${qtde}${rolos}`
}

/**
 * Opções do select: uma linha por SKU×modelo (rolos).
 * SKUs só com saldo (sem rolo) entram como fallback — modo etiquetas.
 */
function buildOpcoesSku(saldos: Saldo[], porModelo: SaldoModelo[]): Array<Saldo | SaldoModelo> {
  if (porModelo.length === 0) return saldos
  const cobertos = new Set(porModelo.map((s) => s.produto_id))
  const extras = saldos.filter(
    (s) => !cobertos.has(s.produto_id) && Number(s.qtde) > 0,
  )
  return [...porModelo, ...extras].sort((a, b) => {
    const bySku = String(a.produto_codigo ?? '').localeCompare(
      String(b.produto_codigo ?? ''),
      'pt-BR',
    )
    if (bySku !== 0) return bySku
    const na = a.modelo_nome?.trim() || 'Sem modelo'
    const nb = b.modelo_nome?.trim() || 'Sem modelo'
    return na.localeCompare(nb, 'pt-BR')
  })
}

function volumeDoModelo(
  v: VolumeOpt,
  produtoId: string,
  modeloId: number | '' | null,
): boolean {
  if (String(v.produto_id) !== produtoId) return false
  if (modeloId === null) return true
  if (modeloId === '') return v.modelo_id == null
  return Number(v.modelo_id) === modeloId
}

function rotuloSkuItem(it: {
  produto_codigo?: string
  modelo_nome?: string | null
  descricao?: string
}): string {
  const parts = [it.produto_codigo, it.modelo_nome?.trim() || null, it.descricao].filter(Boolean)
  return parts.join(' — ')
}

function IconRemover() {
  return (
    <svg viewBox="0 0 24 24" width="16" height="16" aria-hidden>
      <path fill="currentColor" d="M6.4 5 5 6.4 10.6 12 5 17.6 6.4 19 12 13.4 17.6 19 19 17.6 13.4 12 19 6.4 17.6 5 12 10.6z" />
    </svg>
  )
}

function AcaoIcone({
  label,
  onClick,
  disabled,
  tone = 'default',
  children,
}: {
  label: string
  onClick?: () => void
  disabled?: boolean
  tone?: 'default' | 'primary' | 'danger'
  children: ReactNode
}) {
  return (
    <button
      type="button"
      className={`nf-icon-btn${tone === 'primary' ? ' is-primary' : ''}${tone === 'danger' ? ' is-danger' : ''}`}
      title={label}
      aria-label={label}
      disabled={disabled}
      onClick={onClick}
    >
      {children}
    </button>
  )
}

/** Alinha ao backend temFreteTerceiros: "0.00" NÃO conta como frete escolhido. */
function freteTerceirosFechado(v: Pick<Venda, 'tipo_entrega' | 'frete'> | null | undefined): boolean {
  if (!v || v.tipo_entrega !== 'TERCEIROS') return false
  const valor = Number(v.frete?.valor ?? 0)
  return Number.isFinite(valor) && valor > 0
}

function aguardandoFreteCliente(v: Venda | null | undefined): boolean {
  if (!v || v.tipo_entrega !== 'TERCEIROS') return false
  // Frete manual não usa link público de cotação.
  if (v.frete?.origem === 'MANUAL') return false
  if (v.checkout?.precisa_escolher_frete === true) return true
  if (v.checkout?.precisa_escolher_frete === false) return false
  return !freteTerceirosFechado(v)
}

function digitsOnly(v: string): string {
  return v.replace(/\D+/g, '')
}

function precoFreteNumerico(preco: string): number {
  const n = Number(String(preco).replace(',', '.'))
  return Number.isFinite(n) ? n : Number.POSITIVE_INFINITY
}

/** Destaques só no front — mesmos dados da cotação, sem alterar API (padrão checkout). */
function destaqueFreteOpcao(
  op: FreteOpcao,
  opcoes: FreteOpcao[],
): 'menor_preco' | 'menor_prazo' | null {
  if (opcoes.length < 2) return null
  const precos = opcoes.map((o) => precoFreteNumerico(o.preco))
  const menorPreco = Math.min(...precos)
  const prazos = opcoes
    .map((o) => o.prazo_dias)
    .filter((d): d is number => d != null && Number.isFinite(d))
  const menorPrazo = prazos.length > 0 ? Math.min(...prazos) : null
  const ehMaisBarato = precoFreteNumerico(op.preco) === menorPreco
  const ehMaisRapido =
    menorPrazo != null && op.prazo_dias != null && op.prazo_dias === menorPrazo
  if (ehMaisBarato) return 'menor_preco'
  if (ehMaisRapido) return 'menor_prazo'
  return null
}

function rotuloDestaqueFrete(d: 'menor_preco' | 'menor_prazo' | null): string | null {
  if (d === 'menor_preco') return 'Melhor preço'
  if (d === 'menor_prazo') return 'Menor prazo'
  return null
}

type FatOut = {
  id: number
  codigo: string
  status: string
  dfs?: { codigo: string; status: string } | null
}

type ListaSortKey =
  | 'id'
  | 'codigo'
  | 'created_at'
  | 'status'
  | 'cliente'
  | 'total'
  | 'n_rolos'
  | 'n_caixas'
  | 'tipo_entrega'

const LISTA_PAGE_SIZE = 15

/** Data da venda: só dd/mm/aaaa (compacto, sem quebra). */
function formatDataVenda(iso?: string | null): string {
  if (!iso) return '—'
  const d = new Date(iso)
  if (Number.isNaN(d.getTime())) {
    const m = /^(\d{4})-(\d{2})-(\d{2})/.exec(iso)
    return m ? `${m[3]}/${m[2]}/${m[1]}` : '—'
  }
  return d.toLocaleDateString('pt-BR')
}

/** Tooltip: data + hora local (sem poluir a célula). */
function formatDataVendaTitle(iso?: string | null): string | undefined {
  if (!iso) return undefined
  const d = new Date(iso)
  if (Number.isNaN(d.getTime())) return undefined
  return d.toLocaleString('pt-BR')
}

function statusTone(v: Pick<Venda, 'status' | 'dfs_status'>): 'ok' | 'warn' | 'danger' | 'info' | undefined {
  if (v.status === 'CANCELADA') return 'danger'
  if (v.status === 'RASCUNHO') return 'info'
  if (v.status === 'CONFIRMADA') return 'warn'
  if (v.status === 'FATURADA') {
    if (v.dfs_status === 'AUTORIZADO') return 'ok'
    if (v.dfs_status === 'REJEITADO' || v.dfs_status === 'CANCELADO') return 'danger'
    return 'warn' // FAT ok, NF ainda pendente
  }
  return undefined
}

function statusListaLabel(v: Pick<Venda, 'status' | 'status_label'>): string {
  return v.status_label || v.status
}

function entregaLabel(t?: TipoEntrega): string {
  if (t === 'RETIRAR') return 'Retirar'
  if (t === 'PROPRIA') return 'Própria'
  if (t === 'TERCEIROS') return 'Terceiros'
  return '—'
}

function sortValueLista(v: Venda, key: ListaSortKey): string | number {
  switch (key) {
    case 'id':
      return v.id
    case 'codigo':
      return v.codigo
    case 'created_at': {
      if (!v.created_at) return 0
      const t = new Date(v.created_at).getTime()
      return Number.isNaN(t) ? 0 : t
    }
    case 'status':
      return v.status
    case 'cliente':
      return v.cliente?.nome ?? ''
    case 'total':
      return Number(v.total) || 0
    case 'n_rolos':
      return v.n_rolos ?? 0
    case 'n_caixas':
      return v.n_caixas ?? 0
    case 'tipo_entrega':
      return v.tipo_entrega ?? ''
  }
}

export function VendasPage({ user }: { user?: User | null }) {
  const pedirConfirmacao = useConfirmacao()
  const podeFinanceiro = can(user, 'financeiro.escrever')
  const podeVerNf = can(user, 'financeiro.ler', 'faturamento.escrever')
  const [params, setParams] = useSearchParams()
  const recebimentoParam = Number(params.get('recebimento') || 0)
  const [recebimentoOrigem, setRecebimentoOrigem] = useState<MovResumo | null>(null)
  const [escolhendoRecebimento, setEscolhendoRecebimento] = useState(false)
  const [lista, setLista] = useState<Venda[]>([])
  const [listaMeta, setListaMeta] = useState<ListMeta | null>(null)
  const [listaResumo, setListaResumo] = useState<VendaResumo | null>(null)
  const [busca, setBusca] = useState('')
  const [buscaAplicada, setBuscaAplicada] = useState('')
  const [filtroDe, setFiltroDe] = useState('')
  const [filtroAte, setFiltroAte] = useState('')
  const [filtroStatus, setFiltroStatus] = useState('')
  const [filtroCobranca, setFiltroCobranca] = useState('')
  const [clientes, setClientes] = useState<Cliente[]>([])
  const [saldos, setSaldos] = useState<Saldo[]>([])
  const [saldosPorModelo, setSaldosPorModelo] = useState<SaldoModelo[]>([])
  const [volumesDisp, setVolumesDisp] = useState<VolumeOpt[]>([])
  const [parceiroId, setParceiroId] = useState('')
  const [itens, setItens] = useState<ItemForm[]>([
    {
      produto_id: '',
      modelo_id: null,
      qtde: '1',
      preco_unitario: '0',
      modo: 'ROLOS',
      volume_ids: [],
    },
  ])
  const [rolosPorCaixa, setRolosPorCaixa] = useState('10')
  const [nCaixas, setNCaixas] = useState('')
  const [tipoEntrega, setTipoEntrega] = useState<TipoEntrega>('RETIRAR')
  const [escolhaEntrega, setEscolhaEntrega] = useState<{ cliente: string; id: number | null } | null>(null)
  const [novoEndereco, setNovoEndereco] = useState<{ cliente: Cliente; vendaId?: number } | null>(null)
  const [trocandoEntrega, setTrocandoEntrega] = useState<{ vendaId: number; id: number | null } | null>(null)
  const podeCadastrarEndereco = can(user, 'parceiros.escrever')
  const [freteModo, setFreteModo] = useState<FreteOrigem>('SUPERFRETE')
  const [freteOpcoes, setFreteOpcoes] = useState<FreteOpcao[]>([])
  const [freteEscolhido, setFreteEscolhido] = useState<FreteOpcao | null>(null)
  /** Cubagem do rolo na cotação — default do sistema; editável só nesta cotação. */
  const [roloAlturaCm, setRoloAlturaCm] = useState('15')
  const [roloLarguraCm, setRoloLarguraCm] = useState('15')
  const [roloComprimentoCm, setRoloComprimentoCm] = useState('15')
  const [roloPesoKg, setRoloPesoKg] = useState('1')
  const [freteManualValor, setFreteManualValor] = useState('')
  const [freteTransportadorId, setFreteTransportadorId] = useState('')
  const [novoTransportador, setNovoTransportador] = useState(false)
  const [novoTranspDoc, setNovoTranspDoc] = useState('')
  const [novoTranspNome, setNovoTranspNome] = useState('')
  const [fornecedores, setFornecedores] = useState<FornecedorOpt[]>([])
  const [selecionada, setSelecionada] = useState<Venda | null>(null)
  const [vista, setVista] = useState('Lista')
  const [totalCombinado, setTotalCombinado] = useState('')
  const [totalRascunho, setTotalRascunho] = useState('')
  const [ultimoFat, setUltimoFat] = useState<(FatOut & { vendaId: number }) | null>(null)
  const [msg, setMsg] = useState<string | null>(null)
  const [error, setError] = useState<string | null>(null)
  const [busy, setBusy] = useState(false)
  const [integracoes, setIntegracoes] = useState<IntegracoesStatus | null>(null)
  const [listaSort, setListaSort] = useState<{ key: ListaSortKey; dir: 'asc' | 'desc' }>({
    key: 'id',
    dir: 'desc',
  })
  const [listaPage, setListaPage] = useState(1)

  const opcoesSku = useMemo(
    () => buildOpcoesSku(saldos, saldosPorModelo),
    [saldos, saldosPorModelo],
  )

  const listaOrdenada = useMemo(() => {
    const rows = [...lista]
    const { key, dir } = listaSort
    const mul = dir === 'asc' ? 1 : -1
    rows.sort((a, b) => {
      const va = sortValueLista(a, key)
      const vb = sortValueLista(b, key)
      if (typeof va === 'number' && typeof vb === 'number') return (va - vb) * mul
      return String(va).localeCompare(String(vb), 'pt-BR', { numeric: true }) * mul
    })
    return rows
  }, [lista, listaSort])

  const listaTotalPages = Math.max(1, Math.ceil(listaOrdenada.length / LISTA_PAGE_SIZE) || 1)

  const listaPagina = useMemo(() => {
    const page = Math.min(Math.max(1, listaPage), listaTotalPages)
    const start = (page - 1) * LISTA_PAGE_SIZE
    return listaOrdenada.slice(start, start + LISTA_PAGE_SIZE)
  }, [listaOrdenada, listaPage, listaTotalPages])

  useEffect(() => {
    setListaPage((p) => Math.min(p, listaTotalPages))
  }, [listaTotalPages])

  function toggleListaSort(key: ListaSortKey) {
    setListaSort((prev) =>
      prev.key === key
        ? { key, dir: prev.dir === 'asc' ? 'desc' : 'asc' }
        : {
            key,
            dir:
              key === 'total' ||
              key === 'id' ||
              key === 'created_at' ||
              key === 'n_rolos' ||
              key === 'n_caixas'
                ? 'desc'
                : 'asc',
          },
    )
    setListaPage(1)
  }

  function sortMark(key: ListaSortKey): string {
    if (listaSort.key !== key) return ''
    return listaSort.dir === 'asc' ? ' ↑' : ' ↓'
  }

  function abrirVenda(v: Venda) {
    setSelecionada(v)
    setVista('Venda')
    setMsg(null)
    setError(null)
  }

  const filtrosLista: FiltrosLista = {
    q: buscaAplicada,
    de: filtroDe,
    ate: filtroAte,
    status: filtroStatus,
    cobranca: filtroCobranca,
  }
  const filtrosRef = useRef(filtrosLista)
  filtrosRef.current = filtrosLista
  const listaReq = useRef(0)

  async function carregarBase() {
    const [c, s, vol, forn] = await Promise.all([
      api<{ clientes: Cliente[] }>('/api/v1/clientes'),
      api<{ saldos: Saldo[]; saldos_por_modelo?: SaldoModelo[] }>('/api/v1/estoque/saldos'),
      api<{ volumes: VolumeOpt[] }>(
        '/api/v1/estoque/volumes?status=DISPONIVEL&livre_picking=1',
      ).catch(() => ({
        volumes: [] as VolumeOpt[],
      })),
      api<{ fornecedores: FornecedorOpt[] }>('/api/v1/fornecedores')
        .then((res) => ({ ...res, _ok: true as const }))
        .catch((err: unknown) => ({
          fornecedores: [] as FornecedorOpt[],
          _ok: false as const,
          _err: err instanceof Error ? err.message : 'Falha ao carregar fornecedores',
        })),
    ])
    setClientes(c.clientes)
    setSaldos(s.saldos)
    setSaldosPorModelo(s.saldos_por_modelo ?? [])
    setVolumesDisp(vol.volumes)
    // Transportador de frete = CNPJ (14). CPF não serve para <transporta> NF-e.
    setFornecedores(
      forn.fornecedores.filter(
        (f) => f.ativo !== false && digitsOnly(f.documento || '').length === 14,
      ),
    )
    if (!forn._ok && '_err' in forn) {
      setError((prev) => prev ?? `Fornecedores/transportadores: ${forn._err}`)
    }
  }

  async function carregarLista() {
    const pedido = ++listaReq.current
    const out = await carregarVendas(filtrosRef.current)
    if (pedido !== listaReq.current) return
    setLista(out.vendas)
    setListaMeta(out.meta)
    setListaResumo(out.resumo)
    setSelecionada((atual) => {
      if (!atual) return atual
      return out.vendas.find((v) => v.id === atual.id) ?? atual
    })
  }

  async function refresh() {
    await Promise.all([carregarLista(), carregarBase()])
  }

  const clienteForm = clientes.find((c) => String(c.id) === parceiroId) ?? null
  const enderecosForm = clienteForm?.enderecos_entrega ?? []
  const entregaFormId =
    escolhaEntrega?.cliente === parceiroId
      ? escolhaEntrega.id
      : (enderecosForm.find((e) => e.preferido)?.id ?? null)
  const entregaForm = enderecosForm.find((e) => e.id === entregaFormId) ?? null

  function escolherEntrega(id: number | null) {
    setEscolhaEntrega({ cliente: parceiroId, id })
    setFreteOpcoes([])
    setFreteEscolhido(null)
  }

  function enderecoSalvo(clienteId: number, e: EnderecoEntrega, vendaId?: number) {
    setClientes((prev) =>
      prev.map((c) => (c.id === clienteId ? { ...c, enderecos_entrega: [...(c.enderecos_entrega ?? []), e] } : c)),
    )
    setNovoEndereco(null)
    if (vendaId) setTrocandoEntrega({ vendaId, id: e.id ?? null })
    else escolherEntrega(e.id ?? null)
  }

  async function salvarEntregaRascunho(venda: Venda, id: number | null) {
    setBusy(true)
    setError(null)
    setMsg(null)
    try {
      const res = await api<Venda>(`/api/v1/vendas/${venda.id}`, {
        method: 'PUT',
        body: JSON.stringify({ endereco_entrega_id: id }),
      })
      setFreteOpcoes([])
      setFreteEscolhido(null)
      setTrocandoEntrega(null)
      await refresh()
      setSelecionada(res)
      setMsg(
        aguardandoFreteCliente(res)
          ? 'Endereço de entrega alterado. Gere um novo link de frete para este destino.'
          : 'Endereço de entrega alterado.',
      )
    } catch (err) {
      setError(err instanceof Error ? err.message : 'Falha ao alterar o endereço de entrega')
    } finally {
      setBusy(false)
    }
  }

  function resetFreteForm() {
    setFreteOpcoes([])
    setFreteEscolhido(null)
    setFreteManualValor('')
    setFreteTransportadorId('')
    setNovoTransportador(false)
    setNovoTranspDoc('')
    setNovoTranspNome('')
  }

  function aplicarTransportadorNaLista(criado: FornecedorOpt) {
    setFornecedores((prev) => {
      const sem = prev.filter((f) => f.id !== criado.id)
      return [...sem, criado].sort((a, b) => a.nome.localeCompare(b.nome, 'pt-BR'))
    })
    setFreteTransportadorId(String(criado.id))
    setNovoTransportador(false)
    setNovoTranspDoc('')
    setNovoTranspNome('')
  }

  /** Cadastra o transportador agora (não espera Salvar rascunho) e já seleciona. */
  async function cadastrarTransportadorAgora() {
    const doc = digitsOnly(novoTranspDoc)
    const nome = novoTranspNome.trim()
    if (doc.length !== 14) {
      setError('CNPJ do transportador inválido.')
      return
    }
    if (!nome) {
      setError('Informe a razão social do transportador.')
      return
    }
    setBusy(true)
    setError(null)
    setMsg(null)
    try {
      const criado = await api<FornecedorOpt>('/api/v1/fornecedores', {
        method: 'POST',
        body: JSON.stringify({ documento: doc, nome }),
      })
      aplicarTransportadorNaLista(criado)
      setMsg(`Transportador cadastrado e selecionado: ${criado.nome}`)
    } catch (err) {
      setError(err instanceof Error ? err.message : 'Falha ao cadastrar transportador')
    } finally {
      setBusy(false)
    }
  }

  async function buscarCnpjTransportador() {
    const doc = digitsOnly(novoTranspDoc)
    if (doc.length !== 14) {
      setError('Informe um CNPJ válido para buscar.')
      return
    }
    setBusy(true)
    setError(null)
    setMsg(null)
    try {
      const res = await api<{ dados: { documento?: string; nome?: string } }>(
        '/api/v1/fornecedores/consultar-cnpj',
        { method: 'POST', body: JSON.stringify({ cnpj: doc }) },
      )
      if (res.dados?.documento) setNovoTranspDoc(res.dados.documento)
      if (res.dados?.nome) setNovoTranspNome(res.dados.nome)
      setMsg('Dados do CNPJ preenchidos — confira e clique em Cadastrar e selecionar.')
    } catch (err) {
      setError(err instanceof Error ? err.message : 'Falha ao consultar CNPJ')
    } finally {
      setBusy(false)
    }
  }

  async function garantirTransportadorManual(): Promise<{
    transportador_parceiro_id?: number
    transportadora?: string
    transportador_cnpj?: string
  }> {
    if (!novoTransportador) {
      const id = Number(freteTransportadorId)
      if (!id) {
        throw new Error('Selecione o transportador/fornecedor.')
      }
      return { transportador_parceiro_id: id }
    }
    // Ainda no modo “novo”: cadastra agora (fallback se não clicou em Cadastrar e selecionar).
    const doc = digitsOnly(novoTranspDoc)
    const nome = novoTranspNome.trim()
    if (doc.length !== 14) {
      throw new Error('CNPJ do transportador inválido.')
    }
    if (!nome) {
      throw new Error('Informe a razão social do transportador.')
    }
    const criado = await api<FornecedorOpt>('/api/v1/fornecedores', {
      method: 'POST',
      body: JSON.stringify({ documento: doc, nome }),
    })
    aplicarTransportadorNaLista(criado)
    return { transportador_parceiro_id: criado.id }
  }

  useEffect(() => {
    carregarBase().catch((err) => setError(err instanceof Error ? err.message : 'Erro ao carregar'))
    api<IntegracoesStatus>('/api/v1/checkout/status')
      .then((res) => setIntegracoes(res))
      .catch(() => setIntegracoes(null))
  }, [])

  useEffect(() => {
    const t = window.setTimeout(() => setBuscaAplicada(busca.trim()), 250)
    return () => window.clearTimeout(t)
  }, [busca])

  useEffect(() => {
    setListaPage(1)
    carregarLista().catch((err) => setError(err instanceof Error ? err.message : 'Erro ao carregar'))
    // A lista acompanha o filtro ativo; as ações chamam refresh() com o mesmo recorte.
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [buscaAplicada, filtroDe, filtroAte, filtroStatus, filtroCobranca])

  useEffect(() => {
    if (!recebimentoParam || !podeFinanceiro) return
    let vivo = true
    api<{ movimento: MovResumo; disponivel: boolean; cliente_id: number | null }>(
      `/api/v1/financeiro/movimentos/${recebimentoParam}/recebimento`,
    )
      .then((res) => {
        if (!vivo) return
        if (!res.disponivel) {
          setError('Este lançamento do banco não está mais disponível.')
          setParams({}, { replace: true })
          return
        }
        setRecebimentoOrigem(res.movimento)
        if (res.cliente_id) setParceiroId(String(res.cliente_id))
        setVista('Nova venda (rascunho)')
        window.setTimeout(() => {
          document.querySelector('.vendas-nova-form')?.scrollIntoView({ behavior: 'smooth', block: 'start' })
        }, 0)
      })
      .catch((err) => vivo && setError(err instanceof Error ? err.message : 'Falha ao carregar o recebimento'))
    return () => {
      vivo = false
    }
  }, [recebimentoParam, podeFinanceiro, setParams])

  function limparRecebimentoOrigem() {
    setRecebimentoOrigem(null)
    setParams({}, { replace: true })
  }

  // Aguarda frete no link ou pagamento: atualiza a tela ao reconhecer.
  useEffect(() => {
    if (!selecionada || selecionada.status !== 'RASCUNHO') return
    const aguardaFrete =
      aguardandoFreteCliente(selecionada) && Boolean(selecionada.checkout?.frete_url)
    const aguardaPagamento = selecionada.cobranca?.status === 'PENDENTE'
    if (!aguardaFrete && !aguardaPagamento) return

    const vendaId = selecionada.id
    const tick = window.setInterval(() => {
      void (async () => {
        try {
          if (aguardaPagamento) {
            await api(`/api/v1/vendas/${vendaId}/checkout/sincronizar-pagamento`, {
              method: 'POST',
            }).catch(() => undefined)
          }
          const refreshed = await api<Venda>(`/api/v1/vendas/${vendaId}`)
          setSelecionada(refreshed)
          setLista((prev) => prev.map((v) => (v.id === refreshed.id ? refreshed : v)))
          if (aguardaPagamento && refreshed.cobranca?.status === 'PAGA') {
            setMsg('Pagamento confirmado — Confirmar venda liberado.')
          } else if (
            aguardaFrete &&
            freteTerceirosFechado(refreshed) &&
            refreshed.checkout?.pode_emitir_cobranca
          ) {
            setMsg('Frete escolhido no link — emita a API Cobrança (Boleto com Pix).')
          }
        } catch {
          /* polling silencioso */
        }
      })()
    }, 4000)

    return () => window.clearInterval(tick)
  }, [
    selecionada?.id,
    selecionada?.status,
    selecionada?.cobranca?.status,
    selecionada?.frete?.valor,
    selecionada?.frete?.servico_id,
    selecionada?.checkout?.frete_url,
    selecionada?.checkout?.precisa_escolher_frete,
    selecionada?.tipo_entrega,
  ])

  function setItem(i: number, patch: Partial<ItemForm>) {
    setItens((prev) => prev.map((row, idx) => (idx === i ? { ...row, ...patch } : row)))
  }

  function removerItem(i: number) {
    setItens((prev) => (prev.length <= 1 ? prev : prev.filter((_, idx) => idx !== i)))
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

  function resumoLinha(it: ItemForm): { qtde: number; preco: number; total: number; alerta: boolean } {
    const porRolo = it.modo === 'ROLOS' && it.volume_ids.length > 0
    const qtde = porRolo
      ? it.volume_ids.reduce((acc, id) => acc + numeroForm(volumesDisp.find((x) => x.id === id)?.qtde), 0)
      : it.modo === 'ROLOS'
        ? 0
        : numeroForm(it.qtde)
    const preco = numeroForm(it.preco_unitario)
    const custo = numeroForm(saldos.find((s) => s.produto_id === Number(it.produto_id))?.custo_medio)
    return {
      qtde,
      preco,
      total: qtde * preco,
      alerta: custo > 0 && preco > custo * FATOR_ALERTA_PRECO,
    }
  }

  function volumeIdsDaVenda(venda: Venda): number[] {
    return venda.itens.flatMap((it) => (it.volumes ?? []).map((v) => v.id))
  }

  function payloadCubagemRolo(): {
    rolo_altura_cm: number
    rolo_largura_cm: number
    rolo_comprimento_cm: number
    rolo_peso_kg: number
  } {
    const num = (raw: string, fallback: number, min: number) => {
      const n = Number(String(raw).replace(',', '.'))
      return Number.isFinite(n) && n >= min ? n : fallback
    }
    return {
      rolo_altura_cm: num(roloAlturaCm, 15, 1),
      rolo_largura_cm: num(roloLarguraCm, 15, 1),
      rolo_comprimento_cm: num(roloComprimentoCm, 15, 1),
      rolo_peso_kg: num(roloPesoKg, 1, 0.1),
    }
  }

  async function cotarOpcoesFrete(
    parceiro: number,
    volumeIds: number[],
    nRolosFallback: number,
    destino: { endereco_entrega_id?: number; venda_id?: number },
  ) {
    const res = await api<{ opcoes: FreteOpcao[] }>('/api/v1/frete/cotar', {
      method: 'POST',
      body: JSON.stringify({
        parceiro_id: parceiro,
        ...destino,
        volume_ids: volumeIds.length ? volumeIds : undefined,
        n_rolos: volumeIds.length ? undefined : Math.max(1, nRolosFallback),
        ...payloadCubagemRolo(),
      }),
    })
    return res.opcoes
  }

  /** Garante link público para o cliente escolher frete (cota se preciso). */
  async function garantirLinkFrete(venda: Venda, opcoesPref?: FreteOpcao[]): Promise<Venda> {
    let opcoes = opcoesPref ?? []
    if (opcoes.length === 0) {
      const vols = volumeIdsDaVenda(venda)
      opcoes = await cotarOpcoesFrete(venda.parceiro_id, vols, venda.n_rolos || vols.length || 1, {
        venda_id: venda.id,
      })
    }
    const res = await api<{ url: string }>(`/api/v1/vendas/${venda.id}/checkout/link-frete`, {
      method: 'POST',
      body: JSON.stringify({ opcoes }),
    })
    await navigator.clipboard.writeText(res.url).catch(() => undefined)
    return api<Venda>(`/api/v1/vendas/${venda.id}`)
  }

  async function criar(e: FormEvent) {
    e.preventDefault()
    const desejado = totalCombinado.trim() === '' ? totalForm : parseReais(totalCombinado)
    if (desejado === null || desejado <= 0) {
      setError('Informe o total da venda.')
      return
    }
    const ajuste = ajusteDe(totalForm, desejado)
    if (Math.abs(ajuste) > AJUSTE_LIMITE) {
      setError('O ajuste da venda fica em até R$ 0,99 para mais ou para menos.')
      return
    }
    if (recebimentoOrigem && Math.round(desejado * 100) !== Math.round(Number(recebimentoOrigem.valor) * 100)) {
      setError(
        `O total da venda (${reais(desejado)}) precisa fechar com o recebimento de ${reais(Number(recebimentoOrigem.valor))}. ` +
          'Ajuste itens, frete ou o total, ou escolha “Não usar este recebimento”.',
      )
      return
    }
    const suspeita = itens.filter((it) => it.produto_id).map(resumoLinha).find((r) => r.alerta)
    if (suspeita) {
      const ok = await pedirConfirmacao({
        titulo: 'Preço acima do custo',
        mensagem:
          `O preço por etiqueta (${suspeita.preco.toLocaleString('pt-BR')}) está muito acima do custo médio. ` +
          `Total da linha: ${reais(suspeita.total)}. Salvar mesmo assim?`,
      })
      if (!ok) return
    }
    setBusy(true)
    setError(null)
    setMsg(null)
    // Cotação da tela (antes do save) — se Terceiros sem escolha, vira link do cliente.
    const opcoesCotadas = freteOpcoes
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
      let fretePayload: Record<string, unknown> | undefined
      if (tipoEntrega === 'TERCEIROS') {
        if (freteModo === 'MANUAL') {
          const valor = Number(String(freteManualValor).replace(',', '.'))
          if (!Number.isFinite(valor) || valor <= 0) {
            throw new Error('Informe o valor do frete manual (maior que zero).')
          }
          const transp = await garantirTransportadorManual()
          fretePayload = {
            origem: 'MANUAL',
            preco: valor.toFixed(2),
            ...transp,
          }
        } else if (freteEscolhido) {
          fretePayload = { origem: 'SUPERFRETE', ...freteEscolhido }
        }
      }

      const res = await api<Venda>('/api/v1/vendas', {
        method: 'POST',
        body: JSON.stringify({
          parceiro_id: Number(parceiroId),
          rolos_por_caixa: Number(rolosPorCaixa) || null,
          n_caixas: nCaixas !== '' ? Number(nCaixas) : null,
          especie_volume: 'CAIXA',
          tipo_entrega: tipoEntrega,
          endereco_entrega_id: tipoEntrega !== 'RETIRAR' && entregaForm?.id ? entregaForm.id : undefined,
          frete: fretePayload,
          itens: payloadItens,
          ajuste: ajuste.toFixed(2),
          recebimento_ids: recebimentoOrigem ? [recebimentoOrigem.id] : undefined,
        }),
      })
      let atual = res
      const baseMsg = atual.n_rolos
        ? `${atual.codigo} salva · ${atual.n_rolos} rolo(s) · ${atual.itens.reduce((a, i) => a + Number(i.qtde), 0)} etiquetas.`
        : `${atual.codigo} salva como rascunho.`

      // Terceiros SuperFrete sem frete fechado: link do cliente. Manual não gera link.
      // Não emite Pix automaticamente (BL-038).
      if (freteModo !== 'MANUAL' && aguardandoFreteCliente(atual)) {
        try {
          atual = await garantirLinkFrete(atual, opcoesCotadas)
          setMsg(
            `${baseMsg} Link frete do cliente pronto (copiado).` +
              (atual.checkout?.frete_url ? ` ${atual.checkout.frete_url}` : ''),
          )
        } catch (freteErr) {
          setMsg(
            `${baseMsg} Use “Gerar link cliente (frete)” abaixo.` +
              (freteErr instanceof Error ? ` (${freteErr.message})` : ''),
          )
        }
      } else if (atual.frete?.origem === 'MANUAL' && freteTerceirosFechado(atual)) {
        setMsg(
          `${baseMsg} Frete manual R$ ${atual.frete.valor}` +
            (atual.frete.transportadora ? ` · ${atual.frete.transportadora}` : '') +
            (atual.frete.transportador_cnpj ? ` · CNPJ ${atual.frete.transportador_cnpj}` : '') +
            '. Próximo: cobrança ou “Seguir sem cobrança” → Confirmar.',
        )
      } else {
        setMsg(`${baseMsg} Próximo: cobrança Pix ou “Seguir sem cobrança” → Confirmar.`)
      }

      if (recebimentoOrigem) {
        limparRecebimentoOrigem()
        setMsg(`${baseMsg} Recebimento do extrato reservado. Próximo: Confirmar venda.`)
      }

      setSelecionada(atual)
      setVista('Venda')
      resetFreteForm()
      setTotalCombinado('')
      setFreteModo('SUPERFRETE')
      setTipoEntrega('RETIRAR')
      setEscolhaEntrega(null)
      await refresh()
      // Mantém a venda salva selecionada (com frete_url) após refresh da lista.
      setSelecionada(atual)
    } catch (err) {
      setError(err instanceof Error ? err.message : 'Falha ao salvar')
    } finally {
      setBusy(false)
    }
  }

  async function cotarFrete() {
    if (!parceiroId) {
      setError('Selecione o cliente antes de cotar o frete.')
      return
    }
    const volumeIds = itens.flatMap((it) => (it.modo === 'ROLOS' ? it.volume_ids : []))
    const nRolos =
      volumeIds.length > 0
        ? volumeIds.length
        : Math.max(1, Math.ceil(resumoForm.etiquetas / 1000) || resumoForm.rolos || 1)
    setBusy(true)
    setError(null)
    setMsg(null)
    try {
      const opcoes = await cotarOpcoesFrete(Number(parceiroId), volumeIds, nRolos, {
        endereco_entrega_id: entregaForm?.id ?? undefined,
      })
      setFreteOpcoes(opcoes)
      setFreteEscolhido(null)
      setMsg(`${opcoes.length} opção(ões) de frete.`)
    } catch (err) {
      setError(err instanceof Error ? err.message : 'Falha ao cotar frete')
    } finally {
      setBusy(false)
    }
  }

  async function aplicarAjusteRascunho() {
    if (!selecionada || selecionada.status !== 'RASCUNHO') return
    const calculado = Number(selecionada.total) - Number(selecionada.ajuste || 0)
    const desejado = totalRascunho.trim() === '' ? Number(selecionada.total) : parseReais(totalRascunho)
    if (desejado === null || desejado <= 0) {
      setError('Informe o total da venda.')
      return
    }
    const ajuste = ajusteDe(calculado, desejado)
    if (Math.abs(ajuste) > AJUSTE_LIMITE) {
      setError('O ajuste da venda fica em até R$ 0,99 para mais ou para menos.')
      return
    }
    setBusy(true)
    setError(null)
    setMsg(null)
    try {
      const res = await api<Venda>(`/api/v1/vendas/${selecionada.id}`, {
        method: 'PUT',
        body: JSON.stringify({ ajuste: ajuste.toFixed(2) }),
      })
      setSelecionada(res)
      setTotalRascunho(Number(res.total).toFixed(2).replace('.', ','))
      setMsg(`${res.codigo}: total ${reais(Number(res.total))}.`)
      await refresh()
      setSelecionada(res)
    } catch (err) {
      setError(err instanceof Error ? err.message : 'Falha ao ajustar o total')
    } finally {
      setBusy(false)
    }
  }

  async function confirmar(id: number) {
    const venda = selecionada?.id === id ? selecionada : lista.find((v) => v.id === id)
    const ok = await pedirConfirmacao({
      titulo: 'Confirmar venda',
      mensagem: `Confirmar ${venda?.codigo || 'esta venda'}? Valida saldo e reserva rolos, se houver.`,
    })
    if (!ok) return
    setBusy(true)
    setError(null)
    setMsg(null)
    try {
      const res = await api<Venda>(`/api/v1/vendas/${id}/confirmar`, { method: 'POST' })
      setSelecionada(res)
      setMsg(`${res.codigo} confirmada. Pode Confirmar faturamento.`)
      await refresh()
    } catch (err) {
      setError(err instanceof Error ? err.message : 'Falha ao confirmar')
    } finally {
      setBusy(false)
    }
  }

  async function gerarLinkFrete(venda: Venda) {
    setBusy(true)
    setError(null)
    setMsg(null)
    try {
      const refreshed = await garantirLinkFrete(venda)
      setSelecionada(refreshed)
      setMsg(
        refreshed.checkout?.frete_url
          ? `Link frete do cliente pronto (copiado): ${refreshed.checkout.frete_url}`
          : 'Link frete gerado.',
      )
      await refresh()
    } catch (err) {
      setError(err instanceof Error ? err.message : 'Falha ao gerar link frete')
    } finally {
      setBusy(false)
    }
  }

  async function emitirCobranca(venda: Venda) {
    setBusy(true)
    setError(null)
    setMsg(null)
    try {
      const res = await api<{ url: string }>(`/api/v1/vendas/${venda.id}/checkout/cobranca`, {
        method: 'POST',
      })
      const refreshed = await api<Venda>(`/api/v1/vendas/${venda.id}`)
      setSelecionada(refreshed)
      setMsg(`API Cobrança (Boleto com Pix): ${res.url}`)
      await navigator.clipboard.writeText(res.url).catch(() => undefined)
    } catch (err) {
      setError(err instanceof Error ? err.message : 'Falha ao emitir cobrança')
    } finally {
      setBusy(false)
    }
  }

  async function sincronizarPagamento(venda: Venda) {
    setBusy(true)
    setError(null)
    setMsg(null)
    try {
      await api(`/api/v1/vendas/${venda.id}/checkout/sincronizar-pagamento`, { method: 'POST' })
      const refreshed = await api<Venda>(`/api/v1/vendas/${venda.id}`)
      setSelecionada(refreshed)
      setMsg(
        refreshed.cobranca?.status === 'PAGA'
          ? 'Pagamento confirmado — Confirmar venda liberado.'
          : `Cobrança: ${refreshed.cobranca?.status || '—'}`,
      )
    } catch (err) {
      setError(err instanceof Error ? err.message : 'Falha ao sincronizar')
    } finally {
      setBusy(false)
    }
  }

  async function dispensarCobranca(venda: Venda) {
    const ok = await pedirConfirmacao({
      titulo: 'Seguir sem cobrança',
      mensagem: `Seguir ${venda.codigo} sem cobrança? A venda fica dispensada de Pix/boleto para confirmar e faturar.`,
    })
    if (!ok) return
    setBusy(true)
    setError(null)
    setMsg(null)
    try {
      await api(`/api/v1/vendas/${venda.id}/checkout/dispensar`, { method: 'POST' })
      const refreshed = await api<Venda>(`/api/v1/vendas/${venda.id}`)
      setSelecionada(refreshed)
      setMsg(
        refreshed.checkout?.pode_confirmar
          ? 'Cobrança dispensada — Confirmar venda liberado (faturar/NF em seguida).'
          : 'Cobrança dispensada. Feche o frete (Terceiros) para Confirmar.',
      )
      await refresh()
    } catch (err) {
      setError(err instanceof Error ? err.message : 'Falha ao dispensar cobrança')
    } finally {
      setBusy(false)
    }
  }

  async function definirRecebimento(venda: Venda, ids: number[]) {
    const res = await api<Venda>(`/api/v1/vendas/${venda.id}/recebimento`, {
      method: 'PUT',
      body: JSON.stringify({ movimento_ids: ids }),
    })
    setSelecionada(res)
    setEscolhendoRecebimento(false)
    setError(null)
    setMsg(ids.length > 0 ? 'Recebimento do extrato reservado para esta venda.' : 'Recebimento removido desta venda.')
    await refresh()
  }

  async function removerRecebimento(venda: Venda) {
    const ok = await pedirConfirmacao({
      titulo: 'Remover recebimento',
      mensagem: `Remover o recebimento reservado de ${venda.codigo}? A venda deixa de usar este lançamento do extrato.`,
      tom: 'danger',
    })
    if (!ok) return
    setBusy(true)
    try {
      await definirRecebimento(venda, [])
    } catch (err) {
      setError(err instanceof Error ? err.message : 'Falha ao remover o recebimento')
    } finally {
      setBusy(false)
    }
  }

  async function cancelar(id: number) {
    const venda = selecionada?.id === id ? selecionada : lista.find((v) => v.id === id)
    const ok = await pedirConfirmacao({
      titulo: 'Cancelar venda',
      mensagem: `Cancelar ${venda?.codigo || 'esta venda'}? Os rolos reservados voltam a ficar disponíveis.`,
      tom: 'danger',
    })
    if (!ok) return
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
    const venda = selecionada?.id === id ? selecionada : lista.find((v) => v.id === id)
    const ok = await pedirConfirmacao({
      titulo: 'Confirmar faturamento',
      mensagem: `Confirmar faturamento de ${venda?.codigo || 'esta venda'}? Gera o faturamento e os títulos para emitir a NF-e.`,
    })
    if (!ok) return
    setBusy(true)
    setError(null)
    setMsg(null)
    try {
      const res = await api<FatOut>(`/api/v1/vendas/${id}/faturar`, {
        method: 'POST',
        body: JSON.stringify({ parcelas: 1, dias_primeira: 0 }),
      })
      setUltimoFat({ ...res, vendaId: id })
      const recebida = selecionada?.id === id && (selecionada.recebimentos?.length ?? 0) > 0
      setMsg(
        `${res.codigo} faturado${recebida ? ' e vinculado ao extrato' : ''} · NF ${res.dfs?.status ?? '—'}. Emita a NF-e em Emitir NF.`,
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

  const clienteSelecionado = selecionada ? (clientes.find((c) => c.id === selecionada.parceiro_id) ?? null) : null
  const fatDaVenda = ultimoFat && ultimoFat.vendaId === selecionada?.id ? ultimoFat : null
  const nfAutorizada = selecionada?.dfs_status === 'AUTORIZADO'
  const recebidos = selecionada?.recebimentos ?? []
  const recebimentoDiverge =
    recebidos.length > 0 && Math.round(somaLiquida(recebidos) * 100) !== Math.round(Number(selecionada?.total ?? 0) * 100)
  const freteForm =
    tipoEntrega !== 'TERCEIROS' ? 0 : freteModo === 'MANUAL' ? numeroForm(freteManualValor) : numeroForm(freteEscolhido?.preco)
  const totalForm =
    itens.filter((it) => it.produto_id).reduce((acc, it) => acc + Math.round(resumoLinha(it).total * 100) / 100, 0) + freteForm
  const totalVendaForm = totalCombinado.trim() === '' ? totalForm : (parseReais(totalCombinado) ?? totalForm)
  const ajusteForm = ajusteDe(totalForm, totalVendaForm)
  const podeAjustarRascunho =
    selecionada?.status === 'RASCUNHO' && !['PENDENTE', 'PAGA'].includes(selecionada.cobranca?.status ?? '')

  useEffect(() => {
    if (!selecionada) {
      setTotalRascunho('')
      return
    }
    setTotalRascunho(Number(selecionada.total).toFixed(2).replace('.', ','))
  }, [selecionada?.id, selecionada?.total])

  return (
    <div className="page desk-page">
      <header className="page-header">
        <div className="page-header-text">
          <h1>Vendas</h1>
          <p className="page-header-desc">
            Vender do estoque. Baixa só com NF autorizada.
          </p>
        </div>
        {integracoes && (
          <div className="page-header-actions" style={{ display: 'flex', gap: '0.5rem', flexWrap: 'wrap', alignItems: 'center' }}>
            {(() => {
              const sf = pillIntegracao(integracoes.superfrete, 'sandbox')
              const cb = pillIntegracao(
                integracoes.cobranca ?? {
                  driver: integracoes.driver || 'fake',
                  implantado: Boolean(integracoes.implantado),
                  configurado: Boolean(integracoes.configurado),
                },
                'fake',
              )
              return (
                <>
                  <span className="muted tiny">SuperFrete</span>
                  <StatusPill status={sf.status} tone={sf.tone} />
                  <span className="muted tiny">Cobrança</span>
                  <StatusPill status={cb.status} tone={cb.tone} />
                  <Link className="btn secondary" to="/integracoes">
                    Setup
                  </Link>
                </>
              )
            })()}
          </div>
        )}
      </header>

      {error && <p className="err">{error}</p>}
      {msg && <p className="ok">{msg}</p>}

      <CadastroTabs
        tabs={['Lista', 'Venda', 'Simular frete', 'Nova venda (rascunho)']}
        active={vista}
        onChange={setVista}
        counts={{ Lista: listaResumo?.qtd ?? lista.length }}
      />

      {vista === 'Lista' ? (
      <section className="panel vendas-lista-panel desk-lista">
        <div className="vendas-lista-head">
          <h2>Lista</h2>
          {lista.length > 0 && (
            <p className="muted vendas-lista-meta">
              {listaMeta ? `${listaMeta.total} no servidor · ` : ''}
              {lista.length} carregada(s) · página {Math.min(listaPage, listaTotalPages)} de{' '}
              {listaTotalPages}
              {listTruncated(listaMeta, lista.length) ? ' · há mais no servidor' : ''}
            </p>
          )}
        </div>
        {(listaResumo?.total_geral ?? 0) > 0 ? (
          <>
            <div className="fin-filtros">
              <label className="fin-filtro-status">
                Status
                <select value={filtroStatus} onChange={(e) => setFiltroStatus(e.target.value)}>
                  <option value="">Todas</option>
                  <option value="RASCUNHO">Rascunho</option>
                  <option value="CONFIRMADA">Confirmada</option>
                  <option value="FATURADA_NF_PENDENTE">Faturada · NF pendente</option>
                  <option value="FATURADA_NF_OK">Faturada · NF ok</option>
                  <option value="FATURADA_NF_REJEITADA">Faturada · NF rejeitada</option>
                  <option value="FATURADA_NF_CANCELADA">Faturada · NF cancelada</option>
                  <option value="FATURADA_NF_ERRO">Faturada · NF com erro</option>
                  <option value="CANCELADA">Cancelada</option>
                </select>
              </label>
              <label>
                Cobrança
                <select value={filtroCobranca} onChange={(e) => setFiltroCobranca(e.target.value)}>
                  <option value="">Todas</option>
                  <option value="PENDENTE">Pendente</option>
                  <option value="PAGA">Paga</option>
                  <option value="DISPENSADA">Dispensada</option>
                  <option value="NENHUMA">Nenhuma</option>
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
                  placeholder="Código ou cliente"
                  autoComplete="off"
                />
              </label>
              <button
                type="button"
                className="nf-icon-btn"
                title="Limpar filtros"
                aria-label="Limpar filtros"
                onClick={() => {
                  setBusca(FILTROS_VAZIOS.q)
                  setBuscaAplicada(FILTROS_VAZIOS.q)
                  setFiltroDe(FILTROS_VAZIOS.de)
                  setFiltroAte(FILTROS_VAZIOS.ate)
                  setFiltroStatus(FILTROS_VAZIOS.status)
                  setFiltroCobranca(FILTROS_VAZIOS.cobranca)
                }}
              >
                <IconLimpar />
              </button>
            </div>
            {listaResumo ? (
              <div className="fin-kpis fin-kpis-5">
                <div>
                  <span>Vendas</span>
                  <strong>{listaResumo.qtd}</strong>
                </div>
                <div>
                  <span>Em aberto</span>
                  <strong>{listaResumo.em_aberto}</strong>
                </div>
                <div>
                  <span>NF pendente</span>
                  <strong>{listaResumo.nf_pendente}</strong>
                </div>
                <div>
                  <span>Total</span>
                  <strong>{reais(Number(listaResumo.total))}</strong>
                </div>
                <div>
                  <span>Cancelado</span>
                  <strong>{reais(Number(listaResumo.total_cancelado))}</strong>
                </div>
              </div>
            ) : null}
          </>
        ) : null}
        {lista.length === 0 ? (
          <p className="muted">
            {filtrosAtivos(filtrosLista) || (listaResumo?.total_geral ?? 0) > 0 ? (
              'Nenhuma venda neste filtro.'
            ) : (
              <>
                Nenhuma venda. Precisa de <Link to="/clientes">cliente apto</Link> e{' '}
                <Link to="/estoque">saldo</Link>.
              </>
            )}
          </p>
        ) : (
          <>
            <div className="vendas-lista-scroll">
              <table className="itens vendas-lista-table">
                <thead>
                  <tr>
                    <th>
                      <button type="button" className="vendas-th-btn" onClick={() => toggleListaSort('codigo')}>
                        Código{sortMark('codigo')}
                      </button>
                    </th>
                    <th>
                      <button
                        type="button"
                        className="vendas-th-btn"
                        onClick={() => toggleListaSort('created_at')}
                      >
                        Data{sortMark('created_at')}
                      </button>
                    </th>
                    <th>
                      <button type="button" className="vendas-th-btn" onClick={() => toggleListaSort('status')}>
                        Status{sortMark('status')}
                      </button>
                    </th>
                    <th>
                      <button type="button" className="vendas-th-btn" onClick={() => toggleListaSort('cliente')}>
                        Cliente{sortMark('cliente')}
                      </button>
                    </th>
                    <th className="num">
                      <button type="button" className="vendas-th-btn" onClick={() => toggleListaSort('total')}>
                        Total{sortMark('total')}
                      </button>
                    </th>
                    <th className="num">
                      <button type="button" className="vendas-th-btn" onClick={() => toggleListaSort('n_rolos')}>
                        Rolos{sortMark('n_rolos')}
                      </button>
                    </th>
                    <th className="num">
                      <button type="button" className="vendas-th-btn" onClick={() => toggleListaSort('n_caixas')}>
                        Caixas{sortMark('n_caixas')}
                      </button>
                    </th>
                    <th>
                      <button
                        type="button"
                        className="vendas-th-btn"
                        onClick={() => toggleListaSort('tipo_entrega')}
                      >
                        Entrega{sortMark('tipo_entrega')}
                      </button>
                    </th>
                  </tr>
                </thead>
                <tbody>
                  {listaPagina.map((v) => (
                    <tr
                      key={v.id}
                      className={selecionada?.id === v.id ? 'is-selected' : undefined}
                      onClick={() => abrirVenda(v)}
                    >
                      <td className="mono">
                        <button
                          type="button"
                          className="linkish"
                          onClick={(e) => {
                            e.stopPropagation()
                            abrirVenda(v)
                          }}
                        >
                          {v.codigo}
                        </button>
                      </td>
                      <td className="mono vendas-cell-data" title={formatDataVendaTitle(v.created_at)}>
                        {formatDataVenda(v.created_at)}
                      </td>
                      <td>
                        <span
                          className="pill"
                          data-tone={statusTone(v)}
                          title={
                            v.status === 'FATURADA' && v.dfs_status !== 'AUTORIZADO'
                              ? 'Faturamento comercial ok — emita a NF-e em Emitir NF'
                              : undefined
                          }
                        >
                          {statusListaLabel(v)}
                        </span>
                      </td>
                      <td className="vendas-cell-clip" title={v.cliente?.nome || undefined}>
                        {v.cliente?.nome || '—'}
                      </td>
                      <td className="num mono">R$ {v.total}</td>
                      <td className="num">{v.n_rolos ? v.n_rolos : '—'}</td>
                      <td className="num">{v.n_caixas ? v.n_caixas : '—'}</td>
                      <td>{entregaLabel(v.tipo_entrega)}</td>
                    </tr>
                  ))}
                </tbody>
              </table>
            </div>
            <div className="vendas-lista-pager">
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
      ) : null}

      {vista === 'Simular frete' ? (
        <SimularFretePanel
          clientes={clientes}
          superfreteImplantado={Boolean(integracoes?.superfrete?.implantado)}
          onNovaVenda={() => setVista('Nova venda (rascunho)')}
        />
      ) : null}

      {vista === 'Nova venda (rascunho)' ? (
      <form className="panel vendas-nova-form desk-ficha" onSubmit={criar}>
        <div className="desk-ficha-scroll">
        <h2>Nova venda (rascunho)</h2>

        {recebimentoOrigem ? (
          <div className="vinc-recebido" role="status">
            <p>
              <strong>Recebimento do extrato: {reais(Number(recebimentoOrigem.valor))}</strong> · {diaBr(recebimentoOrigem.data)} ·{' '}
              {recebimentoOrigem.conta || 'Banco'}
            </p>
            <p className="muted">{recebimentoOrigem.descricao}</p>
            <p>
              Total desta venda: {reais(totalVendaForm)}
              {Math.round(totalVendaForm * 100) === Math.round(Number(recebimentoOrigem.valor) * 100)
                ? ' · valores fecham'
                : ` · diferença de ${reais(Math.abs(Number(recebimentoOrigem.valor) - totalVendaForm))}`}
            </p>
            <button type="button" className="btn secondary" disabled={busy} onClick={limparRecebimentoOrigem}>
              Não usar este recebimento
            </button>
          </div>
        ) : null}

        <div className="vendas-section">
          <h3 className="vendas-section-title">Cliente</h3>
          <ClienteCombobox
            clientes={clientes}
            value={parceiroId}
            onChange={(v) => {
              if (v !== parceiroId) {
                setEscolhaEntrega(null)
                setFreteOpcoes([])
                setFreteEscolhido(null)
              }
              setParceiroId(v)
            }}
            required
            disabled={busy}
          />
        </div>

        <div className="vendas-section">
          <h3 className="vendas-section-title">Itens</h3>
          {itens.map((it, i) => {
            const volsSku = volumesDisp.filter((v) =>
              volumeDoModelo(v, it.produto_id, it.modelo_id),
            )
            const modeloCabecalho =
              it.modelo_id === null
                ? null
                : it.modelo_id === ''
                  ? null
                  : volsSku[0]?.modelo_nome ||
                    opcoesSku.find(
                      (s) =>
                        s.produto_id === Number(it.produto_id) &&
                        (s.modelo_id ?? null) === it.modelo_id,
                    )?.modelo_nome ||
                    null
            const selectValue =
              it.produto_id === ''
                ? ''
                : chaveSkuModelo(
                    Number(it.produto_id),
                    typeof it.modelo_id === 'number' ? it.modelo_id : null,
                  )
            const somaRolos = it.volume_ids.reduce((acc, id) => {
              const v = volumesDisp.find((x) => x.id === id)
              return acc + Number(v?.qtde || 0)
            }, 0)
            const linha = resumoLinha(it)
            return (
              <div key={i} className="vendas-item-block">
                <div className="vendas-item-row">
                  <label className="vendas-field-sku">
                    SKU
                    <select
                      required
                      value={selectValue}
                      onChange={(e) => {
                        const raw = e.target.value
                        if (!raw) {
                          setItem(i, {
                            produto_id: '',
                            modelo_id: null,
                            volume_ids: [],
                            qtde: '1',
                          })
                          return
                        }
                        const opt = opcoesSku.find(
                          (s) => chaveSkuModelo(s.produto_id, s.modelo_id ?? null) === raw,
                        )
                        setItem(i, {
                          produto_id: opt ? String(opt.produto_id) : '',
                          modelo_id: opt ? (opt.modelo_id ?? '') : null,
                          volume_ids: [],
                          qtde: '1',
                        })
                      }}
                    >
                      <option value="">Selecione…</option>
                      {opcoesSku.map((s) => {
                        const key = chaveSkuModelo(s.produto_id, s.modelo_id ?? null)
                        return (
                          <option key={key} value={key}>
                            {rotuloSkuSaldo(s)}
                          </option>
                        )
                      })}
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
                  <div className="vendas-item-acoes">
                    <AcaoIcone
                      label={itens.length <= 1 ? 'A venda precisa de ao menos um item' : 'Remover item'}
                      tone="danger"
                      disabled={busy || itens.length <= 1}
                      onClick={() => removerItem(i)}
                    >
                      <IconRemover />
                    </AcaoIcone>
                  </div>
                </div>

                {it.modo === 'ETIQUETAS' ? (
                  <label className="vendas-field-qtde">
                    Qtde etiquetas
                    <input
                      required
                      value={it.qtde}
                      onChange={(e) => setItem(i, { qtde: e.target.value })}
                    />
                  </label>
                ) : (
                  <div className="vendas-picking">
                    <p className="muted vendas-picking-lead">
                      Marque os rolos
                      {it.volume_ids.length > 0
                        ? ` · ${it.volume_ids.length} rolo(s) · ${somaRolos} etiquetas`
                        : ''}
                      {modeloCabecalho ? ` · ${modeloCabecalho}` : ''}
                    </p>
                    {volsSku.length === 0 ? (
                      <p className="muted">
                        Sem rolos disponíveis neste SKU
                        {modeloCabecalho ? ` / ${modeloCabecalho}` : ''} — use modo etiquetas ou{' '}
                        <Link to="/entradas">receba NF com composição</Link>.
                      </p>
                    ) : (
                      <ul className="list-rolos-pick">
                        {volsSku.map((v) => {
                          const checked = it.volume_ids.includes(v.id)
                          return (
                            <li key={v.id}>
                              <label title={v.observacao || undefined}>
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
                                <span className="muted">
                                  {formatarQtde(v.qtde)} etq
                                  {v.modelo_nome ? ` · ${v.modelo_nome}` : ''}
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
                {it.produto_id && linha.qtde > 0 ? (
                  <p className="muted vendas-item-total">
                    {formatarQtde(linha.qtde)} etiquetas × R${' '}
                    {linha.preco.toLocaleString('pt-BR', { minimumFractionDigits: 2, maximumFractionDigits: 6 })} ={' '}
                    <strong>{reais(linha.total)}</strong>
                  </p>
                ) : null}
                {it.produto_id && linha.alerta ? (
                  <p className="warn-text vendas-item-total" role="status">
                    Preço por etiqueta muito acima do custo médio. Confira se não foi digitado o preço do rolo.
                  </p>
                ) : null}
              </div>
            )
          })}

          <button
            type="button"
            className="btn secondary"
            onClick={() =>
              setItens((p) => [
                ...p,
                {
                  produto_id: '',
                  modelo_id: null,
                  qtde: '1',
                  preco_unitario: '0',
                  modo: 'ROLOS',
                  volume_ids: [],
                },
              ])
            }
          >
            + item
          </button>
        </div>

        <div className="vendas-section">
          <h3 className="vendas-section-title">Embalagem e entrega</h3>
          <div className="vendas-embalagem-row">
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
            <label>
              Entrega
              <select
                value={tipoEntrega}
                onChange={(e) => {
                  const v = e.target.value as TipoEntrega
                  setTipoEntrega(v)
                  if (v !== 'TERCEIROS') {
                    resetFreteForm()
                    setFreteModo('SUPERFRETE')
                  }
                }}
              >
                <option value="RETIRAR">Retirar</option>
                <option value="PROPRIA">Própria</option>
                <option value="TERCEIROS">Terceiros</option>
              </select>
            </label>
          </div>

          {tipoEntrega !== 'RETIRAR' && clienteForm && (
            <EscolherEntrega
              cliente={clienteForm}
              valor={entregaForm?.id ?? null}
              disabled={busy}
              onChange={escolherEntrega}
              onNovo={podeCadastrarEndereco ? () => setNovoEndereco({ cliente: clienteForm }) : undefined}
            />
          )}

          {tipoEntrega === 'TERCEIROS' && (
            <div className="vendas-frete-box">
              <div className="vendas-frete-head">
                <div className="vendas-frete-head-text">
                  <h3 className="vendas-frete-title">Frete (Terceiros)</h3>
                  <p className="muted vendas-frete-hint">
                    Cotação SuperFrete ou valor/transportador manual. Impacta total e NF neste modo.
                    {!integracoes?.superfrete?.implantado ? (
                      <>
                        {' '}
                        <Link to="/integracoes">Integrações</Link>: setup ainda não marcado como
                        implantado.
                      </>
                    ) : null}
                  </p>
                </div>
                {integracoes?.superfrete && (
                  <StatusPill
                    status={pillIntegracao(integracoes.superfrete, 'sandbox').status}
                    tone={pillIntegracao(integracoes.superfrete, 'sandbox').tone}
                  />
                )}
              </div>

              <div
                className="vendas-frete-modo"
                role="radiogroup"
                aria-label="Como informar o frete"
              >
                <button
                  type="button"
                  role="radio"
                  aria-checked={freteModo === 'SUPERFRETE'}
                  className={`vendas-frete-modo-btn${freteModo === 'SUPERFRETE' ? ' is-active' : ''}`}
                  onClick={() => {
                    setFreteModo('SUPERFRETE')
                    setFreteManualValor('')
                    setFreteTransportadorId('')
                    setNovoTransportador(false)
                  }}
                >
                  Cotar SuperFrete
                </button>
                <button
                  type="button"
                  role="radio"
                  aria-checked={freteModo === 'MANUAL'}
                  className={`vendas-frete-modo-btn${freteModo === 'MANUAL' ? ' is-active' : ''}`}
                  onClick={() => {
                    setFreteModo('MANUAL')
                    setFreteOpcoes([])
                    setFreteEscolhido(null)
                  }}
                >
                  Informar manual
                </button>
              </div>

              {freteModo === 'SUPERFRETE' && (
                <div className="vendas-frete-superfrete">
                  <p className="muted vendas-frete-hint">
                    Cubagem por rolo (padrão 15×15×15 cm · 1 kg). Altere só se esta venda precisar —
                    não muda o default do sistema.
                  </p>
                  <div className="vendas-frete-cubagem" aria-label="Cubagem do rolo para cotação">
                    <label>
                      Altura (cm)
                      <input
                        inputMode="decimal"
                        value={roloAlturaCm}
                        onChange={(e) => setRoloAlturaCm(e.target.value)}
                      />
                    </label>
                    <label>
                      Largura (cm)
                      <input
                        inputMode="decimal"
                        value={roloLarguraCm}
                        onChange={(e) => setRoloLarguraCm(e.target.value)}
                      />
                    </label>
                    <label>
                      Comp. (cm)
                      <input
                        inputMode="decimal"
                        value={roloComprimentoCm}
                        onChange={(e) => setRoloComprimentoCm(e.target.value)}
                      />
                    </label>
                    <label>
                      Peso (kg)
                      <input
                        inputMode="decimal"
                        value={roloPesoKg}
                        onChange={(e) => setRoloPesoKg(e.target.value)}
                      />
                    </label>
                  </div>
                  <div className="vendas-frete-actions">
                    <button
                      type="button"
                      className="btn secondary"
                      disabled={busy || !parceiroId}
                      onClick={() => cotarFrete()}
                    >
                      {busy ? 'Cotando…' : 'Cotar frete'}
                    </button>
                  </div>
                  {freteOpcoes.length > 0 && (
                    <ul className="checkout-frete-list vendas-frete-opcoes">
                      {freteOpcoes.map((op) => {
                        const selected = freteEscolhido?.servico_id === op.servico_id
                        const destaque = destaqueFreteOpcao(op, freteOpcoes)
                        const badge = rotuloDestaqueFrete(destaque)
                        const prazoLabel =
                          op.prazo_dias != null
                            ? `${op.prazo_dias} dia${op.prazo_dias === 1 ? '' : 's'} úteis`
                            : 'Prazo a confirmar'
                        return (
                          <li key={op.servico_id}>
                            <button
                              type="button"
                              className={`checkout-frete-card${destaque ? ` is-${destaque}` : ''}${
                                selected ? ' is-selected' : ''
                              }`}
                              aria-pressed={selected}
                              disabled={busy}
                              onClick={() => setFreteEscolhido(op)}
                            >
                              <div className="checkout-frete-card-top">
                                <span className="checkout-frete-carrier">
                                  {op.transportadora || 'Transportadora'}
                                </span>
                                {badge ? (
                                  <span
                                    className={`checkout-frete-badge checkout-frete-badge--${destaque}`}
                                  >
                                    {badge}
                                  </span>
                                ) : null}
                              </div>
                              <span className="checkout-frete-service">
                                {op.servico_nome || `Serviço ${op.servico_id}`}
                              </span>
                              <div className="checkout-frete-meta">
                                <span className="checkout-frete-price">R$ {op.preco}</span>
                                <span className="checkout-frete-prazo">{prazoLabel}</span>
                              </div>
                              <span className="checkout-frete-cta">
                                {selected ? 'Selecionado' : 'Selecionar este frete'}
                              </span>
                            </button>
                          </li>
                        )
                      })}
                    </ul>
                  )}
                  {freteEscolhido ? (
                    <div className="checkout-frete-escolhido" role="status">
                      <p className="checkout-frete-escolhido-label">Frete selecionado</p>
                      <p className="checkout-frete-escolhido-body">
                        <strong>
                          {freteEscolhido.transportadora
                            ? `${freteEscolhido.transportadora} · `
                            : ''}
                          {freteEscolhido.servico_nome}
                        </strong>
                        <span className="checkout-frete-escolhido-valor">
                          {' '}
                          · R$ {freteEscolhido.preco}
                          {freteEscolhido.prazo_dias != null
                            ? ` · ${freteEscolhido.prazo_dias} dia(s)`
                            : ''}
                        </span>
                      </p>
                    </div>
                  ) : null}
                  {freteOpcoes.length > 0 && !freteEscolhido ? (
                    <p className="muted vendas-frete-hint">
                      Selecione uma opção ou, após salvar o rascunho, gere o link para o cliente
                      escolher.
                    </p>
                  ) : null}
                </div>
              )}

              {freteModo === 'MANUAL' && (
                <div className="vendas-frete-manual">
                  <p className="muted vendas-frete-hint">
                    Sem cotação e sem etiqueta SuperFrete. O transportador entra no XML/DANFE.
                  </p>
                  <div className="vendas-embalagem-row">
                    <label>
                      Valor do frete (R$)
                      <input
                        value={freteManualValor}
                        inputMode="decimal"
                        placeholder="0,00"
                        onChange={(e) => setFreteManualValor(e.target.value)}
                      />
                    </label>
                    {!novoTransportador ? (
                      <label>
                        Transportador (CNPJ)
                        <select
                          value={freteTransportadorId}
                          onChange={(e) => setFreteTransportadorId(e.target.value)}
                        >
                          <option value="">
                            {fornecedores.length === 0
                              ? 'Nenhum CNPJ — cadastre abaixo…'
                              : 'Selecione…'}
                          </option>
                          {fornecedores.map((f) => (
                            <option key={f.id} value={String(f.id)}>
                              {f.nome} · {f.documento}
                            </option>
                          ))}
                        </select>
                      </label>
                    ) : (
                      <>
                        <label>
                          CNPJ
                          <input
                            value={novoTranspDoc}
                            placeholder="00.000.000/0000-00"
                            onChange={(e) => setNovoTranspDoc(e.target.value)}
                          />
                        </label>
                        <label>
                          Razão social
                          <input
                            value={novoTranspNome}
                            placeholder="Transportadora Ltda"
                            onChange={(e) => setNovoTranspNome(e.target.value)}
                          />
                        </label>
                      </>
                    )}
                  </div>
                  <div className="row" style={{ gap: '0.5rem', flexWrap: 'wrap', marginTop: '0.5rem' }}>
                    {!novoTransportador ? (
                      <button
                        type="button"
                        className="btn secondary"
                        disabled={busy}
                        onClick={() => {
                          setNovoTransportador(true)
                          setFreteTransportadorId('')
                          setNovoTranspDoc('')
                          setNovoTranspNome('')
                        }}
                      >
                        Cadastrar novo transportador
                      </button>
                    ) : (
                      <>
                        <button
                          type="button"
                          className="btn secondary"
                          disabled={busy || digitsOnly(novoTranspDoc).length !== 14}
                          onClick={() => void buscarCnpjTransportador()}
                        >
                          Buscar CNPJ
                        </button>
                        <button
                          type="button"
                          className="btn"
                          disabled={
                            busy ||
                            digitsOnly(novoTranspDoc).length !== 14 ||
                            !novoTranspNome.trim()
                          }
                          onClick={() => void cadastrarTransportadorAgora()}
                        >
                          Cadastrar e selecionar
                        </button>
                        <button
                          type="button"
                          className="btn secondary"
                          disabled={busy}
                          onClick={() => {
                            setNovoTransportador(false)
                            setNovoTranspDoc('')
                            setNovoTranspNome('')
                          }}
                        >
                          Cancelar
                        </button>
                      </>
                    )}
                  </div>
                  {freteManualValor &&
                    Number(String(freteManualValor).replace(',', '.')) > 0 &&
                    freteTransportadorId &&
                    !novoTransportador && (
                      <div className="checkout-frete-escolhido" role="status">
                        <p className="checkout-frete-escolhido-label">Frete manual</p>
                        <p className="checkout-frete-escolhido-body">
                          <strong>
                            {fornecedores.find((f) => String(f.id) === freteTransportadorId)?.nome ||
                              'Transportador'}
                          </strong>
                          <span className="checkout-frete-escolhido-valor">
                            {' '}
                            · R${' '}
                            {Number(String(freteManualValor).replace(',', '.')).toFixed(2)}
                          </span>
                        </p>
                      </div>
                    )}
                  {novoTransportador && (
                    <p className="muted vendas-frete-hint">
                      Preencha CNPJ e razão · Buscar CNPJ (opcional) · Cadastrar e selecionar.
                    </p>
                  )}
                </div>
              )}
            </div>
          )}
        </div>

        <div className="vendas-section vendas-actions">
          {(resumoForm.rolos > 0 || resumoForm.etiquetas > 0) && (
            <p className="ok" style={{ margin: 0 }}>
              Resumo: {resumoForm.rolos > 0 ? `${resumoForm.rolos} rolo(s) · ` : ''}
              {resumoForm.etiquetas} etiquetas
              {resumoForm.rolos > 0
                ? ` · ${nCaixas !== '' ? nCaixas : resumoForm.caixasSug} caixa(s) sugerida(s)`
                : ''}
              {tipoEntrega === 'TERCEIROS' && freteModo === 'SUPERFRETE' && freteEscolhido
                ? ` · frete R$ ${freteEscolhido.preco}`
                : ''}
              {tipoEntrega === 'TERCEIROS' &&
              freteModo === 'MANUAL' &&
              Number(String(freteManualValor).replace(',', '.')) > 0
                ? ` · frete manual R$ ${Number(String(freteManualValor).replace(',', '.')).toFixed(2)}${
                    freteTransportadorId
                      ? ` · ${
                          fornecedores.find((f) => String(f.id) === freteTransportadorId)?.nome ||
                          'transportador'
                        }`
                      : ''
                  }`
                : ''}
            </p>
          )}

          <div className="vendas-ajuste">
            <p className="muted" style={{ margin: 0 }}>
              Total calculado: {reais(totalForm)}
              {ajusteForm !== 0 ? ` · ajuste ${ajusteForm > 0 ? '+' : ''}${reais(ajusteForm)}` : ''}
            </p>
            <label>
              Total da venda
              <input
                inputMode="decimal"
                value={totalCombinado}
                placeholder={totalForm.toFixed(2).replace('.', ',')}
                disabled={busy}
                onChange={(e) => setTotalCombinado(e.target.value)}
              />
            </label>
            <p className="muted" style={{ margin: 0 }}>
              Use o total combinado quando faltar ou sobrar centavo. O limite é R$ 0,99.
            </p>
          </div>

        </div>
        </div>

        <div className="desk-ficha-actions">
          <button className="btn" type="submit" disabled={busy || opcoesSku.length === 0}>
            Salvar rascunho
          </button>
          {opcoesSku.length === 0 && (
            <p className="muted">Sem saldo — confirme uma entrada antes de vender.</p>
          )}
        </div>
      </form>
      ) : null}

      {vista === 'Venda' ? (
        selecionada ? (
        <section className="panel vendas-detalhe desk-ficha">
          <div className="vendas-detalhe-head">
            <h2>
              {selecionada.codigo} · {statusListaLabel(selecionada)}
            </h2>
            <button type="button" className="btn secondary" onClick={() => setVista('Lista')}>
              Voltar à lista
            </button>
          </div>
          <p className="muted">
            {selecionada.created_at ? `${formatDataVenda(selecionada.created_at)} · ` : ''}
            {selecionada.cliente?.nome} · total R$ {selecionada.total}
            {Number(selecionada.ajuste || 0) !== 0
              ? ` · ajuste ${Number(selecionada.ajuste) > 0 ? '+' : ''}${Number(selecionada.ajuste).toFixed(2)}`
              : ''}
            {selecionada.tipo_entrega ? ` · entrega ${selecionada.tipo_entrega}` : ''}
            {freteTerceirosFechado(selecionada)
              ? ` · frete R$ ${selecionada.frete?.valor}${
                  selecionada.frete?.origem === 'MANUAL'
                    ? ` (manual${
                        selecionada.frete.transportadora
                          ? ` · ${selecionada.frete.transportadora}`
                          : ''
                      }${
                        selecionada.frete.transportador_cnpj
                          ? ` · CNPJ ${selecionada.frete.transportador_cnpj}`
                          : ''
                      })`
                    : selecionada.frete?.servico_nome
                      ? ` · ${selecionada.frete.servico_nome}`
                      : ''
                }`
              : selecionada.tipo_entrega === 'TERCEIROS'
                ? ' · frete pendente'
                : ''}
            {selecionada.n_rolos ? ` · ${selecionada.n_rolos} rolo(s)` : ''}
            {selecionada.n_caixas
              ? ` · ${selecionada.n_caixas} ${selecionada.especie_volume || 'CAIXA'}(s)`
              : ''}
          </p>
          {clienteSelecionado && (selecionada.tipo_entrega ?? 'RETIRAR') !== 'RETIRAR' && (
            <div className="entrega-venda">
              {trocandoEntrega?.vendaId === selecionada.id ? (
                <>
                  <EscolherEntrega
                    cliente={clienteSelecionado}
                    valor={trocandoEntrega.id}
                    disabled={busy}
                    onChange={(id) => setTrocandoEntrega({ vendaId: selecionada.id, id })}
                    onNovo={
                      podeCadastrarEndereco
                        ? () => setNovoEndereco({ cliente: clienteSelecionado, vendaId: selecionada.id })
                        : undefined
                    }
                  />
                  <div className="row entrega-acoes">
                    <button
                      type="button"
                      className="btn"
                      disabled={busy}
                      onClick={() => void salvarEntregaRascunho(selecionada, trocandoEntrega.id)}
                    >
                      Salvar endereço
                    </button>
                    <button type="button" className="btn secondary" disabled={busy} onClick={() => setTrocandoEntrega(null)}>
                      Voltar
                    </button>
                  </div>
                </>
              ) : (
                <p className="muted">
                  Entregar em:{' '}
                  {selecionada.endereco_entrega
                    ? `${selecionada.endereco_entrega.apelido} · ${resumoEndereco(selecionada.endereco_entrega)}`
                    : 'endereço principal do cliente'}
                  {selecionada.endereco_entrega?.recebedor ? ` · recebe ${selecionada.endereco_entrega.recebedor}` : ''}
                  {selecionada.status === 'RASCUNHO' &&
                    !['PENDENTE', 'PAGA'].includes(selecionada.cobranca?.status ?? '') && (
                      <>
                        {' '}
                        <button
                          type="button"
                          className="linkish"
                          disabled={busy}
                          onClick={() => {
                            const atual = clienteSelecionado.enderecos_entrega?.find(
                              (e) => e.id === selecionada.endereco_entrega?.id,
                            )
                            setTrocandoEntrega({ vendaId: selecionada.id, id: atual?.id ?? null })
                          }}
                        >
                          Alterar
                        </button>
                      </>
                    )}
                </p>
              )}
            </div>
          )}
          <p className="muted">{selecionada.avisos?.estoque}</p>
          <table className="itens">
            <thead>
              <tr>
                <th>#</th>
                <th>SKU</th>
                <th>Etiquetas</th>
                <th>Rolos</th>
                <th>Preço / etiqueta</th>
                <th>Total</th>
              </tr>
            </thead>
            <tbody>
              {selecionada.itens.map((it) => (
                <tr key={it.n_item}>
                  <td>{it.n_item}</td>
                  <td className="mono">
                    {rotuloSkuItem(it)}
                    {it.composicao_texto ? (
                      <div className="muted">{it.composicao_texto}</div>
                    ) : null}
                  </td>
                  <td>
                    {qtdeComUnidade(it.qtde, it.unidade, true)}
                  </td>
                  <td>{it.volumes_qtde ?? it.volumes?.length ?? '—'}</td>
                  <td>{it.preco_unitario}</td>
                  <td>{it.total}</td>
                </tr>
              ))}
            </tbody>
          </table>
          {podeAjustarRascunho ? (
            <div className="vendas-ajuste">
              <label>
                Total da venda
                <input
                  inputMode="decimal"
                  value={totalRascunho}
                  placeholder={Number(selecionada.total).toFixed(2).replace('.', ',')}
                  disabled={busy}
                  onChange={(e) => setTotalRascunho(e.target.value)}
                />
              </label>
              <button
                type="button"
                className="btn secondary"
                disabled={busy}
                onClick={() => void aplicarAjusteRascunho()}
              >
                Aplicar total
              </button>
              <p className="muted" style={{ margin: 0 }}>
                Ajuste só os centavos, até R$ 0,99, antes de confirmar.
              </p>
            </div>
          ) : null}
          {selecionada.status === 'RASCUNHO' && aguardandoFreteCliente(selecionada) && (
            <div className="confirm-box">
              <h3>Frete (Terceiros)</h3>
              <p className="muted">
                Cotou e não escolheu na tela? O link abaixo é para o cliente escolher o frete.
                Depois: Pix ou “Seguir sem cobrança” → Confirmar.
              </p>
              <div className="row" style={{ marginTop: '0.75rem', flexWrap: 'wrap', gap: '0.5rem' }}>
                <button
                  type="button"
                  className="btn secondary"
                  disabled={busy}
                  onClick={() => gerarLinkFrete(selecionada)}
                >
                  {selecionada.checkout?.frete_url
                    ? 'Regenerar link cliente (frete)'
                    : 'Gerar link cliente (frete)'}
                </button>
                {selecionada.checkout?.frete_url && (
                  <button
                    type="button"
                    className="btn"
                    disabled={busy}
                    onClick={() => {
                      const url = selecionada.checkout?.frete_url
                      if (!url) return
                      void navigator.clipboard.writeText(url).catch(() => undefined)
                      window.open(url, '_blank', 'noopener,noreferrer')
                      setMsg('Link frete aberto e copiado.')
                    }}
                  >
                    Abrir / copiar link frete
                  </button>
                )}
              </div>
              {selecionada.checkout?.frete_url && (
                <p className="mono muted" style={{ marginTop: '0.5rem', wordBreak: 'break-all' }}>
                  {selecionada.checkout.frete_url}
                </p>
              )}
            </div>
          )}

          {(selecionada.status === 'RASCUNHO' || selecionada.status === 'CONFIRMADA') &&
            (selecionada.checkout?.pode_emitir_cobranca ||
              selecionada.checkout?.pode_dispensar_cobranca ||
              selecionada.cobranca?.status === 'PENDENTE' ||
              selecionada.cobranca?.status === 'PAGA' ||
              selecionada.cobranca?.status === 'DISPENSADA' ||
              selecionada.checkout?.cobranca_url) && (
            <div className="confirm-box">
              <div className="row" style={{ justifyContent: 'space-between', gap: '0.5rem', flexWrap: 'wrap' }}>
                <h3 style={{ margin: 0 }}>Cobrança</h3>
                {integracoes && (
                  <StatusPill
                    status={
                      pillIntegracao(
                        integracoes.cobranca ?? {
                          driver: integracoes.driver || 'fake',
                          implantado: Boolean(integracoes.implantado),
                          configurado: Boolean(integracoes.configurado),
                        },
                        'fake',
                      ).status
                    }
                    tone={
                      pillIntegracao(
                        integracoes.cobranca ?? {
                          driver: integracoes.driver || 'fake',
                          implantado: Boolean(integracoes.implantado),
                          configurado: Boolean(integracoes.configurado),
                        },
                        'fake',
                      ).tone
                    }
                  />
                )}
              </div>
              <p className="muted">
                {aguardandoFreteCliente(selecionada)
                  ? 'Feche o frete antes de cobrar ou dispensar.'
                  : selecionada.cobranca?.status === 'PAGA'
                    ? 'Pagamento reconhecido. Pode Confirmar venda.'
                    : recebidos.length > 0
                      ? 'Já recebido no extrato. O líquido (entrada menos devolução) precisa fechar com a venda. Ao faturar, o título nasce baixado e vinculado ao banco.'
                      : selecionada.cobranca?.status === 'DISPENSADA'
                        ? 'Cobrança dispensada — venda direta para faturar/NF.'
                        : 'Escolha: cobrar com Pix/Boleto, informar um recebimento do extrato ou seguir sem cobrança.'}
                {selecionada.cobranca?.status
                  ? ` Status: ${selecionada.cobranca.status}.`
                  : ''}
                {selecionada.cobranca?.status === 'PENDENTE' ? (
                  <>
                    {' '}
                    {COBRANCA_PRAZO_OPERADOR}
                  </>
                ) : null}
                {integracoes &&
                !(integracoes.cobranca?.implantado ?? integracoes.implantado) ? (
                  <>
                    {' '}
                    <Link to="/integracoes">Integrações</Link>: API Cobrança ainda não marcada como implantada.
                  </>
                ) : null}
              </p>
              <div className="row" style={{ marginTop: '0.75rem', flexWrap: 'wrap', gap: '0.5rem' }}>
                {selecionada.checkout?.pode_emitir_cobranca && (
                  <button
                    type="button"
                    className="btn secondary"
                    disabled={busy}
                    onClick={() => emitirCobranca(selecionada)}
                  >
                    API Cobrança (Boleto com Pix)
                  </button>
                )}
                {podeFinanceiro &&
                  !aguardandoFreteCliente(selecionada) &&
                  (selecionada.checkout?.pode_dispensar_cobranca || selecionada.cobranca?.status === 'DISPENSADA') && (
                    <button
                      type="button"
                      className="btn secondary"
                      disabled={busy}
                      onClick={() => setEscolhendoRecebimento(true)}
                    >
                      {recebidos.length > 0 ? 'Alterar recebimento' : 'Já recebido no extrato'}
                    </button>
                  )}
                {podeFinanceiro && recebidos.length > 0 && (
                  <button type="button" className="btn secondary" disabled={busy} onClick={() => void removerRecebimento(selecionada)}>
                    Remover recebimento
                  </button>
                )}
                {selecionada.checkout?.pode_dispensar_cobranca && (
                  <button
                    type="button"
                    className="btn secondary"
                    disabled={busy}
                    onClick={() => dispensarCobranca(selecionada)}
                  >
                    Seguir sem cobrança (NF)
                  </button>
                )}
                {selecionada.checkout?.cobranca_url && (
                  <a
                    className="btn secondary"
                    href={selecionada.checkout.cobranca_url}
                    target="_blank"
                    rel="noreferrer"
                  >
                    Abrir link pagamento
                  </a>
                )}
                {selecionada.cobranca?.status === 'PENDENTE' && (
                  <button
                    type="button"
                    className="btn secondary"
                    disabled={busy}
                    onClick={() => sincronizarPagamento(selecionada)}
                  >
                    Sincronizar pagamento
                  </button>
                )}
              </div>
              {recebidos.length > 0 ? (
                <div className="vinc-recebido" style={{ marginTop: '0.75rem', marginBottom: 0 }}>
                  {recebidos.map((m) => (
                    <p key={m.id}>
                      {valorAssinado(m) < 0 ? 'Devolução · ' : ''}
                      {diaBr(m.data)} · {m.conta || 'Banco'} · {m.descricao || 'Lançamento do banco'} ·{' '}
                      <strong>{reais(valorAssinado(m))}</strong>
                    </p>
                  ))}
                  {recebimentoDiverge ? (
                    <p className="warn-text" role="status">
                      Recebido líquido {reais(somaLiquida(recebidos))} e venda {reais(Number(selecionada.total))}. Altere ou remova o
                      recebimento.
                    </p>
                  ) : null}
                </div>
              ) : null}
            </div>
          )}

          {selecionada.status === 'CONFIRMADA' && (
            <div className="confirm-box">
              <h3>Faturamento</h3>
              <p className="muted">
                Venda confirmada. Confirme o faturamento para emitir a NF-e.
              </p>
            </div>
          )}

          {(selecionada.status === 'RASCUNHO' || selecionada.status === 'CONFIRMADA') && (
            <div className="vendas-detalhe-acoes">
              {selecionada.status === 'RASCUNHO' && (
                <button
                  type="button"
                  className="btn"
                  disabled={busy || selecionada.checkout?.pode_confirmar === false || recebimentoDiverge}
                  title={
                    selecionada.checkout?.pode_confirmar === false
                      ? freteTerceirosFechado(selecionada)
                        ? 'Regularize cobrança (PAGA ou “Seguir sem cobrança”)'
                        : 'Feche frete (Terceiros) e cobrança (PAGA ou dispensar)'
                      : undefined
                  }
                  onClick={() => confirmar(selecionada.id)}
                >
                  Confirmar venda
                </button>
              )}
              {selecionada.status === 'CONFIRMADA' && (
                <button
                  type="button"
                  className="btn"
                  disabled={busy || selecionada.checkout?.pode_faturar === false || recebimentoDiverge}
                  onClick={() => faturar(selecionada.id)}
                  title={
                    selecionada.checkout?.pode_faturar === false
                      ? 'Aguarde pagamento do Bolepix'
                      : undefined
                  }
                >
                  Confirmar faturamento
                </button>
              )}
              <button
                type="button"
                className="btn secondary"
                disabled={busy}
                onClick={() => cancelar(selecionada.id)}
              >
                Cancelar
              </button>
            </div>
          )}

          {selecionada.status === 'FATURADA' && (
            <div className="confirm-box">
              <h3>Faturamento</h3>
              <p className="muted">
                {fatDaVenda ? `${fatDaVenda.codigo} · ` : ''}
                {nfAutorizada
                  ? 'NF-e autorizada.'
                  : selecionada.dfs_status === 'REJEITADO'
                    ? 'NF-e rejeitada. Revise a nota em Emitir NF.'
                    : selecionada.dfs_status === 'CANCELADO'
                      ? 'NF-e cancelada. Consulte o faturamento em Emitir NF.'
                      : 'Faturamento confirmado. Próximo passo: emitir a NF-e.'}
              </p>
              {podeVerNf && (
                <div className="row" style={{ marginTop: '0.75rem', flexWrap: 'wrap', gap: '0.5rem' }}>
                  <Link className={nfAutorizada ? 'btn secondary' : 'btn'} to={`/titulos?venda=${selecionada.id}`}>
                    {nfAutorizada ? 'Ver em Emitir NF' : 'Ir para Emitir NF'}
                  </Link>
                </div>
              )}
            </div>
          )}
        </section>
        ) : (
          <section className="panel desk-lista">
            <h2>Venda</h2>
            <p className="muted">Selecione uma venda na aba Lista para ver itens, cobrança e faturamento.</p>
            <button type="button" className="btn secondary" onClick={() => setVista('Lista')}>
              Ir para a Lista
            </button>
          </section>
        )
      ) : null}
      {novoEndereco ? (
        <NovoEnderecoEntregaDialog
          clienteId={novoEndereco.cliente.id}
          uf={novoEndereco.cliente.uf ?? ''}
          onFechar={() => setNovoEndereco(null)}
          onSalvo={(e) => enderecoSalvo(novoEndereco.cliente.id, e, novoEndereco.vendaId)}
        />
      ) : null}
      {escolhendoRecebimento && selecionada ? (
        <EscolherExtrato
          titulo={`Recebimento de ${selecionada.codigo}`}
          resumo={`${selecionada.cliente?.nome ?? 'Cliente'} · ${reais(Number(selecionada.total))}. Marque a entrada e, se houve devolução, a saída. O líquido precisa fechar com a venda.`}
          url={`/api/v1/vendas/${selecionada.id}/recebimento`}
          valor={selecionada.total}
          iniciais={recebidos}
          acao="Usar este recebimento"
          liquido
          onFechar={() => setEscolhendoRecebimento(false)}
          onConfirmar={(ids) => definirRecebimento(selecionada, ids)}
        />
      ) : null}
    </div>
  )
}

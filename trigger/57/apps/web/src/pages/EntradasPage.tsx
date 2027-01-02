import { Fragment, useEffect, useMemo, useRef, useState, type FormEvent, type ReactNode } from 'react'
import { Link } from 'react-router-dom'
import { CadastroTabs } from '../components/CadastroTabs'
import { useConfirmacao } from '../components/Confirmacao'
import { ModeloCombobox, type ModeloOpt } from '../components/ModeloCombobox'
import { PageHeader } from '../components/PageHeader'
import { StatusPill } from '../components/StatusPill'
import { api } from '../lib/api'
import { listTruncated, withListQuery, type ListMeta } from '../lib/pagination'
import { ehUnidadeRolo, formatarQtde } from '../lib/unidade'

const ESTOQUE_PAGE_SIZE = 10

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

type DocResumo = {
  id: number
  codigo: string
  tipo: string
  chave?: string | null
  status: string
  origem?: string | null
  nsu?: number | null
  numero?: string | null
  serie?: string | null
  emitido_em?: string | null
  emitente_nome?: string | null
  emitente_cnpj?: string | null
  valor_total?: string | null
  warnings?: string[] | null
  created_at?: string
  tem_xml?: boolean
  resumo_an?: boolean
  itens_qtde?: number
}

type ProdutoOpt = {
  id: number
  codigo: string
  descricao: string
  ncm?: string | null
  modelo_id?: number | null
  unidade_interna?: string | null
}

type ConferenciaItem = {
  n_item: number
  c_prod?: string | null
  x_prod?: string | null
  ncm?: string | null
  estoqueavel_sugerido?: boolean
  de_para?: {
    produto_id: number
    produto_codigo: string
    produto_descricao: string
    modelo_id?: number | null
    modelo_codigo?: string | null
    modelo_nome?: string | null
  } | null
  candidatos?: ProdutoOpt[]
  preparado?: {
    produto_id?: number
    produto_codigo?: string
    modelo_id?: number | null
    modelo_codigo?: string | null
    modelo_nome?: string | null
  } | null
  produto_sugerido_id?: number | null
  modelo_sugerido_id?: number | null
  modelo_sugerido?: { id: number; codigo?: string | null; nome?: string | null } | null
  /** true = prep já definiu modelo desta linha (mesmo null) — não herdar default do SKU */
  modelo_da_preparacao?: boolean
}

type Conferencia = {
  fornecedor?: { id: number; codigo: string; nome: string; documento: string } | null
  itens: ConferenciaItem[]
  preparacao?: { estoque_lancado?: boolean } | null
}

type ComposicaoRolo = { rolos: string; etiquetas_por_rolo: string }
type QcomSignifica = 'ETIQUETAS' | 'ROLOS'

type ItemConfLocal = {
  n_item: number
  estoqueavel: boolean
  /** '' = automático (de-para existente ou criar novo) */
  produto_id: number | ''
  /** '' = sem modelo · number = existente · '__novo__' = cadastrar */
  modelo_id: number | '' | '__novo__'
  modelo_novo: string
  /** Declarar rolos com qtde variável (ADR_015) — opcional */
  declarar_rolos: boolean
  /** qCom da NF = etiquetas (6863) ou = rolos (6881) */
  qcom_significa: QcomSignifica
  composicao: ComposicaoRolo[]
}

type CaixaStatus = {
  stage: string
  sync_sefaz_habilitado: boolean
  empresa_ok?: boolean
  empresa_cnpj?: string | null
  a1_apto: boolean
  pode_sincronizar?: boolean
  sync_bloqueio?: string | null
  proximo_passo?: string
  driver?: string
  estado: {
    ult_nsu: number
    sync_status: string
    last_sync_at?: string | null
    last_error?: string | null
  }
  caixa: { na_caixa: number; origem_dfe: number; origem_upload: number }
  avisos: string[]
}

function IconDownload() {
  return (
    <svg viewBox="0 0 24 24" width="16" height="16" aria-hidden>
      <path fill="currentColor" d="M12 3v10.2l3.6-3.6L17 11l-5 5-5-5 1.4-1.4 3.6 3.6V3zM5 19h14v2H5z" />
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

function IconStatusOk() {
  return (
    <svg viewBox="0 0 24 24" width="15" height="15" aria-hidden>
      <path fill="currentColor" d="M12 2a10 10 0 1 0 0 20 10 10 0 0 0 0-20zm-1.1 14.2-3.6-3.6 1.4-1.4 2.2 2.2 4.8-4.8 1.4 1.4-6.2 6.2z" />
    </svg>
  )
}

function StatusEstoque() {
  return (
    <span className="fin-status-ico is-ok" title="No estoque" aria-label="No estoque" role="img">
      <IconStatusOk />
    </span>
  )
}

function ActionIcon({
  label,
  onClick,
  disabled,
  children,
}: {
  label: string
  onClick?: () => void
  disabled?: boolean
  children: ReactNode
}) {
  return (
    <button
      type="button"
      className="nf-icon-btn"
      title={label}
      aria-label={label}
      disabled={disabled}
      onClick={(e) => {
        e.stopPropagation()
        onClick?.()
      }}
    >
      {children}
    </button>
  )
}

function formatEmitidoEm(iso?: string | null): string {
  if (!iso) return '—'
  const d = new Date(iso)
  if (Number.isNaN(d.getTime())) {
    const m = /^(\d{4})-(\d{2})-(\d{2})/.exec(iso)
    return m ? `${m[3]}/${m[2]}/${m[1]}` : iso
  }
  return d.toLocaleDateString('pt-BR')
}

function formatEmitidoEmTitle(iso?: string | null): string | undefined {
  if (!iso) return undefined
  const d = new Date(iso)
  if (Number.isNaN(d.getTime())) return undefined
  return `Emitida em ${d.toLocaleString('pt-BR')}`
}

type EntradaListaSortKey = 'nf' | 'emissao' | 'fornecedor' | 'total' | 'origem' | 'status'

function sortValueEntrada(d: DocResumo, key: EntradaListaSortKey): string | number {
  switch (key) {
    case 'nf':
      return `${d.numero ?? ''}/${d.serie ?? ''}`
    case 'emissao': {
      if (!d.emitido_em) return 0
      const t = new Date(d.emitido_em).getTime()
      return Number.isNaN(t) ? 0 : t
    }
    case 'fornecedor':
      return d.emitente_nome || d.emitente_cnpj || ''
    case 'total':
      return Number(d.valor_total) || 0
    case 'origem':
      return `${d.origem || 'UPLOAD'}${d.resumo_an ? '|resumo' : ''}`
    case 'status':
      return d.status
  }
}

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

function rotuloProximoPasso(passo?: string): string | null {
  switch (passo) {
    case 'cadastrar_empresa':
      return 'Cadastre a empresa (CNPJ) antes de atualizar do fisco.'
    case 'certificado_a1':
      return 'Envie o certificado A1 (.pfx) com CNPJ idêntico ao da empresa.'
    case 'aguardar_cooldown':
      return 'Aguarde o cooldown do fisco (cStat 656) antes de clicar de novo.'
    case 'sync_ou_upload_xml':
      return 'Em homologação, use sync para testar; NF real: upload XML ou ambiente de produção.'
    case 'atualizar_do_fisco':
      return 'Pronto para atualizar do fisco.'
    default:
      return null
  }
}

type Preview = {
  emitente?: { nome?: string; documento?: string; ie?: string; uf?: string }
  destinatario?: { nome?: string; documento?: string }
  itens?: Array<{
    n_item: number
    c_prod: string
    x_prod: string
    ncm: string
    cfop: string
    u_com: string
    q_com: string
    v_un_com: string
    v_prod: string
    estoqueavel_sugerido?: boolean
  }>
  valor_total?: string
  estoque?: { auto: boolean; mensagem: string }
  confirmacao?: {
    itens?: Array<{
      n_item: number
      produto_codigo?: string
      modelo_id?: number | null
      modelo_nome?: string | null
      modelo_codigo?: string | null
    }>
  }
}

function sugerirComposicao(qCom: string, modo: QcomSignifica = 'ETIQUETAS'): ComposicaoRolo[] {
  const n = Number(String(qCom).replace(',', '.'))
  if (!Number.isFinite(n) || n <= 0) return [{ rolos: '1', etiquetas_por_rolo: '1000' }]
  if (modo === 'ROLOS') {
    // qCom = nº de rolos (ex.: 53) → sugerir N × 1000 etiquetas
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

/** Heurística leve: qCom pequeno + preço unitário “de rolo” → sugere ROLOS. */
function sugerirModo(qCom: string, vUnCom?: string): QcomSignifica {
  const q = Number(String(qCom).replace(',', '.'))
  const v = Number(String(vUnCom ?? '').replace(',', '.'))
  if (Number.isFinite(q) && q > 0 && q <= 500 && Number.isFinite(v) && v >= 5) return 'ROLOS'
  return 'ETIQUETAS'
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

/** Modelo por n_item: prep explícita (incl. null) vence o default do SKU/de-para. */
function resolveModeloSugestao(conf?: ConferenciaItem): number | '' {
  if (conf?.modelo_da_preparacao || (conf?.preparado && 'modelo_id' in conf.preparado)) {
    const fromPrep = conf.preparado?.modelo_id ?? conf.modelo_sugerido_id ?? null
    return fromPrep ?? ''
  }
  return conf?.modelo_sugerido_id ?? conf?.de_para?.modelo_id ?? ''
}

/**
 * Modelos a priorizar no combobox: default do SKU escolhido + modelos
 * já ligados ao mesmo produto nesta conferência (sem mudar o catálogo).
 */
function resolveModeloPriorityIds(
  conf: ItemConfLocal | undefined,
  sug: ConferenciaItem | undefined,
  produtos: ProdutoOpt[],
  conferenciaItens: ConferenciaItem[] | undefined,
): number[] {
  const ids = new Set<number>()
  const produtoId =
    conf?.produto_id !== undefined && conf.produto_id !== ''
      ? conf.produto_id
      : (sug?.produto_sugerido_id ?? sug?.de_para?.produto_id ?? null)

  if (produtoId) {
    const prod = produtos.find((p) => p.id === produtoId)
    if (prod?.modelo_id) ids.add(prod.modelo_id)
    if (sug?.de_para?.modelo_id) ids.add(sug.de_para.modelo_id)
    for (const c of conferenciaItens ?? []) {
      const sameSku =
        c.de_para?.produto_id === produtoId || c.produto_sugerido_id === produtoId
      if (!sameSku) continue
      if (c.modelo_sugerido_id) ids.add(c.modelo_sugerido_id)
      if (c.de_para?.modelo_id) ids.add(c.de_para.modelo_id)
      if (c.preparado?.modelo_id) ids.add(c.preparado.modelo_id)
    }
  }

  return Array.from(ids)
}

function buildItemConf(preview?: Preview, conferencia?: Conferencia | null): ItemConfLocal[] {
  const itens = preview?.itens ?? []
  return itens.map((it) => {
    const conf = conferencia?.itens?.find((c) => c.n_item === it.n_item)
    const sugerido = conf?.produto_sugerido_id ?? conf?.de_para?.produto_id ?? null
    const modeloSug = resolveModeloSugestao(conf)
    const modo = sugerirModo(it.q_com, it.v_un_com)
    return {
      n_item: it.n_item,
      estoqueavel: conf?.estoqueavel_sugerido ?? it.estoqueavel_sugerido ?? true,
      produto_id: sugerido ?? '',
      modelo_id: modeloSug,
      modelo_novo: '',
      declarar_rolos: false,
      qcom_significa: modo,
      composicao: sugerirComposicao(it.q_com, modo),
    }
  })
}

export function EntradasPage() {
  const pedirConfirmacao = useConfirmacao()
  const [docs, setDocs] = useState<DocResumo[]>([])
  const [docsMeta, setDocsMeta] = useState<ListMeta | null>(null)
  const [produtos, setProdutos] = useState<ProdutoOpt[]>([])
  const [modelos, setModelos] = useState<ModeloOpt[]>([])
  const [selected, setSelected] = useState<{
    documento: DocResumo & { preview?: Preview; destinatario_cnpj?: string }
    preview?: Preview
    warnings?: string[]
    conferencia?: Conferencia | null
  } | null>(null)
  const [itemConf, setItemConf] = useState<ItemConfLocal[]>([])
  const [arquivo, setArquivo] = useState<File | null>(null)
  const [caixa, setCaixa] = useState<CaixaStatus | null>(null)
  const [busy, setBusy] = useState(false)
  const [msg, setMsg] = useState<string | null>(null)
  const [error, setError] = useState<string | null>(null)
  const [ajudaFiscoAberta, setAjudaFiscoAberta] = useState(false)
  const [vista, setVista] = useState('Caixa')
  const ajudaFiscoRef = useRef<HTMLDivElement>(null)
  const [listaSort, setListaSort] = useState<{ key: EntradaListaSortKey; dir: 'asc' | 'desc' }>({
    key: 'emissao',
    dir: 'desc',
  })
  const [estoqueSort, setEstoqueSort] = useState<{ key: EntradaListaSortKey; dir: 'asc' | 'desc' }>({
    key: 'emissao',
    dir: 'desc',
  })
  const [estoquePage, setEstoquePage] = useState(1)
  const [confirmResult, setConfirmResult] = useState<{
    fornecedor?: { codigo: string; nome: string; documento: string }
    itens?: Array<{
      n_item: number
      produto_codigo: string
      produto_criado: boolean
      vinculado?: boolean
      estoqueavel: boolean
      modelo_id?: number | null
      modelo_nome?: string | null
      modelo_codigo?: string | null
      movimento?: { codigo: string; qtde: string } | null
    }>
  } | null>(null)

  async function loadList() {
    const [res, st, prods, mods] = await Promise.all([
      api<{ documentos: DocResumo[]; meta?: ListMeta }>(withListQuery('/api/v1/entradas')),
      api<CaixaStatus>('/api/v1/entradas/caixa/status'),
      api<{ produtos: ProdutoOpt[] }>('/api/v1/produtos?ativos=1').catch(() => ({ produtos: [] as ProdutoOpt[] })),
      api<{ modelos: ModeloOpt[] }>('/api/v1/modelos?ativos=1').catch(() => ({ modelos: [] as ModeloOpt[] })),
    ])
    setDocs(res.documentos)
    setDocsMeta(res.meta ?? null)
    setCaixa(st)
    setProdutos(prods.produtos)
    setModelos(mods.modelos)
  }

  useEffect(() => {
    loadList().catch((err) => setError(err instanceof Error ? err.message : 'Erro'))
  }, [])

  useEffect(() => {
    if (!ajudaFiscoAberta) return
    function onDoc(e: MouseEvent) {
      if (ajudaFiscoRef.current && !ajudaFiscoRef.current.contains(e.target as Node)) {
        setAjudaFiscoAberta(false)
      }
    }
    function onKey(e: KeyboardEvent) {
      if (e.key === 'Escape') setAjudaFiscoAberta(false)
    }
    document.addEventListener('mousedown', onDoc)
    document.addEventListener('keydown', onKey)
    return () => {
      document.removeEventListener('mousedown', onDoc)
      document.removeEventListener('keydown', onKey)
    }
  }, [ajudaFiscoAberta])

  function applySelection(
    documento: DocResumo & { preview?: Preview; destinatario_cnpj?: string },
    conferencia?: Conferencia | null,
    warnings?: string[],
  ) {
    const preview = documento.preview
    setSelected({ documento, preview, warnings: warnings ?? documento.warnings ?? [], conferencia })
    setItemConf(buildItemConf(preview, conferencia))
    setVista('Conferir')
  }

  function payloadItens(incluirVolumes = false) {
    return itemConf.map((row) => {
      const base: Record<string, unknown> = {
        n_item: row.n_item,
        estoqueavel: row.estoqueavel,
        ...(row.produto_id === '' ? {} : { produto_id: row.produto_id }),
      }
      if (row.modelo_id === '__novo__') {
        const nome = row.modelo_novo.trim()
        if (nome) base.modelo_novo = nome
      } else if (row.modelo_id !== '') {
        base.modelo_id = row.modelo_id
      }
      if (
        incluirVolumes &&
        row.estoqueavel &&
        row.declarar_rolos &&
        row.composicao.some((c) => Number(c.rolos) > 0)
      ) {
        base.qcom_significa = row.qcom_significa
        base.composicao = row.composicao
          .filter((c) => Number(c.rolos) > 0 && Number(String(c.etiquetas_por_rolo).replace(',', '.')) > 0)
          .map((c) => ({
            rolos: Number(c.rolos),
            etiquetas_por_rolo: Number(String(c.etiquetas_por_rolo).replace(',', '.')),
          }))
      }
      return base
    })
  }

  async function atualizarDfe() {
    if (caixa && caixa.pode_sincronizar === false) {
      setError(caixa.sync_bloqueio || 'Sync bloqueado — conclua o próximo passo antes.')
      return
    }
    setBusy(true)
    setError(null)
    setMsg(null)
    try {
      const res = await api<{ mensagem: string; enfileirado: boolean }>(
        '/api/v1/entradas/caixa/sync',
        { method: 'POST', body: JSON.stringify({ modo: 'delta' }) },
      )
      setMsg(res.mensagem)
      await loadList()
    } catch (err) {
      setError(apiErrorMessage(err, 'Falha ao atualizar caixa'))
      await loadList().catch(() => undefined)
    } finally {
      setBusy(false)
    }
  }

  async function upload(e: FormEvent) {
    e.preventDefault()
    if (!arquivo) {
      setError('Selecione um XML de NF-e.')
      return
    }
    setBusy(true)
    setError(null)
    setMsg(null)
    setConfirmResult(null)
    try {
      const body = new FormData()
      body.append('arquivo', arquivo)
      const res = await api<{
        documento: DocResumo & { preview?: Preview }
        preview: Preview
        warnings: string[]
        estoque: { lancado: boolean; mensagem: string }
      }>('/api/v1/entradas/upload', { method: 'POST', body })
      applySelection({ ...res.documento, preview: res.preview }, null, res.warnings)
      setArquivo(null)
      setMsg(res.estoque.mensagem)
      await loadList()
      await openDoc(res.documento.id)
    } catch (err) {
      setError(apiErrorMessage(err, 'Falha no upload'))
    } finally {
      setBusy(false)
    }
  }

  async function openDoc(id: number) {
    setBusy(true)
    setError(null)
    setConfirmResult(null)
    try {
      const res = await api<{
        documento: DocResumo & { preview?: Preview; destinatario_cnpj?: string }
        conferencia?: Conferencia
      }>(`/api/v1/entradas/${id}`)
      applySelection(res.documento, res.conferencia ?? null, res.documento.warnings ?? [])
    } catch (err) {
      setError(err instanceof Error ? err.message : 'Erro ao abrir')
    } finally {
      setBusy(false)
    }
  }

  async function buscarXmlCompleto() {
    if (!selected) return
    setBusy(true)
    setError(null)
    setMsg(null)
    try {
      const res = await api<{ mensagem: string }>(`/api/v1/entradas/${selected.documento.id}/buscar-xml`, {
        method: 'POST',
        body: JSON.stringify({}),
      })
      setMsg(res.mensagem || 'XML completo gravado — pode conferir.')
      await openDoc(selected.documento.id)
      await loadList()
    } catch (err) {
      setError(apiErrorMessage(err, 'Falha ao buscar XML'))
    } finally {
      setBusy(false)
    }
  }

  async function ignorar() {
    if (!selected) return
    const ok = await pedirConfirmacao({
      titulo: 'Sem interesse',
      mensagem: `Marcar ${selected.documento.codigo || 'esta NF'} sem interesse? Ela sai da fila e não gera estoque.`,
      tom: 'danger',
    })
    if (!ok) return
    setBusy(true)
    setError(null)
    setMsg(null)
    try {
      const res = await api<{ mensagem: string; documento: DocResumo }>(
        `/api/v1/entradas/${selected.documento.id}/ignorar`,
        { method: 'POST', body: JSON.stringify({}) },
      )
      setMsg(res.mensagem)
      setSelected(null)
      setItemConf([])
      await loadList()
    } catch (err) {
      setError(apiErrorMessage(err, 'Falha ao ignorar'))
    } finally {
      setBusy(false)
    }
  }

  async function reabrir(id: number) {
    const doc = docs.find((d) => d.id === id) || (selected?.documento.id === id ? selected.documento : null)
    const ok = await pedirConfirmacao({
      titulo: 'Reabrir na caixa',
      mensagem: `Reabrir ${doc?.codigo || 'esta NF'} na caixa? Ela volta para conferência.`,
    })
    if (!ok) return
    setBusy(true)
    setError(null)
    setMsg(null)
    try {
      const res = await api<{ mensagem: string }>(`/api/v1/entradas/${id}/reabrir`, {
        method: 'POST',
        body: JSON.stringify({}),
      })
      setMsg(res.mensagem)
      await loadList()
      await openDoc(id)
    } catch (err) {
      setError(apiErrorMessage(err, 'Falha ao reabrir'))
    } finally {
      setBusy(false)
    }
  }

  async function garantirFornecedor() {
    if (!selected) return
    setBusy(true)
    setError(null)
    setMsg(null)
    try {
      const res = await api<{
        mensagem: string
        documento: DocResumo & { preview?: Preview; destinatario_cnpj?: string }
        conferencia?: Conferencia
      }>(`/api/v1/entradas/${selected.documento.id}/garantir-fornecedor`, {
        method: 'POST',
        body: JSON.stringify({}),
      })
      applySelection(res.documento, res.conferencia ?? null, res.documento.warnings ?? [])
      setMsg(res.mensagem)
      await loadList()
    } catch (err) {
      setError(apiErrorMessage(err, 'Falha ao cadastrar fornecedor'))
    } finally {
      setBusy(false)
    }
  }

  async function prepararItens() {
    if (!selected) return
    setBusy(true)
    setError(null)
    setMsg(null)
    try {
      const res = await api<{
        mensagem: string
        documento: DocResumo & { preview?: Preview; destinatario_cnpj?: string }
        conferencia?: Conferencia
      }>(`/api/v1/entradas/${selected.documento.id}/preparar-itens`, {
        method: 'POST',
        body: JSON.stringify({ itens: payloadItens() }),
      })
      applySelection(res.documento, res.conferencia ?? null, res.documento.warnings ?? [])
      setMsg(res.mensagem)
      await loadList()
      const [prods, mods] = await Promise.all([
        api<{ produtos: ProdutoOpt[] }>('/api/v1/produtos?ativos=1').catch(() => ({
          produtos: [] as ProdutoOpt[],
        })),
        api<{ modelos: ModeloOpt[] }>('/api/v1/modelos?ativos=1').catch(() => ({
          modelos: [] as ModeloOpt[],
        })),
      ])
      setProdutos(prods.produtos)
      setModelos(mods.modelos)
    } catch (err) {
      setError(apiErrorMessage(err, 'Falha ao preparar produtos'))
    } finally {
      setBusy(false)
    }
  }

  async function confirmar() {
    if (!selected) return
    const ok = await pedirConfirmacao({
      titulo: 'Confirmar entrada',
      mensagem: `Confirmar ${selected.documento.codigo || 'esta NF'}? Isso lança estoque nos itens marcados como estoqueáveis.`,
    })
    if (!ok) return
    setBusy(true)
    setError(null)
    setMsg(null)
    try {
      const res = await api<{
        documento: DocResumo & { preview?: Preview }
        fornecedor: { codigo: string; nome: string; documento: string }
        itens: Array<{
          n_item: number
          produto_codigo: string
          produto_criado: boolean
          vinculado?: boolean
          estoqueavel: boolean
          movimento?: { codigo: string; qtde: string } | null
        }>
      }>(`/api/v1/entradas/${selected.documento.id}/confirmar`, {
        method: 'POST',
        body: JSON.stringify({ itens: payloadItens(true) }),
      })
      applySelection(
        { ...res.documento, preview: res.documento.preview },
        null,
        res.documento.warnings ?? [],
      )
      setConfirmResult({ fornecedor: res.fornecedor, itens: res.itens })
      const nVol = res.itens.reduce(
        (acc, it) => acc + ((it as { volumes_qtde?: number }).volumes_qtde ?? 0),
        0,
      )
      setMsg(
        nVol > 0
          ? `Entrada confirmada · +${nVol} rolo(s). Próximo: estoque ou venda.`
          : 'Entrada confirmada. Próximo: estoque ou venda.',
      )
      await loadList()
    } catch (err) {
      setError(apiErrorMessage(err, 'Falha ao confirmar'))
    } finally {
      setBusy(false)
    }
  }

  const preview = selected?.preview
  const ignorados = docs.filter((d) => d.status === 'IGNORADO')
  const lancados = docs.filter((d) => d.status === 'LANCADO')
  const lancadosOrdenados = useMemo(() => {
    const rows = docs.filter((d) => d.status === 'LANCADO')
    const { key, dir } = estoqueSort
    const mul = dir === 'asc' ? 1 : -1
    rows.sort((a, b) => {
      const va = sortValueEntrada(a, key)
      const vb = sortValueEntrada(b, key)
      if (typeof va === 'number' && typeof vb === 'number') return (va - vb) * mul
      return String(va).localeCompare(String(vb), 'pt-BR', { numeric: true }) * mul
    })
    return rows
  }, [docs, estoqueSort])
  const estoqueTotalPages = Math.max(1, Math.ceil(lancadosOrdenados.length / ESTOQUE_PAGE_SIZE) || 1)
  const estoquePaginaAtual = Math.min(Math.max(1, estoquePage), estoqueTotalPages)
  const lancadosPagina = useMemo(() => {
    const start = (estoquePaginaAtual - 1) * ESTOQUE_PAGE_SIZE
    return lancadosOrdenados.slice(start, start + ESTOQUE_PAGE_SIZE)
  }, [lancadosOrdenados, estoquePaginaAtual])

  useEffect(() => {
    setEstoquePage((p) => Math.min(p, estoqueTotalPages))
  }, [estoqueTotalPages])

  function toggleEstoqueSort(key: EntradaListaSortKey) {
    setEstoqueSort((prev) =>
      prev.key === key
        ? { key, dir: prev.dir === 'asc' ? 'desc' : 'asc' }
        : { key, dir: key === 'emissao' || key === 'total' ? 'desc' : 'asc' },
    )
    setEstoquePage(1)
  }

  function estoqueSortMark(key: EntradaListaSortKey): string {
    if (estoqueSort.key !== key) return ''
    return estoqueSort.dir === 'asc' ? ' ↑' : ' ↓'
  }

  async function baixarXmlEntrada(d: DocResumo) {
    setError(null)
    try {
      const res = await fetch(`/api/v1/entradas/${d.id}/xml`, {
        credentials: 'same-origin',
        headers: { Accept: 'application/xml' },
      })
      if (!res.ok) throw new Error('Não foi possível baixar o XML.')
      const blob = await res.blob()
      const url = URL.createObjectURL(blob)
      const a = document.createElement('a')
      a.href = url
      a.download = `${d.chave || d.codigo || d.numero || 'nfe'}.xml`
      document.body.appendChild(a)
      a.click()
      a.remove()
      URL.revokeObjectURL(url)
    } catch (err) {
      setError(err instanceof Error ? err.message : 'Falha ao baixar o XML')
    }
  }

  function abrirDanfeEntrada(d: DocResumo) {
    window.open(`/entradas/${d.id}/danfe`, '_blank', 'noopener')
  }
  const local = caixa?.stage === 'local'

  const naCaixaOrdenada = useMemo(() => {
    const rows = docs.filter((d) => d.status === 'NA_CAIXA' || d.status === 'EM_CONFERENCIA')
    const { key, dir } = listaSort
    const mul = dir === 'asc' ? 1 : -1
    rows.sort((a, b) => {
      const va = sortValueEntrada(a, key)
      const vb = sortValueEntrada(b, key)
      if (typeof va === 'number' && typeof vb === 'number') return (va - vb) * mul
      return String(va).localeCompare(String(vb), 'pt-BR', { numeric: true }) * mul
    })
    return rows
  }, [docs, listaSort])

  function toggleListaSort(key: EntradaListaSortKey) {
    setListaSort((prev) =>
      prev.key === key
        ? { key, dir: prev.dir === 'asc' ? 'desc' : 'asc' }
        : {
            key,
            dir: key === 'emissao' || key === 'total' ? 'desc' : 'asc',
          },
    )
  }

  function sortMark(key: EntradaListaSortKey): string {
    if (listaSort.key !== key) return ''
    return listaSort.dir === 'asc' ? ' ↑' : ' ↓'
  }

  function origemLabel(d: DocResumo): string {
    return `${d.origem || 'UPLOAD'}${d.resumo_an ? ' · resumo' : ''}`
  }
  const pendente =
    selected &&
    (selected.documento.status === 'NA_CAIXA' || selected.documento.status === 'EM_CONFERENCIA')

  const cProdDuplicados = useMemo(() => {
    const counts = new Map<string, number>()
    for (const it of preview?.itens ?? []) {
      const c = String(it.c_prod ?? '').trim()
      if (!c) continue
      counts.set(c, (counts.get(c) ?? 0) + 1)
    }
    return new Set([...counts.entries()].filter(([, n]) => n > 1).map(([c]) => c))
  }, [preview?.itens])

  const produtoOptions = useMemo(() => {
    const map = new Map<number, ProdutoOpt>()
    for (const p of produtos) map.set(p.id, p)
    for (const c of selected?.conferencia?.itens ?? []) {
      if (c.de_para) {
        map.set(c.de_para.produto_id, {
          id: c.de_para.produto_id,
          codigo: c.de_para.produto_codigo,
          descricao: c.de_para.produto_descricao,
        })
      }
      for (const cand of c.candidatos ?? []) map.set(cand.id, cand)
    }
    return Array.from(map.values()).sort((a, b) => a.codigo.localeCompare(b.codigo))
  }, [produtos, selected?.conferencia])

  const modeloOptions = useMemo(() => {
    const map = new Map<number, ModeloOpt>()
    for (const m of modelos) map.set(m.id, m)
    for (const c of selected?.conferencia?.itens ?? []) {
      const sug = c.modelo_sugerido
      if (sug?.id) {
        map.set(sug.id, {
          id: sug.id,
          codigo: sug.codigo || `MOD-${sug.id}`,
          nome: sug.nome || sug.codigo || `Modelo #${sug.id}`,
        })
      }
      if (c.de_para?.modelo_id) {
        map.set(c.de_para.modelo_id, {
          id: c.de_para.modelo_id,
          codigo: c.de_para.modelo_codigo || `MOD-${c.de_para.modelo_id}`,
          nome: c.de_para.modelo_nome || c.de_para.modelo_codigo || `Modelo #${c.de_para.modelo_id}`,
        })
      }
    }
    return Array.from(map.values()).sort((a, b) => a.nome.localeCompare(b.nome, 'pt-BR'))
  }, [modelos, selected?.conferencia])

  return (
    <div className="page desk-page">
      <PageHeader
        title="Receber NF"
        description="Carregar XML, conferir e gerar estoque."
      />

      <CadastroTabs
        tabs={['Caixa', 'Conferir', 'Fisco']}
        active={vista}
        onChange={setVista}
      />

      {vista === 'Caixa' ? (
      <>
      <section className="panel entrada-upload-panel">
        <div className="nf-lista-head">
          <h2>1 · Carregar XML</h2>
          <p className="muted nf-lista-meta">XML da NF-e emitida para o CNPJ da empresa.</p>
        </div>
        <form className="entrada-upload-row" onSubmit={upload}>
          <label className="entrada-upload-file">
            Arquivo .xml
            <input
              type="file"
              accept=".xml,text/xml,application/xml"
              onChange={(e) => setArquivo(e.target.files?.[0] ?? null)}
              required
            />
          </label>
          <button type="submit" className="btn" disabled={busy}>
            {busy ? 'Enviando…' : 'Carregar XML'}
          </button>
        </form>
        {msg && <p className="ok">{msg}</p>}
        {error && <p className="err">{error}</p>}
      </section>

      <section className="panel nf-lista-panel desk-lista">
        <div className="nf-lista-head">
          <h2>2 · Aguardando conferência</h2>
          <p className="muted nf-lista-meta">
            {naCaixaOrdenada.length} pendente(s)
            {docsMeta ? ` · ${docsMeta.total} doc(s) no servidor` : ''}
            {listTruncated(docsMeta, docs.length) ? ' · lista truncada (per_page)' : ''}
          </p>
        </div>
        {naCaixaOrdenada.length === 0 ? (
          <p className="muted">Nenhuma nota pendente. Carregue um XML acima.</p>
        ) : (
          <div className="nf-lista-scroll entrada-lista-scroll">
            <table className="itens nf-lista-table">
              <thead>
                <tr>
                  <th>
                    <button type="button" className="nf-th-btn" onClick={() => toggleListaSort('nf')}>
                      NF{sortMark('nf')}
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
                      onClick={() => toggleListaSort('fornecedor')}
                    >
                      Fornecedor{sortMark('fornecedor')}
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
                      onClick={() => toggleListaSort('origem')}
                    >
                      Origem{sortMark('origem')}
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
                </tr>
              </thead>
              <tbody>
                {naCaixaOrdenada.map((d) => (
                  <tr
                    key={d.id}
                    className={selected?.documento.id === d.id ? 'is-selected' : undefined}
                    onClick={() => openDoc(d.id)}
                  >
                    <td className="mono">
                      <button
                        type="button"
                        className="linkish"
                        onClick={(e) => {
                          e.stopPropagation()
                          openDoc(d.id)
                        }}
                      >
                        {d.numero}/{d.serie}
                      </button>
                    </td>
                    <td className="mono nf-cell-data" title={formatEmitidoEmTitle(d.emitido_em)}>
                      {formatEmitidoEm(d.emitido_em)}
                    </td>
                    <td
                      className="nf-cell-clip"
                      title={d.emitente_nome || d.emitente_cnpj || undefined}
                    >
                      {d.emitente_nome || d.emitente_cnpj || '—'}
                    </td>
                    <td className="num mono">R$ {d.valor_total ?? '—'}</td>
                    <td>{origemLabel(d)}</td>
                    <td>
                      <StatusPill status={d.status} />
                    </td>
                  </tr>
                ))}
              </tbody>
            </table>
          </div>
        )}

        {ignorados.length > 0 && (
          <>
            <h3 className="subhead">Sem interesse ({ignorados.length})</h3>
            <div className="nf-lista-scroll entrada-lista-scroll entrada-lista-scroll--sec">
              <table className="itens nf-lista-table">
                <thead>
                  <tr>
                    <th>NF</th>
                    <th>Emissão</th>
                    <th>Fornecedor</th>
                    <th className="num">Total</th>
                    <th>Status</th>
                    <th className="nf-col-acoes">Ações</th>
                  </tr>
                </thead>
                <tbody>
                  {ignorados.map((d) => (
                    <tr
                      key={d.id}
                      className={selected?.documento.id === d.id ? 'is-selected' : undefined}
                      onClick={() => openDoc(d.id)}
                    >
                      <td className="mono">
                        <button
                          type="button"
                          className="linkish"
                          onClick={(e) => {
                            e.stopPropagation()
                            openDoc(d.id)
                          }}
                        >
                          {d.numero}/{d.serie}
                        </button>
                      </td>
                      <td className="mono nf-cell-data" title={formatEmitidoEmTitle(d.emitido_em)}>
                        {formatEmitidoEm(d.emitido_em)}
                      </td>
                      <td className="nf-cell-clip" title={d.emitente_nome || undefined}>
                        {d.emitente_nome || '—'}
                      </td>
                      <td className="num mono">R$ {d.valor_total ?? '—'}</td>
                      <td>
                        <StatusPill status={d.status} />
                      </td>
                      <td className="nf-col-acoes">
                        <button
                          type="button"
                          className="btn secondary entrada-doc-action"
                          disabled={busy}
                          onClick={(e) => {
                            e.stopPropagation()
                            reabrir(d.id)
                          }}
                        >
                          Reabrir
                        </button>
                      </td>
                    </tr>
                  ))}
                </tbody>
              </table>
            </div>
          </>
        )}

        {lancados.length > 0 && (
          <>
            <div className="nf-lista-head entrada-estoque-head">
              <h3 className="subhead">Já no estoque ({lancados.length})</h3>
            </div>
            <div className="nf-lista-scroll entrada-lista-scroll entrada-lista-scroll--sec">
              <table className="itens nf-lista-table">
                <thead>
                  <tr>
                    {(
                      [
                        ['nf', 'NF'],
                        ['emissao', 'Emissão'],
                        ['fornecedor', 'Fornecedor'],
                        ['total', 'Total'],
                        ['status', 'Status'],
                      ] as [EntradaListaSortKey, string][]
                    ).map(([key, label]) => (
                      <th
                        key={key}
                        className={key === 'total' ? 'num' : undefined}
                        aria-sort={
                          estoqueSort.key === key
                            ? estoqueSort.dir === 'asc'
                              ? 'ascending'
                              : 'descending'
                            : 'none'
                        }
                      >
                        <button type="button" className="nf-th-btn" onClick={() => toggleEstoqueSort(key)}>
                          {label}
                          {estoqueSortMark(key)}
                        </button>
                      </th>
                    ))}
                    <th className="nf-col-acoes">Ações</th>
                  </tr>
                </thead>
                <tbody>
                  {lancadosPagina.map((d) => (
                    <tr
                      key={d.id}
                      className={selected?.documento.id === d.id ? 'is-selected' : undefined}
                      onClick={() => openDoc(d.id)}
                    >
                      <td className="mono">
                        <button
                          type="button"
                          className="linkish"
                          onClick={(e) => {
                            e.stopPropagation()
                            openDoc(d.id)
                          }}
                        >
                          {d.numero}/{d.serie}
                        </button>
                      </td>
                      <td className="mono nf-cell-data" title={formatEmitidoEmTitle(d.emitido_em)}>
                        {formatEmitidoEm(d.emitido_em)}
                      </td>
                      <td className="nf-cell-clip" title={d.emitente_nome || d.emitente_cnpj || undefined}>
                        {d.emitente_nome || d.emitente_cnpj || '—'}
                      </td>
                      <td className="num mono">
                        {d.valor_total == null || d.valor_total === ''
                          ? '—'
                          : Number(d.valor_total).toLocaleString('pt-BR', {
                              style: 'currency',
                              currency: 'BRL',
                            })}
                      </td>
                      <td>
                        <StatusEstoque />
                      </td>
                      <td className="nf-col-acoes">
                        <div className="nf-icon-actions">
                          <ActionIcon
                            label="Baixar XML"
                            disabled={busy || !d.tem_xml}
                            onClick={() => {
                              void baixarXmlEntrada(d)
                            }}
                          >
                            <IconDownload />
                          </ActionIcon>
                          <ActionIcon
                            label="Baixar DANFE"
                            disabled={busy || !d.tem_xml}
                            onClick={() => abrirDanfeEntrada(d)}
                          >
                            <IconDanfe />
                          </ActionIcon>
                        </div>
                      </td>
                    </tr>
                  ))}
                </tbody>
              </table>
            </div>
            <div className="nf-lista-pager entrada-estoque-pager">
              <button
                type="button"
                className="btn secondary"
                disabled={estoquePaginaAtual <= 1}
                onClick={() => setEstoquePage((p) => Math.max(1, p - 1))}
              >
                Anterior
              </button>
              <span className="muted">
                {(estoquePaginaAtual - 1) * ESTOQUE_PAGE_SIZE + 1}–
                {Math.min(estoquePaginaAtual * ESTOQUE_PAGE_SIZE, lancadosOrdenados.length)} de{' '}
                {lancadosOrdenados.length}
              </span>
              <button
                type="button"
                className="btn secondary"
                disabled={estoquePaginaAtual >= estoqueTotalPages}
                onClick={() => setEstoquePage((p) => Math.min(estoqueTotalPages, p + 1))}
              >
                Próxima
              </button>
            </div>
          </>
        )}
      </section>
      </>
      ) : null}

      {vista === 'Conferir' ? (
        selected && preview ? (
        <section className="panel desk-ficha">
          <h2>3 · Conferir (cadastros → estoque)</h2>
          <dl className="meta">
            <div>
              <dt>Chave</dt>
              <dd className="mono">{selected.documento.chave || '—'}</dd>
            </div>
            <div>
              <dt>NF</dt>
              <dd>
                {selected.documento.numero}/{selected.documento.serie}
              </dd>
            </div>
            <div>
              <dt>Emissão</dt>
              <dd>{formatEmitidoEm(selected.documento.emitido_em)}</dd>
            </div>
            <div>
              <dt>Fornecedor</dt>
              <dd>
                {selected.conferencia?.fornecedor
                  ? `${selected.conferencia.fornecedor.codigo} · ${selected.conferencia.fornecedor.nome}`
                  : `${preview.emitente?.nome ?? '—'} (${preview.emitente?.documento ?? '—'})`}
              </dd>
            </div>
            <div>
              <dt>Destinatário</dt>
              <dd>{preview.destinatario?.documento || selected.documento.destinatario_cnpj}</dd>
            </div>
            <div>
              <dt>Total</dt>
              <dd>R$ {preview.valor_total}</dd>
            </div>
            <div>
              <dt>Estoque</dt>
              <dd>{preview.estoque?.mensagem || 'Não lançado'}</dd>
            </div>
          </dl>

          {(selected.warnings?.length ?? 0) > 0 && (
            <ul className="warnings">
              {selected.warnings!.map((w) => (
                <li key={w}>{w}</li>
              ))}
            </ul>
          )}

          <div className="fat-actions">
            {selected.documento.tem_xml ? (
              <a className="btn secondary" href={`/api/v1/entradas/${selected.documento.id}/xml`}>
                Baixar XML
              </a>
            ) : null}
            {(selected.documento.resumo_an || (preview.itens?.length ?? 0) === 0) &&
            selected.documento.status === 'NA_CAIXA' ? (
              <button
                type="button"
                className="btn"
                disabled={busy}
                title="Registra ciência da operação (se preciso) e baixa o XML completo no Ambiente Nacional"
                onClick={buscarXmlCompleto}
              >
                Buscar XML completo no fisco
              </button>
            ) : null}
            {pendente ? (
              <>
                <button type="button" className="btn secondary" disabled={busy} onClick={garantirFornecedor}>
                  Cadastrar fornecedor (sem estoque)
                </button>
                <button type="button" className="btn secondary" disabled={busy} onClick={prepararItens}>
                  Preparar produtos / vínculos
                </button>
                <button type="button" className="btn secondary" disabled={busy} onClick={ignorar}>
                  Sem interesse
                </button>
              </>
            ) : null}
            {selected.documento.status === 'IGNORADO' ? (
              <button
                type="button"
                className="btn"
                disabled={busy}
                onClick={() => reabrir(selected.documento.id)}
              >
                Reabrir na caixa
              </button>
            ) : null}
          </div>

          {(preview.itens?.length ?? 0) > 0 && cProdDuplicados.size > 0 ? (
            <p className="muted">
              Mesmo cProd em várias linhas → mesmo SKU; o <strong>modelo é por item</strong> (cada
              linha pode ter o seu).
            </p>
          ) : null}

          {(preview.itens?.length ?? 0) > 0 && (
            <div className="table-wrap">
            <table className="itens">
              <thead>
                <tr>
                  <th>#</th>
                  <th>cProd</th>
                  <th>Descrição</th>
                  <th>NCM</th>
                  <th>Qtde</th>
                  <th>Estoqueável</th>
                  <th>SKU / vínculo</th>
                  <th>Modelo</th>
                  <th>Rolos</th>
                </tr>
              </thead>
              <tbody>
                {(preview.itens ?? []).map((it) => {
                  const conf = itemConf.find((c) => c.n_item === it.n_item)
                  const sug = selected.conferencia?.itens?.find((c) => c.n_item === it.n_item)
                  const confModelo = preview.confirmacao?.itens?.find((c) => c.n_item === it.n_item)
                  const somaEtq = conf ? somaComposicao(conf.composicao) : 0
                  const nRolos = conf ? contarRolos(conf.composicao) : 0
                  const qNf = Number(String(it.q_com).replace(',', '.')) || 0
                  const modo = conf?.qcom_significa ?? 'ETIQUETAS'
                  const somaOk =
                    !conf?.declarar_rolos ||
                    (modo === 'ROLOS'
                      ? Math.abs(nRolos - qNf) < 0.000001
                      : Math.abs(somaEtq - qNf) < 0.000001)
                  const produtoAlvoId =
                    conf?.produto_id || sug?.preparado?.produto_id || sug?.de_para?.produto_id || null
                  const unidadeBase =
                    (produtoAlvoId
                      ? produtos.find((p) => p.id === produtoAlvoId)?.unidade_interna
                      : null) ||
                    it.u_com ||
                    'UN'
                  const unidadeEstoque = ehUnidadeRolo(unidadeBase) ? 'UN' : unidadeBase
                  const roloSemDeclarar =
                    pendente && conf?.estoqueavel && !conf.declarar_rolos && ehUnidadeRolo(it.u_com)
                  return (
                    <Fragment key={it.n_item}>
                      <tr>
                        <td>{it.n_item}</td>
                        <td className="mono">{it.c_prod}</td>
                        <td>
                          {it.x_prod}
                          {sug?.de_para ? (
                            <div className="muted">
                              De-para: {sug.de_para.produto_codigo}
                            </div>
                          ) : null}
                        </td>
                        <td>{it.ncm}</td>
                        <td>
                          {it.q_com} {it.u_com}
                          {conf?.declarar_rolos ? (
                            <div className="muted">
                              → {formatarQtde(somaEtq)} {unidadeEstoque} no estoque · {nRolos} rolo(s)
                            </div>
                          ) : null}
                          {roloSemDeclarar ? (
                            <div className="warn-text">
                              Sem declarar rolos, o estoque recebe só {formatarQtde(qNf)}.
                            </div>
                          ) : null}
                        </td>
                        <td>
                          {pendente ? (
                            <input
                              type="checkbox"
                              checked={conf?.estoqueavel ?? true}
                              onChange={(e) =>
                                setItemConf((prev) =>
                                  prev.map((row) =>
                                    row.n_item === it.n_item
                                      ? { ...row, estoqueavel: e.target.checked }
                                      : row,
                                  ),
                                )
                              }
                            />
                          ) : (
                            conf?.estoqueavel ? 'sim' : 'não'
                          )}
                        </td>
                        <td>
                          {pendente ? (
                            <select
                              value={conf?.produto_id === '' ? '' : String(conf?.produto_id ?? '')}
                              onChange={(e) => {
                                const v = e.target.value
                                setItemConf((prev) =>
                                  prev.map((row) =>
                                    row.n_item === it.n_item
                                      ? { ...row, produto_id: v === '' ? '' : Number(v) }
                                      : row,
                                  ),
                                )
                              }}
                            >
                              <option value="">Automático (vínculo ou criar)</option>
                              {produtoOptions.map((p) => (
                                <option key={p.id} value={p.id}>
                                  {p.codigo} — {p.descricao}
                                </option>
                              ))}
                            </select>
                          ) : (
                            '—'
                          )}
                        </td>
                        <td>
                          {pendente ? (
                            <ModeloCombobox
                              modelos={modeloOptions}
                              value={conf?.modelo_id ?? ''}
                              modeloNovo={conf?.modelo_novo ?? ''}
                              suggestedId={
                                sug?.modelo_da_preparacao
                                  ? (sug.modelo_sugerido_id ?? null)
                                  : (sug?.modelo_sugerido_id ??
                                    sug?.de_para?.modelo_id ??
                                    null)
                              }
                              priorityIds={resolveModeloPriorityIds(
                                conf,
                                sug,
                                produtos,
                                selected.conferencia?.itens,
                              )}
                              disabled={busy}
                              onChange={(next) =>
                                setItemConf((prev) =>
                                  prev.map((row) =>
                                    row.n_item === it.n_item
                                      ? {
                                          ...row,
                                          modelo_id: next.modelo_id,
                                          modelo_novo: next.modelo_novo,
                                        }
                                      : row,
                                  ),
                                )
                              }
                            />
                          ) : (
                            confModelo?.modelo_nome ||
                            sug?.modelo_sugerido?.nome ||
                            sug?.preparado?.modelo_nome ||
                            '—'
                          )}
                        </td>
                        <td>
                          {pendente && conf?.estoqueavel ? (
                            <label className="muted" style={{ display: 'flex', gap: '0.35rem', alignItems: 'center' }}>
                              <input
                                type="checkbox"
                                checked={conf.declarar_rolos}
                                onChange={(e) =>
                                  setItemConf((prev) =>
                                    prev.map((row) =>
                                      row.n_item === it.n_item
                                        ? {
                                            ...row,
                                            declarar_rolos: e.target.checked,
                                            composicao: e.target.checked
                                              ? sugerirComposicao(it.q_com, row.qcom_significa)
                                              : row.composicao,
                                          }
                                        : row,
                                    ),
                                  )
                                }
                              />
                              Declarar
                            </label>
                          ) : (
                            '—'
                          )}
                        </td>
                      </tr>
                      {pendente && conf?.estoqueavel && conf.declarar_rolos ? (
                        <tr>
                          <td colSpan={9}>
                            <div style={{ display: 'grid', gap: '0.5rem' }}>
                              <label>
                                A quantidade da NF ({it.q_com} {it.u_com}) significa
                                <select
                                  value={conf.qcom_significa}
                                  onChange={(e) => {
                                    const m = e.target.value as QcomSignifica
                                    setItemConf((prev) =>
                                      prev.map((row) =>
                                        row.n_item !== it.n_item
                                          ? row
                                          : {
                                              ...row,
                                              qcom_significa: m,
                                              composicao: sugerirComposicao(it.q_com, m),
                                            },
                                      ),
                                    )
                                  }}
                                >
                                  <option value="ETIQUETAS">Etiquetas (ex.: 10.000 UN)</option>
                                  <option value="ROLOS">Rolos (ex.: 53 = 53 rolos)</option>
                                </select>
                              </label>
                              <p style={{ margin: 0 }}>
                                {formatarQtde(qNf)} {it.u_com} do fornecedor → {formatarQtde(somaEtq)}{' '}
                                {unidadeEstoque} no estoque
                              </p>
                              <p className="muted" style={{ margin: 0 }}>
                                {modo === 'ROLOS'
                                  ? `A soma dos rolos deve ser ${it.q_com}. O saldo entra em etiquetas.`
                                  : `A soma das etiquetas deve ser ${it.q_com} ${it.u_com}. Cada rolo pode ter qtde diferente.`}
                              </p>
                              {conf.composicao.map((linha, idx) => (
                                <div className="row" key={`${it.n_item}-c-${idx}`} style={{ gap: '0.5rem' }}>
                                  <label>
                                    Rolos
                                    <input
                                      value={linha.rolos}
                                      onChange={(e) =>
                                        setItemConf((prev) =>
                                          prev.map((row) =>
                                            row.n_item !== it.n_item
                                              ? row
                                              : {
                                                  ...row,
                                                  composicao: row.composicao.map((c, i) =>
                                                    i === idx ? { ...c, rolos: e.target.value } : c,
                                                  ),
                                                },
                                          ),
                                        )
                                      }
                                    />
                                  </label>
                                  <label>
                                    Etiquetas / rolo
                                    <input
                                      value={linha.etiquetas_por_rolo}
                                      onChange={(e) =>
                                        setItemConf((prev) =>
                                          prev.map((row) =>
                                            row.n_item !== it.n_item
                                              ? row
                                              : {
                                                  ...row,
                                                  composicao: row.composicao.map((c, i) =>
                                                    i === idx
                                                      ? { ...c, etiquetas_por_rolo: e.target.value }
                                                      : c,
                                                  ),
                                                },
                                          ),
                                        )
                                      }
                                    />
                                  </label>
                                  <button
                                    type="button"
                                    className="btn secondary"
                                    disabled={conf.composicao.length <= 1}
                                    onClick={() =>
                                      setItemConf((prev) =>
                                        prev.map((row) =>
                                          row.n_item !== it.n_item
                                            ? row
                                            : {
                                                ...row,
                                                composicao: row.composicao.filter((_, i) => i !== idx),
                                              },
                                        ),
                                      )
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
                                  onClick={() =>
                                    setItemConf((prev) =>
                                      prev.map((row) =>
                                        row.n_item !== it.n_item
                                          ? row
                                          : {
                                              ...row,
                                              composicao: [
                                                ...row.composicao,
                                                { rolos: '1', etiquetas_por_rolo: '1000' },
                                              ],
                                            },
                                      ),
                                    )
                                  }
                                >
                                  + faixa de rolos
                                </button>
                                <span className={somaOk ? 'ok' : 'err'}>
                                  {modo === 'ROLOS'
                                    ? `${nRolos} rolo(s) · ${somaEtq} etiquetas`
                                    : `Soma ${somaEtq} etiquetas`}
                                  {somaOk
                                    ? ' · fecha a NF'
                                    : modo === 'ROLOS'
                                      ? ` · falta fechar ${it.q_com} rolos`
                                      : ` · falta fechar ${it.q_com}`}
                                </span>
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
          )}

          {pendente ? (
            <div className="fat-actions" style={{ marginTop: '1rem' }}>
              <button type="button" className="btn" onClick={confirmar} disabled={busy}>
                {busy ? 'Confirmando…' : 'Confirmar entrada'}
              </button>
              <p className="muted" style={{ margin: 0 }}>
                Só este passo gera estoque. Cadastros podem ser preparados antes.
              </p>
            </div>
          ) : selected.documento.status === 'LANCADO' ? (
            <p className="ok">
              Documento lançado.{' '}
              <Link to="/estoque">Ver estoque</Link> · <Link to="/vendas">Vender</Link>
            </p>
          ) : null}

          {confirmResult && (
            <div className="confirm-box">
              <h3>Resultado</h3>
              <p>
                Fornecedor {confirmResult.fornecedor?.codigo}: {confirmResult.fornecedor?.nome} (
                {confirmResult.fornecedor?.documento})
              </p>
              <ul>
                {(confirmResult.itens ?? []).map((it) => (
                  <li key={it.n_item}>
                    Item {it.n_item} → {it.produto_codigo}
                    {it.produto_criado ? ' (novo)' : it.vinculado ? ' (vinculado)' : ' (reutilizado)'}
                    {it.modelo_nome ? ` · modelo ${it.modelo_nome}` : ''}
                    {it.estoqueavel && it.movimento
                      ? ` · ${it.movimento.codigo} qtde ${it.movimento.qtde}`
                      : ' · sem estoque'}
                  </li>
                ))}
              </ul>
              <p>
                <Link className="btn" to="/estoque">
                  Ir para estoque
                </Link>
              </p>
            </div>
          )}
        </section>
        ) : (
          <section className="panel desk-lista">
            <h2>3 · Conferir (cadastros → estoque)</h2>
            <p className="muted">Selecione uma nota na aba Caixa para conferir cadastros e gerar estoque.</p>
            <button type="button" className="btn secondary" onClick={() => setVista('Caixa')}>
              Ir para a Caixa
            </button>
          </section>
        )
      ) : null}

      {vista === 'Fisco' ? (
      <section className="panel nf-lista-panel desk-ficha">
        <div className="nf-lista-head">
          <div className="nf-lista-title-row">
            <h2>Atualizar do fisco</h2>
            {caixa ? (
              <div className="nf-ajuda-wrap" ref={ajudaFiscoRef}>
                <button
                  type="button"
                  className="nf-icon-btn"
                  title="Sobre atualizar do fisco"
                  aria-label="Sobre atualizar do fisco"
                  aria-expanded={ajudaFiscoAberta}
                  aria-controls="entrada-ajuda-fisco"
                  onClick={() => setAjudaFiscoAberta((v) => !v)}
                >
                  <IconHelp />
                </button>
                {ajudaFiscoAberta ? (
                  <div
                    id="entrada-ajuda-fisco"
                    className="nf-ajuda-popover is-up"
                    role="dialog"
                    aria-label="Sobre atualizar do fisco"
                  >
                    <p className="nf-ajuda-title">
                      <strong>Atualizar do fisco</strong>
                    </p>
                    <p className="muted">
                      {local
                        ? 'Ambiente local: importa XMLs de lab destinados ao CNPJ.'
                        : 'Busca notas destinadas ao CNPJ no Ambiente Nacional.'}
                    </p>
                    <p className="muted">
                      Status {caixa.estado.sync_status} · NSU {caixa.estado.ult_nsu}
                      {caixa.empresa_ok === false
                        ? ' · Empresa pendente'
                        : caixa.empresa_cnpj
                          ? ` · CNPJ ${caixa.empresa_cnpj}`
                          : ''}
                      {caixa.a1_apto ? ' · A1 ok' : ' · A1 pendente'}
                      {caixa.pode_sincronizar ? ' · apto' : ' · bloqueado'}
                      {caixa.estado.last_error ? ` · erro: ${caixa.estado.last_error}` : ''}
                    </p>
                    {rotuloProximoPasso(caixa.proximo_passo) ? (
                      <p className={caixa.pode_sincronizar ? 'ok' : 'err'}>
                        Próximo passo: {rotuloProximoPasso(caixa.proximo_passo)}
                      </p>
                    ) : null}
                    {caixa.avisos.map((a) => (
                      <p key={a} className="muted">
                        {a}
                      </p>
                    ))}
                  </div>
                ) : null}
              </div>
            ) : null}
          </div>
          {caixa ? (
            <button
              type="button"
              className="btn"
              disabled={busy || caixa.pode_sincronizar === false}
              onClick={atualizarDfe}
              title={
                caixa.pode_sincronizar === false
                  ? caixa.sync_bloqueio || 'Conclua o próximo passo'
                  : 'Consulta o fisco uma vez'
              }
            >
              Atualizar do fisco
            </button>
          ) : null}
        </div>

        {caixa ? (
          <>
            <div className="nf-cap-strip" aria-label="Prontidão para atualizar do fisco">
              <span className="nf-cap-item nf-cap-rotulo">
                <strong>{local ? 'Lab local' : 'Ambiente Nacional'}</strong>
                <StatusPill
                  status={caixa.pode_sincronizar ? 'APTO' : 'BLOQUEADO'}
                  tone={caixa.pode_sincronizar ? 'ok' : 'warn'}
                />
              </span>
              <span className="nf-cap-item">
                <span className="nf-cap-label">Empresa</span>
                {caixa.empresa_ok === false ? (
                  <StatusPill status="PENDENTE" tone="warn" />
                ) : (
                  <span className="mono" title={caixa.empresa_cnpj || undefined}>
                    {caixa.empresa_cnpj || '—'}
                  </span>
                )}
              </span>
              <span className="nf-cap-item">
                <span className="nf-cap-label">A1</span>
                <StatusPill
                  status={caixa.a1_apto ? 'OK' : 'PENDENTE'}
                  tone={caixa.a1_apto ? 'ok' : 'warn'}
                />
              </span>
              <span className="nf-cap-item">
                <span className="nf-cap-label">Sync</span>
                <span>
                  {caixa.estado.sync_status} · NSU {caixa.estado.ult_nsu}
                </span>
              </span>
            </div>

            {caixa.pode_sincronizar === false && rotuloProximoPasso(caixa.proximo_passo) ? (
              <p className="err" style={{ margin: 0 }}>
                Próximo passo: {rotuloProximoPasso(caixa.proximo_passo)}
                {caixa.proximo_passo === 'cadastrar_empresa' ? (
                  <>
                    {' '}
                    <Link to="/empresa">Abrir Empresa</Link>
                  </>
                ) : null}
                {caixa.proximo_passo === 'certificado_a1' ? (
                  <>
                    {' '}
                    <Link to="/certificado-a1">Abrir Certificado A1</Link>
                  </>
                ) : null}
              </p>
            ) : null}
          </>
        ) : (
          <p className="muted">Carregando…</p>
        )}
      </section>
      ) : null}
    </div>
  )
}

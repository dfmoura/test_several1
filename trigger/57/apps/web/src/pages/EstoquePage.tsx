import { useEffect, useMemo, useState, type FormEvent } from 'react'
import { Link } from 'react-router-dom'
import { CadastroTabs } from '../components/CadastroTabs'
import { useConfirmacao } from '../components/Confirmacao'
import { ModeloCombobox, type ModeloOpt, type ModeloSelecao } from '../components/ModeloCombobox'
import { PageHeader } from '../components/PageHeader'
import { api, can, type User } from '../lib/api'
import { qtdeComUnidade } from '../lib/unidade'

const LISTA_PAGE_SIZE = 15

type Saldo = {
  produto_id: number
  produto_codigo?: string
  descricao?: string
  modelo_id?: number | null
  modelo_codigo?: string | null
  modelo_nome?: string | null
  unidade?: string
  qtde: string
  custo_medio: string
  volumes_disponiveis?: number
  qtde_volumes?: string | null
}

/** Agregado por SKU×modelo a partir dos rolos (mesmo SKU · vários modelos). */
type SaldoModelo = {
  produto_id: number
  produto_codigo?: string
  descricao?: string
  modelo_id?: number | null
  modelo_codigo?: string | null
  modelo_nome?: string | null
  unidade?: string
  qtde: string
  custo_medio: string
  volumes_disponiveis: number
}

type Volume = {
  id: number
  codigo: string
  produto_codigo?: string
  descricao?: string
  modelo_nome?: string | null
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
  modelo_nome?: string | null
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
  modelo?: { id: number; codigo: string; nome: string } | null
  modelo_id?: number | null
}

type ComposicaoRolo = { rolos: string; etiquetas_por_rolo: string }
type QcomSignifica = 'ETIQUETAS' | 'ROLOS'

type SortDir = 'asc' | 'desc'
type SaldoSkuSortKey = 'sku' | 'descricao' | 'qtde' | 'rolos' | 'custo'
type SaldoModSortKey = 'modelo' | 'sku' | 'descricao' | 'qtde' | 'rolos' | 'custo'
type VolumeSortKey = 'codigo' | 'sku' | 'qtde' | 'status' | 'obs'
type MovSortKey = 'codigo' | 'tipo' | 'sku' | 'qtde' | 'custo' | 'data' | 'obs'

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

function rotuloProduto(p: {
  codigo: string
  descricao: string
  modelo?: { nome: string } | null
  modelo_nome?: string | null
}) {
  const modelo = p.modelo?.nome || p.modelo_nome
  return modelo ? `${p.codigo} — ${p.descricao} · ${modelo}` : `${p.codigo} — ${p.descricao}`
}

function numVal(v: string | number | null | undefined): number {
  const n = Number(String(v ?? '').replace(',', '.'))
  return Number.isFinite(n) ? n : 0
}

function cmpSort(a: string | number, b: string | number, mul: number): number {
  if (typeof a === 'number' && typeof b === 'number') return (a - b) * mul
  return String(a).localeCompare(String(b), 'pt-BR', { numeric: true }) * mul
}

function formatDataCurta(iso?: string | null): string {
  if (!iso) return '—'
  const m = /^(\d{4})-(\d{2})-(\d{2})[T ](\d{2}):(\d{2})/.exec(iso)
  if (m) return `${m[3]}/${m[2]} ${m[4]}:${m[5]}`
  const d = new Date(iso)
  if (Number.isNaN(d.getTime())) return iso
  return d.toLocaleString('pt-BR', {
    day: '2-digit',
    month: '2-digit',
    hour: '2-digit',
    minute: '2-digit',
  })
}

function ListaPager({
  page,
  totalPages,
  total,
  onPage,
}: {
  page: number
  totalPages: number
  total: number
  onPage: (p: number) => void
}) {
  if (total <= LISTA_PAGE_SIZE) return null
  const safe = Math.min(Math.max(1, page), totalPages)
  return (
    <div className="nf-lista-pager">
      <button
        type="button"
        className="btn secondary"
        disabled={safe <= 1}
        onClick={() => onPage(Math.max(1, safe - 1))}
      >
        Anterior
      </button>
      <span className="muted">
        {(safe - 1) * LISTA_PAGE_SIZE + 1}–{Math.min(safe * LISTA_PAGE_SIZE, total)} de {total}
      </span>
      <button
        type="button"
        className="btn secondary"
        disabled={safe >= totalPages}
        onClick={() => onPage(Math.min(totalPages, safe + 1))}
      >
        Próxima
      </button>
    </div>
  )
}

export function EstoquePage({ user }: Props = {}) {
  const pedirConfirmacao = useConfirmacao()
  const [saldos, setSaldos] = useState<Saldo[]>([])
  const [saldosModeloApi, setSaldosModeloApi] = useState<SaldoModelo[]>([])
  const [volumes, setVolumes] = useState<Volume[]>([])
  const [movs, setMovs] = useState<Mov[]>([])
  const [produtos, setProdutos] = useState<ProdutoOpt[]>([])
  const [produtoId, setProdutoId] = useState('')
  const [sentido, setSentido] = useState<'entrada' | 'saida'>('entrada')
  const [qtde, setQtde] = useState('1')
  const [custo, setCusto] = useState('0')
  const [motivo, setMotivo] = useState('SALDO_INICIAL')
  const [observacao, setObservacao] = useState('')
  const [modeloId, setModeloId] = useState<ModeloSelecao>('')
  const [modeloNovo, setModeloNovo] = useState('')
  const [modelos, setModelos] = useState<ModeloOpt[]>([])
  const [declararRolos, setDeclararRolos] = useState(false)
  const [qcomSignifica, setQcomSignifica] = useState<QcomSignifica>('ETIQUETAS')
  const [composicao, setComposicao] = useState<ComposicaoRolo[]>([{ rolos: '1', etiquetas_por_rolo: '1000' }])
  const [saldoTab, setSaldoTab] = useState('Por SKU')
  const [vista, setVista] = useState('Saldos')
  const [error, setError] = useState<string | null>(null)
  const [msg, setMsg] = useState<string | null>(null)
  const [busy, setBusy] = useState(false)
  const canAjuste = can(user, 'estoque.escrever')

  const [skuSort, setSkuSort] = useState<{ key: SaldoSkuSortKey; dir: SortDir }>({
    key: 'sku',
    dir: 'asc',
  })
  const [modSort, setModSort] = useState<{ key: SaldoModSortKey; dir: SortDir }>({
    key: 'modelo',
    dir: 'asc',
  })
  const [volSort, setVolSort] = useState<{ key: VolumeSortKey; dir: SortDir }>({
    key: 'codigo',
    dir: 'asc',
  })
  const [movSort, setMovSort] = useState<{ key: MovSortKey; dir: SortDir }>({
    key: 'data',
    dir: 'desc',
  })
  const [skuPage, setSkuPage] = useState(1)
  const [modPage, setModPage] = useState(1)
  const [volPage, setVolPage] = useState(1)
  const [movPage, setMovPage] = useState(1)

  const modelosPorSku = useMemo(() => {
    const map = new Map<number, string[]>()
    for (const s of saldosModeloApi) {
      const nome = s.modelo_nome?.trim()
      if (!nome) continue
      const list = map.get(s.produto_id) ?? []
      if (!list.includes(nome)) list.push(nome)
      map.set(s.produto_id, list)
    }
    return map
  }, [saldosModeloApi])

  /** Custo médio vive no saldo do SKU — eco na visão por modelo. */
  const custoMedioPorSku = useMemo(() => {
    const map = new Map<number, string>()
    for (const s of saldos) map.set(s.produto_id, s.custo_medio)
    return map
  }, [saldos])

  const linhasPorModeloBase = useMemo(() => {
    return saldosModeloApi.length > 0 ? saldosModeloApi : saldos
  }, [saldos, saldosModeloApi])

  const nModelos = useMemo(() => {
    const keys = new Set<string>()
    for (const s of linhasPorModeloBase) {
      keys.add(s.modelo_id ? `m-${s.modelo_id}` : `sem-${s.produto_id}`)
    }
    return keys.size
  }, [linhasPorModeloBase])

  const saldosSkuOrdenados = useMemo(() => {
    const rows = [...saldos]
    const mul = skuSort.dir === 'asc' ? 1 : -1
    rows.sort((a, b) => {
      const va =
        skuSort.key === 'sku'
          ? a.produto_codigo ?? ''
          : skuSort.key === 'descricao'
            ? a.descricao ?? ''
            : skuSort.key === 'qtde'
              ? numVal(a.qtde)
              : skuSort.key === 'rolos'
                ? a.volumes_disponiveis ?? 0
                : numVal(a.custo_medio)
      const vb =
        skuSort.key === 'sku'
          ? b.produto_codigo ?? ''
          : skuSort.key === 'descricao'
            ? b.descricao ?? ''
            : skuSort.key === 'qtde'
              ? numVal(b.qtde)
              : skuSort.key === 'rolos'
                ? b.volumes_disponiveis ?? 0
                : numVal(b.custo_medio)
      return cmpSort(va, vb, mul)
    })
    return rows
  }, [saldos, skuSort])

  const saldosModOrdenados = useMemo(() => {
    const rows = [...linhasPorModeloBase]
    const mul = modSort.dir === 'asc' ? 1 : -1
    rows.sort((a, b) => {
      const modeloA = a.modelo_nome?.trim() || 'Sem modelo'
      const modeloB = b.modelo_nome?.trim() || 'Sem modelo'
      const custoA = numVal(
        ('custo_medio' in a && a.custo_medio != null && a.custo_medio !== ''
          ? a.custo_medio
          : null) ??
          custoMedioPorSku.get(a.produto_id) ??
          0,
      )
      const custoB = numVal(
        ('custo_medio' in b && b.custo_medio != null && b.custo_medio !== ''
          ? b.custo_medio
          : null) ??
          custoMedioPorSku.get(b.produto_id) ??
          0,
      )
      const va =
        modSort.key === 'modelo'
          ? modeloA
          : modSort.key === 'sku'
            ? a.produto_codigo ?? ''
            : modSort.key === 'descricao'
              ? a.descricao ?? ''
              : modSort.key === 'qtde'
                ? numVal(a.qtde)
                : modSort.key === 'rolos'
                  ? a.volumes_disponiveis ?? 0
                  : custoA
      const vb =
        modSort.key === 'modelo'
          ? modeloB
          : modSort.key === 'sku'
            ? b.produto_codigo ?? ''
            : modSort.key === 'descricao'
              ? b.descricao ?? ''
              : modSort.key === 'qtde'
                ? numVal(b.qtde)
                : modSort.key === 'rolos'
                  ? b.volumes_disponiveis ?? 0
                  : custoB
      // "Sem modelo" no fim quando ordenando por modelo asc
      if (modSort.key === 'modelo') {
        if (modeloA === 'Sem modelo' && modeloB !== 'Sem modelo') return 1 * mul
        if (modeloB === 'Sem modelo' && modeloA !== 'Sem modelo') return -1 * mul
      }
      return cmpSort(va, vb, mul)
    })
    return rows
  }, [linhasPorModeloBase, modSort, custoMedioPorSku])

  const volumesOrdenados = useMemo(() => {
    const rows = [...volumes]
    const mul = volSort.dir === 'asc' ? 1 : -1
    rows.sort((a, b) => {
      const va =
        volSort.key === 'codigo'
          ? a.codigo
          : volSort.key === 'sku'
            ? a.produto_codigo ?? ''
            : volSort.key === 'qtde'
              ? numVal(a.qtde)
              : volSort.key === 'status'
                ? a.status
                : a.observacao ?? ''
      const vb =
        volSort.key === 'codigo'
          ? b.codigo
          : volSort.key === 'sku'
            ? b.produto_codigo ?? ''
            : volSort.key === 'qtde'
              ? numVal(b.qtde)
              : volSort.key === 'status'
                ? b.status
                : b.observacao ?? ''
      return cmpSort(va, vb, mul)
    })
    return rows
  }, [volumes, volSort])

  const movsOrdenados = useMemo(() => {
    const rows = [...movs]
    const mul = movSort.dir === 'asc' ? 1 : -1
    rows.sort((a, b) => {
      const va =
        movSort.key === 'codigo'
          ? a.codigo
          : movSort.key === 'tipo'
            ? a.tipo
            : movSort.key === 'sku'
              ? a.produto_codigo ?? ''
              : movSort.key === 'qtde'
                ? numVal(a.qtde)
                : movSort.key === 'custo'
                  ? numVal(a.custo_unitario)
                  : movSort.key === 'data'
                    ? a.created_at ?? ''
                    : a.observacao ?? ''
      const vb =
        movSort.key === 'codigo'
          ? b.codigo
          : movSort.key === 'tipo'
            ? b.tipo
            : movSort.key === 'sku'
              ? b.produto_codigo ?? ''
              : movSort.key === 'qtde'
                ? numVal(b.qtde)
                : movSort.key === 'custo'
                  ? numVal(b.custo_unitario)
                  : movSort.key === 'data'
                    ? b.created_at ?? ''
                    : b.observacao ?? ''
      return cmpSort(va, vb, mul)
    })
    return rows
  }, [movs, movSort])

  const skuTotalPages = Math.max(1, Math.ceil(saldosSkuOrdenados.length / LISTA_PAGE_SIZE) || 1)
  const modTotalPages = Math.max(1, Math.ceil(saldosModOrdenados.length / LISTA_PAGE_SIZE) || 1)
  const volTotalPages = Math.max(1, Math.ceil(volumesOrdenados.length / LISTA_PAGE_SIZE) || 1)
  const movTotalPages = Math.max(1, Math.ceil(movsOrdenados.length / LISTA_PAGE_SIZE) || 1)

  const saldosSkuPagina = useMemo(() => {
    const page = Math.min(Math.max(1, skuPage), skuTotalPages)
    const start = (page - 1) * LISTA_PAGE_SIZE
    return saldosSkuOrdenados.slice(start, start + LISTA_PAGE_SIZE)
  }, [saldosSkuOrdenados, skuPage, skuTotalPages])

  const saldosModPagina = useMemo(() => {
    const page = Math.min(Math.max(1, modPage), modTotalPages)
    const start = (page - 1) * LISTA_PAGE_SIZE
    return saldosModOrdenados.slice(start, start + LISTA_PAGE_SIZE)
  }, [saldosModOrdenados, modPage, modTotalPages])

  const volumesPagina = useMemo(() => {
    const page = Math.min(Math.max(1, volPage), volTotalPages)
    const start = (page - 1) * LISTA_PAGE_SIZE
    return volumesOrdenados.slice(start, start + LISTA_PAGE_SIZE)
  }, [volumesOrdenados, volPage, volTotalPages])

  const movsPagina = useMemo(() => {
    const page = Math.min(Math.max(1, movPage), movTotalPages)
    const start = (page - 1) * LISTA_PAGE_SIZE
    return movsOrdenados.slice(start, start + LISTA_PAGE_SIZE)
  }, [movsOrdenados, movPage, movTotalPages])

  useEffect(() => {
    setSkuPage((p) => Math.min(p, skuTotalPages))
  }, [skuTotalPages])
  useEffect(() => {
    setModPage((p) => Math.min(p, modTotalPages))
  }, [modTotalPages])
  useEffect(() => {
    setVolPage((p) => Math.min(p, volTotalPages))
  }, [volTotalPages])
  useEffect(() => {
    setMovPage((p) => Math.min(p, movTotalPages))
  }, [movTotalPages])

  function toggleSkuSort(key: SaldoSkuSortKey) {
    setSkuSort((prev) =>
      prev.key === key
        ? { key, dir: prev.dir === 'asc' ? 'desc' : 'asc' }
        : { key, dir: key === 'qtde' || key === 'rolos' || key === 'custo' ? 'desc' : 'asc' },
    )
    setSkuPage(1)
  }
  function toggleModSort(key: SaldoModSortKey) {
    setModSort((prev) =>
      prev.key === key
        ? { key, dir: prev.dir === 'asc' ? 'desc' : 'asc' }
        : { key, dir: key === 'qtde' || key === 'rolos' || key === 'custo' ? 'desc' : 'asc' },
    )
    setModPage(1)
  }
  function toggleVolSort(key: VolumeSortKey) {
    setVolSort((prev) =>
      prev.key === key
        ? { key, dir: prev.dir === 'asc' ? 'desc' : 'asc' }
        : { key, dir: key === 'qtde' ? 'desc' : 'asc' },
    )
    setVolPage(1)
  }
  function toggleMovSort(key: MovSortKey) {
    setMovSort((prev) =>
      prev.key === key
        ? { key, dir: prev.dir === 'asc' ? 'desc' : 'asc' }
        : { key, dir: key === 'qtde' || key === 'custo' || key === 'data' ? 'desc' : 'asc' },
    )
    setMovPage(1)
  }

  function markSku(key: SaldoSkuSortKey): string {
    if (skuSort.key !== key) return ''
    return skuSort.dir === 'asc' ? ' ↑' : ' ↓'
  }
  function markMod(key: SaldoModSortKey): string {
    if (modSort.key !== key) return ''
    return modSort.dir === 'asc' ? ' ↑' : ' ↓'
  }
  function markVol(key: VolumeSortKey): string {
    if (volSort.key !== key) return ''
    return volSort.dir === 'asc' ? ' ↑' : ' ↓'
  }
  function markMov(key: MovSortKey): string {
    if (movSort.key !== key) return ''
    return movSort.dir === 'asc' ? ' ↑' : ' ↓'
  }

  const somaEtq = useMemo(() => somaComposicao(composicao), [composicao])
  const nRolos = useMemo(() => contarRolos(composicao), [composicao])
  const qtdeNum = Number(String(qtde).replace(',', '.'))
  const somaOk =
    !declararRolos ||
    !Number.isFinite(qtdeNum) ||
    qtdeNum <= 0 ||
    (qcomSignifica === 'ROLOS' ? nRolos === Math.round(qtdeNum) : somaEtq === qtdeNum)

  const produtoSelecionado = useMemo(
    () => produtos.find((p) => String(p.id) === String(produtoId)) ?? null,
    [produtos, produtoId],
  )

  const modeloSuggestedId = useMemo(() => {
    if (!produtoSelecionado) return null
    return (
      produtoSelecionado.modelo?.id ??
      (produtoSelecionado.modelo_id ? Number(produtoSelecionado.modelo_id) : null)
    )
  }, [produtoSelecionado])

  /** Modelos já presentes no estoque deste SKU — sobem no combobox (ADR_016). */
  const modeloPriorityIds = useMemo(() => {
    if (!produtoId) return [] as number[]
    const pid = Number(produtoId)
    const ids = new Set<number>()
    for (const s of saldosModeloApi) {
      if (s.produto_id === pid && s.modelo_id) ids.add(s.modelo_id)
    }
    if (modeloSuggestedId) ids.add(modeloSuggestedId)
    return [...ids]
  }, [produtoId, saldosModeloApi, modeloSuggestedId])

  function sugerirModeloDoProduto(p: ProdutoOpt | null | undefined): void {
    const mid = p?.modelo?.id ?? (p?.modelo_id ? Number(p.modelo_id) : null)
    setModeloId(mid && mid > 0 ? mid : '')
    setModeloNovo('')
  }

  async function refresh(): Promise<ProdutoOpt[]> {
    const [s, v, m, p, mods] = await Promise.all([
      api<{ saldos: Saldo[]; saldos_por_modelo?: SaldoModelo[] }>('/api/v1/estoque/saldos'),
      api<{ volumes: Volume[] }>('/api/v1/estoque/volumes?status=DISPONIVEL').catch(() => ({
        volumes: [] as Volume[],
      })),
      api<{ movimentos: Mov[] }>('/api/v1/estoque/movimentos'),
      api<{ produtos: ProdutoOpt[] }>('/api/v1/produtos?ativos=1').catch(() => ({ produtos: [] })),
      api<{ modelos: ModeloOpt[] }>('/api/v1/modelos?ativos=1').catch(() => ({
        modelos: [] as ModeloOpt[],
      })),
    ])
    const estoqueaveis = p.produtos.filter((x) => x.estoqueavel && x.ativo)
    setSaldos(s.saldos)
    setSaldosModeloApi(s.saldos_por_modelo ?? [])
    setVolumes(v.volumes)
    setMovs(m.movimentos)
    setProdutos(estoqueaveis)
    setModelos(mods.modelos)
    return estoqueaveis
  }
  useEffect(() => {
    refresh().catch((err) => setError(err instanceof Error ? err.message : 'Erro'))
  }, [])

  async function onAjuste(e: FormEvent) {
    e.preventDefault()
    if (!canAjuste) return
    const produto = produtos.find((p) => String(p.id) === String(produtoId))
    const ok = await pedirConfirmacao({
      titulo: sentido === 'entrada' ? 'Registrar entrada' : 'Registrar saída',
      mensagem: `Registrar ${sentido} de ${qtde} em ${produto?.codigo || 'este produto'}? O saldo é atualizado na hora.`,
      tom: sentido === 'saida' ? 'danger' : 'primary',
    })
    if (!ok) return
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
      // ADR_016 — contrato espelhado do Receber NF (modelo por rolo na entrada).
      if (sentido === 'entrada') {
        if (modeloId === '__novo__') {
          const nome = modeloNovo.trim()
          if (!nome) {
            setError('Informe o nome do novo modelo.')
            setBusy(false)
            return
          }
          body.modelo_novo = nome
        } else if (modeloId === '') {
          body.modelo_id = null
        } else {
          body.modelo_id = Number(modeloId)
        }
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
      setModeloNovo('')
      const estoqueaveis = await refresh()
      // Produto pode ter recebido default de modelo (ADR_016) — re-sugere.
      sugerirModeloDoProduto(estoqueaveis.find((x) => String(x.id) === String(produtoId)) ?? null)
    } catch (err) {
      setError(apiErrorMessage(err, 'Falha no ajuste'))
    } finally {
      setBusy(false)
    }
  }

  return (
    <div className="page desk-page">
      <PageHeader
        title="Estoque"
        description="Saldos, rolos e movimentos — ajuste manual opcional."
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

      <CadastroTabs
        tabs={
          canAjuste
            ? ['Saldos', 'Rolos disponíveis', 'Movimentos', 'Entrada / saída manual']
            : ['Saldos', 'Rolos disponíveis', 'Movimentos']
        }
        active={vista}
        onChange={setVista}
        counts={{
          Saldos: saldos.length,
          'Rolos disponíveis': volumes.length,
          Movimentos: movs.length,
        }}
      />

      {vista === 'Saldos' ? (
      <section className="panel nf-lista-panel desk-lista">
        <div className="nf-lista-head">
          <div className="nf-lista-title-row">
            <h2>Saldos</h2>
          </div>
          {saldos.length > 0 ? (
            <p className="muted nf-lista-meta">
              {saldos.length} SKU(s) · {nModelos} modelo(s)
              {saldoTab === 'Por SKU'
                ? ` · página ${Math.min(skuPage, skuTotalPages)}/${skuTotalPages}`
                : ` · página ${Math.min(modPage, modTotalPages)}/${modTotalPages}`}
            </p>
          ) : null}
        </div>

        {saldos.length === 0 ? (
          <p className="muted">
            Sem saldo. Confirme uma NF em <Link to="/entradas">Receber NF</Link>
            {canAjuste ? (
              <>
                {' '}
                ou use a aba <button type="button" className="linkish" onClick={() => setVista('Entrada / saída manual')}>Entrada / saída manual</button>
              </>
            ) : null}
            .
          </p>
        ) : (
          <>
            <CadastroTabs
              tabs={['Por SKU', 'Por modelo']}
              active={saldoTab}
              onChange={(t) => {
                setSaldoTab(t)
                setSkuPage(1)
                setModPage(1)
              }}
              counts={{
                'Por SKU': saldos.length,
                'Por modelo': nModelos,
              }}
            />
            {saldoTab === 'Por SKU' ? (
              <>
                <div className="nf-lista-scroll">
                  <table className="itens nf-lista-table">
                    <thead>
                      <tr>
                        <th>
                          <button type="button" className="nf-th-btn" onClick={() => toggleSkuSort('sku')}>
                            SKU{markSku('sku')}
                          </button>
                        </th>
                        <th>
                          <button
                            type="button"
                            className="nf-th-btn"
                            onClick={() => toggleSkuSort('descricao')}
                          >
                            Descrição{markSku('descricao')}
                          </button>
                        </th>
                        <th className="num">
                          <button type="button" className="nf-th-btn" onClick={() => toggleSkuSort('qtde')}>
                            Qtde{markSku('qtde')}
                          </button>
                        </th>
                        <th className="num">
                          <button type="button" className="nf-th-btn" onClick={() => toggleSkuSort('rolos')}>
                            Rolos{markSku('rolos')}
                          </button>
                        </th>
                        <th className="num">
                          <button type="button" className="nf-th-btn" onClick={() => toggleSkuSort('custo')}>
                            Custo méd.{markSku('custo')}
                          </button>
                        </th>
                      </tr>
                    </thead>
                    <tbody>
                      {saldosSkuPagina.map((s) => {
                        const mods = modelosPorSku.get(s.produto_id) ?? []
                        const modeloLabel =
                          mods.length > 1
                            ? `Vários modelos: ${mods.join(' · ')}`
                            : mods[0] || s.modelo_nome || null
                        return (
                          <tr key={s.produto_id}>
                            <td className="mono">{s.produto_codigo}</td>
                            <td>
                              {s.descricao}
                              {modeloLabel ? <div className="sku-modelo">{modeloLabel}</div> : null}
                            </td>
                            <td className="num">
                              {qtdeComUnidade(s.qtde, s.unidade, (s.volumes_disponiveis ?? 0) > 0)}
                            </td>
                            <td className="num">
                              {(s.volumes_disponiveis ?? 0) > 0
                                ? `${s.volumes_disponiveis}`
                                : '—'}
                            </td>
                            <td className="num">{s.custo_medio}</td>
                          </tr>
                        )
                      })}
                    </tbody>
                  </table>
                </div>
                <ListaPager
                  page={skuPage}
                  totalPages={skuTotalPages}
                  total={saldosSkuOrdenados.length}
                  onPage={setSkuPage}
                />
              </>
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
                            onClick={() => toggleModSort('modelo')}
                          >
                            Modelo{markMod('modelo')}
                          </button>
                        </th>
                        <th>
                          <button type="button" className="nf-th-btn" onClick={() => toggleModSort('sku')}>
                            SKU{markMod('sku')}
                          </button>
                        </th>
                        <th>
                          <button
                            type="button"
                            className="nf-th-btn"
                            onClick={() => toggleModSort('descricao')}
                          >
                            Descrição{markMod('descricao')}
                          </button>
                        </th>
                        <th className="num">
                          <button type="button" className="nf-th-btn" onClick={() => toggleModSort('qtde')}>
                            Qtde{markMod('qtde')}
                          </button>
                        </th>
                        <th className="num">
                          <button type="button" className="nf-th-btn" onClick={() => toggleModSort('rolos')}>
                            Rolos{markMod('rolos')}
                          </button>
                        </th>
                        <th className="num">
                          <button type="button" className="nf-th-btn" onClick={() => toggleModSort('custo')}>
                            Custo méd.{markMod('custo')}
                          </button>
                        </th>
                      </tr>
                    </thead>
                    <tbody>
                      {saldosModPagina.map((s) => {
                        const modelo = s.modelo_nome?.trim() || 'Sem modelo'
                        const custo =
                          ('custo_medio' in s && s.custo_medio != null && s.custo_medio !== ''
                            ? s.custo_medio
                            : null) ??
                          custoMedioPorSku.get(s.produto_id) ??
                          '—'
                        return (
                          <tr
                            key={`${s.modelo_id ?? 'sem'}-${s.produto_id}-${s.produto_codigo ?? ''}`}
                          >
                            <td>{modelo}</td>
                            <td className="mono">{s.produto_codigo}</td>
                            <td>{s.descricao}</td>
                            <td className="num">
                              {qtdeComUnidade(s.qtde, s.unidade, (s.volumes_disponiveis ?? 0) > 0)}
                            </td>
                            <td className="num">
                              {(s.volumes_disponiveis ?? 0) > 0
                                ? `${s.volumes_disponiveis}`
                                : '—'}
                            </td>
                            <td className="num">{custo}</td>
                          </tr>
                        )
                      })}
                    </tbody>
                  </table>
                </div>
                <ListaPager
                  page={modPage}
                  totalPages={modTotalPages}
                  total={saldosModOrdenados.length}
                  onPage={setModPage}
                />
              </>
            )}
          </>
        )}
      </section>
      ) : null}

      {vista === 'Rolos disponíveis' ? (
      <section className="panel nf-lista-panel desk-lista">
        <div className="nf-lista-head">
          <div className="nf-lista-title-row">
            <h2>Rolos disponíveis</h2>
          </div>
          {volumes.length > 0 ? (
            <p className="muted nf-lista-meta">
              {volumes.length} rolo(s) · página {Math.min(volPage, volTotalPages)}/{volTotalPages}
            </p>
          ) : null}
        </div>
        {volumes.length === 0 ? (
          <p className="muted">Nenhum rolo disponível. Declare na entrada ou receba NF com volumes.</p>
        ) : (
          <>
            <div className="nf-lista-scroll">
              <table className="itens nf-lista-table">
                <thead>
                  <tr>
                    <th>
                      <button type="button" className="nf-th-btn" onClick={() => toggleVolSort('codigo')}>
                        Código{markVol('codigo')}
                      </button>
                    </th>
                    <th>
                      <button type="button" className="nf-th-btn" onClick={() => toggleVolSort('sku')}>
                        SKU{markVol('sku')}
                      </button>
                    </th>
                    <th className="num">
                      <button type="button" className="nf-th-btn" onClick={() => toggleVolSort('qtde')}>
                        Qtde{markVol('qtde')}
                      </button>
                    </th>
                    <th>
                      <button type="button" className="nf-th-btn" onClick={() => toggleVolSort('status')}>
                        Status{markVol('status')}
                      </button>
                    </th>
                    <th>
                      <button type="button" className="nf-th-btn" onClick={() => toggleVolSort('obs')}>
                        Obs.{markVol('obs')}
                      </button>
                    </th>
                  </tr>
                </thead>
                <tbody>
                  {volumesPagina.map((v) => (
                    <tr key={v.id}>
                      <td className="mono">{v.codigo}</td>
                      <td>
                        {v.produto_codigo}
                        {v.modelo_nome ? <div className="sku-modelo">{v.modelo_nome}</div> : null}
                      </td>
                      <td className="num">
                        {qtdeComUnidade(v.qtde, v.unidade, true)}
                      </td>
                      <td>{v.status}</td>
                      <td className="muted">{v.observacao || '—'}</td>
                    </tr>
                  ))}
                </tbody>
              </table>
            </div>
            <ListaPager
              page={volPage}
              totalPages={volTotalPages}
              total={volumesOrdenados.length}
              onPage={setVolPage}
            />
          </>
        )}
      </section>
      ) : null}

      {vista === 'Movimentos' ? (
      <section className="panel nf-lista-panel desk-lista">
        <div className="nf-lista-head">
          <div className="nf-lista-title-row">
            <h2>Movimentos</h2>
          </div>
          {movs.length > 0 ? (
            <p className="muted nf-lista-meta">
              {movs.length} movimento(s) · página {Math.min(movPage, movTotalPages)}/{movTotalPages}
            </p>
          ) : null}
        </div>
        {movs.length === 0 ? (
          <p className="muted">Nenhum movimento ainda.</p>
        ) : (
          <>
            <div className="nf-lista-scroll">
              <table className="itens nf-lista-table">
                <thead>
                  <tr>
                    <th>
                      <button type="button" className="nf-th-btn" onClick={() => toggleMovSort('codigo')}>
                        Código{markMov('codigo')}
                      </button>
                    </th>
                    <th>
                      <button type="button" className="nf-th-btn" onClick={() => toggleMovSort('tipo')}>
                        Tipo{markMov('tipo')}
                      </button>
                    </th>
                    <th>
                      <button type="button" className="nf-th-btn" onClick={() => toggleMovSort('sku')}>
                        SKU{markMov('sku')}
                      </button>
                    </th>
                    <th className="num">
                      <button type="button" className="nf-th-btn" onClick={() => toggleMovSort('qtde')}>
                        Qtde{markMov('qtde')}
                      </button>
                    </th>
                    <th className="num">
                      <button type="button" className="nf-th-btn" onClick={() => toggleMovSort('custo')}>
                        Custo{markMov('custo')}
                      </button>
                    </th>
                    <th>
                      <button type="button" className="nf-th-btn" onClick={() => toggleMovSort('data')}>
                        Data{markMov('data')}
                      </button>
                    </th>
                    <th>
                      <button type="button" className="nf-th-btn" onClick={() => toggleMovSort('obs')}>
                        Obs.{markMov('obs')}
                      </button>
                    </th>
                  </tr>
                </thead>
                <tbody>
                  {movsPagina.map((m) => (
                    <tr key={m.codigo}>
                      <td className="mono">{m.codigo}</td>
                      <td>{m.tipo}</td>
                      <td>
                        {m.produto_codigo}
                        {m.modelo_nome ? <div className="sku-modelo">{m.modelo_nome}</div> : null}
                      </td>
                      <td className="num">{m.qtde}</td>
                      <td className="num">{m.custo_unitario}</td>
                      <td className="muted">{formatDataCurta(m.created_at)}</td>
                      <td className="muted">{m.observacao || '—'}</td>
                    </tr>
                  ))}
                </tbody>
              </table>
            </div>
            <ListaPager
              page={movPage}
              totalPages={movTotalPages}
              total={movsOrdenados.length}
              onPage={setMovPage}
            />
          </>
        )}
      </section>
      ) : null}

      {vista === 'Entrada / saída manual' && canAjuste && (
        <section className="panel desk-ficha">
          <h2>Entrada / saída manual</h2>
          <p className="muted tiny" style={{ marginTop: 0 }}>
            Ajuste pontual. Na entrada, informe o modelo (padrão Receber NF) e, se quiser, declare
            rolos.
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
                    onChange={(e) => {
                      const next = e.target.value
                      setProdutoId(next)
                      const p = produtos.find((x) => String(x.id) === next) ?? null
                      sugerirModeloDoProduto(p)
                    }}
                  >
                    <option value="">Selecione…</option>
                    {produtos.map((p) => (
                      <option key={p.id} value={p.id}>
                        {rotuloProduto(p)}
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
                      if (next === 'saida') {
                        setDeclararRolos(false)
                        setModeloId('')
                        setModeloNovo('')
                      } else {
                        sugerirModeloDoProduto(produtoSelecionado)
                      }
                    }}
                  >
                    <option value="entrada">Entrada</option>
                    <option value="saida">Saída</option>
                  </select>
                </label>
              </div>
              {sentido === 'entrada' ? (
                <div
                  style={{
                    display: 'grid',
                    gap: '0.35rem',
                    fontSize: '0.9rem',
                    color: 'var(--muted)',
                    fontWeight: 600,
                  }}
                >
                  Modelo
                  <ModeloCombobox
                    modelos={modelos}
                    value={modeloId}
                    modeloNovo={modeloNovo}
                    suggestedId={modeloSuggestedId}
                    priorityIds={modeloPriorityIds}
                    disabled={busy || !produtoId}
                    onChange={(next) => {
                      setModeloId(next.modelo_id)
                      setModeloNovo(next.modelo_novo)
                    }}
                  />
                </div>
              ) : null}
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
                    Declarar rolos (opcional)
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
                      <p className="muted tiny" style={{ margin: 0 }}>
                        {qcomSignifica === 'ROLOS'
                          ? `A soma dos rolos deve ser ${qtde}. O saldo entra em etiquetas. Custo = R$/rolo.`
                          : `A soma das etiquetas deve ser ${qtde}. Cada rolo pode ter qtde diferente.`}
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
    </div>
  )
}

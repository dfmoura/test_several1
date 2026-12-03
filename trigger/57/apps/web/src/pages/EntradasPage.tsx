import { Fragment, useEffect, useMemo, useState, type FormEvent } from 'react'
import { Link } from 'react-router-dom'
import { PageHeader } from '../components/PageHeader'
import { StatusPill } from '../components/StatusPill'
import { api } from '../lib/api'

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
  emitente_nome?: string | null
  emitente_cnpj?: string | null
  valor_total?: string | null
  warnings?: string[] | null
  created_at?: string
  tem_xml?: boolean
  resumo_an?: boolean
  itens_qtde?: number
}

type ProdutoOpt = { id: number; codigo: string; descricao: string; ncm?: string | null }

type ConferenciaItem = {
  n_item: number
  c_prod?: string | null
  x_prod?: string | null
  ncm?: string | null
  estoqueavel_sugerido?: boolean
  de_para?: { produto_id: number; produto_codigo: string; produto_descricao: string } | null
  candidatos?: ProdutoOpt[]
  preparado?: { produto_id?: number; produto_codigo?: string } | null
  produto_sugerido_id?: number | null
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
      return 'Homolog: sync valida integração; NF comercial real → upload XML ou virada para production.'
    case 'atualizar_do_fisco':
      return 'Pronto: um clique em Atualizar do fisco (não martelar).'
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

function buildItemConf(preview?: Preview, conferencia?: Conferencia | null): ItemConfLocal[] {
  const itens = preview?.itens ?? []
  return itens.map((it) => {
    const conf = conferencia?.itens?.find((c) => c.n_item === it.n_item)
    const sugerido = conf?.produto_sugerido_id ?? conf?.de_para?.produto_id ?? null
    const modo = sugerirModo(it.q_com, it.v_un_com)
    return {
      n_item: it.n_item,
      estoqueavel: conf?.estoqueavel_sugerido ?? it.estoqueavel_sugerido ?? true,
      produto_id: sugerido ?? '',
      declarar_rolos: false,
      qcom_significa: modo,
      composicao: sugerirComposicao(it.q_com, modo),
    }
  })
}

export function EntradasPage() {
  const [docs, setDocs] = useState<DocResumo[]>([])
  const [produtos, setProdutos] = useState<ProdutoOpt[]>([])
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
  const [confirmResult, setConfirmResult] = useState<{
    fornecedor?: { codigo: string; nome: string; documento: string }
    itens?: Array<{
      n_item: number
      produto_codigo: string
      produto_criado: boolean
      vinculado?: boolean
      estoqueavel: boolean
      movimento?: { codigo: string; qtde: string } | null
    }>
  } | null>(null)

  async function loadList() {
    const [res, st, prods] = await Promise.all([
      api<{ documentos: DocResumo[] }>('/api/v1/entradas'),
      api<CaixaStatus>('/api/v1/entradas/caixa/status'),
      api<{ produtos: ProdutoOpt[] }>('/api/v1/produtos?ativos=1').catch(() => ({ produtos: [] as ProdutoOpt[] })),
    ])
    setDocs(res.documentos)
    setCaixa(st)
    setProdutos(prods.produtos)
  }

  useEffect(() => {
    loadList().catch((err) => setError(err instanceof Error ? err.message : 'Erro'))
  }, [])

  function applySelection(
    documento: DocResumo & { preview?: Preview; destinatario_cnpj?: string },
    conferencia?: Conferencia | null,
    warnings?: string[],
  ) {
    const preview = documento.preview
    setSelected({ documento, preview, warnings: warnings ?? documento.warnings ?? [], conferencia })
    setItemConf(buildItemConf(preview, conferencia))
  }

  function payloadItens(incluirVolumes = false) {
    return itemConf.map((row) => {
      const base: Record<string, unknown> = {
        n_item: row.n_item,
        estoqueavel: row.estoqueavel,
        ...(row.produto_id === '' ? {} : { produto_id: row.produto_id }),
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
      await api<{ mensagem: string }>(`/api/v1/entradas/${selected.documento.id}/buscar-xml`, {
        method: 'POST',
        body: JSON.stringify({}),
      })
      setMsg('XML completo gravado — pode conferir.')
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
    if (!confirm('Marcar esta NF sem interesse? Ela sai da fila e não gera estoque.')) return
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
      const prods = await api<{ produtos: ProdutoOpt[] }>('/api/v1/produtos?ativos=1').catch(() => ({
        produtos: [] as ProdutoOpt[],
      }))
      setProdutos(prods.produtos)
    } catch (err) {
      setError(apiErrorMessage(err, 'Falha ao preparar produtos'))
    } finally {
      setBusy(false)
    }
  }

  async function confirmar() {
    if (!selected) return
    if (!confirm('Confirmar entrada? Isso lança estoque nos itens marcados como estoqueáveis.')) return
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
          ? `Entrada confirmada — estoque + ${nVol} rolo(s). Próximo: ver saldos ou vender.`
          : 'Entrada confirmada — estoque atualizado. Próximo: ver saldos ou vender.',
      )
      await loadList()
    } catch (err) {
      setError(apiErrorMessage(err, 'Falha ao confirmar'))
    } finally {
      setBusy(false)
    }
  }

  const preview = selected?.preview
  const naCaixa = docs.filter((d) => d.status === 'NA_CAIXA' || d.status === 'EM_CONFERENCIA')
  const ignorados = docs.filter((d) => d.status === 'IGNORADO')
  const lancados = docs.filter((d) => d.status === 'LANCADO')
  const local = caixa?.stage === 'local'
  const pendente =
    selected &&
    (selected.documento.status === 'NA_CAIXA' || selected.documento.status === 'EM_CONFERENCIA')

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

  return (
    <div className="page">
      <PageHeader
        title="Receber NF"
        description="Upload ou fisco → conferir de-para → confirmar estoque. Dá para ignorar NF e cadastrar fornecedor/produtos antes do lançamento."
      />

      <form className="panel form-grid single" onSubmit={upload}>
        <h2>1 · Carregar XML</h2>
        <p className="muted" style={{ margin: 0, gridColumn: '1 / -1' }}>
          Arquivo da NF-e emitida contra o CNPJ da empresa. Lab:{' '}
          <code>docs/fixtures/lab-nfe-ciclo.xml</code>
        </p>
        <label>
          Arquivo .xml
          <input
            type="file"
            accept=".xml,text/xml,application/xml"
            onChange={(e) => setArquivo(e.target.files?.[0] ?? null)}
            required
          />
        </label>
        {msg && <p className="ok">{msg}</p>}
        {error && <p className="err">{error}</p>}
        <button type="submit" className="btn" disabled={busy}>
          {busy ? 'Enviando…' : 'Carregar XML (ainda sem estoque)'}
        </button>
      </form>

      <section className="panel">
        <h2>2 · Aguardando conferência ({naCaixa.length})</h2>
        {naCaixa.length === 0 ? (
          <p className="muted">Nenhuma nota pendente. Carregue um XML acima.</p>
        ) : (
          <ul className="doc-list">
            {naCaixa.map((d) => (
              <li key={d.id}>
                <button type="button" className="linkish" onClick={() => openDoc(d.id)}>
                  NF {d.numero}/{d.serie} · {d.emitente_nome || d.emitente_cnpj || '—'} · R${' '}
                  {d.valor_total ?? '—'} · {d.origem || 'UPLOAD'}
                  {d.resumo_an ? ' · resumo' : ''} <StatusPill status={d.status} />
                </button>
              </li>
            ))}
          </ul>
        )}

        {ignorados.length > 0 && (
          <>
            <h3 className="subhead">Sem interesse ({ignorados.length})</h3>
            <ul className="doc-list">
              {ignorados.map((d) => (
                <li key={d.id}>
                  <button type="button" className="linkish" onClick={() => openDoc(d.id)}>
                    NF {d.numero}/{d.serie} · {d.emitente_nome || '—'} <StatusPill status={d.status} />
                  </button>{' '}
                  <button type="button" className="btn secondary" disabled={busy} onClick={() => reabrir(d.id)}>
                    Reabrir
                  </button>
                </li>
              ))}
            </ul>
          </>
        )}

        {lancados.length > 0 && (
          <>
            <h3 className="subhead">Já no estoque ({lancados.length})</h3>
            <ul className="doc-list">
              {lancados.map((d) => (
                <li key={d.id}>
                  <button type="button" className="linkish" onClick={() => openDoc(d.id)}>
                    NF {d.numero}/{d.serie} · {d.emitente_nome || '—'} · R$ {d.valor_total ?? '—'}{' '}
                    <StatusPill status={d.status} />
                  </button>
                </li>
              ))}
            </ul>
          </>
        )}
      </section>

      {selected && preview && (
        <section className="panel">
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
              <button type="button" className="btn" disabled={busy} onClick={buscarXmlCompleto}>
                Buscar XML completo no fisco
              </button>
            ) : null}
            {pendente ? (
              <>
                <button type="button" className="btn secondary" disabled={busy} onClick={garantirFornecedor}>
                  Cadastrar fornecedor (sem estoque)
                </button>
                <button type="button" className="btn secondary" disabled={busy} onClick={prepararItens}>
                  Preparar produtos / de-para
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

          {(preview.itens?.length ?? 0) > 0 && (
            <table className="itens">
              <thead>
                <tr>
                  <th>#</th>
                  <th>cProd</th>
                  <th>Descrição</th>
                  <th>NCM</th>
                  <th>Qtde</th>
                  <th>Estoqueável</th>
                  <th>SKU / de-para</th>
                  <th>Rolos</th>
                </tr>
              </thead>
              <tbody>
                {(preview.itens ?? []).map((it) => {
                  const conf = itemConf.find((c) => c.n_item === it.n_item)
                  const sug = selected.conferencia?.itens?.find((c) => c.n_item === it.n_item)
                  const somaEtq = conf ? somaComposicao(conf.composicao) : 0
                  const nRolos = conf ? contarRolos(conf.composicao) : 0
                  const qNf = Number(String(it.q_com).replace(',', '.')) || 0
                  const modo = conf?.qcom_significa ?? 'ETIQUETAS'
                  const somaOk =
                    !conf?.declarar_rolos ||
                    (modo === 'ROLOS'
                      ? Math.abs(nRolos - qNf) < 0.000001
                      : Math.abs(somaEtq - qNf) < 0.000001)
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
                              {modo === 'ROLOS'
                                ? `→ ${nRolos} rolo(s) · ${somaEtq} etiquetas`
                                : `→ ${somaEtq} etiquetas`}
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
                              <option value="">Automático (de-para ou criar)</option>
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
                          <td colSpan={8}>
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
                                  <option value="ROLOS">Rolos (ex.: 53 UN = 53 rolos)</option>
                                </select>
                              </label>
                              <p className="muted" style={{ margin: 0 }}>
                                {modo === 'ROLOS'
                                  ? `Σ rolos deve fechar ${it.q_com}. Saldo entra em etiquetas (Σ conteúdo).`
                                  : `Σ etiquetas deve fechar ${it.q_com} ${it.u_com}. Cada rolo pode ter qtde diferente.`}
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
          )}

          {pendente ? (
            <div className="fat-actions" style={{ marginTop: '1rem' }}>
              <button type="button" className="btn" onClick={confirmar} disabled={busy}>
                {busy ? 'Confirmando…' : 'Confirmar entrada → gerar estoque'}
              </button>
              <p className="muted" style={{ margin: 0 }}>
                Opcional: prepare fornecedor/produtos antes. Confirmar é o único passo que move estoque.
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
      )}

      <section className="panel">
        <h2>Atualizar do fisco</h2>
        {caixa ? (
          <>
            <p>
              {local
                ? 'Ambiente local: importa XMLs da pasta lab destinados ao CNPJ (sem AN).'
                : `Busca notas destinadas ao CNPJ no Ambiente Nacional (driver ${caixa.driver || 'sefaz'}).`}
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
            {rotuloProximoPasso(caixa.proximo_passo) && (
              <p className={caixa.pode_sincronizar ? 'ok' : 'err'}>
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
            )}
            {caixa.avisos.map((a) => (
              <p key={a} className="muted">
                {a}
              </p>
            ))}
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
          </>
        ) : (
          <p className="muted">Carregando…</p>
        )}
      </section>
    </div>
  )
}

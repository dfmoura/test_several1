import { useEffect, useMemo, useRef, useState, type FormEvent } from 'react'
import { CadastroTabs } from '../components/CadastroTabs'
import { CepLookupField } from '../components/CepLookupField'
import { CnaesAtividadesPanel } from '../components/CnaesAtividadesPanel'
import { MaiusculasButton } from '../components/MaiusculasButton'
import { QsaSociosPanel } from '../components/QsaSociosPanel'
import {
  api,
  type CnaeSecundario,
  type CnpjConsultaDados,
  type SocioQsa,
} from '../lib/api'
import { useCadastroTexto } from '../lib/cadastroTexto'
import { patchEnderecoFromCep } from '../lib/cepConsulta'
import { normalizeCnaesSecundarios, normalizeQsa } from '../lib/cnpjConsulta'

type Fornecedor = {
  id: number
  codigo: string
  documento: string
  nome: string
  nome_fantasia?: string | null
  ie?: string | null
  ind_ie_dest?: number | null
  im?: string | null
  suframa?: string | null
  regime?: string | null
  cnae?: string | null
  cnae_descricao?: string | null
  cnaes_secundarios?: CnaeSecundario[] | null
  email?: string | null
  telefone?: string | null
  cep?: string | null
  logradouro?: string | null
  numero?: string | null
  complemento?: string | null
  bairro?: string | null
  municipio?: string | null
  municipio_ibge?: string | null
  uf?: string | null
  ativo: boolean
}

type FormState = {
  documento: string
  nome: string
  nome_fantasia: string
  ie: string
  im: string
  suframa: string
  regime: string
  cnae: string
  cnae_descricao: string
  cnaes_secundarios: CnaeSecundario[]
  email: string
  telefone: string
  cep: string
  logradouro: string
  numero: string
  complemento: string
  bairro: string
  municipio: string
  municipio_ibge: string
  uf: string
  ativo: boolean
}

const TABS = ['Identificação', 'Atividades', 'Sócios'] as const

const LISTA_PAGE_SIZE = 15

type ListaSortKey = 'codigo' | 'nome' | 'documento' | 'municipio' | 'uf' | 'telefone' | 'situacao'
type SituacaoFiltro = 'todos' | 'ativos' | 'inativos'

function digitsOnly(v: string): string {
  return v.replace(/\D+/g, '')
}

function sortValueFornecedor(f: Fornecedor, key: ListaSortKey): string | number {
  switch (key) {
    case 'codigo':
      return f.codigo ?? ''
    case 'nome':
      return f.nome ?? ''
    case 'documento':
      return digitsOnly(f.documento ?? '')
    case 'municipio':
      return f.municipio ?? ''
    case 'uf':
      return f.uf ?? ''
    case 'telefone':
      return digitsOnly(f.telefone ?? '')
    case 'situacao':
      return f.ativo ? 1 : 0
  }
}

function fornecedorCombinaBusca(f: Fornecedor, busca: string): boolean {
  const q = busca.trim().toLowerCase()
  if (!q) return true
  const qDigits = digitsOnly(q)
  const campos = [f.codigo, f.nome, f.documento, f.municipio, f.uf, f.telefone, f.email, f.nome_fantasia]
  if (campos.some((v) => (v ?? '').toLowerCase().includes(q))) return true
  if (qDigits.length >= 2) {
    return [f.documento, f.telefone, f.cep].some((v) => digitsOnly(v ?? '').includes(qDigits))
  }
  return false
}

const empty: FormState = {
  documento: '',
  nome: '',
  nome_fantasia: '',
  ie: '',
  im: '',
  suframa: '',
  regime: '',
  cnae: '',
  cnae_descricao: '',
  cnaes_secundarios: [],
  email: '',
  telefone: '',
  cep: '',
  logradouro: '',
  numero: '',
  complemento: '',
  bairro: '',
  municipio: '',
  municipio_ibge: '',
  uf: '',
  ativo: true,
}

function deriveIndIeDest(ie: string): number {
  const raw = ie.trim().toUpperCase()
  if (!raw) return 9
  const norm = raw.replace(/\s+/g, ' ')
  if (['ISENTO', 'ISENTA', 'IE ISENTO', 'IE ISENTA'].includes(norm)) return 2
  if (/\d/.test(norm)) return 1
  return 9
}

function indLabel(ind: number): string {
  if (ind === 1) return '1 — Contribuinte ICMS'
  if (ind === 2) return '2 — Isento'
  return '9 — Não contribuinte'
}

function fromFornecedor(f: Fornecedor): FormState {
  return {
    documento: f.documento ?? '',
    nome: f.nome ?? '',
    nome_fantasia: f.nome_fantasia ?? '',
    ie: f.ie ?? '',
    im: f.im ?? '',
    suframa: f.suframa ?? '',
    regime: f.regime ?? '',
    cnae: f.cnae ?? '',
    cnae_descricao: f.cnae_descricao ?? '',
    cnaes_secundarios: normalizeCnaesSecundarios(f.cnaes_secundarios),
    email: f.email ?? '',
    telefone: f.telefone ?? '',
    cep: f.cep ?? '',
    logradouro: f.logradouro ?? '',
    numero: f.numero ?? '',
    complemento: f.complemento ?? '',
    bairro: f.bairro ?? '',
    municipio: f.municipio ?? '',
    municipio_ibge: f.municipio_ibge ?? '',
    uf: f.uf ?? '',
    ativo: f.ativo,
  }
}

export function FornecedoresPage() {
  const [lista, setLista] = useState<Fornecedor[]>([])
  const [form, setForm] = useState<FormState>(empty)
  const texto = useCadastroTexto(form, setForm)
  const [busy, setBusy] = useState(false)
  const [msg, setMsg] = useState<string | null>(null)
  const [error, setError] = useState<string | null>(null)
  const [tab, setTab] = useState<string>('Identificação')
  const [vista, setVista] = useState('Cadastrados')
  const [socios, setSocios] = useState<SocioQsa[]>([])
  const [busca, setBusca] = useState('')
  const [situacao, setSituacao] = useState<SituacaoFiltro>('todos')
  const [ufFiltro, setUfFiltro] = useState('')
  const [listaSort, setListaSort] = useState<{ key: ListaSortKey; dir: 'asc' | 'desc' }>({
    key: 'nome',
    dir: 'asc',
  })
  const [listaPage, setListaPage] = useState(1)
  const [selecionadoId, setSelecionadoId] = useState<number | null>(null)
  const cepMarkRef = useRef<((cep: string) => void) | null>(null)

  const indDerivado = useMemo(() => deriveIndIeDest(form.ie), [form.ie])

  const ufsDisponiveis = useMemo(() => {
    const set = new Set<string>()
    for (const f of lista) {
      const uf = (f.uf ?? '').trim().toUpperCase()
      if (uf) set.add(uf)
    }
    return [...set].sort((a, b) => a.localeCompare(b, 'pt-BR'))
  }, [lista])

  const listaFiltrada = useMemo(() => {
    return lista.filter((f) => {
      if (situacao === 'ativos' && !f.ativo) return false
      if (situacao === 'inativos' && f.ativo) return false
      if (ufFiltro && (f.uf ?? '').toUpperCase() !== ufFiltro) return false
      return fornecedorCombinaBusca(f, busca)
    })
  }, [lista, busca, situacao, ufFiltro])

  const listaOrdenada = useMemo(() => {
    const rows = [...listaFiltrada]
    const { key, dir } = listaSort
    const mul = dir === 'asc' ? 1 : -1
    rows.sort((a, b) => {
      const va = sortValueFornecedor(a, key)
      const vb = sortValueFornecedor(b, key)
      if (typeof va === 'number' && typeof vb === 'number') return (va - vb) * mul
      return String(va).localeCompare(String(vb), 'pt-BR', { numeric: true }) * mul
    })
    return rows
  }, [listaFiltrada, listaSort])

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
        : { key, dir: key === 'situacao' ? 'desc' : 'asc' },
    )
    setListaPage(1)
  }

  function sortMark(key: ListaSortKey): string {
    if (listaSort.key !== key) return ''
    return listaSort.dir === 'asc' ? ' ↑' : ' ↓'
  }

  function alterarBusca(v: string) {
    setBusca(v)
    setListaPage(1)
  }

  function alterarSituacao(v: SituacaoFiltro) {
    setSituacao(v)
    setListaPage(1)
  }

  function alterarUf(v: string) {
    setUfFiltro(v)
    setListaPage(1)
  }

  async function load() {
    const res = await api<{ fornecedores: Fornecedor[] }>('/api/v1/fornecedores')
    setLista(res.fornecedores)
  }

  useEffect(() => {
    load().catch((err) => setError(err instanceof Error ? err.message : 'Erro'))
  }, [])

  function setField<K extends keyof FormState>(key: K, value: FormState[K]) {
    texto.alterarCampo(key, value)
    setForm((prev) => ({ ...prev, [key]: value }))
  }

  async function buscarCnpj() {
    setBusy(true)
    setError(null)
    setMsg(null)
    try {
      const res = await api<{ dados: CnpjConsultaDados }>('/api/v1/fornecedores/consultar-cnpj', {
        method: 'POST',
        body: JSON.stringify({ cnpj: form.documento }),
      })
      const d = res.dados
      const sec = normalizeCnaesSecundarios(d.cnaes_secundarios)
      const qsa = normalizeQsa(d.qsa)
      setForm((prev) => ({
        ...prev,
        documento: d.documento || prev.documento,
        ...texto.nomesDaConsulta(prev, d),
        cnae: d.cnae || prev.cnae,
        cnae_descricao: d.cnae_descricao || prev.cnae_descricao,
        cnaes_secundarios: sec.length > 0 ? sec : prev.cnaes_secundarios,
        regime: d.regime_sugerido || prev.regime,
        email: d.email || prev.email,
        telefone: d.telefone || prev.telefone,
        cep: d.cep || prev.cep,
        logradouro: d.logradouro || prev.logradouro,
        numero: d.numero || prev.numero,
        complemento: d.complemento || prev.complemento,
        bairro: d.bairro || prev.bairro,
        municipio: d.municipio || prev.municipio,
        municipio_ibge: d.municipio_ibge || prev.municipio_ibge,
        uf: d.uf || prev.uf,
      }))
      texto.registrarConsulta(d)
      if (d.cep) cepMarkRef.current?.(d.cep)
      setSocios(qsa)
      setMsg(
        `Dados carregados (${sec.length} CNAE(s), ${qsa.length} sócio(s)). Preferência: origem via XML.`,
      )
    } catch (err) {
      setError(err instanceof Error ? err.message : 'Falha na consulta')
    } finally {
      setBusy(false)
    }
  }

  async function salvar(e: FormEvent) {
    e.preventDefault()
    setBusy(true)
    setError(null)
    setMsg(null)
    try {
      const res = await api<Fornecedor>('/api/v1/fornecedores', {
        method: 'POST',
        body: JSON.stringify({
          ...form,
          regime: form.regime.trim() || null,
          cnae: form.cnae || null,
          cnae_descricao: form.cnae_descricao || null,
          cnaes_secundarios: form.cnaes_secundarios,
        }),
      })
      setForm(texto.salvo(fromFornecedor(res)))
      setMsg('Fornecedor salvo. Preferência: origem via Receber NF (XML).')
      await load()
    } catch (err) {
      const anyErr = err as Error & { data?: { message?: string; errors?: Record<string, string[]> } }
      if (anyErr.data?.errors) {
        setError(Object.values(anyErr.data.errors).flat().join(' · '))
      } else {
        setError(anyErr.message || 'Falha ao salvar')
      }
    } finally {
      setBusy(false)
    }
  }

  function editar(f: Fornecedor) {
    setForm(texto.abrir(fromFornecedor(f)))
    setSocios([])
    setTab('Identificação')
    setSelecionadoId(f.id)
    setVista('Novo / corrigir')
    setMsg(null)
    setError(null)
  }

  function novo() {
    setForm(empty)
    texto.novo()
    setSocios([])
    setTab('Identificação')
    setSelecionadoId(null)
    setVista('Novo / corrigir')
    setMsg(null)
    setError(null)
  }

  return (
    <div className="page desk-page">
      <header className="page-head">
        <h1>Fornecedores</h1>
        <p className="muted">Consulta e correção. Preferência: criar via Receber NF (XML).</p>
      </header>

      <CadastroTabs
        tabs={['Cadastrados', 'Novo / corrigir']}
        active={vista}
        onChange={setVista}
        counts={{ Cadastrados: lista.length }}
      />

      {vista === 'Cadastrados' ? (
      <section className="panel desk-lista">
        <div className="vendas-lista-head">
          <h2>Cadastrados</h2>
          {lista.length > 0 && (
            <p className="muted vendas-lista-meta">
              {listaOrdenada.length} de {lista.length} · página {Math.min(listaPage, listaTotalPages)} de{' '}
              {listaTotalPages}
            </p>
          )}
        </div>
        {lista.length === 0 ? (
          <p className="muted">Nenhum fornecedor. Confirme uma NF de compra ou cadastre abaixo.</p>
        ) : (
          <>
            <div className="clientes-lista-filtros">
              <label>
                Buscar
                <input
                  value={busca}
                  onChange={(e) => alterarBusca(e.target.value)}
                  placeholder="Nome, documento, código, cidade…"
                  autoComplete="off"
                />
              </label>
              <label>
                Situação
                <select
                  value={situacao}
                  onChange={(e) => alterarSituacao(e.target.value as SituacaoFiltro)}
                >
                  <option value="todos">Todos</option>
                  <option value="ativos">Ativos</option>
                  <option value="inativos">Inativos</option>
                </select>
              </label>
              <label>
                UF
                <select value={ufFiltro} onChange={(e) => alterarUf(e.target.value)}>
                  <option value="">Todas</option>
                  {ufsDisponiveis.map((uf) => (
                    <option key={uf} value={uf}>
                      {uf}
                    </option>
                  ))}
                </select>
              </label>
            </div>
            {listaOrdenada.length === 0 ? (
              <p className="muted">Nenhum fornecedor corresponde ao filtro.</p>
            ) : (
              <>
                <div className="vendas-lista-scroll clientes-lista-scroll">
                  <table className="itens vendas-lista-table">
                    <thead>
                      <tr>
                        {(
                          [
                            ['codigo', 'Código'],
                            ['nome', 'Nome'],
                            ['documento', 'Documento'],
                            ['municipio', 'Município'],
                            ['uf', 'UF'],
                            ['telefone', 'Telefone'],
                            ['situacao', 'Situação'],
                          ] as [ListaSortKey, string][]
                        ).map(([key, label]) => (
                          <th key={key}>
                            <button
                              type="button"
                              className="vendas-th-btn"
                              onClick={() => toggleListaSort(key)}
                            >
                              {label}
                              {sortMark(key)}
                            </button>
                          </th>
                        ))}
                      </tr>
                    </thead>
                    <tbody>
                      {listaPagina.map((f) => (
                        <tr
                          key={f.id}
                          className={selecionadoId === f.id ? 'is-selected' : undefined}
                          onClick={() => editar(f)}
                          title={[f.logradouro, f.numero, f.bairro].filter(Boolean).join(', ') || undefined}
                        >
                          <td className="mono">
                            <button
                              type="button"
                              className="linkish"
                              onClick={(e) => {
                                e.stopPropagation()
                                editar(f)
                              }}
                            >
                              {f.codigo}
                            </button>
                          </td>
                          <td className="vendas-cell-clip" title={f.nome}>
                            {f.nome}
                          </td>
                          <td className="mono">{f.documento}</td>
                          <td>{f.municipio || '—'}</td>
                          <td>{f.uf || '—'}</td>
                          <td className="mono">{f.telefone || '—'}</td>
                          <td>{f.ativo ? 'ativo' : 'inativo'}</td>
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
                    {(Math.min(listaPage, listaTotalPages) - 1) * LISTA_PAGE_SIZE + 1}–
                    {Math.min(listaPage * LISTA_PAGE_SIZE, listaOrdenada.length)} de {listaOrdenada.length}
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
          </>
        )}
        <button type="button" className="btn secondary" onClick={novo}>
          Novo / corrigir
        </button>
      </section>
      ) : null}

      {vista === 'Novo / corrigir' ? (
      <form className="panel cadastro-ficha desk-ficha" onSubmit={salvar}>
        <div className="cadastro-tabs-bar">
          <CadastroTabs
            tabs={[...TABS]}
            active={tab}
            onChange={setTab}
            counts={{
              Atividades: form.cnaes_secundarios.length + (form.cnae ? 1 : 0),
              Sócios: socios.length,
            }}
          />
          <MaiusculasButton acao={texto.maiusculas} disabled={busy} />
        </div>

        <div className="desk-ficha-scroll">
        {tab === 'Identificação' && (
          <div className="form-grid">
            <div className="row cnpj-row">
              <label>
                CNPJ / CPF
                <input
                  value={form.documento}
                  onChange={(e) => setField('documento', e.target.value)}
                  required
                />
              </label>
              <button type="button" className="btn secondary" onClick={buscarCnpj} disabled={busy}>
                Buscar CNPJ
              </button>
            </div>

            <label>
              Nome / razão social
              <input value={form.nome} onChange={(e) => setField('nome', e.target.value)} required />
            </label>
            <label>
              Nome fantasia
              <input
                value={form.nome_fantasia}
                onChange={(e) => setField('nome_fantasia', e.target.value)}
              />
            </label>

            <label>
              IE
              <input
                value={form.ie}
                onChange={(e) => setField('ie', e.target.value)}
                placeholder="número ou ISENTO"
              />
            </label>
            <label>
              Indicador de IE (calculado)
              <input value={indLabel(indDerivado)} readOnly />
            </label>
            <label>
              Regime
              <select value={form.regime} onChange={(e) => setField('regime', e.target.value)}>
                <option value="">—</option>
                <option value="SIMPLES_NACIONAL">Simples Nacional</option>
                <option value="MEI">MEI</option>
                <option value="PRESUMIDO">Lucro Presumido</option>
                <option value="REAL">Lucro Real</option>
                <option value="ISENTO">Isento</option>
                <option value="OUTRO">Outro</option>
              </select>
            </label>
            <label>
              IM
              <input value={form.im} onChange={(e) => setField('im', e.target.value)} />
            </label>
            <label>
              SUFRAMA
              <input value={form.suframa} onChange={(e) => setField('suframa', e.target.value)} />
            </label>

            <label>
              E-mail
              <input
                type="email"
                value={form.email}
                onChange={(e) => setField('email', e.target.value)}
              />
            </label>
            <label>
              Telefone
              <input value={form.telefone} onChange={(e) => setField('telefone', e.target.value)} />
            </label>

            <CepLookupField
              value={form.cep}
              disabled={busy}
              markRef={cepMarkRef}
              onCepChange={(cep) => setField('cep', cep)}
              onConsulta={(d) => {
                setForm((prev) => ({ ...prev, ...patchEnderecoFromCep(d, prev) }))
              }}
              onOk={(m) => {
                setError(null)
                setMsg(m)
              }}
              onErr={(m) => {
                if (m) setError(m)
              }}
            />
            <label>
              Logradouro
              <input value={form.logradouro} onChange={(e) => setField('logradouro', e.target.value)} />
            </label>
            <label>
              Número
              <input value={form.numero} onChange={(e) => setField('numero', e.target.value)} />
            </label>
            <label>
              Complemento
              <input
                value={form.complemento}
                onChange={(e) => setField('complemento', e.target.value)}
              />
            </label>
            <label>
              Bairro
              <input value={form.bairro} onChange={(e) => setField('bairro', e.target.value)} />
            </label>
            <label>
              Município
              <input value={form.municipio} onChange={(e) => setField('municipio', e.target.value)} />
            </label>
            <label>
              IBGE
              <input
                value={form.municipio_ibge}
                onChange={(e) => setField('municipio_ibge', e.target.value)}
              />
            </label>
            <label>
              UF
              <input
                value={form.uf}
                maxLength={2}
                onChange={(e) => setField('uf', e.target.value.toUpperCase())}
              />
            </label>
            <label className="check">
              <input
                type="checkbox"
                checked={form.ativo}
                onChange={(e) => setField('ativo', e.target.checked)}
              />
              Ativo
            </label>
          </div>
        )}

        {tab === 'Atividades' && (
          <CnaesAtividadesPanel
            cnae={form.cnae}
            cnaeDescricao={form.cnae_descricao}
            cnaesSecundarios={form.cnaes_secundarios}
            onCnaeChange={(v) => setField('cnae', v)}
            onCnaeDescricaoChange={(v) => setField('cnae_descricao', v)}
          />
        )}

        {tab === 'Sócios' && (
          <QsaSociosPanel
            socios={socios}
            loading={busy}
            emptyHint="Consulte o CNPJ na aba Identificação para carregar os sócios."
          />
        )}

        </div>

        <div className="desk-ficha-actions">
          {msg && <p className="ok">{msg}</p>}
          {error && <p className="err">{error}</p>}
          <button type="submit" className="btn" disabled={busy}>
            {busy ? 'Salvando…' : 'Salvar fornecedor'}
          </button>
        </div>
      </form>
      ) : null}
    </div>
  )
}

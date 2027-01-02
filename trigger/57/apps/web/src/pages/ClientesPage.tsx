import { useEffect, useMemo, useRef, useState, type FormEvent } from 'react'
import { CadastroTabs } from '../components/CadastroTabs'
import { useConfirmacao } from '../components/Confirmacao'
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
import { EnderecosEntregaPanel } from '../components/EnderecoEntrega'
import { useCadastroTexto, type MaiusculasExtras } from '../lib/cadastroTexto'
import {
  enderecoMaiusculas,
  enderecoTemMinusculas,
  faltaNoEnderecoEntrega,
  formEnderecoEntrega,
  payloadEnderecoEntrega,
  type EnderecoEntrega,
  type EnderecoEntregaForm,
} from '../lib/enderecoEntrega'
import { patchEnderecoFromCep } from '../lib/cepConsulta'
import { CONTATO_PADRAO, contatosSubstituidos, xmlAcompanhaEmail } from '../lib/contatoCliente'
import { normalizeCnaesSecundarios, normalizeQsa } from '../lib/cnpjConsulta'

type Aptidao = {
  apto: boolean
  itens: Record<string, boolean>
  faltantes: string[]
}

type Cliente = {
  id: number
  codigo: string
  documento: string
  nome: string
  nome_fantasia?: string | null
  ie?: string | null
  ind_ie_dest?: number | null
  finalidade?: string | null
  consumidor_final?: boolean
  im?: string | null
  suframa?: string | null
  cnae?: string | null
  cnae_descricao?: string | null
  cnaes_secundarios?: CnaeSecundario[] | null
  email?: string | null
  email_xml?: string | null
  telefone?: string | null
  cep?: string | null
  logradouro?: string | null
  numero?: string | null
  complemento?: string | null
  bairro?: string | null
  municipio?: string | null
  municipio_ibge?: string | null
  uf?: string | null
  enderecos_entrega?: EnderecoEntrega[]
  aptidao: Aptidao
}

type FormState = {
  documento: string
  nome: string
  nome_fantasia: string
  ie: string
  finalidade: string
  consumidor_final: boolean
  im: string
  suframa: string
  cnae: string
  cnae_descricao: string
  cnaes_secundarios: CnaeSecundario[]
  email: string
  email_xml: string
  telefone: string
  cep: string
  logradouro: string
  numero: string
  complemento: string
  bairro: string
  municipio: string
  municipio_ibge: string
  uf: string
  enderecos_entrega: EnderecoEntregaForm[]
}

const TABS = ['Identificação', 'Entrega', 'Atividades', 'Sócios'] as const

const MAIUSCULAS_ENTREGA: MaiusculasExtras<FormState> = {
  pendente: (f) => f.enderecos_entrega.some(enderecoTemMinusculas),
  converter: (f) => ({ enderecos_entrega: f.enderecos_entrega.map(enderecoMaiusculas) }),
  capturar: (f) => ({ enderecos_entrega: f.enderecos_entrega }),
}

const LISTA_PAGE_SIZE = 15

type ListaSortKey = 'codigo' | 'nome' | 'documento' | 'municipio' | 'uf' | 'telefone' | 'situacao'
type SituacaoFiltro = 'todos' | 'aptos' | 'incompletos'

function digitsOnly(v: string): string {
  return v.replace(/\D+/g, '')
}

function sortValueCliente(c: Cliente, key: ListaSortKey): string | number {
  switch (key) {
    case 'codigo':
      return c.codigo ?? ''
    case 'nome':
      return c.nome ?? ''
    case 'documento':
      return digitsOnly(c.documento ?? '')
    case 'municipio':
      return c.municipio ?? ''
    case 'uf':
      return c.uf ?? ''
    case 'telefone':
      return digitsOnly(c.telefone ?? '')
    case 'situacao':
      return c.aptidao?.apto ? 1 : 0
  }
}

function clienteCombinaBusca(c: Cliente, busca: string): boolean {
  const q = busca.trim().toLowerCase()
  if (!q) return true
  const qDigits = digitsOnly(q)
  const campos = [c.codigo, c.nome, c.documento, c.municipio, c.uf, c.telefone, c.email, c.email_xml]
  if (campos.some((v) => (v ?? '').toLowerCase().includes(q))) return true
  if (qDigits.length >= 2) {
    return [c.documento, c.telefone, c.cep].some((v) => digitsOnly(v ?? '').includes(qDigits))
  }
  return false
}

const empty: FormState = {
  documento: '',
  nome: '',
  nome_fantasia: '',
  ie: '',
  finalidade: 'REVENDA',
  consumidor_final: false,
  im: '',
  suframa: '',
  cnae: '',
  cnae_descricao: '',
  cnaes_secundarios: [],
  email: CONTATO_PADRAO.email,
  email_xml: CONTATO_PADRAO.email,
  telefone: CONTATO_PADRAO.telefone,
  cep: '',
  logradouro: '',
  numero: '',
  complemento: '',
  bairro: '',
  municipio: '',
  municipio_ibge: '',
  uf: '',
  enderecos_entrega: [],
}

const LABELS: Record<string, string> = {
  documento: 'CNPJ/CPF válido',
  nome: 'Nome / razão',
  ind_ie_dest: 'Indicador de IE',
  ie_coerente: 'IE coerente com o indicador',
  endereco: 'Endereço + CEP + UF',
  municipio_ibge: 'IBGE município',
  email: 'E-mail',
  finalidade: 'Finalidade (recomendado)',
  papel_cliente: 'Papel CLIENTE/AMBOS',
}

/** IE manda — indIEDest derivado (padrão 43). */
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

function fromCliente(c: Cliente): FormState {
  return {
    documento: c.documento ?? '',
    nome: c.nome ?? '',
    nome_fantasia: c.nome_fantasia ?? '',
    ie: c.ie ?? '',
    finalidade: c.finalidade ?? 'REVENDA',
    consumidor_final: Boolean(c.consumidor_final),
    im: c.im ?? '',
    suframa: c.suframa ?? '',
    cnae: c.cnae ?? '',
    cnae_descricao: c.cnae_descricao ?? '',
    cnaes_secundarios: normalizeCnaesSecundarios(c.cnaes_secundarios),
    email: c.email ?? '',
    email_xml: c.email_xml ?? '',
    telefone: c.telefone ?? '',
    cep: c.cep ?? '',
    logradouro: c.logradouro ?? '',
    numero: c.numero ?? '',
    complemento: c.complemento ?? '',
    bairro: c.bairro ?? '',
    municipio: c.municipio ?? '',
    municipio_ibge: c.municipio_ibge ?? '',
    uf: c.uf ?? '',
    enderecos_entrega: (c.enderecos_entrega ?? []).map(formEnderecoEntrega),
  }
}

export function ClientesPage() {
  const pedirConfirmacao = useConfirmacao()
  const [lista, setLista] = useState<Cliente[]>([])
  const [form, setForm] = useState<FormState>(empty)
  const texto = useCadastroTexto(form, setForm, MAIUSCULAS_ENTREGA)
  const [entregasIniciais, setEntregasIniciais] = useState<EnderecoEntregaForm[]>(empty.enderecos_entrega)
  const [entregasDoc, setEntregasDoc] = useState('')
  const [xmlAcompanha, setXmlAcompanha] = useState(true)
  const [aptidao, setAptidao] = useState<Aptidao | null>(null)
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
    for (const c of lista) {
      const uf = (c.uf ?? '').trim().toUpperCase()
      if (uf) set.add(uf)
    }
    return [...set].sort((a, b) => a.localeCompare(b, 'pt-BR'))
  }, [lista])

  const listaFiltrada = useMemo(() => {
    return lista.filter((c) => {
      if (situacao === 'aptos' && !c.aptidao?.apto) return false
      if (situacao === 'incompletos' && c.aptidao?.apto) return false
      if (ufFiltro && (c.uf ?? '').toUpperCase() !== ufFiltro) return false
      return clienteCombinaBusca(c, busca)
    })
  }, [lista, busca, situacao, ufFiltro])

  const listaOrdenada = useMemo(() => {
    const rows = [...listaFiltrada]
    const { key, dir } = listaSort
    const mul = dir === 'asc' ? 1 : -1
    rows.sort((a, b) => {
      const va = sortValueCliente(a, key)
      const vb = sortValueCliente(b, key)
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
    const res = await api<{ clientes: Cliente[] }>('/api/v1/clientes')
    setLista(res.clientes)
  }

  useEffect(() => {
    load().catch((err) => setError(err instanceof Error ? err.message : 'Erro'))
  }, [])

  function setField<K extends keyof FormState>(key: K, value: FormState[K]) {
    texto.alterarCampo(key, value)
    if (key === 'email_xml') setXmlAcompanha(false)
    setForm((prev) => {
      const next = { ...prev, [key]: value }
      if (key === 'email' && xmlAcompanha && typeof value === 'string') {
        next.email_xml = value
      }
      if (key === 'finalidade' && value === 'USO_CONSUMO') {
        next.consumidor_final = true
      }
      return next
    })
  }

  async function buscarCnpj() {
    setBusy(true)
    setError(null)
    setMsg(null)
    try {
      const res = await api<{ dados: CnpjConsultaDados }>('/api/v1/clientes/consultar-cnpj', {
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
        email: d.email || prev.email,
        email_xml: d.email || prev.email_xml,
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
      if (d.email) setXmlAcompanha(xmlAcompanhaEmail({ email: d.email, email_xml: d.email }))
      if (d.cep) cepMarkRef.current?.(d.cep)
      setSocios(qsa)
      setMsg(
        `Dados carregados (${sec.length} CNAE(s), ${qsa.length} sócio(s)). Informe IE e salve.`,
      )
    } catch (err) {
      setError(err instanceof Error ? err.message : 'Falha na consulta')
    } finally {
      setBusy(false)
    }
  }

  async function salvar(e: FormEvent) {
    e.preventDefault()
    const { enderecos_entrega: entregas, ...dados } = form
    const entregasMudaram = entregas !== entregasIniciais
    const doc = digitsOnly(form.documento)
    const outroCliente = doc !== entregasDoc && lista.some((c) => digitsOnly(c.documento) === doc && c.enderecos_entrega?.length)
    const falta = !entregasMudaram
      ? null
      : outroCliente
        ? 'Este cliente já tem endereços de entrega. Abra o cadastro dele na lista para alterá-los.'
        : entregas.map((x) => faltaNoEnderecoEntrega(x, form.uf)).find(Boolean)
    if (falta) {
      setMsg(null)
      setError(falta)
      setTab('Entrega')
      return
    }
    const existente = doc !== entregasDoc ? lista.find((c) => digitsOnly(c.documento) === doc) : undefined
    const trocados = existente ? contatosSubstituidos(existente, form) : []
    if (existente && trocados.length > 0) {
      const ok = await pedirConfirmacao({
        titulo: 'Atualizar cliente',
        mensagem: `${existente.nome} já está cadastrado. Salvar vai trocar ${trocados.join(', ')} pelo contato padrão. Continuar?`,
      })
      if (!ok) return
    }
    setBusy(true)
    setError(null)
    setMsg(null)
    try {
      const res = await api<Cliente>('/api/v1/clientes', {
        method: 'POST',
        body: JSON.stringify({
          ...dados,
          enderecos_entrega: entregasMudaram ? entregas.map(payloadEnderecoEntrega) : undefined,
          ind_ie_dest: indDerivado,
          finalidade: form.finalidade || null,
          consumidor_final: form.consumidor_final,
          email_xml: form.email_xml.trim() || form.email.trim() || null,
          cnae: form.cnae || null,
          cnae_descricao: form.cnae_descricao || null,
          cnaes_secundarios: form.cnaes_secundarios,
        }),
      })
      const salvo = texto.salvo(fromCliente(res))
      setForm(salvo)
      setXmlAcompanha(xmlAcompanhaEmail(salvo))
      setEntregasIniciais(salvo.enderecos_entrega)
      setEntregasDoc(digitsOnly(res.documento))
      setAptidao(res.aptidao)
      setMsg(res.aptidao.apto ? 'Cliente salvo e apto a NF-e.' : 'Cliente salvo — complete o checklist.')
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

  function editar(c: Cliente) {
    const aberto = texto.abrir(fromCliente(c))
    setForm(aberto)
    setXmlAcompanha(xmlAcompanhaEmail(aberto))
    setEntregasIniciais(aberto.enderecos_entrega)
    setEntregasDoc(digitsOnly(c.documento))
    setAptidao(c.aptidao)
    setSocios([])
    setTab('Identificação')
    setSelecionadoId(c.id)
    setVista('Novo / corrigir')
    setMsg(null)
    setError(null)
  }

  function novo() {
    setForm(empty)
    setXmlAcompanha(true)
    setEntregasIniciais(empty.enderecos_entrega)
    setEntregasDoc('')
    texto.novo()
    setAptidao(null)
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
        <h1>Clientes</h1>
        <p className="muted">Destinatário da NF-e. Indicador de IE sai da inscrição estadual.</p>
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
          <p className="muted">
            Nenhum cliente. Cadastre CPF/CNPJ completo antes de faturar.
          </p>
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
                  <option value="aptos">Aptos NF-e</option>
                  <option value="incompletos">Incompletos</option>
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
              <p className="muted">Nenhum cliente corresponde ao filtro.</p>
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
                      {listaPagina.map((c) => (
                        <tr
                          key={c.id}
                          className={selecionadoId === c.id ? 'is-selected' : undefined}
                          onClick={() => editar(c)}
                          title={[c.logradouro, c.numero, c.bairro].filter(Boolean).join(', ') || undefined}
                        >
                          <td className="mono">
                            <button
                              type="button"
                              className="linkish"
                              onClick={(e) => {
                                e.stopPropagation()
                                editar(c)
                              }}
                            >
                              {c.codigo}
                            </button>
                          </td>
                          <td className="vendas-cell-clip" title={c.nome}>
                            {c.nome}
                          </td>
                          <td className="mono">{c.documento}</td>
                          <td>{c.municipio || '—'}</td>
                          <td>{c.uf || '—'}</td>
                          <td className="mono">{c.telefone || '—'}</td>
                          <td>{c.aptidao.apto ? 'apto NF-e' : 'incompleto'}</td>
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
          Novo cliente
        </button>
      </section>
      ) : null}

      {vista === 'Novo / corrigir' ? (
      <div className="desk-stack">
      <form className="panel cadastro-ficha desk-ficha" onSubmit={salvar}>
        <div className="cadastro-tabs-bar">
          <CadastroTabs
            tabs={[...TABS]}
            active={tab}
            onChange={setTab}
            counts={{
              Entrega: form.enderecos_entrega.length,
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
                placeholder="número, ISENTO ou vazio"
              />
            </label>
            <label>
              Indicador de IE (calculado)
              <input value={indLabel(indDerivado)} readOnly title="Derivado automaticamente da IE" />
            </label>

            <label>
              Finalidade
              <select value={form.finalidade} onChange={(e) => setField('finalidade', e.target.value)}>
                <option value="REVENDA">Revenda</option>
                <option value="INDUSTRIALIZACAO">Industrialização</option>
                <option value="USO_CONSUMO">Uso e consumo</option>
              </select>
            </label>
            <label className="check">
              <input
                type="checkbox"
                checked={form.consumidor_final}
                onChange={(e) => setField('consumidor_final', e.target.checked)}
              />
              Consumidor final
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
              E-mail XML / DANFE
              <input
                type="email"
                value={form.email_xml}
                onChange={(e) => setField('email_xml', e.target.value)}
                placeholder="Se vazio, usa o e-mail"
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
          </div>
        )}

        {tab === 'Entrega' && (
          <EnderecosEntregaPanel
            principal={form}
            lista={form.enderecos_entrega}
            disabled={busy}
            onChange={(fn) => setForm((prev) => ({ ...prev, enderecos_entrega: fn(prev.enderecos_entrega) }))}
            onErr={(m) => {
              if (m) setError(m)
            }}
          />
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
            {busy ? 'Salvando…' : 'Salvar cliente'}
          </button>
        </div>
      </form>

      {aptidao && (
        <section className="panel">
          <h2>Checklist apto a NF-e</h2>
          <ul className="checklist">
            {Object.entries(aptidao.itens).map(([k, ok]) => (
              <li key={k} data-ok={ok}>
                <span>{ok ? '✓' : '○'}</span> {LABELS[k] ?? k}
              </li>
            ))}
          </ul>
          <p className="muted">
            {aptidao.apto ? 'Pronto para faturar/emitir.' : 'Complete os itens pendentes.'}
          </p>
        </section>
      )}
      </div>
      ) : null}
    </div>
  )
}

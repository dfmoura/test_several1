import { useEffect, useMemo, useRef, useState, type FormEvent } from 'react'
import { CadastroTabs } from '../components/CadastroTabs'
import { CepLookupField } from '../components/CepLookupField'
import { CnaesAtividadesPanel } from '../components/CnaesAtividadesPanel'
import { QsaSociosPanel } from '../components/QsaSociosPanel'
import {
  api,
  type CnaeSecundario,
  type CnpjConsultaDados,
  type SocioQsa,
} from '../lib/api'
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
  const [busy, setBusy] = useState(false)
  const [msg, setMsg] = useState<string | null>(null)
  const [error, setError] = useState<string | null>(null)
  const [tab, setTab] = useState<string>('Identificação')
  const [socios, setSocios] = useState<SocioQsa[]>([])
  const cepMarkRef = useRef<((cep: string) => void) | null>(null)

  const indDerivado = useMemo(() => deriveIndIeDest(form.ie), [form.ie])

  async function load() {
    const res = await api<{ fornecedores: Fornecedor[] }>('/api/v1/fornecedores')
    setLista(res.fornecedores)
  }

  useEffect(() => {
    load().catch((err) => setError(err instanceof Error ? err.message : 'Erro'))
  }, [])

  function setField<K extends keyof FormState>(key: K, value: FormState[K]) {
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
        nome: d.nome || prev.nome,
        nome_fantasia: d.nome_fantasia || prev.nome_fantasia,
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
      if (d.cep) cepMarkRef.current?.(d.cep)
      setSocios(qsa)
      setMsg(
        `Dados + CNAEs/QSA carregados (${sec.length} CNAE(s) secundário(s), ${qsa.length} sócio(s)). Preferência: origem via XML (ADR-004).`,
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
      setForm(fromFornecedor(res))
      setMsg('Fornecedor salvo. Entradas por XML continuam sendo a origem canônica.')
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
    setForm(fromFornecedor(f))
    setSocios([])
    setTab('Identificação')
    setMsg(null)
    setError(null)
  }

  function novo() {
    setForm(empty)
    setSocios([])
    setTab('Identificação')
    setMsg(null)
    setError(null)
  }

  return (
    <div className="page">
      <header className="page-head">
        <h1>Fornecedores</h1>
        <p className="muted">
          Consulta e correção fiscal. Criação preferencial via Receber NF (XML) — ADR-004.
        </p>
      </header>

      <section className="panel">
        <h2>Cadastrados</h2>
        {lista.length === 0 ? (
          <p className="muted">Nenhum fornecedor. Confirme uma NF de compra ou cadastre abaixo.</p>
        ) : (
          <ul className="doc-list">
            {lista.map((f) => (
              <li key={f.id}>
                <button type="button" className="linkish" onClick={() => editar(f)}>
                  {f.codigo} · {f.nome} · {f.documento}
                  {!f.ativo ? ' · inativo' : ''}
                </button>
              </li>
            ))}
          </ul>
        )}
        <button type="button" className="btn secondary" onClick={novo}>
          Novo / corrigir
        </button>
      </section>

      <form className="panel cadastro-ficha" onSubmit={salvar}>
        <CadastroTabs
          tabs={[...TABS]}
          active={tab}
          onChange={setTab}
          counts={{
            Atividades: form.cnaes_secundarios.length + (form.cnae ? 1 : 0),
            Sócios: socios.length,
          }}
        />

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
                Buscar CNPJ (API free)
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
              indIEDest (calculado)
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
            emptyHint="Consulte o CNPJ na aba Identificação para carregar o QSA (não é gravado)."
          />
        )}

        {msg && <p className="ok">{msg}</p>}
        {error && <p className="err">{error}</p>}
        <button type="submit" className="btn" disabled={busy}>
          {busy ? 'Salvando…' : 'Salvar fornecedor'}
        </button>
      </form>
    </div>
  )
}

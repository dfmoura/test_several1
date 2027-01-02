import { useEffect, useRef, useState, type FormEvent } from 'react'
import { useSearchParams } from 'react-router-dom'
import { CadastroTabs } from '../components/CadastroTabs'
import { CepLookupField } from '../components/CepLookupField'
import { CnaesAtividadesPanel } from '../components/CnaesAtividadesPanel'
import { EmpresaAptidaoCabecalho } from '../components/EmpresaAptidaoCabecalho'
import { PageHeader } from '../components/PageHeader'
import { QsaSociosPanel } from '../components/QsaSociosPanel'
import { SetupFiscalHistoricoPanel } from '../components/SetupFiscalHistoricoPanel'
import { SetupFiscalPanel } from '../components/SetupFiscalPanel'
import {
  api,
  type Aptidao,
  type CnaeSecundario,
  type CnpjConsultaDados,
  type Empresa,
  type SocioQsa,
} from '../lib/api'
import { patchEnderecoFromCep } from '../lib/cepConsulta'
import { normalizeCnaesSecundarios, normalizeQsa } from '../lib/cnpjConsulta'

type FormState = {
  cnpj: string
  razao_social: string
  nome_fantasia: string
  crt: string
  ie: string
  im: string
  cnae: string
  cnae_descricao: string
  cnaes_secundarios: CnaeSecundario[]
  suframa: string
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
  serie_nfe_default: string
}

const TABS = ['Identificação', 'Atividades', 'Sócios', 'Setup fiscal', 'Histórico'] as const

const empty: FormState = {
  cnpj: '',
  razao_social: '',
  nome_fantasia: '',
  crt: '1',
  ie: '',
  im: '',
  cnae: '',
  cnae_descricao: '',
  cnaes_secundarios: [],
  suframa: '',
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
  serie_nfe_default: '1',
}

function fromEmpresa(e: Empresa | null): FormState {
  if (!e) return empty
  return {
    cnpj: e.cnpj ?? '',
    razao_social: e.razao_social ?? '',
    nome_fantasia: e.nome_fantasia ?? '',
    crt: e.crt != null ? String(e.crt) : '1',
    ie: e.ie ?? '',
    im: e.im ?? '',
    cnae: e.cnae ?? '',
    cnae_descricao: e.cnae_descricao ?? '',
    cnaes_secundarios: normalizeCnaesSecundarios(e.cnaes_secundarios),
    suframa: e.suframa ?? '',
    email: e.email ?? '',
    telefone: e.telefone ?? '',
    cep: e.cep ?? '',
    logradouro: e.logradouro ?? '',
    numero: e.numero ?? '',
    complemento: e.complemento ?? '',
    bairro: e.bairro ?? '',
    municipio: e.municipio ?? '',
    municipio_ibge: e.municipio_ibge ?? '',
    uf: e.uf ?? '',
    serie_nfe_default: String(e.serie_nfe_default ?? 1),
  }
}

function onlyDigits(v: string): string {
  return v.replace(/\D+/g, '')
}

export function EmpresaPage() {
  const [form, setForm] = useState<FormState>(empty)
  const [aptidao, setAptidao] = useState<Aptidao | null>(null)
  const [msg, setMsg] = useState<string | null>(null)
  const [error, setError] = useState<string | null>(null)
  const [busy, setBusy] = useState(false)
  /** CNPJ canônico da instalação — imutável após o 1º cadastro (ADR-001). */
  const [cnpjFixo, setCnpjFixo] = useState<string | null>(null)
  const [searchParams] = useSearchParams()
  const [tab, setTab] = useState<string>(
    searchParams.get('aba') === 'setup-fiscal'
      ? 'Setup fiscal'
      : searchParams.get('aba') === 'historico'
        ? 'Histórico'
        : 'Identificação',
  )
  const [socios, setSocios] = useState<SocioQsa[]>([])
  const cepMarkRef = useRef<((cep: string) => void) | null>(null)
  const [metaConsulta, setMetaConsulta] = useState<{
    situacao_rfb?: string | null
    natureza_juridica?: string | null
    porte?: string | null
  }>({})

  function carregarEmpresa() {
    return api<{ empresa: Empresa | null; aptidao: Aptidao }>('/api/v1/empresa')
      .then((res) => {
        setForm(fromEmpresa(res.empresa))
        setAptidao(res.aptidao)
        const dig = res.empresa?.cnpj ? onlyDigits(res.empresa.cnpj) : null
        setCnpjFixo(dig && dig.length === 14 ? dig : null)
      })
      .catch((err) => setError(err instanceof Error ? err.message : 'Erro'))
  }

  useEffect(() => {
    void carregarEmpresa()
  }, [])

  function setField<K extends keyof FormState>(key: K, value: FormState[K]) {
    setForm((prev) => ({ ...prev, [key]: value }))
  }

  async function consultarCnpj() {
    setBusy(true)
    setError(null)
    setMsg(null)
    try {
      const cnpjConsulta = cnpjFixo ?? form.cnpj
      if (cnpjFixo && onlyDigits(form.cnpj) !== cnpjFixo) {
        setError('CNPJ desta instalação é fixo. A busca usa o CNPJ já cadastrado.')
      }
      const res = await api<{ dados: CnpjConsultaDados }>('/api/v1/empresa/consultar-cnpj', {
        method: 'POST',
        body: JSON.stringify({ cnpj: cnpjConsulta }),
      })
      const d = res.dados
      const str = (v: string | number | boolean | null | undefined): string =>
        v == null || v === false ? '' : String(v)
      const crtSug =
        d.crt_sugerido != null && d.crt_sugerido !== '' ? String(d.crt_sugerido) : null
      const sec = normalizeCnaesSecundarios(d.cnaes_secundarios)
      const qsa = normalizeQsa(d.qsa)
      setForm((prev) => ({
        ...prev,
        cnpj: cnpjFixo ?? (str(d.cnpj) || prev.cnpj),
        razao_social: str(d.razao_social) || prev.razao_social,
        nome_fantasia: str(d.nome_fantasia) || prev.nome_fantasia,
        cnae: str(d.cnae) || prev.cnae,
        cnae_descricao: str(d.cnae_descricao) || prev.cnae_descricao,
        cnaes_secundarios: sec.length > 0 ? sec : prev.cnaes_secundarios,
        email: str(d.email) || prev.email,
        telefone: str(d.telefone) || prev.telefone,
        cep: str(d.cep) || prev.cep,
        logradouro: str(d.logradouro) || prev.logradouro,
        numero: str(d.numero) || prev.numero,
        complemento: str(d.complemento) || prev.complemento,
        bairro: str(d.bairro) || prev.bairro,
        municipio: str(d.municipio) || prev.municipio,
        municipio_ibge: str(d.municipio_ibge) || prev.municipio_ibge,
        uf: str(d.uf) || prev.uf,
        crt: crtSug ?? prev.crt,
      }))
      if (d.cep) cepMarkRef.current?.(str(d.cep))
      setSocios(qsa)
      setMetaConsulta({
        situacao_rfb: d.situacao_rfb ?? null,
        natureza_juridica: d.natureza_juridica ?? null,
        porte: d.porte ?? null,
      })
      setMsg(
        cnpjFixo
          ? `Dados atualizados (${sec.length} CNAE(s), ${qsa.length} sócio(s)). Revise CRT/IE e salve.`
          : `Dados carregados (${sec.length} CNAE(s), ${qsa.length} sócio(s)). Revise CRT e salve.`,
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
      const cnpjEnvio = cnpjFixo ?? onlyDigits(form.cnpj)
      if (cnpjFixo && onlyDigits(form.cnpj) !== cnpjFixo) {
        setError('CNPJ desta instalação é fixo. Edite IE, CRT ou endereço — não o CNPJ.')
        setBusy(false)
        return
      }
      const res = await api<{ empresa: Empresa; aptidao: Aptidao }>('/api/v1/empresa', {
        method: 'PUT',
        body: JSON.stringify({
          ...form,
          cnpj: cnpjEnvio,
          crt: form.crt ? Number(form.crt) : null,
          serie_nfe_default: Number(form.serie_nfe_default || 1),
          cnae: form.cnae || null,
          cnae_descricao: form.cnae_descricao || null,
          cnaes_secundarios: form.cnaes_secundarios,
        }),
      })
      setForm(fromEmpresa(res.empresa))
      setAptidao(res.aptidao)
      const dig = onlyDigits(res.empresa.cnpj)
      setCnpjFixo(dig)
      setMsg('Empresa salva.')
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

  return (
    <div className="page desk-page">
      <PageHeader
        title="Empresa"
        description="Uma empresa por instalação · CNPJ único."
        actions={aptidao ? <EmpresaAptidaoCabecalho aptidao={aptidao} /> : null}
      />

      {cnpjFixo && (
        <p className="ok" style={{ marginBottom: '0.75rem' }}>
          Empresa cadastrada. CNPJ <strong className="mono">{cnpjFixo}</strong> é fixo — atualize IE,
          CRT, endereço e demais campos.
        </p>
      )}

      {(metaConsulta.situacao_rfb || metaConsulta.natureza_juridica || metaConsulta.porte) && (
        <p className="muted consulta-meta">
          {metaConsulta.situacao_rfb ? <>Situação RFB: <strong>{metaConsulta.situacao_rfb}</strong></> : null}
          {metaConsulta.natureza_juridica ? <> · {metaConsulta.natureza_juridica}</> : null}
          {metaConsulta.porte ? <> · Porte: {metaConsulta.porte}</> : null}
        </p>
      )}

      <div className="desk-stack">
      <div className="panel cadastro-ficha desk-ficha">
        <CadastroTabs
          tabs={[...TABS]}
          active={tab}
          onChange={setTab}
          counts={{
            Atividades: form.cnaes_secundarios.length + (form.cnae ? 1 : 0),
            Sócios: socios.length,
          }}
        />

      {tab === 'Setup fiscal' ? (
        cnpjFixo ? (
          <SetupFiscalPanel crtEmpresa={form.crt} onAptidaoRefresh={() => void carregarEmpresa()} />
        ) : (
          <p className="muted">Salve a empresa na aba Identificação antes do setup fiscal.</p>
        )
      ) : tab === 'Histórico' ? (
        cnpjFixo ? (
          <SetupFiscalHistoricoPanel />
        ) : (
          <p className="muted">Salve a empresa na aba Identificação antes do histórico fiscal.</p>
        )
      ) : (
      <form onSubmit={salvar}>
        {tab === 'Identificação' && (
          <div className="form-grid">
            <div className="row cnpj-row">
              <label>
                CNPJ
                <input
                  value={form.cnpj}
                  onChange={(e) => setField('cnpj', e.target.value)}
                  placeholder="00.000.000/0000-00"
                  required
                  readOnly={Boolean(cnpjFixo)}
                  title={cnpjFixo ? 'CNPJ imutável nesta instalação' : undefined}
                />
              </label>
              <button type="button" className="btn secondary" onClick={consultarCnpj} disabled={busy}>
                {cnpjFixo ? 'Atualizar dados do CNPJ' : 'Buscar CNPJ'}
              </button>
            </div>

            <label>
              Razão social
              <input
                value={form.razao_social}
                onChange={(e) => setField('razao_social', e.target.value)}
                required
              />
            </label>
            <label>
              Nome fantasia
              <input
                value={form.nome_fantasia}
                onChange={(e) => setField('nome_fantasia', e.target.value)}
              />
            </label>

            <label>
              CRT
              <select value={form.crt} onChange={(e) => setField('crt', e.target.value)}>
                <option value="1">1 — Simples Nacional</option>
                <option value="2">2 — Simples excesso sublimite</option>
                <option value="3">3 — Regime Normal</option>
                <option value="4">4 — MEI</option>
              </select>
            </label>
            <label>
              IE
              <input
                value={form.ie}
                onChange={(e) => setField('ie', e.target.value)}
                placeholder="ISENTO ou número"
              />
            </label>
            <label>
              IM
              <input value={form.im} onChange={(e) => setField('im', e.target.value)} />
            </label>
            <label>
              SUFRAMA
              <input
                value={form.suframa}
                onChange={(e) => setField('suframa', e.target.value)}
                placeholder="Se houver inscrição"
              />
            </label>

            <label>
              E-mail fiscal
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
              <input
                value={form.logradouro}
                onChange={(e) => setField('logradouro', e.target.value)}
              />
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
              <input
                value={form.municipio}
                onChange={(e) => setField('municipio', e.target.value)}
              />
            </label>
            <label>
              IBGE município
              <input
                value={form.municipio_ibge}
                onChange={(e) => setField('municipio_ibge', e.target.value)}
              />
            </label>
            <label>
              UF
              <input
                value={form.uf}
                onChange={(e) => setField('uf', e.target.value.toUpperCase())}
                maxLength={2}
              />
            </label>
            <label>
              Série NF-e
              <input
                type="number"
                min={1}
                value={form.serie_nfe_default}
                onChange={(e) => setField('serie_nfe_default', e.target.value)}
              />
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

        {msg && <p className="ok">{msg}</p>}
        {error && <p className="err">{error}</p>}

        <button type="submit" className="btn" disabled={busy}>
          {busy ? 'Salvando…' : 'Salvar empresa'}
        </button>
      </form>
      )}
      </div>
      </div>
    </div>
  )
}

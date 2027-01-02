import { useCallback, useEffect, useState, type FormEvent } from 'react'
import { Link } from 'react-router-dom'
import { CadastroTabs } from '../components/CadastroTabs'
import { FiscalCombobox, formatCest, formatNcm } from '../components/FiscalCombobox'
import { PageHeader } from '../components/PageHeader'
import { api, can, fiscalConsulta, type FiscalCatalogItem, type User } from '../lib/api'

type Produto = {
  id: number
  codigo: string
  descricao: string
  ncm?: string | null
  cest?: string | null
  unidade_comercial: string
  unidade_interna: string
  fator_conversao: string
  origem: number
  gtin?: string | null
  cfop_saida_padrao?: string | null
  csosn?: string | null
  cst_icms?: string | null
  cst_pis?: string | null
  cst_cofins?: string | null
  aliquota_icms?: string | null
  aliquota_pis?: string | null
  aliquota_cofins?: string | null
  cst_cbs?: string | null
  cclass_trib?: string | null
  aliquota_cbs?: string | null
  estoqueavel: boolean
  ativo: boolean
  saldo?: { qtde: string; custo_medio: string } | null
}

type FormState = {
  descricao: string
  ncm: string
  cest: string
  unidade_comercial: string
  origem: string
  gtin: string
  cfop_saida_padrao: string
  csosn: string
  cst_icms: string
  cst_pis: string
  cst_cofins: string
  aliquota_icms: string
  aliquota_pis: string
  aliquota_cofins: string
  cst_cbs: string
  cclass_trib: string
  aliquota_cbs: string
  estoqueavel: boolean
  ativo: boolean
}

const empty: FormState = {
  descricao: '',
  ncm: '',
  cest: '',
  unidade_comercial: 'UN',
  origem: '0',
  gtin: '',
  cfop_saida_padrao: '',
  csosn: '102',
  cst_icms: '',
  cst_pis: '',
  cst_cofins: '',
  aliquota_icms: '',
  aliquota_pis: '',
  aliquota_cofins: '',
  cst_cbs: '',
  cclass_trib: '',
  aliquota_cbs: '',
  estoqueavel: true,
  ativo: true,
}

const ORIGEM_FALLBACK: FiscalCatalogItem[] = [
  { codigo: '0', descricao: 'Nacional, exceto as indicadas nos códigos 3, 4, 5 e 8' },
  { codigo: '1', descricao: 'Estrangeira — importação direta' },
  { codigo: '2', descricao: 'Estrangeira — adquirida no mercado interno' },
  { codigo: '3', descricao: 'Nacional, Conteúdo de Importação > 40% e ≤ 70%' },
  { codigo: '4', descricao: 'Nacional, processos produtivos básicos' },
  { codigo: '5', descricao: 'Nacional, Conteúdo de Importação ≤ 40%' },
  { codigo: '6', descricao: 'Estrangeira — importação direta, sem similar nacional' },
  { codigo: '7', descricao: 'Estrangeira — mercado interno, sem similar nacional' },
  { codigo: '8', descricao: 'Nacional, Conteúdo de Importação > 70%' },
]

type Props = { user?: User | null }

export function ProdutosPage({ user }: Props = {}) {
  const [lista, setLista] = useState<Produto[]>([])
  const [form, setForm] = useState<FormState>(empty)
  const [editId, setEditId] = useState<number | null>(null)
  const [vista, setVista] = useState('Lista')
  const [msg, setMsg] = useState<string | null>(null)
  const [error, setError] = useState<string | null>(null)
  const [busy, setBusy] = useState(false)
  const [origens, setOrigens] = useState<FiscalCatalogItem[]>(ORIGEM_FALLBACK)
  const canWrite = can(user, 'produtos.escrever')

  async function refresh() {
    const res = await api<{ produtos: Produto[] }>('/api/v1/produtos')
    setLista(res.produtos)
  }

  useEffect(() => {
    refresh().catch((err) => setError(err instanceof Error ? err.message : 'Erro'))
    fiscalConsulta
      .origens()
      .then((res) => {
        if (res.data?.length) setOrigens(res.data)
      })
      .catch(() => {
        /* fallback local */
      })
  }, [])

  function pick(p: Produto) {
    setEditId(p.id)
    setForm({
      descricao: p.descricao,
      ncm: p.ncm ?? '',
      cest: p.cest ?? '',
      unidade_comercial: p.unidade_comercial || 'UN',
      origem: String(p.origem ?? 0),
      gtin: p.gtin ?? '',
      cfop_saida_padrao: p.cfop_saida_padrao ?? '',
      csosn: p.csosn ?? '102',
      cst_icms: p.cst_icms ?? '',
      cst_pis: p.cst_pis ?? '',
      cst_cofins: p.cst_cofins ?? '',
      aliquota_icms: p.aliquota_icms ?? '',
      aliquota_pis: p.aliquota_pis ?? '',
      aliquota_cofins: p.aliquota_cofins ?? '',
      cst_cbs: p.cst_cbs ?? '',
      cclass_trib: p.cclass_trib ?? '',
      aliquota_cbs: p.aliquota_cbs?.trim() ? p.aliquota_cbs : '',
      estoqueavel: p.estoqueavel,
      ativo: p.ativo,
    })
    setMsg(null)
    setError(null)
    setVista('Novo produto')
  }

  function resetForm() {
    setEditId(null)
    setForm(empty)
    setVista('Novo produto')
  }

  function setField<K extends keyof FormState>(key: K, value: FormState[K]) {
    setForm((prev) => ({ ...prev, [key]: value }))
  }

  const searchNcm = useCallback(async (q: string) => {
    const res = await fiscalConsulta.ncm(q)
    return res.data.map((r) => ({
      codigo: r.codigo,
      descricao: r.descricao,
      destaque: r.destaque,
      meta: r.fonte === 'brasilapi' ? 'BrasilAPI' : undefined,
    }))
  }, [])

  const searchCest = useCallback(
    async (q: string) => {
      const res = await fiscalConsulta.cest(q, form.ncm)
      return res.data.map((r) => ({
        codigo: r.codigo,
        descricao: r.descricao,
        observacao: r.observacao,
        meta: r.meta ?? (r.vinculado_ncm ? 'Vinculado ao NCM' : null),
        destaque: r.destaque,
      }))
    },
    [form.ncm],
  )

  const searchCsosn = useCallback(async (q: string) => {
    const res = await fiscalConsulta.csosn(q)
    return res.data
  }, [])

  const searchCfop = useCallback(async (q: string) => {
    const res = await fiscalConsulta.cfop(q, 'SAIDA')
    return res.data.map((r) => ({
      codigo: r.codigo,
      descricao: r.descricao,
      destaque: r.destaque,
      meta: r.tipo ?? 'SAIDA',
    }))
  }, [])

  const searchCstIcms = useCallback(async (q: string) => {
    const res = await fiscalConsulta.cstIcms(q)
    return res.data
  }, [])

  const searchCstPisCofins = useCallback(async (q: string) => {
    const res = await fiscalConsulta.cstPisCofins(q)
    return res.data
  }, [])

  const searchCstCbs = useCallback(async (q: string) => {
    const res = await fiscalConsulta.cstCbs(q)
    return res.data
  }, [])

  const searchCClassTrib = useCallback(async (q: string) => {
    const res = await fiscalConsulta.cClassTrib(q, 40)
    return res.data
  }, [])

  async function submit(e: FormEvent) {
    e.preventDefault()
    if (!canWrite) return
    setBusy(true)
    setError(null)
    setMsg(null)
    const body = {
      descricao: form.descricao.trim(),
      ncm: form.ncm.trim() || null,
      cest: form.cest.trim() || null,
      unidade_comercial: form.unidade_comercial.trim() || 'UN',
      unidade_interna: form.unidade_comercial.trim() || 'UN',
      origem: Number(form.origem) || 0,
      gtin: form.gtin.trim() || null,
      cfop_saida_padrao: form.cfop_saida_padrao.trim() || null,
      csosn: form.csosn.trim() || null,
      cst_icms: form.cst_icms.trim() || null,
      cst_pis: form.cst_pis.trim() || null,
      cst_cofins: form.cst_cofins.trim() || null,
      aliquota_icms: form.aliquota_icms.trim() !== '' ? Number(form.aliquota_icms) : null,
      aliquota_pis: form.aliquota_pis.trim() !== '' ? Number(form.aliquota_pis) : null,
      aliquota_cofins: form.aliquota_cofins.trim() !== '' ? Number(form.aliquota_cofins) : null,
      cst_cbs: form.cst_cbs.trim() || null,
      cclass_trib: form.cclass_trib.trim() || null,
      aliquota_cbs: form.aliquota_cbs.trim() !== '' ? Number(form.aliquota_cbs) : null,
      estoqueavel: form.estoqueavel,
      ativo: form.ativo,
    }
    try {
      if (editId) {
        const p = await api<Produto>(`/api/v1/produtos/${editId}`, {
          method: 'PUT',
          body: JSON.stringify(body),
        })
        setMsg(`${p.codigo} atualizado.`)
      } else {
        const p = await api<Produto>('/api/v1/produtos', {
          method: 'POST',
          body: JSON.stringify(body),
        })
        setMsg(`${p.codigo} criado. Use Estoque ou Receber NF para entrada.`)
      }
      resetForm()
      await refresh()
    } catch (err) {
      setError(err instanceof Error ? err.message : 'Falha ao salvar')
    } finally {
      setBusy(false)
    }
  }

  return (
    <div className="page desk-page">
      <PageHeader
        title="Produtos"
        description="Cadastro fiscal do SKU."
        actions={
          <Link className="btn secondary" to="/estoque">
            Ir ao estoque
          </Link>
        }
      />
      {error && <p className="err">{error}</p>}
      {msg && <p className="ok">{msg}</p>}

      <CadastroTabs
        tabs={['Lista', 'Novo produto']}
        active={vista}
        onChange={setVista}
        counts={{ Lista: lista.length }}
      />

      {vista === 'Lista' ? (
        <section className="panel desk-lista">
          <div className="vendas-lista-head">
            <h2>Lista</h2>
            {lista.length > 0 ? <p className="muted vendas-lista-meta">{lista.length} produto(s)</p> : null}
          </div>
          {lista.length === 0 ? (
            <p className="muted">Nenhum produto. Use a aba Novo produto ou confirme uma NF de compra.</p>
          ) : (
            <div className="produtos-lista-scroll">
              <table className="itens produtos-lista-table">
                <thead>
                  <tr>
                    <th>Código</th>
                    <th>Descrição</th>
                    <th>NCM</th>
                    <th>Unidade</th>
                    <th className="num">Saldo</th>
                    <th>Situação</th>
                  </tr>
                </thead>
                <tbody>
                  {lista.map((p) => (
                    <tr
                      key={p.id}
                      className={editId === p.id ? 'is-selected' : undefined}
                      onClick={() => pick(p)}
                    >
                      <td className="mono">
                        <button
                          type="button"
                          className="linkish"
                          onClick={(e) => {
                            e.stopPropagation()
                            pick(p)
                          }}
                        >
                          {p.codigo}
                        </button>
                      </td>
                      <td>{p.descricao}</td>
                      <td className="mono">{p.ncm || 'sem NCM'}</td>
                      <td>{p.unidade_comercial}</td>
                      <td className="num">{p.saldo ? p.saldo.qtde : '—'}</td>
                      <td>{p.ativo ? 'ativo' : 'inativo'}</td>
                    </tr>
                  ))}
                </tbody>
              </table>
            </div>
          )}
          <button
            type="button"
            className="btn secondary"
            onClick={() => {
              resetForm()
            }}
          >
            Novo produto
          </button>
        </section>
      ) : (
        <form className="panel produto-fiscal-form desk-ficha" onSubmit={submit}>
          <div className="desk-ficha-scroll">
          <div className="produto-form-head">
            <h2>{editId ? 'Editar produto' : 'Novo produto'}</h2>
            {!canWrite && <p className="muted">Sem permissão para escrever produtos.</p>}
          </div>

          <section className="fiscal-section">
            <h3 className="fiscal-section-title">Identificação</h3>
            <div className="fiscal-grid">
              <label className="span-2">
                Descrição
                <input
                  required
                  disabled={!canWrite || busy}
                  value={form.descricao}
                  onChange={(e) => setField('descricao', e.target.value)}
                />
              </label>
              <label>
                Unidade
                <input
                  disabled={!canWrite || busy}
                  value={form.unidade_comercial}
                  onChange={(e) => setField('unidade_comercial', e.target.value)}
                />
              </label>
              <label>
                GTIN / EAN
                <input
                  disabled={!canWrite || busy}
                  value={form.gtin}
                  onChange={(e) => setField('gtin', e.target.value)}
                  placeholder="vazio = SEM GTIN"
                />
              </label>
              <label className="check">
                <input
                  type="checkbox"
                  disabled={!canWrite || busy}
                  checked={form.estoqueavel}
                  onChange={(e) => setField('estoqueavel', e.target.checked)}
                />
                Estoqueável
              </label>
              <label className="check">
                <input
                  type="checkbox"
                  disabled={!canWrite || busy}
                  checked={form.ativo}
                  onChange={(e) => setField('ativo', e.target.checked)}
                />
                Ativo
              </label>
            </div>
          </section>

          <section className="fiscal-section">
            <h3 className="fiscal-section-title">Classificação</h3>
            <p className="fiscal-section-lead">Busque por código ou descrição.</p>
            <div className="fiscal-grid">
              <div className="span-2">
                <FiscalCombobox
                  label="NCM"
                  value={form.ncm}
                  disabled={!canWrite || busy}
                  digitsOnly
                  maxLength={8}
                  formatCodigo={formatNcm}
                  hint="Obrigatório para emitir NF-e."
                  search={searchNcm}
                  onChange={(codigo) => {
                    setForm((prev) => ({
                      ...prev,
                      ncm: codigo,
                      cest: codigo !== prev.ncm ? '' : prev.cest,
                    }))
                  }}
                />
              </div>
              <div className="span-2">
                <FiscalCombobox
                  label="CEST"
                  value={form.cest}
                  disabled={!canWrite || busy}
                  digitsOnly
                  maxLength={7}
                  allowEmpty
                  emptyLabel="Sem CEST"
                  formatCodigo={formatCest}
                  hint="Opcional. Use “Sem CEST” se não houver ST."
                  search={searchCest}
                  onChange={(codigo) => setField('cest', codigo)}
                />
              </div>
              <label className="span-2">
                Origem da mercadoria
                <select
                  disabled={!canWrite || busy}
                  value={form.origem}
                  onChange={(e) => setField('origem', e.target.value)}
                >
                  {origens.map((o) => (
                    <option key={o.codigo} value={o.codigo}>
                      {o.codigo} — {o.descricao}
                    </option>
                  ))}
                </select>
              </label>
            </div>
          </section>

          <section className="fiscal-section">
            <h3 className="fiscal-section-title">Tributação de saída</h3>
            <p className="fiscal-section-lead">
              Campos vazios usam o setup fiscal da empresa. Preencha só quando o SKU for exceção.
            </p>
            <div className="fiscal-grid">
              <FiscalCombobox
                label="CFOP saída"
                value={form.cfop_saida_padrao}
                disabled={!canWrite || busy}
                digitsOnly
                maxLength={4}
                hint="Vazio = 5102/6102 conforme UF."
                search={searchCfop}
                onChange={(codigo) => setField('cfop_saida_padrao', codigo)}
              />
              <FiscalCombobox
                label="CSOSN"
                value={form.csosn}
                disabled={!canWrite || busy}
                digitsOnly
                maxLength={3}
                hint="CRT 1/4 — padrão 102."
                search={searchCsosn}
                onChange={(codigo) => setField('csosn', codigo)}
              />
              <FiscalCombobox
                label="CST ICMS"
                value={form.cst_icms}
                disabled={!canWrite || busy}
                digitsOnly
                maxLength={2}
                allowEmpty
                hint="CRT 2/3 — padrão 00."
                search={searchCstIcms}
                onChange={(codigo) => setField('cst_icms', codigo)}
              />
              <FiscalCombobox
                label="CST PIS"
                value={form.cst_pis}
                disabled={!canWrite || busy}
                digitsOnly
                maxLength={2}
                allowEmpty
                hint="Vazio = 07 (Simples) ou 01 (CRT 3)."
                search={searchCstPisCofins}
                onChange={(codigo) => setField('cst_pis', codigo)}
              />
              <FiscalCombobox
                label="CST COFINS"
                value={form.cst_cofins}
                disabled={!canWrite || busy}
                digitsOnly
                maxLength={2}
                allowEmpty
                hint="Vazio = 07 (Simples) ou 01 (CRT 3)."
                search={searchCstPisCofins}
                onChange={(codigo) => setField('cst_cofins', codigo)}
              />
              <label>
                Alíq. ICMS %
                <input
                  disabled={!canWrite || busy}
                  value={form.aliquota_icms}
                  onChange={(e) => setField('aliquota_icms', e.target.value)}
                  placeholder="Setup da empresa"
                />
                <span className="fiscal-combo-hint">Só CRT 2/3. Vazio = setup fiscal da empresa.</span>
              </label>
              <label>
                Alíq. PIS %
                <input
                  disabled={!canWrite || busy}
                  value={form.aliquota_pis}
                  onChange={(e) => setField('aliquota_pis', e.target.value)}
                  placeholder="Setup da empresa"
                />
                <span className="fiscal-combo-hint">Só CST PIS 01/02.</span>
              </label>
              <label>
                Alíq. COFINS %
                <input
                  disabled={!canWrite || busy}
                  value={form.aliquota_cofins}
                  onChange={(e) => setField('aliquota_cofins', e.target.value)}
                  placeholder="Setup da empresa"
                />
                <span className="fiscal-combo-hint">Só CST COFINS 01/02.</span>
              </label>
            </div>
          </section>

          <section className="fiscal-section">
            <h3 className="fiscal-section-title">Reforma tributária (IBS/CBS)</h3>
            <p className="fiscal-section-lead">
              Vazio usa o setup da empresa. No CRT 3, a alíquota da CBS sai da tabela legal do ano,
              salvo exceção com parecer. No Simples “puro”, a partir de 01/03/2027, CST e cClassTrib
              do produto só entram quando forem exceção; as alíquotas efetivas ficam no setup.
            </p>
            <div className="fiscal-grid">
              <div className="span-2">
                <FiscalCombobox
                  label="cClassTrib"
                  value={form.cclass_trib}
                  disabled={!canWrite || busy}
                  digitsOnly
                  maxLength={6}
                  hint="Opcional. Os 3 primeiros dígitos preenchem o CST CBS."
                  search={searchCClassTrib}
                  onChange={(codigo) => {
                    setForm((prev) => ({
                      ...prev,
                      cclass_trib: codigo,
                      cst_cbs: codigo.length >= 3 ? codigo.slice(0, 3) : prev.cst_cbs,
                      aliquota_cbs: prev.aliquota_cbs,
                    }))
                  }}
                />
              </div>
              <FiscalCombobox
                label="CST CBS"
                value={form.cst_cbs}
                disabled={!canWrite || busy}
                digitsOnly
                maxLength={3}
                search={searchCstCbs}
                onChange={(codigo) => setField('cst_cbs', codigo)}
              />
              <label>
                Alíq. CBS %
                <input
                  disabled={!canWrite || busy}
                  value={form.aliquota_cbs}
                  onChange={(e) => setField('aliquota_cbs', e.target.value)}
                  placeholder="Tabela do ano"
                />
                <span className="fiscal-combo-hint">
                  Vazio = tabela legal do ano. Preencha só com orientação contábil.
                </span>
              </label>
            </div>
          </section>
          </div>

          <div className="produto-form-actions">
            <button type="submit" className="btn" disabled={!canWrite || busy}>
              {editId ? 'Salvar' : 'Criar'}
            </button>
            {editId ? (
              <button type="button" className="btn secondary" disabled={busy} onClick={resetForm}>
                Novo
              </button>
            ) : null}
          </div>
        </form>
      )}
    </div>
  )
}

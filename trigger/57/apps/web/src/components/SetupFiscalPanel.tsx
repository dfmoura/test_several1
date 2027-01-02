import { useCallback, useEffect, useState, type FormEvent } from 'react'
import { Link } from 'react-router-dom'
import { FiscalCombobox } from './FiscalCombobox'
import { useConfirmacao } from './Confirmacao'
import { api, fiscalConsulta } from '../lib/api'

export type SetupFiscal = {
  id: number
  status: string
  vigente_de?: string | null
  vigente_ate?: string | null
  crt: number
  operacao: string
  nat_op: string
  cfop_interna: string
  cfop_interestadual: string
  csosn?: string | null
  cst_icms?: string | null
  icms_modo?: string | null
  aliquota_icms_interna?: string | null
  aliquota_icms_interestadual?: string | null
  base_legal_icms?: string | null
  cst_pis: string
  cst_cofins: string
  pis_cofins_modo?: string | null
  aliquota_pis?: string | null
  aliquota_cofins?: string | null
  ipi_modo?: string | null
  cst_ipi?: string | null
  c_enq?: string | null
  aliquota_ipi?: string | null
  cst_cbs?: string | null
  cclass_trib?: string | null
  aliquota_cbs?: string | null
  c_ativ_sn?: string | null
  aliquota_ibs_sn?: string | null
  aliquota_cbs_sn?: string | null
}

type Diagnostico = {
  apto: boolean
  crt_divergente: boolean
  faltantes: string[]
  mensagem: string
}

type PreviaLinha = {
  uf_dest: string
  cfop: string
  csosn?: string | null
  cst_icms?: string | null
  cst_pis: string
  cst_cofins: string
  usa_csosn: boolean
  incluir_ipi: boolean
  cst_ipi?: string | null
  c_enq?: string | null
  ipi_modo?: string | null
  cst_cbs?: string | null
  cclass_trib?: string | null
  incluir_ibscbs?: boolean
  incluir_simples_sn?: boolean
  c_ativ_sn?: string | null
  aliquota_cbs?: string | null
  aliquota_ibs_sn?: string | null
  aliquota_cbs_sn?: string | null
  simples_sn?: {
    pendente?: boolean
    c_ativ_sn?: string | null
    cst?: string | null
    cclass_trib?: string | null
    p_ibs_sn?: string
    p_cbs_sn?: string
    entra_no_total?: boolean
  } | null
  ibs_cbs?: {
    p_uf: string
    p_mun: string
    p_cbs: string
    fonte: string
    ano: number
    entra_no_total: boolean
    cst?: string | null
    cclass_trib?: string | null
    p_efet_uf?: string
    p_efet_mun?: string
    p_efet_cbs?: string
    p_red_ibs?: string
    p_red_cbs?: string
    pendente?: boolean
  } | null
}

type PreviaSaida = {
  fonte: string
  nat_op: string
  rascunho_pendente: boolean
  sku_prevalece: boolean
  interna: PreviaLinha | null
  interestadual: PreviaLinha | null
  aviso: string
}

type AliquotasIbsCbs = {
  ano: number
  p_uf: string
  p_mun: string
  p_cbs: string
  fonte: string
}

type Payload = {
  crt_empresa?: number | null
  vigente: SetupFiscal | null
  rascunho: SetupFiscal | null
  edicao: SetupFiscal | null
  diagnostico: Diagnostico
  previa_saida?: PreviaSaida | null
  aliquotas_ibs_cbs?: AliquotasIbsCbs | null
  simples_ibscbs?: {
    inicio: string
    obrigatorio: boolean
    mei_dispensado: boolean
  } | null
}

function textoIpi(linha: PreviaLinha): string {
  if (!linha.incluir_ipi) return 'Sem grupo IPI'
  if (!linha.cst_ipi || !linha.c_enq) return 'CST e cEnq pendentes'
  if (linha.ipi_modo === 'tributado') return `Tributado · CST ${linha.cst_ipi} · cEnq ${linha.c_enq}`
  return `Não tributado · CST ${linha.cst_ipi} · cEnq ${linha.c_enq}`
}

function PreviaDestino({ titulo, linha }: { titulo: string; linha: PreviaLinha }) {
  return (
    <div className="span-2">
      <p className="fiscal-section-lead">{titulo}</p>
      <div className="form-grid">
        <label>
          CFOP
          <input value={linha.cfop} readOnly />
        </label>
        <label>
          {linha.usa_csosn ? 'CSOSN' : 'CST ICMS'}
          <input value={linha.usa_csosn ? (linha.csosn ?? '—') : (linha.cst_icms ?? '—')} readOnly />
        </label>
        <label>
          CST PIS
          <input value={linha.cst_pis} readOnly />
        </label>
        <label>
          CST COFINS
          <input value={linha.cst_cofins} readOnly />
        </label>
        <label className="span-2">
          IPI
          <input value={textoIpi(linha)} readOnly />
        </label>
        {linha.incluir_simples_sn ? (
          <>
            <label>
              cAtivSN
              <input value={linha.simples_sn?.c_ativ_sn || linha.c_ativ_sn || 'Pendente'} readOnly />
            </label>
            <label>
              CST IBS/CBS
              <input value={linha.simples_sn?.cst || linha.cst_cbs || 'Pendente'} readOnly />
            </label>
            <label>
              cClassTrib
              <input value={linha.simples_sn?.cclass_trib || linha.cclass_trib || 'Pendente'} readOnly />
            </label>
            <label>
              IBS Simples %
              <input value={linha.simples_sn?.p_ibs_sn ?? linha.aliquota_ibs_sn ?? 'Pendente'} readOnly />
            </label>
            <label>
              CBS Simples %
              <input value={linha.simples_sn?.p_cbs_sn ?? linha.aliquota_cbs_sn ?? 'Pendente'} readOnly />
            </label>
            <label className="span-2">
              IBS/CBS no total a pagar
              <input
                value={
                  linha.simples_sn?.pendente
                    ? 'Classificação ou alíquota efetiva pendente · fora do total'
                    : 'Destaque do Simples no DAS · fora do total a pagar'
                }
                readOnly
              />
            </label>
          </>
        ) : null}
        {linha.incluir_ibscbs ? (
          <>
            <label>
              CST IBS/CBS
              <input value={linha.cst_cbs || 'Pendente'} readOnly />
            </label>
            <label>
              cClassTrib
              <input value={linha.cclass_trib || 'Pendente'} readOnly />
            </label>
            <label>
              IBS UF %
              <input value={linha.ibs_cbs?.p_efet_uf ?? linha.ibs_cbs?.p_uf ?? '—'} readOnly />
            </label>
            <label>
              IBS município %
              <input value={linha.ibs_cbs?.p_efet_mun ?? linha.ibs_cbs?.p_mun ?? '—'} readOnly />
            </label>
            <label>
              CBS %
              <input value={linha.ibs_cbs?.p_efet_cbs ?? linha.ibs_cbs?.p_cbs ?? '—'} readOnly />
            </label>
            <label className="span-2">
              IBS/CBS no total a pagar
              <input
                value={
                  linha.ibs_cbs?.pendente
                    ? 'Classificação pendente · destaque fora do total'
                    : 'Destaque de teste · fora do total a pagar'
                }
                readOnly
              />
            </label>
          </>
        ) : null}
      </div>
    </div>
  )
}

type FormState = {
  nat_op: string
  cfop_interna: string
  cfop_interestadual: string
  csosn: string
  cst_icms: string
  icms_modo: string
  aliquota_icms_interna: string
  aliquota_icms_interestadual: string
  base_legal_icms: string
  cst_pis: string
  cst_cofins: string
  pis_cofins_modo: string
  aliquota_pis: string
  aliquota_cofins: string
  ipi_modo: string
  cst_ipi: string
  c_enq: string
  aliquota_ipi: string
  cst_cbs: string
  cclass_trib: string
  aliquota_cbs: string
  c_ativ_sn: string
  aliquota_ibs_sn: string
  aliquota_cbs_sn: string
}

const emptyForm: FormState = {
  nat_op: 'Venda de mercadoria adquirida de terceiros',
  cfop_interna: '5102',
  cfop_interestadual: '6102',
  csosn: '102',
  cst_icms: '00',
  icms_modo: 'tributado',
  aliquota_icms_interna: '',
  aliquota_icms_interestadual: '',
  base_legal_icms: '',
  cst_pis: '01',
  cst_cofins: '01',
  pis_cofins_modo: 'nao_cumulativo',
  aliquota_pis: '',
  aliquota_cofins: '',
  ipi_modo: 'nao_tributado',
  cst_ipi: '',
  c_enq: '',
  aliquota_ipi: '',
  cst_cbs: '',
  cclass_trib: '',
  aliquota_cbs: '',
  c_ativ_sn: '',
  aliquota_ibs_sn: '',
  aliquota_cbs_sn: '',
}

function fromSetup(s: SetupFiscal | null, crt: number): FormState {
  if (!s) {
    return {
      ...emptyForm,
      icms_modo: crt === 1 || crt === 4 ? 'csosn' : 'tributado',
      cst_pis: crt === 3 ? '01' : '07',
      cst_cofins: crt === 3 ? '01' : '07',
      pis_cofins_modo: crt === 3 ? 'nao_cumulativo' : 'simples',
    }
  }
  return {
    nat_op: s.nat_op ?? emptyForm.nat_op,
    cfop_interna: s.cfop_interna ?? '5102',
    cfop_interestadual: s.cfop_interestadual ?? '6102',
    csosn: s.csosn ?? '102',
    cst_icms: s.cst_icms ?? '00',
    icms_modo: s.icms_modo ?? (crt === 1 || crt === 4 ? 'csosn' : 'tributado'),
    aliquota_icms_interna: s.aliquota_icms_interna ?? '',
    aliquota_icms_interestadual: s.aliquota_icms_interestadual ?? '',
    base_legal_icms: s.base_legal_icms ?? '',
    cst_pis: s.cst_pis ?? (crt === 3 ? '01' : '07'),
    cst_cofins: s.cst_cofins ?? (crt === 3 ? '01' : '07'),
    pis_cofins_modo: s.pis_cofins_modo ?? (crt === 3 ? '' : 'simples'),
    aliquota_pis: s.aliquota_pis ?? '',
    aliquota_cofins: s.aliquota_cofins ?? '',
    ipi_modo: s.ipi_modo ?? 'nao_tributado',
    cst_ipi: s.cst_ipi ?? '',
    c_enq: s.c_enq ?? '',
    aliquota_ipi: s.aliquota_ipi ?? '',
    cst_cbs: s.cst_cbs ?? '',
    cclass_trib: s.cclass_trib ?? '',
    aliquota_cbs: s.aliquota_cbs ?? '',
    c_ativ_sn: s.c_ativ_sn ?? '',
    aliquota_ibs_sn: s.aliquota_ibs_sn ?? '',
    aliquota_cbs_sn: s.aliquota_cbs_sn ?? '',
  }
}

function regimeLabel(crt: number | null | undefined): string {
  if (crt === 1) return '1 — Simples Nacional'
  if (crt === 2) return '2 — Simples excesso sublimite'
  if (crt === 3) return '3 — Regime Normal'
  if (crt === 4) return '4 — MEI'
  return 'CRT não informado'
}

type Props = {
  crtEmpresa: string
  onAptidaoRefresh?: () => void
}

export function SetupFiscalPanel({ crtEmpresa, onAptidaoRefresh }: Props) {
  const confirmar = useConfirmacao()
  const crt = Number(crtEmpresa || 0)
  const simples = crt === 1 || crt === 4
  const sublimite = crt === 2
  const normal = crt === 3
  const [payload, setPayload] = useState<Payload | null>(null)
  const [form, setForm] = useState<FormState>(emptyForm)
  const [msg, setMsg] = useState<string | null>(null)
  const [error, setError] = useState<string | null>(null)
  const [busy, setBusy] = useState(false)

  const aplicar = useCallback(
    (res: Payload) => {
      setPayload(res)
      setForm(fromSetup(res.edicao, Number(res.crt_empresa ?? crt)))
    },
    [crt],
  )

  useEffect(() => {
    api<Payload>('/api/v1/empresa/setup-fiscal')
      .then(aplicar)
      .catch((err) => setError(err instanceof Error ? err.message : 'Erro'))
  }, [aplicar])

  function setField<K extends keyof FormState>(key: K, value: FormState[K]) {
    setForm((prev) => ({ ...prev, [key]: value }))
  }

  const searchCfop = useCallback(async (q: string) => {
    const res = await fiscalConsulta.cfop(q, 'SAIDA')
    return res.data.map((r) => ({
      codigo: r.codigo,
      descricao: r.descricao,
      destaque: r.destaque,
      meta: r.tipo ?? 'SAIDA',
    }))
  }, [])

  const searchCsosn = useCallback(async (q: string) => {
    const res = await fiscalConsulta.csosn(q)
    return res.data
  }, [])

  const searchCstIcms = useCallback(async (q: string) => {
    const res = await fiscalConsulta.cstIcms(q)
    return res.data
  }, [])

  const searchCstPis = useCallback(async (q: string) => {
    const res = await fiscalConsulta.cstPisCofins(q)
    return res.data
  }, [])

  const searchCstIpi = useCallback(
    async (q: string) => {
      const modo = form.ipi_modo === 'tributado' ? 'tributado' : 'nao_tributado'
      const res = await fiscalConsulta.cstIpi(q, 40, 'SAIDA', modo)
      return res.data
    },
    [form.ipi_modo],
  )

  const searchCEnq = useCallback(
    async (q: string) => {
      const res = await fiscalConsulta.cEnq(q, 40, form.cst_ipi)
      return res.data
    },
    [form.cst_ipi],
  )

  const searchCstCbs = useCallback(async (q: string) => {
    const res = await fiscalConsulta.cstCbs(q)
    return res.data
  }, [])

  const searchCClassTrib = useCallback(
    async (q: string) => {
      const res = await fiscalConsulta.cClassTrib(q, 40, form.cst_cbs)
      return res.data
    },
    [form.cst_cbs],
  )

  async function salvar(e: FormEvent) {
    e.preventDefault()
    setBusy(true)
    setError(null)
    setMsg(null)
    try {
      const res = await api<Payload>('/api/v1/empresa/setup-fiscal', {
        method: 'PUT',
        body: JSON.stringify(form),
      })
      aplicar(res)
      setMsg('Rascunho salvo. A NF continua usando o setup ativo até você ativar.')
      onAptidaoRefresh?.()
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

  async function ativar() {
    const ok = await confirmar({
      titulo: 'Ativar setup fiscal',
      mensagem:
        'A próxima NF-e de saída passa a usar este enquadramento. Notas já autorizadas não mudam. Confirma com o que o contador validou?',
    })
    if (!ok) return
    setBusy(true)
    setError(null)
    setMsg(null)
    try {
      const res = await api<Payload>('/api/v1/empresa/setup-fiscal/ativar', { method: 'POST' })
      aplicar(res)
      setMsg('Setup fiscal ativado.')
      onAptidaoRefresh?.()
    } catch (err) {
      const anyErr = err as Error & { data?: { message?: string; errors?: Record<string, string[]> } }
      if (anyErr.data?.errors) {
        setError(Object.values(anyErr.data.errors).flat().join(' · '))
      } else {
        setError(anyErr.message || 'Falha ao ativar')
      }
    } finally {
      setBusy(false)
    }
  }

  const diag = payload?.diagnostico

  return (
    <form className="setup-fiscal" onSubmit={salvar}>
      <div className="setup-fiscal-toolbar">
        <Link className="btn secondary" to="/empresa/setup-fiscal/ficha">
          Imprimir ficha
        </Link>
      </div>
      <section className="fiscal-section">
        <h3 className="fiscal-section-title">Regime e operação</h3>
        <p className="fiscal-section-lead">
          O CRT vem da aba Identificação. A entrada de NF-e continua copiando o XML do fornecedor.
          A saída usa este setup; o produto só entra quando for exceção.
        </p>
        <div className="form-grid">
          <label>
            Regime da empresa
            <input value={regimeLabel(payload?.crt_empresa ?? crt)} readOnly />
          </label>
          <label>
            Operação
            <input value="Venda de mercadoria adquirida de terceiros" readOnly />
          </label>
          <label className="span-2">
            Natureza da operação (natOp)
            <input
              value={form.nat_op}
              onChange={(e) => setField('nat_op', e.target.value)}
              maxLength={60}
              required
            />
          </label>
          <FiscalCombobox
            label="CFOP interno"
            value={form.cfop_interna}
            disabled={busy}
            digitsOnly
            maxLength={4}
            hint="Venda dentro do estado. Padrão 5102."
            search={searchCfop}
            onChange={(codigo) => setField('cfop_interna', codigo)}
          />
          <FiscalCombobox
            label="CFOP interestadual"
            value={form.cfop_interestadual}
            disabled={busy}
            digitsOnly
            maxLength={4}
            hint="Venda para outra UF. Padrão 6102."
            search={searchCfop}
            onChange={(codigo) => setField('cfop_interestadual', codigo)}
          />
        </div>
      </section>

      {simples && (
        <section className="fiscal-section">
          <h3 className="fiscal-section-title">ICMS e PIS/COFINS</h3>
          <p className="fiscal-section-lead">
            Simples e MEI destacam CSOSN. PIS e COFINS saem no grupo não tributado da NF, como hoje.
          </p>
          <div className="fiscal-grid">
            <FiscalCombobox
              label="CSOSN"
              value={form.csosn}
              disabled={busy}
              digitsOnly
              maxLength={3}
              hint="Padrão 102 — sem permissão de crédito."
              search={searchCsosn}
              onChange={(codigo) => setField('csosn', codigo)}
            />
          </div>
        </section>
      )}

      {(sublimite || normal) && (
        <section className="fiscal-section">
          <h3 className="fiscal-section-title">ICMS</h3>
          <p className="fiscal-section-lead">
            Informe o que o contador confirmou. O sistema não sugere alíquota.
          </p>
          <div className="form-grid">
            <label>
              ICMS na saída
              <select
                value={form.icms_modo}
                onChange={(e) => setField('icms_modo', e.target.value)}
              >
                <option value="tributado">Tributado</option>
                <option value="beneficio">Benefício (isento / não tributado / suspensão)</option>
              </select>
            </label>
            <FiscalCombobox
              label="CST ICMS"
              value={form.cst_icms}
              disabled={busy}
              digitsOnly
              maxLength={2}
              search={searchCstIcms}
              onChange={(codigo) => setField('cst_icms', codigo)}
            />
            {form.icms_modo === 'tributado' && (
              <>
                <label>
                  Alíq. ICMS interna %
                  <input
                    value={form.aliquota_icms_interna}
                    onChange={(e) => setField('aliquota_icms_interna', e.target.value)}
                    placeholder="Confirmada pelo contador"
                  />
                </label>
                <label>
                  Alíq. ICMS interestadual %
                  <input
                    value={form.aliquota_icms_interestadual}
                    onChange={(e) => setField('aliquota_icms_interestadual', e.target.value)}
                    placeholder="Confirmada pelo contador"
                  />
                </label>
              </>
            )}
            {form.icms_modo === 'beneficio' && (
              <label className="span-2">
                Base legal
                <input
                  value={form.base_legal_icms}
                  onChange={(e) => setField('base_legal_icms', e.target.value)}
                  placeholder="Dispositivo legal informado pelo contador"
                />
              </label>
            )}
          </div>
        </section>
      )}

      {crt === 4 && (
        <section className="fiscal-section">
          <h3 className="fiscal-section-title">IBS/CBS</h3>
          <p className="fiscal-section-lead">
            O MEI não informa o grupo IBSCBS na NF-e. Os R$ 1,00 mensais de CBS e IBS entram no DAS a
            partir de março, sem campo novo nesta tela.
          </p>
        </section>
      )}

      {crt === 1 && (
        <section className="fiscal-section">
          <h3 className="fiscal-section-title">IBS/CBS do Simples</h3>
          <p className="fiscal-section-lead">
            Até 28/02/2027 a NF do Simples “puro” segue sem IBS/CBS. A partir de 01/03/2027 a nota
            leva o grupo do Simples, com alíquotas efetivas do DAS. O ERP não calcula a RBT12 e não
            soma esses valores ao total a pagar.
            {payload?.simples_ibscbs?.obrigatorio
              ? ' Nesta data o preenchimento já é obrigatório para emitir.'
              : ' Dá para gravar agora e ativar antes de março; a emissão de janeiro e fevereiro não muda.'}
          </p>
          <div className="form-grid">
            <label>
              Código de atividade (cAtivSN)
              <select
                value={form.c_ativ_sn}
                onChange={(e) => setField('c_ativ_sn', e.target.value)}
                disabled={busy}
              >
                <option value="">Selecione com o contador</option>
                <option value="01">01 — Revenda / mercadoria industrializada (Anexo I)</option>
                <option value="02">02 — Demais bens sem ICMS (Anexo I)</option>
                <option value="03">03 — Industrialização incentivada ZFM (Anexo II)</option>
                <option value="04">04 — Demais bens ZFM sem ICMS (Anexo II)</option>
                <option value="90">90 — Operações não tributáveis</option>
              </select>
            </label>
            <FiscalCombobox
              label="CST IBS/CBS"
              value={form.cst_cbs}
              disabled={busy}
              digitsOnly
              maxLength={3}
              hint="Tabela oficial SVRS. O contador escolhe o código da operação."
              search={searchCstCbs}
              onChange={(codigo) => {
                setForm((prev) => ({
                  ...prev,
                  cst_cbs: codigo,
                  cclass_trib: prev.cclass_trib.startsWith(codigo) ? prev.cclass_trib : '',
                }))
              }}
            />
            <div className="span-2">
              <FiscalCombobox
                label="cClassTrib"
                value={form.cclass_trib}
                disabled={busy}
                digitsOnly
                maxLength={6}
                hint="Os 3 primeiros dígitos são o CST."
                search={searchCClassTrib}
                onChange={(codigo) => {
                  setForm((prev) => ({
                    ...prev,
                    cclass_trib: codigo,
                    cst_cbs: codigo.length >= 3 ? codigo.slice(0, 3) : prev.cst_cbs,
                  }))
                }}
              />
            </div>
            <label>
              Alíq. efetiva IBS Simples %
              <input
                value={form.aliquota_ibs_sn}
                onChange={(e) => setField('aliquota_ibs_sn', e.target.value)}
                placeholder="Confirmada pelo contador"
              />
            </label>
            <label>
              Alíq. efetiva CBS Simples %
              <input
                value={form.aliquota_cbs_sn}
                onChange={(e) => setField('aliquota_cbs_sn', e.target.value)}
                placeholder="Confirmada pelo contador"
              />
              <span className="fiscal-combo-hint">
                Sem valor o ERP não inventa a faixa. Zero só com parecer.
              </span>
            </label>
          </div>
        </section>
      )}

      {sublimite && (
        <section className="fiscal-section">
          <h3 className="fiscal-section-title">PIS/COFINS</h3>
          <p className="fiscal-section-lead">
            No excesso de sublimite o ICMS sai do DAS; PIS e COFINS permanecem no Simples (CST 07).
          </p>
        </section>
      )}

      {normal && (
        <section className="fiscal-section">
          <h3 className="fiscal-section-title">PIS/COFINS</h3>
          <p className="fiscal-section-lead">
            Cumulativo ou não cumulativo: o percentual é o que o contador gravar. Sem valor padrão.
          </p>
          <div className="form-grid">
            <label>
              Regime PIS/COFINS
              <select
                value={form.pis_cofins_modo}
                onChange={(e) => setField('pis_cofins_modo', e.target.value)}
              >
                <option value="cumulativo">Cumulativo</option>
                <option value="nao_cumulativo">Não cumulativo</option>
              </select>
            </label>
            <FiscalCombobox
              label="CST PIS"
              value={form.cst_pis}
              disabled={busy}
              digitsOnly
              maxLength={2}
              search={searchCstPis}
              onChange={(codigo) => setField('cst_pis', codigo)}
            />
            <FiscalCombobox
              label="CST COFINS"
              value={form.cst_cofins}
              disabled={busy}
              digitsOnly
              maxLength={2}
              search={searchCstPis}
              onChange={(codigo) => setField('cst_cofins', codigo)}
            />
            <label>
              Alíq. PIS %
              <input
                value={form.aliquota_pis}
                onChange={(e) => setField('aliquota_pis', e.target.value)}
                placeholder="Confirmada pelo contador"
              />
            </label>
            <label>
              Alíq. COFINS %
              <input
                value={form.aliquota_cofins}
                onChange={(e) => setField('aliquota_cofins', e.target.value)}
                placeholder="Confirmada pelo contador"
              />
            </label>
          </div>
        </section>
      )}

      {normal && (
        <section className="fiscal-section">
          <h3 className="fiscal-section-title">IPI</h3>
          <p className="fiscal-section-lead">
            O contador informa CST e código de enquadramento. Sem esses códigos o regime normal não
            ativa. IPI tributado entra no total da NF e nos títulos — o destaque espera o FAT alinhado.
          </p>
          <div className="form-grid">
            <label>
              IPI
              <select value={form.ipi_modo} onChange={(e) => setField('ipi_modo', e.target.value)}>
                <option value="nao_tributado">Não tributado nesta emissão</option>
                <option value="tributado">Tributado (aguardar FAT alinhado)</option>
              </select>
            </label>
            <FiscalCombobox
              label="CST IPI"
              value={form.cst_ipi}
              disabled={busy}
              digitsOnly
              maxLength={2}
              hint="Busca na tabela oficial. Saída não tributada costuma usar 53."
              search={searchCstIpi}
              onChange={(codigo) => {
                setForm((prev) => ({ ...prev, cst_ipi: codigo, c_enq: '' }))
              }}
            />
            <FiscalCombobox
              label="Código de enquadramento"
              value={form.c_enq}
              disabled={busy}
              digitsOnly
              maxLength={3}
              hint="cEnq do MOC. A lista respeita o CST IPI (isenção, imunidade, suspensão)."
              search={searchCEnq}
              onChange={(codigo) => setField('c_enq', codigo)}
            />
            {form.ipi_modo === 'tributado' && (
              <label>
                Alíq. IPI %
                <input
                  value={form.aliquota_ipi}
                  onChange={(e) => setField('aliquota_ipi', e.target.value)}
                  placeholder="Confirmada pelo contador"
                />
              </label>
            )}
          </div>
        </section>
      )}

      {normal && (
        <section className="fiscal-section">
          <h3 className="fiscal-section-title">IBS/CBS</h3>
          <p className="fiscal-section-lead">
            Escolha CST e cClassTrib na tabela oficial. O produto só entra quando for exceção. As
            alíquotas abaixo são as do ano da emissão; o destaque fica fora do total a pagar.
          </p>
          {payload?.aliquotas_ibs_cbs ? (
            <div className="form-grid">
              <label>
                IBS UF %
                <input value={payload.aliquotas_ibs_cbs.p_uf} readOnly />
              </label>
              <label>
                IBS município %
                <input value={payload.aliquotas_ibs_cbs.p_mun} readOnly />
              </label>
              <label>
                CBS %
                <input value={payload.aliquotas_ibs_cbs.p_cbs} readOnly />
              </label>
              <label className="span-2">
                Fonte
                <input value={payload.aliquotas_ibs_cbs.fonte} readOnly />
              </label>
            </div>
          ) : null}
          <div className="form-grid">
            <FiscalCombobox
              label="CST IBS/CBS"
              value={form.cst_cbs}
              disabled={busy}
              digitsOnly
              maxLength={3}
              hint="Tabela oficial SVRS. Tributação integral = 000."
              search={searchCstCbs}
              onChange={(codigo) => {
                setForm((prev) => ({
                  ...prev,
                  cst_cbs: codigo,
                  cclass_trib: prev.cclass_trib.startsWith(codigo) ? prev.cclass_trib : '',
                }))
              }}
            />
            <div className="span-2">
              <FiscalCombobox
                label="cClassTrib"
                value={form.cclass_trib}
                disabled={busy}
                digitsOnly
                maxLength={6}
                hint="Os 3 primeiros dígitos são o CST. Mercadoria tributada integral = 000001."
                search={searchCClassTrib}
                onChange={(codigo) => {
                  setForm((prev) => ({
                    ...prev,
                    cclass_trib: codigo,
                    cst_cbs: codigo.length >= 3 ? codigo.slice(0, 3) : prev.cst_cbs,
                  }))
                }}
              />
            </div>
            <label>
              Alíq. CBS % excepcional
              <input
                value={form.aliquota_cbs}
                onChange={(e) => setField('aliquota_cbs', e.target.value)}
                placeholder="Vazio = tabela do ano"
              />
              <span className="fiscal-combo-hint">
                Só preencha com parecer. Sem valor, a NF usa a CBS legal do ano.
              </span>
            </label>
          </div>
        </section>
      )}

      <section className="fiscal-section">
        <h3 className="fiscal-section-title">O que a próxima NF leva</h3>
        <p className="fiscal-section-lead">
          {payload?.previa_saida?.aviso ??
            'A prévia usa o mesmo resolvedor da emissão. Campo preenchido no produto prevalece.'}
        </p>
        {payload?.previa_saida?.interna && payload.previa_saida.interestadual ? (
          <div className="form-grid">
            <label className="span-2">
              Natureza da operação
              <input value={payload.previa_saida.nat_op} readOnly />
            </label>
            <PreviaDestino
              titulo={`Dentro do estado · UF ${payload.previa_saida.interna.uf_dest}`}
              linha={payload.previa_saida.interna}
            />
            <PreviaDestino
              titulo={`Outra UF · exemplo ${payload.previa_saida.interestadual.uf_dest}`}
              linha={payload.previa_saida.interestadual}
            />
          </div>
        ) : (
          <p className="muted">Prévia indisponível até CRT e UF da empresa estarem preenchidos.</p>
        )}
      </section>

      <section className="fiscal-section">
        <h3 className="fiscal-section-title">Situação</h3>
        {payload?.vigente ? (
          <p className="muted">
            Ativo desde {(payload.vigente.vigente_de ?? '—').toString().slice(0, 10)} · CRT {payload.vigente.crt}
            {payload.rascunho ? ' · há rascunho ainda não ativado' : ''}
          </p>
        ) : (
          <p className="muted">Nenhum setup ativo. Salve o rascunho e ative após o contador conferir.</p>
        )}
        {diag && (
          <p className={diag.apto ? 'ok' : 'err'}>
            {diag.mensagem}
            {diag.faltantes.length > 0 ? ` Falta: ${diag.faltantes.join(', ')}.` : ''}
          </p>
        )}
      </section>

      {msg && <p className="ok">{msg}</p>}
      {error && <p className="err">{error}</p>}

      <div className="row">
        <button type="submit" className="btn" disabled={busy}>
          {busy ? 'Salvando…' : 'Salvar rascunho'}
        </button>
        <button type="button" className="btn secondary" disabled={busy || !payload?.rascunho} onClick={ativar}>
          Ativar setup
        </button>
      </div>
    </form>
  )
}

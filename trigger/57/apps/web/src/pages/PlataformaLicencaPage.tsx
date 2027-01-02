import { useCallback, useEffect, useState, type FormEvent, type ReactNode } from 'react'
import { useConfirmacao } from '../components/Confirmacao'
import { PageHeader } from '../components/PageHeader'
import { StatusPill } from '../components/StatusPill'
import { api, can, type User } from '../lib/api'
import type { LicencaFatura } from './LicencaQuitacaoPage'

type Catalogo = {
  valor_mensalidade: string
  valor_implantacao: string
  descricao_mensalidade: string
  descricao_implantacao: string
  implantacao_cobrada: boolean
  ciclo: string
}

type Verba = {
  id: number
  descricao: string
  valor: string
  categoria?: string
  descricao_livre?: string
  created_at?: string | null
}

type CategoriaOpt = { id: string; label: string }

type PreviaItem = { tipo: string; descricao: string; valor: string }

type Previa = {
  competencia: string
  vencimento: string | null
  total: string
  itens: PreviaItem[]
  inclui_implantacao: boolean
  verbas_qtde: number
  fatura_aberta: {
    id: number
    codigo: string
    total: string
    vencimento: string | null
  } | null
}

type Cutoff = {
  dias: number
  prazo_ate: string | null
  dentro_prazo: boolean
  aviso: boolean
  ciclo_inicio: string | null
  ciclo_fim: string | null
}

type Beneficiario = {
  cnpj_formatado?: string | null
  razao_social?: string | null
  nome_fantasia?: string | null
  logradouro?: string | null
  numero?: string | null
  complemento?: string | null
  bairro?: string | null
  cidade?: string | null
  uf?: string | null
  cep?: string | null
}

type InterStatus = {
  configurado: boolean
  ambiente: string
  conta_corrente?: string | null
  ativo: boolean
  tem_cert: boolean
  tem_webhook_secret?: boolean
}

type Estado = {
  primeiro_login_em?: string | null
  ciclo_inicio?: string | null
  ciclo_fim?: string | null
}

type Props = { user: User }

function money(v: string | number): string {
  return Number(v).toLocaleString('pt-BR', { minimumFractionDigits: 2 })
}

function formatDate(iso: string | null | undefined): string {
  if (!iso) return '—'
  const d = iso.length <= 10 ? `${iso}T12:00:00` : iso
  const dt = new Date(d)
  if (Number.isNaN(dt.getTime())) return iso
  return dt.toLocaleDateString('pt-BR')
}

function IconCycle() {
  return (
    <svg width="18" height="18" viewBox="0 0 24 24" fill="none" aria-hidden>
      <path
        d="M4 12a8 8 0 0 1 13.5-5.8M20 12a8 8 0 0 1-13.5 5.8"
        stroke="currentColor"
        strokeWidth="1.75"
        strokeLinecap="round"
      />
      <path d="M17 4v4h4M7 20v-4H3" stroke="currentColor" strokeWidth="1.75" strokeLinecap="round" />
    </svg>
  )
}

function IconBill() {
  return (
    <svg width="18" height="18" viewBox="0 0 24 24" fill="none" aria-hidden>
      <path
        d="M7 3h8l4 4v14H7V3z"
        stroke="currentColor"
        strokeWidth="1.75"
        strokeLinejoin="round"
      />
      <path d="M15 3v4h4M9 12h6M9 16h6" stroke="currentColor" strokeWidth="1.75" strokeLinecap="round" />
    </svg>
  )
}

function IconCloud() {
  return (
    <svg width="18" height="18" viewBox="0 0 24 24" fill="none" aria-hidden>
      <path
        d="M7.5 18h9a4 4 0 0 0 .4-8 5.5 5.5 0 0 0-10.6 1.5A3.5 3.5 0 0 0 7.5 18z"
        stroke="currentColor"
        strokeWidth="1.75"
        strokeLinejoin="round"
      />
    </svg>
  )
}

function IconBuilding() {
  return (
    <svg width="18" height="18" viewBox="0 0 24 24" fill="none" aria-hidden>
      <path
        d="M4 20V6l8-3 8 3v14H4z"
        stroke="currentColor"
        strokeWidth="1.75"
        strokeLinejoin="round"
      />
      <path d="M9 20v-6h6v6M10 9h.01M14 9h.01M10 12h.01M14 12h.01" stroke="currentColor" strokeWidth="1.75" strokeLinecap="round" />
    </svg>
  )
}

function SectionHead({
  icon,
  title,
  hint,
  action,
}: {
  icon: ReactNode
  title: string
  hint?: string
  action?: ReactNode
}) {
  return (
    <header className="plat-lic-head">
      <div className="plat-lic-head-main">
        <span className="plat-lic-icon" aria-hidden>
          {icon}
        </span>
        <div>
          <h2>{title}</h2>
          {hint ? <p className="muted tiny plat-lic-hint">{hint}</p> : null}
        </div>
      </div>
      {action ? <div className="plat-lic-head-action">{action}</div> : null}
    </header>
  )
}

export function PlataformaLicencaPage({ user }: Props) {
  const pedirConfirmacao = useConfirmacao()
  const podeBilling = can(user, 'plataforma.billing.gerir')
  const podeInter = can(user, 'plataforma.integracoes.gerir')
  const [catalogo, setCatalogo] = useState<Catalogo | null>(null)
  const [verbas, setVerbas] = useState<Verba[]>([])
  const [faturas, setFaturas] = useState<LicencaFatura[]>([])
  const [inter, setInter] = useState<InterStatus | null>(null)
  const [estado, setEstado] = useState<Estado | null>(null)
  const [previa, setPrevia] = useState<Previa | null>(null)
  const [cutoff, setCutoff] = useState<Cutoff | null>(null)
  const [beneficiario, setBeneficiario] = useState<Beneficiario | null>(null)
  const [categorias, setCategorias] = useState<CategoriaOpt[]>([])
  const [cobrancaDriver, setCobrancaDriver] = useState('fake')
  const [mensalidade, setMensalidade] = useState('200.00')
  const [implantacao, setImplantacao] = useState('500.00')
  const [verbaCat, setVerbaCat] = useState('NUVEM')
  const [verbaDesc, setVerbaDesc] = useState('')
  const [verbaValor, setVerbaValor] = useState('')
  const [clientId, setClientId] = useState('')
  const [clientSecret, setClientSecret] = useState('')
  const [certPem, setCertPem] = useState('')
  const [keyPem, setKeyPem] = useState('')
  const [certNome, setCertNome] = useState('')
  const [keyNome, setKeyNome] = useState('')
  const [conta, setConta] = useState('')
  const [ambiente, setAmbiente] = useState('SANDBOX')
  const [webhookSecret, setWebhookSecret] = useState('')
  const [error, setError] = useState<string | null>(null)
  const [okMsg, setOkMsg] = useState<string | null>(null)
  const [busy, setBusy] = useState(false)

  function readPemFile(
    file: File | null,
    setter: (v: string) => void,
    nameSetter: (v: string) => void,
  ) {
    if (!file) return
    nameSetter(file.name)
    const reader = new FileReader()
    reader.onload = () => {
      if (typeof reader.result === 'string') setter(reader.result)
    }
    reader.readAsText(file)
  }

  const carregar = useCallback(async () => {
    try {
      const res = await api<{
        catalogo: Catalogo
        verbas_pendentes: Verba[]
        faturas: LicencaFatura[]
        inter: InterStatus
        cobranca_driver?: string
        estado?: Estado
        previa?: Previa
        cutoff?: Cutoff
        beneficiario?: Beneficiario
        categorias_verba?: CategoriaOpt[]
      }>('/api/v1/plataforma/licenca')
      setCatalogo(res.catalogo)
      setMensalidade(res.catalogo.valor_mensalidade)
      setImplantacao(res.catalogo.valor_implantacao)
      setVerbas(res.verbas_pendentes)
      setFaturas(res.faturas)
      setInter(res.inter)
      setCobrancaDriver(res.cobranca_driver ?? 'fake')
      setConta(res.inter.conta_corrente ?? '')
      setAmbiente(res.inter.ambiente || 'SANDBOX')
      setEstado(res.estado ?? null)
      setPrevia(res.previa ?? null)
      setCutoff(res.cutoff ?? null)
      setBeneficiario(res.beneficiario ?? null)
      if (res.categorias_verba?.length) {
        setCategorias(res.categorias_verba)
        setVerbaCat((cur) =>
          res.categorias_verba!.some((c) => c.id === cur) ? cur : res.categorias_verba![0].id,
        )
      }
    } catch (err) {
      setError(err instanceof Error ? err.message : 'Falha ao carregar')
    }
  }, [])

  useEffect(() => {
    void carregar()
  }, [carregar])

  async function salvarCatalogo(e: FormEvent) {
    e.preventDefault()
    if (!podeBilling) return
    setBusy(true)
    setError(null)
    try {
      const res = await api<{ catalogo: Catalogo }>('/api/v1/plataforma/licenca/catalogo', {
        method: 'PUT',
        body: JSON.stringify({
          valor_mensalidade: mensalidade,
          valor_implantacao: implantacao,
        }),
      })
      setCatalogo(res.catalogo)
      setOkMsg('Catálogo atualizado.')
      await carregar()
    } catch (err) {
      setError(err instanceof Error ? err.message : 'Falha ao salvar catálogo')
    } finally {
      setBusy(false)
    }
  }

  async function addVerba(e: FormEvent) {
    e.preventDefault()
    if (!podeBilling) return
    setBusy(true)
    setError(null)
    try {
      await api('/api/v1/plataforma/licenca/verbas', {
        method: 'POST',
        body: JSON.stringify({
          descricao: verbaDesc,
          valor: verbaValor,
          categoria: verbaCat,
        }),
      })
      setVerbaDesc('')
      setVerbaValor('')
      setOkMsg('Lançamento incluído na prévia da próxima cobrança.')
      await carregar()
    } catch (err) {
      setError(err instanceof Error ? err.message : 'Falha ao adicionar verba')
    } finally {
      setBusy(false)
    }
  }

  async function removerVerba(id: number, label: string) {
    if (!podeBilling) return
    const ok = await pedirConfirmacao({
      titulo: 'Remover lançamento',
      mensagem: `Remover lançamento pendente “${label}”?`,
      tom: 'danger',
    })
    if (!ok) return
    setBusy(true)
    setError(null)
    try {
      await api(`/api/v1/plataforma/licenca/verbas/${id}`, { method: 'DELETE' })
      setOkMsg('Lançamento removido da prévia.')
      await carregar()
    } catch (err) {
      setError(err instanceof Error ? err.message : 'Falha ao remover')
    } finally {
      setBusy(false)
    }
  }

  async function emitir() {
    if (!podeBilling) return
    if (previa?.fatura_aberta) {
      setError(
        `Já existe fatura aberta (${previa.fatura_aberta.codigo}). Quite o pagamento, reemita o Pix ou atualize a fatura com os lançamentos pendentes — não empilhar.`,
      )
      return
    }
    const totalLabel = previa ? `R$ ${money(previa.total)}` : 'total calculado'
    const ok = await pedirConfirmacao({
      titulo: 'Emitir cobrança',
      mensagem:
        `Emitir cobrança oficial (${totalLabel}) — mensalidade` +
        (previa?.inclui_implantacao ? ' + implantação' : '') +
        (previa && previa.verbas_qtde > 0 ? ` + ${previa.verbas_qtde} lançamento(ns)` : '') +
        '?',
    })
    if (!ok) return
    setBusy(true)
    setError(null)
    try {
      await api('/api/v1/plataforma/licenca/faturas', {
        method: 'POST',
        body: JSON.stringify({ incluir_verbas: true }),
      })
      setOkMsg('Fatura emitida com Bolepix Inter.')
      await carregar()
    } catch (err) {
      setError(err instanceof Error ? err.message : 'Falha ao emitir')
    } finally {
      setBusy(false)
    }
  }

  async function recomporFatura(faturaId: number, codigo: string, totalAtual: string) {
    if (!podeBilling) return
    const pendentes = verbas.length
    const somaPendentes = verbas.reduce((acc, v) => acc + Number(v.valor || 0), 0)
    const totalNovo = (Number(totalAtual || 0) + somaPendentes).toFixed(2)
    const ok = await pedirConfirmacao({
      titulo: 'Atualizar fatura',
      mensagem:
        `Atualizar ${codigo} de R$ ${money(totalAtual)} para R$ ${money(totalNovo)}? ` +
        `Inclui ${pendentes} lançamento(ns) pendente(s), cancela o Pix atual e emite nova cobrança com o mesmo vencimento.`,
    })
    if (!ok) return
    setBusy(true)
    setError(null)
    setOkMsg(null)
    try {
      const res = await api<{ fatura: LicencaFatura }>(
        `/api/v1/plataforma/licenca/faturas/${faturaId}/recompor`,
        { method: 'POST' },
      )
      setOkMsg(
        `Fatura ${res.fatura.codigo} atualizada para R$ ${money(res.fatura.total)}. Pix anterior substituído.`,
      )
      await carregar()
    } catch (err) {
      setError(err instanceof Error ? err.message : 'Falha ao atualizar fatura')
    } finally {
      setBusy(false)
    }
  }

  async function reemitirPix(faturaId: number, codigo: string) {
    if (!podeBilling) return
    const ok = await pedirConfirmacao({
      titulo: 'Reemitir Pix',
      mensagem: `Reemitir Pix oficial no Inter para ${codigo}? Substitui o código anterior (ex.: ensaio fake).`,
    })
    if (!ok) return
    setBusy(true)
    setError(null)
    setOkMsg(null)
    try {
      await api(`/api/v1/plataforma/licenca/faturas/${faturaId}/reemitir-pix`, {
        method: 'POST',
      })
      setOkMsg(`Pix oficial reemitido para ${codigo}.`)
      await carregar()
    } catch (err) {
      setError(err instanceof Error ? err.message : 'Falha ao reemitir Pix')
    } finally {
      setBusy(false)
    }
  }

  async function salvarInter(e: FormEvent) {
    e.preventDefault()
    if (!podeInter) return
    setBusy(true)
    setError(null)
    setOkMsg(null)
    try {
      const body: Record<string, unknown> = {
        conta_corrente: conta || null,
        ambiente,
        ativo: true,
      }
      if (clientId.trim()) body.client_id = clientId.trim()
      if (clientSecret.trim()) body.client_secret = clientSecret.trim()
      if (certPem.trim()) body.cert_pem = certPem
      if (keyPem.trim()) body.key_pem = keyPem
      if (webhookSecret.trim()) body.webhook_secret = webhookSecret.trim()
      const res = await api<{ inter: InterStatus }>('/api/v1/plataforma/licenca/inter', {
        method: 'PUT',
        body: JSON.stringify(body),
      })
      setInter(res.inter)
      setClientId('')
      setClientSecret('')
      setWebhookSecret('')
      setCertPem('')
      setKeyPem('')
      setCertNome('')
      setKeyNome('')
      setOkMsg('Credenciais Inter (dono) salvas cifradas.')
    } catch (err) {
      setError(err instanceof Error ? err.message : 'Falha ao salvar Inter')
    } finally {
      setBusy(false)
    }
  }

  async function testarInter() {
    if (!podeInter) return
    setBusy(true)
    setError(null)
    setOkMsg(null)
    try {
      const res = await api<{
        ok: boolean
        teste: { ambiente: string; conta_corrente?: string | null }
      }>('/api/v1/plataforma/licenca/inter/testar', { method: 'POST' })
      setOkMsg(
        `OAuth Inter OK (${res.teste.ambiente}` +
          (res.teste.conta_corrente ? ` · conta ${res.teste.conta_corrente}` : '') +
          '). Pronto para emitir Bolepix.',
      )
    } catch (err) {
      setError(err instanceof Error ? err.message : 'Falha no teste OAuth Inter')
    } finally {
      setBusy(false)
    }
  }

  const temAberta = Boolean(previa?.fatura_aberta)
  const endBenef = beneficiario
    ? [
        [beneficiario.logradouro, beneficiario.numero].filter(Boolean).join(', '),
        beneficiario.complemento,
        [beneficiario.bairro, beneficiario.cidade, beneficiario.uf].filter(Boolean).join(' · '),
        beneficiario.cep
          ? `CEP ${String(beneficiario.cep).replace(/(\d{5})(\d{3})/, '$1-$2')}`
          : null,
      ]
        .filter(Boolean)
        .join(' · ')
    : ''

  return (
    <div className="page plat-lic desk-page desk-scroll">
      <PageHeader
        title="Licença da instalação"
        description="Mensalidade TRIGGER ← LITERP · implantação, nuvem e extras na próxima cobrança (ADR-021)."
      />

      {okMsg ? <p className="ok">{okMsg}</p> : null}
      {error ? <p className="err">{error}</p> : null}

      {podeBilling ? (
        <section className="panel plat-lic-strip" aria-label="Ciclo e prazo">
          <div className="plat-lic-strip-grid">
            <div className="plat-lic-metric">
              <span className="plat-lic-metric-label">
                <IconCycle /> Ciclo
              </span>
              <strong>
                {formatDate(estado?.ciclo_inicio ?? cutoff?.ciclo_inicio)} →{' '}
                {formatDate(estado?.ciclo_fim ?? cutoff?.ciclo_fim)}
              </strong>
            </div>
            <div className="plat-lic-metric">
              <span className="plat-lic-metric-label">Prazo de lançamentos</span>
              <strong>{formatDate(cutoff?.prazo_ate)}</strong>
              <span className="muted tiny">
                {cutoff
                  ? cutoff.dentro_prazo
                    ? `até D-${cutoff.dias} do vencimento do ciclo`
                    : 'prazo passou — ainda entra se emitir agora'
                  : 'definido após 1º login / pagamento'}
              </span>
            </div>
            <div className="plat-lic-metric">
              <span className="plat-lic-metric-label">Próxima competência</span>
              <strong>{previa?.competencia ?? '—'}</strong>
              <span className="muted tiny">vence {formatDate(previa?.vencimento)}</span>
            </div>
            <div className="plat-lic-metric plat-lic-metric--total">
              <span className="plat-lic-metric-label">Prévia</span>
              <strong>R$ {previa ? money(previa.total) : '—'}</strong>
              {temAberta ? (
                <StatusPill status="ABERTA" tone="warn" />
              ) : (
                <span className="muted tiny">pronta para emitir</span>
              )}
            </div>
          </div>
          {cutoff?.aviso ? (
            <p className="licenca-aviso licenca-aviso--compact" role="status">
              Janela de lançamentos (nuvem / extras) próxima do fechamento. Inclua até emitir a
              próxima fatura.
            </p>
          ) : null}
        </section>
      ) : null}

      {podeBilling && previa ? (
        <section className="panel">
          <SectionHead
            icon={<IconBill />}
            title="Próxima cobrança"
            hint={
              temAberta
                ? verbas.length > 0
                  ? `Fatura ${previa.fatura_aberta!.codigo} em aberto (R$ ${money(previa.fatura_aberta!.total)}). Os lançamentos pendentes entram ao atualizar essa fatura — o Pix atual será substituído.`
                  : `Fatura ${previa.fatura_aberta!.codigo} em aberto — quite antes de emitir outra.`
                : 'Mensalidade + implantação (se 1ª) + lançamentos pendentes.'
            }
            action={
              temAberta && verbas.length > 0 && previa.fatura_aberta ? (
                <button
                  type="button"
                  disabled={busy}
                  onClick={() =>
                    void recomporFatura(
                      previa.fatura_aberta!.id,
                      previa.fatura_aberta!.codigo,
                      previa.fatura_aberta!.total,
                    )
                  }
                >
                  {busy ? 'Atualizando…' : 'Atualizar fatura aberta'}
                </button>
              ) : (
                <button
                  type="button"
                  disabled={busy || temAberta}
                  onClick={() => void emitir()}
                >
                  {busy ? 'Emitindo…' : 'Emitir cobrança'}
                </button>
              )
            }
          />
          <table className="itens licenca-itens">
            <thead>
              <tr>
                <th>Discriminação</th>
                <th>Tipo</th>
                <th>Valor</th>
              </tr>
            </thead>
            <tbody>
              {previa.itens.map((i, idx) => (
                <tr key={`${i.tipo}-${idx}`}>
                  <td>{i.descricao}</td>
                  <td className="muted tiny">{i.tipo}</td>
                  <td>R$ {money(i.valor)}</td>
                </tr>
              ))}
            </tbody>
          </table>
          <p className="plat-lic-total">
            Total previsto <strong>R$ {money(previa.total)}</strong>
          </p>
        </section>
      ) : null}

      <div className="plat-lic-two">
        {podeBilling && catalogo ? (
          <section className="panel">
            <SectionHead
              icon={<IconBill />}
              title="Catálogo"
              hint={
                catalogo.implantacao_cobrada
                  ? 'Implantação já cobrada — só mensalidade recorrente.'
                  : 'Implantação entra só na 1ª fatura.'
              }
            />
            <form className="plat-lic-form-inline" onSubmit={salvarCatalogo}>
              <label>
                Mensalidade (R$)
                <input value={mensalidade} onChange={(e) => setMensalidade(e.target.value)} required />
              </label>
              <label>
                Implantação (R$)
                <input
                  value={implantacao}
                  onChange={(e) => setImplantacao(e.target.value)}
                  required
                  disabled={catalogo.implantacao_cobrada}
                />
              </label>
              <button type="submit" disabled={busy}>
                Salvar
              </button>
            </form>
          </section>
        ) : null}

        {podeBilling ? (
          <section className="panel">
            <SectionHead
              icon={<IconBuilding />}
              title="Recebedor TRIGGER"
              hint="Beneficiário fixo do Bolepix (config) — não misturar com Inter de vendas."
            />
            {beneficiario ? (
              <div className="plat-lic-benef">
                <p className="plat-lic-benef-name">
                  <strong>{beneficiario.nome_fantasia || beneficiario.razao_social}</strong>
                </p>
                <p className="muted tiny">{beneficiario.razao_social}</p>
                <p className="muted tiny">CNPJ {beneficiario.cnpj_formatado ?? '—'}</p>
                {endBenef ? <p className="muted tiny">{endBenef}</p> : null}
              </div>
            ) : (
              <p className="muted">Beneficiário não configurado.</p>
            )}
          </section>
        ) : null}
      </div>

      {podeBilling ? (
        <section className="panel">
          <SectionHead
            icon={<IconCloud />}
            title="Lançamentos (próxima cobrança)"
            hint="Nuvem (uso), customização, sustentação e implementações — entram na próxima fatura."
          />
          <form className="plat-lic-form-verba" onSubmit={addVerba}>
            <label>
              Tipo
              <select value={verbaCat} onChange={(e) => setVerbaCat(e.target.value)}>
                {(categorias.length
                  ? categorias
                  : [
                      { id: 'NUVEM', label: 'Nuvem / uso' },
                      { id: 'CUSTOMIZACAO', label: 'Customização' },
                      { id: 'SUSTENTACAO', label: 'Sustentação' },
                      { id: 'IMPLEMENTACAO', label: 'Implementação' },
                      { id: 'OUTROS', label: 'Outros' },
                    ]
                ).map((c) => (
                  <option key={c.id} value={c.id}>
                    {c.label}
                  </option>
                ))}
              </select>
            </label>
            <label className="plat-lic-grow">
              Descrição
              <input
                value={verbaDesc}
                onChange={(e) => setVerbaDesc(e.target.value)}
                placeholder="Ex.: uso AWS dez/2026 · horas extras"
                required
              />
            </label>
            <label>
              Valor (R$)
              <input
                value={verbaValor}
                onChange={(e) => setVerbaValor(e.target.value)}
                placeholder="50.00"
                required
              />
            </label>
            <button type="submit" disabled={busy}>
              Incluir
            </button>
          </form>

          {verbas.length === 0 ? (
            <p className="muted plat-lic-empty">Nenhum lançamento pendente.</p>
          ) : (
            <table className="itens">
              <thead>
                <tr>
                  <th>Tipo</th>
                  <th>Descrição</th>
                  <th>Valor</th>
                  <th></th>
                </tr>
              </thead>
              <tbody>
                {verbas.map((v) => (
                  <tr key={v.id}>
                    <td className="muted tiny">{v.categoria ?? 'OUTROS'}</td>
                    <td>{v.descricao_livre || v.descricao}</td>
                    <td>R$ {money(v.valor)}</td>
                    <td>
                      <button
                        type="button"
                        className="linkish"
                        disabled={busy}
                        onClick={() => void removerVerba(v.id, v.descricao)}
                      >
                        Remover
                      </button>
                    </td>
                  </tr>
                ))}
              </tbody>
            </table>
          )}
        </section>
      ) : null}

      {podeInter ? (
        <section className="panel">
          <SectionHead
            icon={<IconBuilding />}
            title="Inter (mensalidade TRIGGER)"
            hint={`Cofre dono · ${inter?.configurado ? 'credenciais ok' : 'pendente'} · ${inter?.ambiente ?? '—'} · cert ${inter?.tem_cert ? 'ok' : 'ausente'}`}
          />
          <p className="muted tiny">
            Separado do Inter de vendas. Arquivos <code>Inter API_Certificado.crt</code> /{' '}
            <code>Inter API_Chave.key</code>. Segredos em branco mantêm o cofre.
          </p>
          <form className="mfa-stack" onSubmit={salvarInter}>
            <div className="plat-lic-form-inline">
              <label>
                Conta corrente
                <input value={conta} onChange={(e) => setConta(e.target.value)} />
              </label>
              <label>
                Ambiente
                <select value={ambiente} onChange={(e) => setAmbiente(e.target.value)}>
                  <option value="SANDBOX">SANDBOX</option>
                  <option value="PROD">PROD</option>
                </select>
              </label>
            </div>
            <label>
              Client ID {inter?.configurado ? '(deixe em branco para manter)' : ''}
              <input
                value={clientId}
                onChange={(e) => setClientId(e.target.value)}
                placeholder={inter?.configurado ? '••••••••' : 'Client ID do Internet Banking'}
                autoComplete="off"
              />
            </label>
            <label>
              Client Secret {inter?.configurado ? '(deixe em branco para manter)' : ''}
              <input
                type="password"
                value={clientSecret}
                onChange={(e) => setClientSecret(e.target.value)}
                placeholder={inter?.configurado ? '••••••••' : 'Client Secret'}
                autoComplete="new-password"
              />
            </label>
            <div className="plat-lic-form-inline">
              <label>
                Certificado (.crt / .pem)
                {inter?.tem_cert ? ' — já salvo' : ''}
                <input
                  type="file"
                  accept=".crt,.pem,.cer,text/plain"
                  onChange={(e) =>
                    readPemFile(e.target.files?.[0] ?? null, setCertPem, setCertNome)
                  }
                />
                {certNome ? <span className="muted tiny">Selecionado: {certNome}</span> : null}
              </label>
              <label>
                Chave privada (.key)
                {inter?.tem_cert ? ' — já salva' : ''}
                <input
                  type="file"
                  accept=".key,.pem,text/plain"
                  onChange={(e) =>
                    readPemFile(e.target.files?.[0] ?? null, setKeyPem, setKeyNome)
                  }
                />
                {keyNome ? <span className="muted tiny">Selecionado: {keyNome}</span> : null}
              </label>
            </div>
            <label>
              Webhook secret{' '}
              {inter?.tem_webhook_secret
                ? '(já no cofre — deixe em branco para manter)'
                : '(mesmo valor cadastrado no Internet Banking)'}
              <input
                type="password"
                value={webhookSecret}
                onChange={(e) => setWebhookSecret(e.target.value)}
                placeholder={inter?.tem_webhook_secret ? '••••••••' : 'Secret do webhook Inter'}
                autoComplete="new-password"
              />
            </label>
            <details>
              <summary className="muted tiny">Colar PEM manualmente (opcional)</summary>
              <label>
                Certificado PEM
                <textarea
                  rows={3}
                  value={certPem}
                  placeholder={
                    inter?.tem_cert
                      ? 'Já no cofre — cole só para substituir'
                      : '-----BEGIN CERTIFICATE-----'
                  }
                  onChange={(e) => {
                    setCertPem(e.target.value)
                    setCertNome('')
                  }}
                />
              </label>
              <label>
                Chave PEM
                <textarea
                  rows={3}
                  value={keyPem}
                  placeholder={
                    inter?.tem_cert
                      ? 'Já no cofre — cole só para substituir'
                      : '-----BEGIN PRIVATE KEY-----'
                  }
                  onChange={(e) => {
                    setKeyPem(e.target.value)
                    setKeyNome('')
                  }}
                />
              </label>
            </details>
            <div className="fat-actions">
              <button type="submit" disabled={busy}>
                Salvar Inter dono
              </button>
              <button
                type="button"
                className="secondary"
                disabled={busy || !inter?.configurado || !inter?.tem_cert}
                onClick={() => void testarInter()}
              >
                Testar OAuth
              </button>
            </div>
            <p className="muted tiny">
              Status: {inter?.configurado ? 'clientId/secret OK' : 'credenciais pendentes'}
              {' · '}
              {inter?.tem_cert ? 'cert/chave OK' : 'cert/chave pendentes'}
              {' · '}
              {inter?.tem_webhook_secret ? 'webhook secret OK' : 'webhook secret pendente'}
            </p>
          </form>
        </section>
      ) : null}

      <section className="panel">
        <SectionHead
          icon={<IconBill />}
          title="Faturas"
          hint={`Driver: ${cobrancaDriver}${
            cobrancaDriver === 'production' || cobrancaDriver === 'sandbox'
              ? ' · Bolepix oficial Inter (cofre dono)'
              : ' · ensaio local (fake)'
          }`}
        />
        {faturas.length === 0 ? (
          <p className="muted plat-lic-empty">Nenhuma fatura ainda.</p>
        ) : (
          <table className="itens">
            <thead>
              <tr>
                <th>Código</th>
                <th>Vencimento</th>
                <th>Status</th>
                <th>Total</th>
                <th>Itens</th>
                <th></th>
              </tr>
            </thead>
            <tbody>
              {faturas.map((f) => (
                <tr key={f.id}>
                  <td>{f.codigo}</td>
                  <td>{f.vencimento ?? '—'}</td>
                  <td>
                    <StatusPill
                      status={f.status}
                      tone={
                        f.status === 'PAGA' ? 'ok' : f.status === 'ABERTA' ? 'warn' : 'muted'
                      }
                    />
                  </td>
                  <td>R$ {money(f.total)}</td>
                  <td className="muted tiny">
                    {(f.itens ?? []).map((i) => i.descricao).join(' · ') || '—'}
                  </td>
                  <td>
                    {podeBilling && f.status === 'ABERTA' ? (
                      <>
                        {verbas.length > 0 ? (
                          <button
                            type="button"
                            className="linkish"
                            disabled={busy}
                            onClick={() => void recomporFatura(f.id, f.codigo, f.total)}
                          >
                            Atualizar fatura
                          </button>
                        ) : null}
                        {verbas.length > 0 ? ' · ' : null}
                        <button
                          type="button"
                          className="linkish"
                          disabled={busy}
                          onClick={() => void reemitirPix(f.id, f.codigo)}
                        >
                          Reemitir Pix
                        </button>
                      </>
                    ) : null}
                  </td>
                </tr>
              ))}
            </tbody>
          </table>
        )}
      </section>
    </div>
  )
}

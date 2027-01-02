import { useEffect, useState, type ReactNode } from 'react'
import { Link } from 'react-router-dom'
import { PageHeader } from '../components/PageHeader'
import { StatusPill } from '../components/StatusPill'
import { api, can, type Aptidao, type Empresa, type User } from '../lib/api'

type Snapshot = {
  naCaixa: number
  emConferencia: number
  lancadas: number
  clientes: number
  saldos: number
  vendas: number
  vendasRascunho: number
  vendasConfirmadas: number
  vendasFaturadas: number
  fatsEmitiveis: number
  fatsRejeitados: number
  titulosAbertos: number
  hasEntradas: boolean
  hasEstoque: boolean
  hasVendas: boolean
  hasFaturamento: boolean
  hasFinanceiro: boolean
}

const EMPTY_SNAP: Snapshot = {
  naCaixa: 0,
  emConferencia: 0,
  lancadas: 0,
  clientes: 0,
  saldos: 0,
  vendas: 0,
  vendasRascunho: 0,
  vendasConfirmadas: 0,
  vendasFaturadas: 0,
  fatsEmitiveis: 0,
  fatsRejeitados: 0,
  titulosAbertos: 0,
  hasEntradas: false,
  hasEstoque: false,
  hasVendas: false,
  hasFaturamento: false,
  hasFinanceiro: false,
}

/** Labels operacionais — mesmas chaves de EmpresaService::aptidao (dados intactos). */
const EMPRESA_APTIDAO_LABELS: Record<string, string> = {
  cnpj: 'CNPJ válido',
  razao_social: 'Razão social',
  crt: 'CRT (regime)',
  ie: 'Inscrição estadual',
  endereco: 'Endereço + CEP + UF',
  municipio_ibge: 'IBGE município',
  email: 'E-mail',
  telefone: 'Telefone',
  serie_nfe: 'Série NF-e padrão',
  setup_fiscal: 'Setup fiscal',
  certificado_a1: 'Certificado A1',
}

function IconInbox() {
  return (
    <svg viewBox="0 0 24 24" width="16" height="16" aria-hidden>
      <path
        fill="currentColor"
        d="M3 5.75A1.75 1.75 0 0 1 4.75 4h14.5A1.75 1.75 0 0 1 21 5.75v12.5A1.75 1.75 0 0 1 19.25 20H4.75A1.75 1.75 0 0 1 3 18.25V5.75zm1.5.25v5.1l2.35 1.88c.4.32.9.5 1.4.5h7.5c.5 0 1-.18 1.4-.5L19.5 11.1V6H4.5zm0 6.95v5.05h15v-5.05l-2.72 2.18a3.25 3.25 0 0 1-2.03.72H9.25c-.74 0-1.45-.26-2.03-.72L4.5 12.95z"
      />
    </svg>
  )
}

function IconBoxes() {
  return (
    <svg viewBox="0 0 24 24" width="16" height="16" aria-hidden>
      <path
        fill="currentColor"
        d="M12 2.6 3.75 7v10L12 21.4 20.25 17V7L12 2.6zm0 1.8 6.5 3.47L12 11.35 5.5 7.87 12 4.4zM5.25 9.5l6 3.2v6.55l-6-3.2V9.5zm7.5 9.75V12.7l6-3.2v6.55l-6 3.2z"
      />
    </svg>
  )
}

function IconCart() {
  return (
    <svg viewBox="0 0 24 24" width="16" height="16" aria-hidden>
      <path
        fill="currentColor"
        d="M7 4h-.75a.75.75 0 0 0 0 1.5H7l.4 1.6 1.55 7.75A2.25 2.25 0 0 0 11.15 17h6.6a.75.75 0 0 0 0-1.5h-6.6a.75.75 0 0 1-.74-.6l-.22-1.1h7.06a1.75 1.75 0 0 0 1.7-1.35l1.1-4.6A.75.75 0 0 0 19.3 7H9.05L8.6 5.15A1.5 1.5 0 0 0 7.15 4H7zm3.25 15.25a1.25 1.25 0 1 1-2.5 0 1.25 1.25 0 0 1 2.5 0zm7.5 0a1.25 1.25 0 1 1-2.5 0 1.25 1.25 0 0 1 2.5 0z"
      />
    </svg>
  )
}

function IconDoc() {
  return (
    <svg viewBox="0 0 24 24" width="16" height="16" aria-hidden>
      <path
        fill="currentColor"
        d="M7 3.75A1.75 1.75 0 0 1 8.75 2h5.69c.46 0 .9.18 1.23.51l3.82 3.82c.33.33.51.77.51 1.23v12.69A1.75 1.75 0 0 1 18.25 22H8.75A1.75 1.75 0 0 1 7 20.25V3.75zM14 3.5v3.75c0 .41.34.75.75.75H18.5L14 3.5zM9.5 11a.75.75 0 0 0 0 1.5h8a.75.75 0 0 0 0-1.5h-8zm0 3.5a.75.75 0 0 0 0 1.5h8a.75.75 0 0 0 0-1.5h-8zm0 3.5a.75.75 0 0 0 0 1.5h5a.75.75 0 0 0 0-1.5h-5z"
      />
    </svg>
  )
}

function IconArrow() {
  return (
    <svg viewBox="0 0 24 24" width="16" height="16" aria-hidden>
      <path
        fill="currentColor"
        d="M13.22 5.47a.75.75 0 0 1 1.06 0l5.25 5.25a.75.75 0 0 1 0 1.06l-5.25 5.25a.75.75 0 1 1-1.06-1.06l3.97-3.97H4.75a.75.75 0 0 1 0-1.5h12.44l-3.97-3.97a.75.75 0 0 1 0-1.06z"
      />
    </svg>
  )
}

type CycleKey = 'entradas' | 'estoque' | 'vendas' | 'emitir'

function cycleIcon(key: CycleKey): ReactNode {
  switch (key) {
    case 'entradas':
      return <IconInbox />
    case 'estoque':
      return <IconBoxes />
    case 'vendas':
      return <IconCart />
    case 'emitir':
      return <IconDoc />
  }
}

type Props = { user?: User | null }

export function PainelPage({ user }: Props = {}) {
  const [empresa, setEmpresa] = useState<Empresa | null>(null)
  const [aptidao, setAptidao] = useState<Aptidao | null>(null)
  const [snap, setSnap] = useState<Snapshot>(EMPTY_SNAP)
  const [health, setHealth] = useState('…')
  const [error, setError] = useState<string | null>(null)

  useEffect(() => {
    let cancelled = false
    ;(async () => {
      try {
        const r = await api<{
          health?: { status?: string }
          empresa?: Empresa | null
          aptidao?: Aptidao | null
          snap?: {
            na_caixa?: number
            em_conferencia?: number
            lancadas?: number
            clientes?: number
            saldos?: number
            vendas?: number
            vendas_rascunho?: number
            vendas_confirmadas?: number
            vendas_faturadas?: number
            fats_emitiveis?: number
            fats_rejeitados?: number
            titulos_abertos?: number
            has_entradas?: boolean
            has_estoque?: boolean
            has_vendas?: boolean
            has_faturamento?: boolean
            has_financeiro?: boolean
          }
        }>('/api/v1/painel/resumo')

        if (cancelled) return

        setHealth(r.health?.status ?? 'ok')
        setEmpresa(r.empresa ?? null)
        setAptidao(r.aptidao ?? null)
        const s = r.snap ?? {}
        setSnap({
          naCaixa: Number(s.na_caixa ?? 0),
          emConferencia: Number(s.em_conferencia ?? 0),
          lancadas: Number(s.lancadas ?? 0),
          clientes: Number(s.clientes ?? 0),
          saldos: Number(s.saldos ?? 0),
          vendas: Number(s.vendas ?? 0),
          vendasRascunho: Number(s.vendas_rascunho ?? 0),
          vendasConfirmadas: Number(s.vendas_confirmadas ?? 0),
          vendasFaturadas: Number(s.vendas_faturadas ?? 0),
          fatsEmitiveis: Number(s.fats_emitiveis ?? 0),
          fatsRejeitados: Number(s.fats_rejeitados ?? 0),
          titulosAbertos: Number(s.titulos_abertos ?? 0),
          hasEntradas: Boolean(s.has_entradas),
          hasEstoque: Boolean(s.has_estoque),
          hasVendas: Boolean(s.has_vendas),
          hasFaturamento: Boolean(s.has_faturamento),
          hasFinanceiro: Boolean(s.has_financeiro),
        })
      } catch (err) {
        if (!cancelled) setError(err instanceof Error ? err.message : 'Erro')
      }
    })()
    return () => {
      cancelled = true
    }
  }, [])

  const a1Ok = Boolean(aptidao?.itens?.certificado_a1)
  const a1Status = aptidao?.certificado?.status
  const a1Tone =
    a1Ok && a1Status !== 'A_VENCER' ? 'ok' : a1Status === 'A_VENCER' ? 'warn' : 'warn'

  const cards = [
    {
      key: 'entradas' as const,
      step: '1 · Comprar',
      title: 'Receber NF',
      body:
        snap.naCaixa > 0
          ? `${snap.naCaixa} nota(s) esperando conferência.`
          : 'Carregue o XML do fornecedor e confirme para gerar estoque.',
      cta: snap.naCaixa > 0 ? 'Conferir agora' : 'Abrir compras',
      to: '/entradas',
      alert: snap.naCaixa > 0,
      show: can(user, 'entradas.ler') || !user,
    },
    {
      key: 'estoque' as const,
      step: '2 · Guardar',
      title: 'Estoque',
      body:
        snap.saldos > 0
          ? `${snap.saldos} produto(s) com saldo.`
          : 'Ainda vazio — confirme uma NF ou faça entrada manual.',
      cta: 'Ver estoque',
      to: '/estoque',
      alert: false,
      show: can(user, 'estoque.ler') || !user,
    },
    {
      key: 'vendas' as const,
      step: '3 · Vender',
      title: 'Vendas',
      body:
        snap.clientes === 0
          ? 'Cadastre um cliente apto a NF-e.'
          : snap.vendas > 0
            ? `${snap.vendas} venda(s) no histórico.`
            : 'Monte a venda a partir do estoque e fature.',
      cta: snap.clientes === 0 ? 'Cadastrar cliente' : 'Abrir vendas',
      to: snap.clientes === 0 ? '/clientes' : '/vendas',
      alert: snap.clientes === 0,
      show: can(user, 'vendas.ler', 'parceiros.ler') || !user,
    },
    {
      key: 'emitir' as const,
      step: '4 · Emitir',
      title: 'Emitir NF-e',
      body:
        snap.fatsEmitiveis > 0
          ? `${snap.fatsEmitiveis} faturamento(s) prontos para emitir.`
          : 'Após faturar, autorize a NF-e e baixe XML/DANFE.',
      cta: snap.fatsEmitiveis > 0 ? 'Emitir agora' : 'Abrir emissão NF-e',
      to: '/titulos',
      alert: snap.fatsEmitiveis > 0,
      show: can(user, 'faturamento.escrever', 'financeiro.ler') || !user,
    },
  ].filter((c) => c.show)

  const next = cards.find((c) => c.alert) ?? cards[0]

  type Kpi = {
    key: string
    label: string
    value: number
    hint: string
    to: string
    alert?: boolean
    pill?: string
    pillTone?: 'ok' | 'warn' | 'danger' | 'muted' | 'info'
    show: boolean
  }

  const kpis = (
    [
      {
        key: 'caixa',
        label: 'Na caixa',
        value: snap.naCaixa,
        hint:
          snap.emConferencia > 0
            ? `${snap.emConferencia} em conferência · ${snap.lancadas} lançadas`
            : `${snap.lancadas} lançadas`,
        to: '/entradas',
        alert: snap.naCaixa > 0,
        pill: snap.naCaixa > 0 ? 'NA_CAIXA' : undefined,
        show: snap.hasEntradas && (can(user, 'entradas.ler') || !user),
      },
      {
        key: 'estoque',
        label: 'SKUs com saldo',
        value: snap.saldos,
        hint: snap.saldos > 0 ? 'Disponível para venda' : 'Estoque ainda vazio',
        to: '/estoque',
        pill: snap.saldos > 0 ? 'OK' : 'VAZIO',
        pillTone: (snap.saldos > 0 ? 'ok' : 'muted') as Kpi['pillTone'],
        show: snap.hasEstoque && (can(user, 'estoque.ler') || !user),
      },
      {
        key: 'vendas',
        label: 'Vendas abertas',
        value: snap.vendasRascunho + snap.vendasConfirmadas,
        hint: `${snap.vendasRascunho} rascunho · ${snap.vendasConfirmadas} confirmada(s) · ${snap.vendasFaturadas} faturada(s)`,
        to: '/vendas',
        alert: snap.vendasConfirmadas > 0,
        pill: snap.vendasConfirmadas > 0 ? 'CONFIRMADA' : snap.vendasRascunho > 0 ? 'RASCUNHO' : undefined,
        show: snap.hasVendas && (can(user, 'vendas.ler') || !user),
      },
      {
        key: 'emitir',
        label: 'Prontos p/ emitir',
        value: snap.fatsEmitiveis,
        hint:
          snap.fatsRejeitados > 0
            ? `${snap.fatsRejeitados} rejeitado(s) na SEFAZ`
            : 'Confirmados, sem NF autorizada',
        to: '/titulos',
        alert: snap.fatsEmitiveis > 0 || snap.fatsRejeitados > 0,
        pill: snap.fatsRejeitados > 0 ? 'REJEITADO' : snap.fatsEmitiveis > 0 ? 'PLANEJADO' : undefined,
        show: snap.hasFaturamento && (can(user, 'faturamento.escrever', 'financeiro.ler') || !user),
      },
      {
        key: 'titulos',
        label: 'Recebíveis abertos',
        value: snap.titulosAbertos,
        hint:
          snap.titulosAbertos > 0
            ? 'Sem cobrança prévia — aguardam baixa'
            : 'Pré-pagos já liquidados no faturamento',
        to: '/titulos',
        alert: snap.titulosAbertos > 0,
        pill: snap.titulosAbertos > 0 ? 'ABERTO' : 'OK',
        pillTone: (snap.titulosAbertos > 0 ? 'warn' : 'ok') as Kpi['pillTone'],
        show: snap.hasFinanceiro && (can(user, 'financeiro.ler') || !user),
      },
    ] satisfies Kpi[]
  ).filter((k) => k.show)

  return (
    <div className="page page-painel desk-page">
      <PageHeader title="Painel" description="Compra → estoque → venda → NF-e." />

      {error && <p className="err">{error}</p>}

      <div className="page-painel-body">
      <section className="panel hero-panel">
        {next ? (
          <div className="hero-next">
            <span className="hero-next-icon" aria-hidden>
              {cycleIcon(next.key)}
            </span>
            <div className="hero-next-body">
              <p className="hero-next-kicker">Próximo passo · {next.step}</p>
              <h3>{next.title}</h3>
              <p className="hero-next-copy">{next.body}</p>
            </div>
            <Link className="btn btn-with-icon hero-next-cta" to={next.to}>
              <span>{next.cta}</span>
              <IconArrow />
            </Link>
          </div>
        ) : (
          <>
            <h2>Próximo passo</h2>
            <p>Sem permissões de operação neste papel.</p>
          </>
        )}
      </section>

      <section className="panel">
        <h2>Situação agora</h2>

        <div className="sys-strip" aria-label="Status do sistema">
          <span className="sys-strip-item">
            <span className="sys-strip-label">API</span>
            <StatusPill status={health === 'ok' ? 'OK' : health.toUpperCase()} tone={health === 'ok' ? 'ok' : 'danger'} />
          </span>
          <span className="sys-strip-item">
            <span className="sys-strip-label">A1</span>
            <StatusPill
              status={a1Ok ? (a1Status === 'A_VENCER' ? 'A_VENCER' : 'VIGENTE') : 'PENDENTE'}
              tone={a1Tone}
            />
          </span>
          {empresa ? (
            <span className="sys-strip-item sys-strip-empresa" title={empresa.cnpj}>
              <span className="sys-strip-label">Empresa</span>
              <span className="sys-strip-value">{empresa.razao_social}</span>
            </span>
          ) : (
            <span className="sys-strip-item">
              <span className="sys-strip-label">Empresa</span>
              <StatusPill status="PENDENTE" tone="warn" />
            </span>
          )}
        </div>

        {kpis.length > 0 ? (
          <div className="kpi-grid">
            {kpis.map((k) => (
              <Link
                key={k.key}
                to={k.to}
                className="kpi-tile"
                data-alert={k.alert ? 'true' : 'false'}
              >
                <div className="kpi-tile-top">
                  <span className="kpi-label">{k.label}</span>
                  {k.pill ? <StatusPill status={k.pill} tone={k.pillTone} /> : null}
                </div>
                <strong className="kpi-value">{k.value}</strong>
                <span className="kpi-hint">{k.hint}</span>
              </Link>
            ))}
          </div>
        ) : (
          <p className="muted">Sem dados de operação visíveis para este papel.</p>
        )}
      </section>

      <section className="panel">
        <h2>Ciclo do dia</h2>
        <div className="action-grid">
          {cards.map((c) => (
            <Link key={c.to + c.step} to={c.to} className="action-card" data-alert={c.alert ? 'true' : 'false'}>
              <span className="action-card-head">
                <span className="action-card-icon" aria-hidden>
                  {cycleIcon(c.key)}
                </span>
                <span className="step">{c.step}</span>
              </span>
              <h3>{c.title}</h3>
              <p>{c.body}</p>
              <span className="cta">
                {c.cta}
                <IconArrow />
              </span>
            </Link>
          ))}
        </div>
      </section>

      {aptidao && can(user, 'empresa.gerir') && (
        <section className="panel">
          <h2>Empresa pronta?</h2>
          <ul className="checklist checklist-dense">
            {Object.entries(aptidao.itens).map(([key, ok]) => {
              const label = EMPRESA_APTIDAO_LABELS[key] ?? key
              const href = key === 'certificado_a1' ? '/certificado-a1' : '/empresa'
              return (
                <li key={key} data-ok={ok}>
                  <span>{ok ? '✓' : '○'}</span>
                  {ok ? (
                    label
                  ) : (
                    <Link to={href} className="checklist-fix">
                      {label}
                    </Link>
                  )}
                </li>
              )
            })}
          </ul>
          {!a1Ok && (
            <p className="muted" style={{ marginTop: '0.65rem' }}>
              Sem A1 você opera em local. Para SEFAZ, envie o certificado.
            </p>
          )}
        </section>
      )}
      </div>
    </div>
  )
}

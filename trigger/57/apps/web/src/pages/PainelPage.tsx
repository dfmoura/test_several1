import { useEffect, useState } from 'react'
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
        const h = await api<{ status: string }>('/api/v1/health')
        if (!cancelled) setHealth(h.status)

        let emp: Empresa | null = null
        let apt: Aptidao | null = null
        try {
          const e = await api<{ empresa: Empresa | null; aptidao: Aptidao }>('/api/v1/empresa')
          emp = e.empresa
          apt = e.aptidao
        } catch {
          /* */
        }

        const next: Snapshot = { ...EMPTY_SNAP }
        let caixaFromStatus = false

        try {
          const caixa = await api<{
            caixa?: { na_caixa?: number }
          }>('/api/v1/entradas/caixa/status')
          next.naCaixa = Number(caixa.caixa?.na_caixa ?? 0)
          next.hasEntradas = true
          caixaFromStatus = true
        } catch {
          /* fallback na lista de entradas */
        }

        try {
          const ent = await api<{ documentos: Array<{ status: string }> }>('/api/v1/entradas')
          next.hasEntradas = true
          next.emConferencia = ent.documentos.filter((d) => d.status === 'EM_CONFERENCIA').length
          next.lancadas = ent.documentos.filter((d) => d.status === 'LANCADO').length
          if (!caixaFromStatus) {
            next.naCaixa = ent.documentos.filter((d) => d.status === 'NA_CAIXA').length
          }
        } catch {
          /* */
        }

        try {
          const c = await api<{ clientes: unknown[] }>('/api/v1/clientes')
          next.clientes = c.clientes.length
        } catch {
          /* */
        }

        try {
          const s = await api<{ saldos: unknown[] }>('/api/v1/estoque/saldos')
          next.saldos = s.saldos.length
          next.hasEstoque = true
        } catch {
          /* */
        }

        try {
          const v = await api<{ vendas: Array<{ status: string }> }>('/api/v1/vendas')
          next.hasVendas = true
          next.vendas = v.vendas.length
          next.vendasRascunho = v.vendas.filter((x) => x.status === 'RASCUNHO').length
          next.vendasConfirmadas = v.vendas.filter((x) => x.status === 'CONFIRMADA').length
          next.vendasFaturadas = v.vendas.filter((x) => x.status === 'FATURADA').length
        } catch {
          /* */
        }

        try {
          const f = await api<{
            faturamentos: Array<{ status: string; dfs?: { status: string } | null }>
          }>('/api/v1/faturamentos')
          next.hasFaturamento = true
          next.fatsEmitiveis = f.faturamentos.filter(
            (x) => x.status === 'CONFIRMADO' && x.dfs && x.dfs.status !== 'AUTORIZADO',
          ).length
          next.fatsRejeitados = f.faturamentos.filter((x) => x.dfs?.status === 'REJEITADO').length
        } catch {
          /* */
        }

        try {
          const t = await api<{ titulos: Array<{ status: string }> }>('/api/v1/titulos')
          next.hasFinanceiro = true
          next.titulosAbertos = t.titulos.filter((x) => x.status === 'ABERTO').length
        } catch {
          /* */
        }

        if (!cancelled) {
          setEmpresa(emp)
          setAptidao(apt)
          setSnap(next)
        }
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
      step: '4 · Emitir',
      title: 'Emitir NF-e',
      body:
        snap.fatsEmitiveis > 0
          ? `${snap.fatsEmitiveis} faturamento(s) prontos para emitir.`
          : 'Depois de faturar a venda, autorize a NF-e e baixe XML/DANFE.',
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
            : 'Faturamentos confirmados sem NF autorizada',
        to: '/titulos',
        alert: snap.fatsEmitiveis > 0 || snap.fatsRejeitados > 0,
        pill: snap.fatsRejeitados > 0 ? 'REJEITADO' : snap.fatsEmitiveis > 0 ? 'PLANEJADO' : undefined,
        show: snap.hasFaturamento && (can(user, 'faturamento.escrever', 'financeiro.ler') || !user),
      },
      {
        key: 'titulos',
        label: 'Títulos abertos',
        value: snap.titulosAbertos,
        hint: snap.titulosAbertos > 0 ? 'Aguardando baixa' : 'Nenhum título em aberto',
        to: '/titulos',
        alert: snap.titulosAbertos > 0,
        pill: snap.titulosAbertos > 0 ? 'ABERTO' : undefined,
        show: snap.hasFinanceiro && (can(user, 'financeiro.ler') || !user),
      },
    ] satisfies Kpi[]
  ).filter((k) => k.show)

  return (
    <div className="page">
      <PageHeader
        title="Painel"
        description="ERP lite de compra e revenda: receber NF → estoque → vender → emitir NF-e."
      />

      {error && <p className="err">{error}</p>}

      <section className="panel hero-panel">
        <h2>Próximo passo</h2>
        <div className="stack-line" style={{ color: '#d7eee2' }}>
          <span>
            API <strong data-ok={health === 'ok'}>{health}</strong>
          </span>
          {empresa && <span>{empresa.razao_social}</span>}
          {a1Ok ? <span>A1 ok</span> : <span>A1 pendente</span>}
        </div>
        {next ? (
          <>
            <h3 style={{ margin: '0 0 0.35rem', fontFamily: 'var(--display)', fontSize: '1.6rem' }}>
              {next.title}
            </h3>
            <p style={{ margin: 0 }}>{next.body}</p>
            <Link className="btn" to={next.to}>
              {next.cta}
            </Link>
          </>
        ) : (
          <p>Sem permissões de operação neste papel.</p>
        )}
      </section>

      <section className="panel">
        <h2>Situação agora</h2>
        <p className="muted" style={{ marginTop: 0 }}>
          Resumo operacional do ciclo — clique para abrir a fila.
        </p>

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
              <span className="step">{c.step}</span>
              <h3>{c.title}</h3>
              <p>{c.body}</p>
              <span className="cta">{c.cta} →</span>
            </Link>
          ))}
        </div>
      </section>

      {aptidao && can(user, 'empresa.gerir') && (
        <section className="panel">
          <h2>Empresa pronta?</h2>
          <ul className="checklist">
            {Object.entries(aptidao.itens).map(([key, ok]) => (
              <li key={key} data-ok={ok}>
                <span>{ok ? '✓' : '○'}</span> {key}
              </li>
            ))}
          </ul>
          {!a1Ok && (
            <p className="muted" style={{ marginTop: '0.75rem' }}>
              Sem A1 você já opera compra/venda em local. Para SEFAZ homolog, envie o certificado.
            </p>
          )}
        </section>
      )}
    </div>
  )
}

import { Link, NavLink, Outlet, useLocation } from 'react-router-dom'
import { can, type User } from '../lib/api'
import { BRAND } from '../lib/brand'
import { BrandBar } from './BrandBar'
import { TriggerByline } from './TriggerAttribution'

type LicencaSnap = {
  status?: string
  dias_restantes?: number | null
  mensagem?: string | null
  fatura?: {
    codigo?: string
    total?: string
    vencimento?: string | null
  } | null
}

type Props = {
  user: User
  onLogout: () => void
  licenca?: LicencaSnap | null
}

type NavItem = { to: string; label: string; hint?: string; end?: boolean; perms?: string[] }
type NavGroup = { label: string; items: NavItem[] }

/** Menu lite — só o ciclo compra/revenda (padrão de rótulos do 43, sem módulos de gráfica). */
const NAV: NavGroup[] = [
  {
    label: 'Operar',
    items: [
      { to: '/', label: 'Painel', end: true, hint: 'O que fazer agora' },
      {
        to: '/faturamento',
        label: 'Faturamento',
        hint: 'Valores e mercadoria no tempo',
        perms: ['faturamento.escrever', 'financeiro.ler', 'vendas.ler'],
      },
      {
        to: '/entradas',
        label: 'Receber NF',
        hint: 'XML de compra → estoque',
        perms: ['entradas.ler'],
      },
      {
        to: '/nfse',
        label: 'Receber NFS-e',
        hint: 'XML de serviço → contas a pagar',
        perms: ['entradas.ler', 'financeiro.ler'],
      },
      {
        to: '/financeiro',
        label: 'Financeiro',
        hint: 'Receber, pagar, bancos e resultado',
        perms: ['financeiro.ler'],
      },
      {
        to: '/estoque',
        label: 'Estoque',
        hint: 'Saldos, NF e ajuste manual',
        perms: ['estoque.ler'],
      },
      { to: '/vendas', label: 'Vendas', hint: 'Vender do estoque', perms: ['vendas.ler'] },
      {
        to: '/titulos',
        label: 'Emitir NF',
        hint: 'Faturar e emitir NF-e',
        perms: ['financeiro.ler', 'faturamento.escrever'],
      },
    ],
  },
  {
    label: 'Cadastros',
    items: [
      { to: '/clientes', label: 'Clientes', hint: 'Destinatário NF-e', perms: ['parceiros.ler'] },
      {
        to: '/fornecedores',
        label: 'Fornecedores',
        hint: 'Ficha + origem XML',
        perms: ['parceiros.ler'],
      },
      {
        to: '/produtos',
        label: 'Produtos',
        hint: 'SKU fiscal e estoque',
        perms: ['produtos.ler'],
      },
      { to: '/empresa', label: 'Empresa', perms: ['empresa.gerir'] },
      {
        to: '/certificado-a1',
        label: 'Certificado A1',
        perms: ['a1.gerir', 'empresa.gerir'],
      },
      {
        to: '/integracoes',
        label: 'Integrações',
        hint: 'SuperFrete · API Cobrança',
        perms: ['empresa.gerir'],
      },
    ],
  },
  {
    label: 'Sistema',
    items: [
      {
        to: '/licenca',
        label: 'Mensalidade',
        hint: 'Cobrança de uso do sistema (TRIGGER)',
      },
      { to: '/seguranca', label: 'Segurança', hint: 'Authenticator (MFA)' },
      { to: '/auditoria', label: 'Auditoria', perms: ['auditoria.ler'] },
      {
        to: '/backlog',
        label: 'Backlog',
        hint: 'Demandas, conclusão e tempo',
        perms: ['backlog.ler'],
      },
      {
        to: '/plataforma/licenca',
        label: 'Licença (dono)',
        hint: 'Mensalidade · Inter TRIGGER',
        perms: ['plataforma.operar'],
      },
    ],
  },
]

function IconVerCobranca() {
  return (
    <svg viewBox="0 0 24 24" width="16" height="16" aria-hidden>
      <rect x="2" y="5" width="20" height="14" rx="2" fill="none" stroke="currentColor" strokeWidth="1.75" />
      <path d="M2 10h20" fill="none" stroke="currentColor" strokeWidth="1.75" />
      <path d="M6 15h2" fill="none" stroke="currentColor" strokeWidth="1.75" />
      <circle cx="17" cy="15" r="1.5" fill="currentColor" />
    </svg>
  )
}

function formatVencCurto(iso?: string | null): string {
  if (!iso) return ''
  const m = /^(\d{4})-(\d{2})-(\d{2})/.exec(iso)
  return m ? `${m[3]}/${m[2]}` : iso
}

export function Shell({ user, onLogout, licenca }: Props) {
  const location = useLocation()
  const temAviso = licenca?.status === 'aviso'
  const naMensalidade = location.pathname === '/licenca'
  const fatura = licenca?.fatura
  const metaParts: string[] = []
  if (fatura?.codigo) metaParts.push(fatura.codigo)
  if (fatura?.vencimento) metaParts.push(`vence ${formatVencCurto(fatura.vencimento)}`)
  if (fatura?.total) {
    metaParts.push(
      `R$ ${Number(fatura.total).toLocaleString('pt-BR', { minimumFractionDigits: 2 })}`,
    )
  }
  const meta = metaParts.join(' · ')
  const title =
    meta !== ''
      ? `Cobrança pendente · ${meta}`
      : (licenca?.mensagem ?? 'Cobrança de uso pendente')

  return (
    <div className="app-shell">
      <aside className="side no-print">
        <div className="brand-block">
          <Link to="/" className="brand-link">
            {BRAND.product.name}
          </Link>
          <p className="brand-tag">{BRAND.product.tagline}</p>
          <TriggerByline className="brand-byline" />
        </div>

        <nav className="side-nav">
          {NAV.map((group) => {
            const items = group.items.filter((item) => {
              if (item.to === '/licenca' && user.is_plataforma) return false
              return !item.perms || can(user, ...item.perms)
            })
            if (items.length === 0) return null
            return (
              <div key={group.label} className="nav-group">
                <p className="nav-group-label">{group.label}</p>
                {items.map((item) => (
                  <NavLink
                    key={item.to}
                    to={item.to}
                    end={item.end}
                    title={item.hint}
                    className={({ isActive }) => (isActive ? 'nav-link active' : 'nav-link')}
                  >
                    <span>{item.label}</span>
                  </NavLink>
                ))}
              </div>
            )
          })}
        </nav>

        <div className="side-foot">
          <BrandBar />
          <div className="side-foot-user">
            <span className="user">{user.name}</span>
            <span className="muted tiny">{user.role_nome ?? user.role ?? 'sem papel'}</span>
            <button type="button" className="linkish" onClick={onLogout}>
              Sair
            </button>
          </div>
        </div>
      </aside>
      <main className="main">
        {temAviso && !naMensalidade ? (
          <div className="licenca-aviso licenca-aviso--compact no-print" role="status">
            <p className="licenca-aviso-line" title={licenca?.mensagem ?? title}>
              <strong>Cobrança pendente</strong>
              {meta ? <span className="licenca-aviso-meta-inline"> · {meta}</span> : null}
            </p>
            <Link
              to="/licenca"
              className="nf-icon-btn is-primary licenca-aviso-icon"
              title="Ver cobrança"
              aria-label="Ver cobrança"
            >
              <IconVerCobranca />
            </Link>
          </div>
        ) : null}
        <Outlet />
      </main>
    </div>
  )
}

import { Link, NavLink, Outlet } from 'react-router-dom'
import { can, type User } from '../lib/api'
import { BRAND } from '../lib/brand'
import { BrandBar } from './BrandBar'
import { TriggerByline } from './TriggerAttribution'

type LicencaSnap = {
  status?: string
  dias_restantes?: number | null
  mensagem?: string | null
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
        to: '/entradas',
        label: 'Receber NF',
        hint: 'XML de compra → estoque',
        perms: ['entradas.ler'],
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
      { to: '/seguranca', label: 'Segurança', hint: 'Authenticator (MFA)' },
      { to: '/auditoria', label: 'Auditoria', perms: ['auditoria.ler'] },
      {
        to: '/plataforma/licenca',
        label: 'Licença (dono)',
        hint: 'Mensalidade · Inter TRIGGER',
        perms: ['plataforma.operar'],
      },
    ],
  },
]

export function Shell({ user, onLogout, licenca }: Props) {
  const aviso =
    licenca?.status === 'aviso' && licenca.mensagem
      ? licenca.mensagem
      : null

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
            const items = group.items.filter((item) => !item.perms || can(user, ...item.perms))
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
        {aviso ? (
          <div className="licenca-aviso no-print" role="status">
            {aviso}
          </div>
        ) : null}
        <Outlet />
      </main>
    </div>
  )
}

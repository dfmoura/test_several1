import { Link, NavLink, Outlet } from 'react-router-dom'
import { can, type User } from '../lib/api'

type Props = {
  user: User
  onLogout: () => void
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
    ],
  },
  {
    label: 'Sistema',
    items: [{ to: '/auditoria', label: 'Auditoria', perms: ['auditoria.ler'] }],
  },
]

export function Shell({ user, onLogout }: Props) {
  return (
    <div className="app-shell">
      <aside className="side no-print">
        <div className="brand-block">
          <Link to="/" className="brand-link">
            LITERP
          </Link>
          <p className="brand-tag">Compra · estoque · venda · NF-e</p>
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
                    {item.hint ? <small>{item.hint}</small> : null}
                  </NavLink>
                ))}
              </div>
            )
          })}
        </nav>

        <div className="side-foot">
          <span className="user">{user.name}</span>
          <span className="muted tiny">{user.role_nome ?? user.role ?? 'sem papel'}</span>
          <button type="button" className="linkish" onClick={onLogout}>
            Sair
          </button>
        </div>
      </aside>
      <main className="main">
        <Outlet />
      </main>
    </div>
  )
}

import { NavLink, useLocation } from 'react-router-dom';
import { useAuth } from '../lib/auth';
import { resolveListHref } from '../lib/listView';

const ITEMS = [
  {
    to: '/estoque',
    label: 'Saldos',
    match: (pathname: string) => pathname === '/estoque' || pathname.startsWith('/estoque/extrato'),
  },
  {
    to: '/estoque/mapa',
    label: 'Mapa',
    match: (pathname: string) => pathname.startsWith('/estoque/mapa'),
  },
  {
    to: '/estoque/guardar',
    label: 'Guardar',
    match: (pathname: string) => pathname.startsWith('/estoque/guardar'),
  },
  {
    to: '/estoque/retiradas',
    label: 'A buscar',
    match: (pathname: string) => pathname.startsWith('/estoque/retiradas'),
  },
  {
    to: '/estoque/separacoes',
    label: 'A separar',
    match: (pathname: string) => pathname.startsWith('/estoque/separacoes'),
  },
  {
    to: '/estoque/inventarios',
    label: 'Inventários',
    match: (pathname: string) => pathname.startsWith('/estoque/inventarios'),
  },
  {
    to: '/estoque/ajustes',
    label: 'Ajustes',
    match: (pathname: string) => pathname.startsWith('/estoque/ajustes'),
  },
] as const;

/** Navegação do módulo — Saldos · Mapa · Guardar · A buscar · A separar · Inventários · Ajustes. */
export function EstoqueModuleNav() {
  const { pathname } = useLocation();
  const { empresaId } = useAuth();

  return (
    <nav className="tabs estoque-module-nav" aria-label="Áreas de estoque">
      {ITEMS.map((item) => (
        <NavLink
          key={item.to}
          to={resolveListHref(item.to, empresaId)}
          className={`tab${item.match(pathname) ? ' active' : ''}`}
        >
          {item.label}
        </NavLink>
      ))}
    </nav>
  );
}

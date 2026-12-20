import type { ReactNode } from 'react';
import { Link } from 'react-router-dom';
import { useAuth } from '../lib/auth';
import { resolveListHref } from '../lib/listView';

type ListHomeLinkProps = {
  to: string;
  className?: string;
  title?: string;
  children: ReactNode;
};

/** Atalho para a casa da lista: reabre o último recorte daquela tela nesta EMP. */
export function ListHomeLink({ to, className, title, children }: ListHomeLinkProps) {
  const { empresaId } = useAuth();
  return (
    <Link to={resolveListHref(to, empresaId)} className={className} title={title}>
      {children}
    </Link>
  );
}

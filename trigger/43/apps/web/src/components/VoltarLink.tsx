import { Link, useLocation } from 'react-router-dom';
import { useAuth } from '../lib/auth';
import { resolveListHref } from '../lib/listView';
import { resolveVoltar } from '../lib/navReturn';

type VoltarLinkProps = {
  /** Casa canônica do módulo quando não há provenance. */
  fallback: string;
  fallbackLabel?: string;
  className?: string;
};

/**
 * Botão Voltar semântico: lê returnTo do location.state se válido;
 * senão reabre o último recorte da lista nesta EMP; senão cai no fallback.
 * Visual idêntico ao Link btn-secondary existente.
 */
export function VoltarLink({
  fallback,
  fallbackLabel = 'Voltar',
  className = 'btn btn-secondary',
}: VoltarLinkProps) {
  const location = useLocation();
  const { empresaId } = useAuth();
  const { to, label } = resolveVoltar(
    fallback,
    location.state,
    fallbackLabel,
    resolveListHref(fallback, empresaId),
  );

  return (
    <Link to={to} className={className}>
      {label}
    </Link>
  );
}

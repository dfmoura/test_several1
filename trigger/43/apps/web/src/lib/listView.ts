/**
 * Último estágio da lista por EMP — o menu e o Voltar reabrem o mesmo recorte.
 * A URL continua sendo a fonte da verdade enquanto a lista está aberta.
 * sessionStorage só lembra path+query internos; F5 no detalhe ainda volta ao recorte.
 */

export const LIST_VIEW_ROOTS = [
  '/ordens-producao/a-fechar',
  '/compras/nfe-destinadas',
  '/compras/nfe-recebidas',
  '/compras/nfse-tomadas',
  '/compras/nfse-vinculadas',
  '/compras/ordens',
  '/compras/reposicao',
  '/estoque/inventarios',
  '/estoque/ajustes',
  '/estoque/retiradas',
  '/estoque/separacoes',
  '/estoque/guardar',
  '/estoque/mapa',
  '/financeiro/contas-a-pagar',
  '/financeiro/contas-a-receber',
  '/orcamento-catalogo',
  '/naturezas-gerenciais',
  '/condicoes-pagamento',
  '/mapa-facas',
  '/faturamentos',
  '/orcamentos',
  '/pedidos',
  '/ordens-producao',
  '/expedicao',
  '/parceiros',
  '/produtos',
  '/patrimonio',
  '/departamentos',
  '/feriados',
  '/empresas',
  '/usuarios',
  '/backlog',
  '/estoque',
  '/plataforma/contas',
] as const;

const STORAGE_PREFIX = 'flexorc.listview';
const SCROLL_PREFIX = 'flexorc.scroll';

function storageKey(prefix: string, empresaId: number | null, path: string): string {
  return `${prefix}.${empresaId ?? 0}.${path}`;
}

function canUseSession(): boolean {
  return typeof sessionStorage !== 'undefined';
}

/** Lista cuja URL deve ser lembrada — só o path canônico, nunca o detalhe. */
export function listViewRoot(pathname: string): string | null {
  return (LIST_VIEW_ROOTS as readonly string[]).includes(pathname) ? pathname : null;
}

function splitHref(href: string): { path: string; search: string } {
  const bare = href.split('#', 1)[0] ?? href;
  const q = bare.indexOf('?');
  if (q < 0) return { path: bare, search: '' };
  return { path: bare.slice(0, q), search: bare.slice(q) };
}

function isSafeInternalHref(href: string): boolean {
  if (!href.startsWith('/') || href.startsWith('//')) return false;
  if (/^[a-zA-Z][a-zA-Z0-9+.-]*:/.test(href)) return false;
  return true;
}

export function rememberListView(
  empresaId: number | null,
  pathname: string,
  search: string,
): void {
  const root = listViewRoot(pathname);
  if (!root || !canUseSession()) return;
  const href = `${root}${search.startsWith('?') || search === '' ? search : `?${search}`}`;
  if (!isSafeInternalHref(href)) return;
  try {
    sessionStorage.setItem(storageKey(STORAGE_PREFIX, empresaId, root), href);
  } catch {
    /* quota / private mode */
  }
}

export function rememberedListHref(
  empresaId: number | null,
  root: string,
): string | null {
  if (!canUseSession()) return null;
  try {
    const raw = sessionStorage.getItem(storageKey(STORAGE_PREFIX, empresaId, root));
    if (!raw || !isSafeInternalHref(raw)) return null;
    const { path } = splitHref(raw);
    return path === root ? raw : null;
  } catch {
    return null;
  }
}

/**
 * Destino de menu / Voltar canônico.
 * Query explícita no fallback permanece (ex.: orçamentos cancelados).
 * Sem query, reabre o último recorte daquela lista nesta EMP.
 */
export function resolveListHref(canonical: string, empresaId: number | null): string {
  if (!isSafeInternalHref(canonical)) return canonical;
  const { path, search } = splitHref(canonical);
  if (search) return canonical;
  const root = listViewRoot(path);
  if (!root) return canonical;
  return rememberedListHref(empresaId, root) ?? canonical;
}

export function rememberScroll(
  empresaId: number | null,
  pathname: string,
  search: string,
  y: number,
): void {
  if (!canUseSession()) return;
  const href = `${pathname}${search}`;
  try {
    sessionStorage.setItem(
      storageKey(SCROLL_PREFIX, empresaId, href),
      String(Math.max(0, Math.round(y))),
    );
  } catch {
    /* ignore */
  }
}

export function rememberedScroll(
  empresaId: number | null,
  pathname: string,
  search: string,
): number | null {
  if (!canUseSession()) return null;
  try {
    const raw = sessionStorage.getItem(storageKey(SCROLL_PREFIX, empresaId, `${pathname}${search}`));
    if (raw == null) return null;
    const y = Number(raw);
    return Number.isFinite(y) && y > 0 ? y : null;
  } catch {
    return null;
  }
}

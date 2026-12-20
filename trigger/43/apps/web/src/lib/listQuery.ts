/**
 * Recorte de listagem na query string — fonte da verdade para voltar ao mesmo estágio.
 * A API continua recebendo os mesmos filtros; só a tela passa a endereçá-los.
 */

import type { PeriodoRange } from './periodo';
import type { SortDir, SortSpec } from './useTableSort';

const ISO_DATE = /^\d{4}-\d{2}-\d{2}$/;

export function readQuery(params: URLSearchParams, key: string): string {
  return (params.get(key) ?? '').trim();
}

export function isIsoDate(value: string): boolean {
  return ISO_DATE.test(value);
}

export function readDateQuery(params: URLSearchParams, key: string): string {
  const value = readQuery(params, key);
  return isIsoDate(value) ? value : '';
}

/** Aplica patch: valor vazio/nulo remove a chave. Preserva as demais. */
export function patchSearchParams(
  prev: URLSearchParams,
  patch: Record<string, string | null | undefined>,
): URLSearchParams {
  const next = new URLSearchParams(prev);
  for (const [key, value] of Object.entries(patch)) {
    const trimmed = value?.trim() ?? '';
    if (!trimmed) next.delete(key);
    else next.set(key, trimmed);
  }
  return next;
}

/**
 * Período da lista.
 * Sem `de`/`ate`/`periodo`: usa o default da tela (mês/ano) ou vazio.
 * `periodo=tudo` = o operador limpou o intervalo.
 */
export function resolvePeriodFromUrl(
  params: URLSearchParams,
  fallback?: PeriodoRange,
): PeriodoRange {
  if (readQuery(params, 'periodo') === 'tudo') {
    return { de: '', ate: '' };
  }
  const de = readDateQuery(params, 'de');
  const ate = readDateQuery(params, 'ate');
  if (de || ate) return { de, ate };
  return fallback ?? { de: '', ate: '' };
}

/** Patch para gravar o período aplicado. `tudoSentinel` nas telas com default de mês/ano. */
export function periodPatch(
  next: PeriodoRange,
  tudoSentinel = false,
): Record<string, string | null> {
  const de = next.de.trim();
  const ate = next.ate.trim();
  if (!de && !ate) {
    return tudoSentinel
      ? { de: null, ate: null, periodo: 'tudo' }
      : { de: null, ate: null, periodo: null };
  }
  return {
    de: de || null,
    ate: ate || null,
    periodo: null,
  };
}

export function parseSortParam(
  raw: string | null,
  allowedKeys: readonly string[],
): SortSpec[] | null {
  if (!raw?.trim()) return null;
  const allowed = new Set(allowedKeys);
  const sorts: SortSpec[] = [];
  for (const part of raw.split(',')) {
    const [keyRaw, dirRaw] = part.split(':');
    const key = keyRaw?.trim() ?? '';
    const dir = (dirRaw?.trim() ?? 'asc') as SortDir;
    if (!key || !allowed.has(key)) continue;
    if (dir !== 'asc' && dir !== 'desc') continue;
    if (sorts.some((s) => s.key === key)) continue;
    sorts.push({ key, dir });
  }
  return sorts.length ? sorts : null;
}

export function serializeSortParam(sorts: readonly SortSpec[]): string | null {
  if (!sorts.length) return null;
  return sorts.map((s) => `${s.key}:${s.dir}`).join(',');
}

export function hrefWithSearch(pathname: string, params: URLSearchParams): string {
  const qs = params.toString();
  return qs ? `${pathname}?${qs}` : pathname;
}

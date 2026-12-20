import { useCallback, useRef } from 'react';
import { useSearchParams } from 'react-router-dom';

/**
 * Aba de cadastro na query (`tab=`).
 * Default some da URL; aliases cobrem deep links antigos (`tab=a1`).
 * Demais chaves da query (`from`, `emp`, …) permanecem.
 */
export function useSearchTab<T extends string>(
  parse: (raw: string | null) => T,
  toSlug: (tab: T) => string | null,
): [T, (next: T) => void] {
  const [params, setParams] = useSearchParams();
  const toSlugRef = useRef(toSlug);
  toSlugRef.current = toSlug;
  const tab = parse(params.get('tab'));

  const setTab = useCallback(
    (next: T) => {
      setParams(
        (prev) => {
          const p = new URLSearchParams(prev);
          const slug = toSlugRef.current(next);
          if (!slug) p.delete('tab');
          else p.set('tab', slug);
          return p;
        },
        { replace: true },
      );
    },
    [setParams],
  );

  return [tab, setTab];
}

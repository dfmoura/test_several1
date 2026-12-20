import { useCallback, useEffect, useState } from 'react';
import { useSearchParams } from 'react-router-dom';
import { patchSearchParams } from './listQuery';

/** Lê/escreve o recorte da lista na URL, sem empilhar histórico a cada filtro. */
export function useListSearchParams() {
  const [params, setParams] = useSearchParams();

  const patch = useCallback(
    (next: Record<string, string | null | undefined>) => {
      setParams((prev) => patchSearchParams(prev, next), { replace: true });
    },
    [setParams],
  );

  return { params, patch, setParams };
}

/** Rascunho do campo Buscar — a URL só muda no submit/aplicar. */
export function useDraftFromApplied(applied: string) {
  const [draft, setDraft] = useState(applied);
  useEffect(() => {
    setDraft(applied);
  }, [applied]);
  return [draft, setDraft] as const;
}

import { useEffect, useRef } from 'react';
import { useLocation } from 'react-router-dom';
import { useAuth } from '../lib/auth';
import {
  rememberListView,
  rememberScroll,
  rememberedScroll,
} from '../lib/listView';

const RESTORE_FRAMES = 24;

function restoreScroll(y: number): void {
  let frames = 0;
  const tick = () => {
    const max = Math.max(0, document.documentElement.scrollHeight - window.innerHeight);
    window.scrollTo(0, Math.min(y, max));
    frames += 1;
    if (frames < RESTORE_FRAMES && max < y) {
      window.requestAnimationFrame(tick);
    }
  };
  window.requestAnimationFrame(tick);
}

/** Grava o recorte da lista e devolve o scroll ao voltar à mesma URL nesta EMP. */
export function ListViewSession() {
  const location = useLocation();
  const { empresaId } = useAuth();
  const prevRef = useRef({ pathname: location.pathname, search: location.search, empresaId });
  const scrollRef = useRef(0);
  const hydratedRef = useRef(false);

  useEffect(() => {
    rememberListView(empresaId, location.pathname, location.search);
  }, [empresaId, location.pathname, location.search]);

  useEffect(() => {
    const onScroll = () => {
      scrollRef.current = window.scrollY;
    };
    window.addEventListener('scroll', onScroll, { passive: true });
    return () => window.removeEventListener('scroll', onScroll);
  }, []);

  useEffect(() => {
    const persist = () => {
      rememberScroll(empresaId, location.pathname, location.search, window.scrollY);
    };
    window.addEventListener('pagehide', persist);
    return () => window.removeEventListener('pagehide', persist);
  }, [empresaId, location.pathname, location.search]);

  useEffect(() => {
    const prev = prevRef.current;
    rememberScroll(prev.empresaId, prev.pathname, prev.search, scrollRef.current);

    prevRef.current = {
      pathname: location.pathname,
      search: location.search,
      empresaId,
    };

    const firstPaint = !hydratedRef.current;
    hydratedRef.current = true;
    const pathChanged = prev.pathname !== location.pathname || prev.empresaId !== empresaId;
    if (!firstPaint && !pathChanged) {
      scrollRef.current = window.scrollY;
      return;
    }

    const y = rememberedScroll(empresaId, location.pathname, location.search);
    scrollRef.current = y ?? 0;
    if (y != null) restoreScroll(y);
    else if (!firstPaint) window.scrollTo(0, 0);
  }, [empresaId, location.pathname, location.search]);

  return null;
}

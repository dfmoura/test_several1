import {
  useCallback,
  useEffect,
  useId,
  useLayoutEffect,
  useRef,
  useState,
  type CSSProperties,
  type ReactNode,
} from 'react';
import { createPortal } from 'react-dom';
import { IconHelp } from './NavIcons';

type Props = {
  /** Acessível: o que o ícone abre (não o corpo do texto). */
  label: string;
  children: ReactNode;
};

const PANEL_W = 320;
const GAP = 6;

function measurePanel(btn: HTMLElement): CSSProperties {
  const r = btn.getBoundingClientRect();
  const width = Math.min(PANEL_W, Math.max(window.innerWidth - 16, 200));
  let left = r.left;
  if (left + width > window.innerWidth - 8) {
    left = Math.max(8, r.right - width);
  }
  if (left < 8) left = 8;
  const spaceBelow = window.innerHeight - r.bottom - GAP;
  const openUp = spaceBelow < 140 && r.top > spaceBelow;
  return {
    position: 'fixed',
    left,
    width,
    zIndex: 1300,
    ...(openUp
      ? { top: 'auto', bottom: window.innerHeight - r.top + GAP }
      : { top: r.bottom + GAP, bottom: 'auto' }),
  };
}

/**
 * Ajuda de campo: ícone ? discreto, conteúdo só ao clicar.
 * Portal + posição fixed — não corta em tabela/scroll (mesmo padrão do combobox).
 */
export function FormHelp({ label, children }: Props) {
  const panelId = useId();
  const rootRef = useRef<HTMLSpanElement>(null);
  const btnRef = useRef<HTMLButtonElement>(null);
  const panelRef = useRef<HTMLDivElement>(null);
  const [open, setOpen] = useState(false);
  const [style, setStyle] = useState<CSSProperties | null>(null);

  const updatePos = useCallback(() => {
    const el = btnRef.current;
    if (!el) return;
    setStyle(measurePanel(el));
  }, []);

  useLayoutEffect(() => {
    if (!open) {
      setStyle(null);
      return;
    }
    updatePos();
  }, [open, updatePos]);

  useEffect(() => {
    if (!open) return;
    const onReposition = () => updatePos();
    window.addEventListener('resize', onReposition);
    window.addEventListener('scroll', onReposition, true);
    return () => {
      window.removeEventListener('resize', onReposition);
      window.removeEventListener('scroll', onReposition, true);
    };
  }, [open, updatePos]);

  useEffect(() => {
    if (!open) return;
    const onPointerDown = (e: MouseEvent | TouchEvent) => {
      const t = e.target as Node | null;
      if (!t) return;
      if (rootRef.current?.contains(t)) return;
      if (panelRef.current?.contains(t)) return;
      setOpen(false);
    };
    const onKey = (e: KeyboardEvent) => {
      if (e.key === 'Escape') {
        e.stopPropagation();
        setOpen(false);
        btnRef.current?.focus();
      }
    };
    document.addEventListener('mousedown', onPointerDown);
    document.addEventListener('touchstart', onPointerDown);
    document.addEventListener('keydown', onKey);
    return () => {
      document.removeEventListener('mousedown', onPointerDown);
      document.removeEventListener('touchstart', onPointerDown);
      document.removeEventListener('keydown', onKey);
    };
  }, [open]);

  const panel =
    open && style ? (
      <div
        ref={panelRef}
        id={panelId}
        role="region"
        aria-label={label}
        className="form-help__panel"
        style={style}
      >
        {children}
      </div>
    ) : null;

  return (
    <span className="form-help" ref={rootRef}>
      <button
        ref={btnRef}
        type="button"
        className={`btn-icon form-help__btn${open ? ' is-open' : ''}`}
        aria-label={label}
        aria-expanded={open}
        aria-controls={open ? panelId : undefined}
        aria-haspopup="true"
        onClick={() => setOpen((v) => !v)}
      >
        <IconHelp />
      </button>
      {panel && typeof document !== 'undefined' ? createPortal(panel, document.body) : null}
    </span>
  );
}

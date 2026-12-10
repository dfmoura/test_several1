import {
  useCallback,
  useEffect,
  useId,
  useRef,
  useState,
  type InputHTMLAttributes,
  type KeyboardEvent,
} from 'react';
import { Link } from 'react-router-dom';
import { api } from '../lib/api';
import { useAuth } from '../lib/auth';
import { CONDICOES_PAGAMENTO_SUGESTOES } from '../lib/condicoesComerciais';

type Props = Omit<InputHTMLAttributes<HTMLInputElement>, 'onChange' | 'value' | 'list' | 'role'> & {
  value: string;
  onChange: (value: string) => void;
  /** Exibe link para cadastro de sugestões (PAR). */
  showCadastroLink?: boolean;
  /** Oculta o hint abaixo do campo (default true). */
  showHint?: boolean;
};

async function buscarSugestoes(empresaId: number | null, q: string): Promise<string[]> {
  if (!empresaId) {
    const needle = q.trim().toLowerCase();
    const base = [...CONDICOES_PAGAMENTO_SUGESTOES];
    if (!needle) return base;
    return base.filter((t) => t.toLowerCase().includes(needle));
  }

  try {
    const qs = new URLSearchParams();
    if (q.trim()) qs.set('q', q.trim());
    const suffix = qs.toString() ? `?${qs}` : '';
    const res = await api.get<{ data: { texto: string }[] }>(
      `/consulta/condicoes-pagamento-sugestoes${suffix}`,
      empresaId,
    );
    const textos = res.data.map((s) => s.texto.trim()).filter(Boolean);
    return textos.length > 0 ? textos : [...CONDICOES_PAGAMENTO_SUGESTOES];
  } catch {
    const needle = q.trim().toLowerCase();
    const base = [...CONDICOES_PAGAMENTO_SUGESTOES];
    if (!needle) return base;
    return base.filter((t) => t.toLowerCase().includes(needle));
  }
}

/**
 * Texto livre com typeahead das sugestões da EMP (padrão FiscalCombobox).
 * Snapshot no documento permanece string — sem FK COND-.
 * ADR: docs/ADR_CONDICOES_COMERCIAIS_PAR.md
 */
export function CondicaoPagamentoInput({
  value,
  onChange,
  disabled,
  placeholder,
  maxLength = 64,
  showCadastroLink = false,
  showHint = true,
  className,
  ...rest
}: Props) {
  const listId = useId();
  const rootRef = useRef<HTMLDivElement>(null);
  const { empresaId, initialized, hasAnyPermission } = useAuth();
  const [open, setOpen] = useState(false);
  const [options, setOptions] = useState<string[]>([]);
  const [loading, setLoading] = useState(false);
  const [highlight, setHighlight] = useState(0);
  const [sugestoesCount, setSugestoesCount] = useState(0);
  const debounceRef = useRef<number | null>(null);
  const blurTimer = useRef<number | null>(null);

  const runSearch = useCallback(
    async (q: string) => {
      if (!initialized) return;
      setLoading(true);
      try {
        const rows = await buscarSugestoes(empresaId, q);
        setOptions(rows);
        setHighlight(0);
        if (!q.trim()) setSugestoesCount(rows.length);
      } catch {
        setOptions([]);
      } finally {
        setLoading(false);
      }
    },
    [empresaId, initialized],
  );

  useEffect(() => {
    if (!initialized) return;
    void runSearch('');
  }, [initialized, runSearch]);

  useEffect(() => {
    return () => {
      if (debounceRef.current) window.clearTimeout(debounceRef.current);
      if (blurTimer.current) window.clearTimeout(blurTimer.current);
    };
  }, []);

  const scheduleSearch = (q: string) => {
    if (debounceRef.current) window.clearTimeout(debounceRef.current);
    debounceRef.current = window.setTimeout(() => {
      void runSearch(q);
    }, 220);
  };

  const openList = (q = value) => {
    if (disabled) return;
    setOpen(true);
    void runSearch(q);
  };

  const closeList = () => {
    setOpen(false);
  };

  const selectOption = (texto: string) => {
    onChange(texto.slice(0, maxLength));
    setOpen(false);
  };

  const onKeyDown = (e: KeyboardEvent<HTMLInputElement>) => {
    if (!open && (e.key === 'ArrowDown' || e.key === 'Enter')) {
      e.preventDefault();
      openList(value);
      return;
    }
    if (!open) return;

    if (e.key === 'ArrowDown') {
      e.preventDefault();
      setHighlight((h) => Math.min(h + 1, Math.max(options.length - 1, 0)));
    } else if (e.key === 'ArrowUp') {
      e.preventDefault();
      setHighlight((h) => Math.max(h - 1, 0));
    } else if (e.key === 'Enter') {
      e.preventDefault();
      const opt = options[highlight];
      if (opt) selectOption(opt);
      else closeList();
    } else if (e.key === 'Escape') {
      e.preventDefault();
      closeList();
    }
  };

  return (
    <div className={`condicao-pagamento-field fiscal-combo ${className ?? ''}`} ref={rootRef}>
      <div className={`fiscal-combo-control${open ? ' is-open' : ''}${disabled ? ' is-disabled' : ''}`}>
        <input
          {...rest}
          role="combobox"
          aria-expanded={open}
          aria-controls={listId}
          aria-autocomplete="list"
          value={value}
          disabled={disabled}
          placeholder={placeholder ?? 'Digite ou escolha (ex.: 28 DDL, 14/28/42)'}
          maxLength={maxLength}
          onFocus={() => {
            if (blurTimer.current) window.clearTimeout(blurTimer.current);
            openList(value);
          }}
          onBlur={() => {
            blurTimer.current = window.setTimeout(() => closeList(), 160);
          }}
          onChange={(e) => {
            const next = e.target.value.slice(0, maxLength);
            onChange(next);
            setOpen(true);
            scheduleSearch(next);
          }}
          onKeyDown={onKeyDown}
        />
        <div className="fiscal-combo-actions">
          {value && !disabled ? (
            <button
              type="button"
              className="fiscal-combo-icon-btn"
              title="Limpar"
              aria-label="Limpar"
              onMouseDown={(e) => e.preventDefault()}
              onClick={() => {
                onChange('');
                openList('');
              }}
            >
              ×
            </button>
          ) : null}
          <button
            type="button"
            className="fiscal-combo-icon-btn"
            disabled={disabled}
            aria-label="Abrir lista"
            onMouseDown={(e) => e.preventDefault()}
            onClick={() => (open ? closeList() : openList(value))}
          >
            ▾
          </button>
        </div>
      </div>

      {open ? (
        <ul id={listId} role="listbox" className="fiscal-combo-list">
          {loading ? <li className="fiscal-combo-empty">Buscando…</li> : null}
          {!loading && options.length === 0 ? (
            <li className="fiscal-combo-empty">
              {value.trim()
                ? 'Nenhuma sugestão — texto livre permitido se o parser reconhecer.'
                : 'Digite para filtrar as condições da EMP.'}
            </li>
          ) : null}
          {!loading
            ? options.map((texto, idx) => (
                <li key={texto} role="option" aria-selected={highlight === idx}>
                  <button
                    type="button"
                    className={`fiscal-combo-option${highlight === idx ? ' is-active' : ''}${
                      value.trim() === texto ? ' is-destaque' : ''
                    }`}
                    onMouseDown={(e) => e.preventDefault()}
                    onMouseEnter={() => setHighlight(idx)}
                    onClick={() => selectOption(texto)}
                  >
                    <span className="fiscal-combo-desc">{texto}</span>
                  </button>
                </li>
              ))
            : null}
        </ul>
      ) : null}

      {showHint ? (
        showCadastroLink && hasAnyPermission('condicao_pagamento.ler', 'parceiro.ler', 'orcamento.ler') ? (
          <span className="form-hint">
            {sugestoesCount > 0 ? `${sugestoesCount} condição(ões) cadastradas · ` : null}
            texto livre permitido · <Link to="/condicoes-pagamento">gerenciar lista</Link>
          </span>
        ) : (
          <span className="form-hint">
            Digite ou escolha · padrões: À vista, N DDL, 14/28/42, 50% sinal + 50% 28 DDL · máx.{' '}
            {maxLength} caracteres.
          </span>
        )
      ) : null}
    </div>
  );
}

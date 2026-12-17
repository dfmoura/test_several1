import {
  useCallback,
  useEffect,
  useId,
  useLayoutEffect,
  useMemo,
  useRef,
  useState,
  type CSSProperties,
  type KeyboardEvent,
} from 'react'
import { createPortal } from 'react-dom'

export type ClienteOpt = {
  id: number
  nome: string
  documento: string
  codigo?: string | null
  nome_fantasia?: string | null
  aptidao?: { apto: boolean }
}

type Props = {
  label?: string
  clientes: ClienteOpt[]
  value: string
  onChange: (id: string) => void
  disabled?: boolean
  required?: boolean
  placeholder?: string
  emptyMessage?: string
  /** Lista em portal (position:fixed) — evita corte por overflow do formulário. */
  portalList?: boolean
  className?: string
}

const LIST_MAX_H = 280
const LIST_MIN_H = 120
const LIST_GAP = 4

function digitsOnly(v: string): string {
  return v.replace(/\D/g, '')
}

function formatDoc(doc: string): string {
  const d = digitsOnly(doc)
  if (d.length === 14) {
    return d.replace(/^(\d{2})(\d{3})(\d{3})(\d{4})(\d{2})$/, '$1.$2.$3/$4-$5')
  }
  if (d.length === 11) {
    return d.replace(/^(\d{3})(\d{3})(\d{3})(\d{2})$/, '$1.$2.$3-$4')
  }
  return doc
}

function normalizeQuery(s: string): string {
  return s
    .normalize('NFD')
    .replace(/\p{M}/gu, '')
    .toLowerCase()
    .trim()
}

function displayName(c: ClienteOpt): string {
  return (c.nome_fantasia?.trim() || c.nome || '').trim() || 'Sem nome'
}

function selectedLabel(c: ClienteOpt): string {
  const codigo = (c.codigo || '').trim()
  const doc = formatDoc(c.documento || '')
  const base = codigo ? `${codigo} — ${displayName(c)}` : displayName(c)
  return doc ? `${base} · ${doc}` : base
}

function optionMeta(c: ClienteOpt): string {
  const parts: string[] = []
  if (c.documento) parts.push(formatDoc(c.documento))
  if (c.aptidao && !c.aptidao.apto) parts.push('cadastro incompleto')
  return parts.join(' · ')
}

function matchesCliente(c: ClienteOpt, q: string): boolean {
  if (!q) return true
  const nq = normalizeQuery(q)
  const qDigits = digitsOnly(q)
  if (
    normalizeQuery(c.nome).includes(nq) ||
    normalizeQuery(c.nome_fantasia || '').includes(nq) ||
    normalizeQuery(c.codigo || '').includes(nq)
  ) {
    return true
  }
  if (qDigits.length >= 2 && digitsOnly(c.documento || '').includes(qDigits)) {
    return true
  }
  return String(c.id) === nq
}

function measurePortalListStyle(control: HTMLElement): CSSProperties {
  const r = control.getBoundingClientRect()
  const spaceBelow = window.innerHeight - r.bottom - LIST_GAP
  const spaceAbove = r.top - LIST_GAP
  const openUp = spaceBelow < Math.min(LIST_MAX_H, 160) && spaceAbove > spaceBelow
  const available = openUp ? spaceAbove : spaceBelow
  const maxHeight = Math.min(LIST_MAX_H, Math.max(LIST_MIN_H, available))
  const width = Math.min(Math.max(r.width, 320), Math.max(window.innerWidth - 16, 200))
  let left = r.left
  if (left + width > window.innerWidth - 8) {
    left = Math.max(8, window.innerWidth - width - 8)
  }
  return {
    position: 'fixed',
    left,
    width,
    maxHeight,
    zIndex: 1200,
    ...(openUp
      ? { top: 'auto', bottom: window.innerHeight - r.top + LIST_GAP }
      : { top: r.bottom + LIST_GAP, bottom: 'auto' }),
  }
}

/**
 * Typeahead de cliente — padrão fiscal-combo / ParceiroCombobox (43).
 * Filtra a lista já carregada (nome, fantasia, código, CNPJ/CPF).
 */
export function ClienteCombobox({
  label = 'Cliente',
  clientes,
  value,
  onChange,
  disabled = false,
  required = false,
  placeholder = 'Buscar por nome, código ou CNPJ…',
  emptyMessage = 'Nenhum cliente encontrado. Ajuste o termo ou cadastre em Clientes.',
  portalList = true,
  className,
}: Props) {
  const listId = useId()
  const rootRef = useRef<HTMLDivElement>(null)
  const controlRef = useRef<HTMLDivElement>(null)
  const listRef = useRef<HTMLUListElement>(null)
  const [open, setOpen] = useState(false)
  const [query, setQuery] = useState('')
  const [highlight, setHighlight] = useState(0)
  const [listStyle, setListStyle] = useState<CSSProperties | null>(null)
  const blurTimer = useRef<number | null>(null)

  const selected = useMemo(
    () => clientes.find((c) => String(c.id) === String(value)) ?? null,
    [clientes, value],
  )

  const options = useMemo(() => {
    const filtered = clientes.filter((c) => matchesCliente(c, open ? query : ''))
    return filtered
      .slice()
      .sort((a, b) => displayName(a).localeCompare(displayName(b), 'pt-BR', { sensitivity: 'base' }))
  }, [clientes, open, query])

  const displayValue = open ? query : selected ? selectedLabel(selected) : ''

  const updateListPosition = useCallback(() => {
    const el = controlRef.current
    if (!el) return
    setListStyle(measurePortalListStyle(el))
  }, [])

  const closeList = useCallback(() => {
    setOpen(false)
    setQuery('')
    setListStyle(null)
  }, [])

  useLayoutEffect(() => {
    if (!open || !portalList) {
      if (!open) setListStyle(null)
      return
    }
    updateListPosition()
  }, [open, portalList, options.length, updateListPosition])

  useEffect(() => {
    if (!open || !portalList) return
    const onReposition = () => updateListPosition()
    window.addEventListener('resize', onReposition)
    window.addEventListener('scroll', onReposition, true)
    return () => {
      window.removeEventListener('resize', onReposition)
      window.removeEventListener('scroll', onReposition, true)
    }
  }, [open, portalList, updateListPosition])

  useEffect(() => {
    if (!open) return
    const onPointerDown = (e: MouseEvent | TouchEvent) => {
      const t = e.target as Node | null
      if (!t) return
      if (rootRef.current?.contains(t)) return
      if (listRef.current?.contains(t)) return
      closeList()
    }
    document.addEventListener('mousedown', onPointerDown)
    document.addEventListener('touchstart', onPointerDown)
    return () => {
      document.removeEventListener('mousedown', onPointerDown)
      document.removeEventListener('touchstart', onPointerDown)
    }
  }, [open, closeList])

  useEffect(() => {
    return () => {
      if (blurTimer.current) window.clearTimeout(blurTimer.current)
    }
  }, [])

  useEffect(() => {
    setHighlight(0)
  }, [query, open])

  const openList = (initial = '') => {
    if (disabled) return
    setOpen(true)
    setQuery(initial)
    setHighlight(0)
  }

  const selectOption = (c: ClienteOpt) => {
    onChange(String(c.id))
    closeList()
  }

  const clearSelection = () => {
    onChange('')
    closeList()
  }

  const onKeyDown = (e: KeyboardEvent<HTMLInputElement>) => {
    if (!open && (e.key === 'ArrowDown' || e.key === 'Enter')) {
      e.preventDefault()
      openList('')
      return
    }
    if (!open) return

    if (e.key === 'ArrowDown') {
      e.preventDefault()
      setHighlight((h) => Math.min(h + 1, Math.max(options.length - 1, 0)))
    } else if (e.key === 'ArrowUp') {
      e.preventDefault()
      setHighlight((h) => Math.max(h - 1, 0))
    } else if (e.key === 'Enter') {
      e.preventDefault()
      const opt = options[highlight]
      if (opt) selectOption(opt)
    } else if (e.key === 'Escape') {
      e.preventDefault()
      closeList()
    }
  }

  const showPortalList = portalList && open && listStyle !== null
  const showInlineList = !portalList && open

  const listbox =
    showPortalList || showInlineList ? (
      <ul
        ref={listRef}
        id={listId}
        role="listbox"
        className={`fiscal-combo-list${portalList ? ' fiscal-combo-list--portal' : ''}`}
        style={portalList ? (listStyle ?? undefined) : undefined}
      >
        {options.length === 0 ? (
          <li className="fiscal-combo-empty">
            {query.trim()
              ? emptyMessage
              : clientes.length === 0
                ? 'Nenhum cliente cadastrado.'
                : 'Digite para filtrar · ou navegue nos resultados.'}
          </li>
        ) : (
          options.map((opt, idx) => {
            const meta = optionMeta(opt)
            const incompleto = Boolean(opt.aptidao && !opt.aptidao.apto)
            return (
              <li key={opt.id} role="option" aria-selected={highlight === idx}>
                <button
                  type="button"
                  className={`fiscal-combo-option cliente-combo-option${highlight === idx ? ' is-active' : ''}${incompleto ? ' is-warn' : ''}`}
                  onMouseDown={(e) => e.preventDefault()}
                  onMouseEnter={() => setHighlight(idx)}
                  onClick={() => selectOption(opt)}
                >
                  <span className="fiscal-combo-code">{opt.codigo || `#${opt.id}`}</span>
                  <span className="fiscal-combo-desc">{displayName(opt)}</span>
                  {meta ? <span className="fiscal-combo-meta">{meta}</span> : null}
                </button>
              </li>
            )
          })
        )}
      </ul>
    ) : null

  return (
    <div className={`fiscal-combo cliente-combo${className ? ` ${className}` : ''}`} ref={rootRef}>
      <label>
        {label}
        {required ? ' *' : ''}
      </label>
      <div
        ref={controlRef}
        className={`fiscal-combo-control${open ? ' is-open' : ''}${disabled ? ' is-disabled' : ''}`}
      >
        <input
          role="combobox"
          aria-expanded={open}
          aria-controls={listId}
          aria-autocomplete="list"
          aria-required={required || undefined}
          disabled={disabled}
          placeholder={placeholder}
          value={displayValue}
          autoComplete="off"
          onFocus={() => {
            if (blurTimer.current) window.clearTimeout(blurTimer.current)
            openList('')
          }}
          onBlur={() => {
            blurTimer.current = window.setTimeout(() => {
              if (portalList && listRef.current) {
                const active = document.activeElement
                if (active && listRef.current.contains(active)) return
              }
              closeList()
            }, 160)
          }}
          onChange={(e) => {
            setQuery(e.target.value)
            setOpen(true)
          }}
          onKeyDown={onKeyDown}
        />
        <div className="fiscal-combo-actions">
          {value && !disabled ? (
            <button
              type="button"
              className="fiscal-combo-icon-btn"
              title="Limpar"
              aria-label="Limpar cliente"
              onMouseDown={(e) => e.preventDefault()}
              onClick={clearSelection}
            >
              ×
            </button>
          ) : null}
          <button
            type="button"
            className="fiscal-combo-icon-btn"
            disabled={disabled}
            aria-label="Abrir lista de clientes"
            onMouseDown={(e) => e.preventDefault()}
            onClick={() => (open ? setOpen(false) : openList(''))}
          >
            ▾
          </button>
        </div>
      </div>

      {/* Validação nativa do formulário sem expor <select> longo */}
      <input
        tabIndex={-1}
        aria-hidden
        required={required}
        value={value}
        onChange={() => undefined}
        style={{
          position: 'absolute',
          opacity: 0,
          width: 0,
          height: 0,
          pointerEvents: 'none',
        }}
      />

      {showPortalList && listbox && typeof document !== 'undefined'
        ? createPortal(listbox, document.body)
        : showInlineList
          ? listbox
          : null}

      {selected && !open ? (
        <p className="cliente-combo-summary">
          Selecionado:{' '}
          <strong>
            {(selected.codigo || '').trim()
              ? `${selected.codigo} — ${displayName(selected)}`
              : displayName(selected)}
          </strong>
          {selected.documento ? ` · ${formatDoc(selected.documento)}` : ''}
          {selected.aptidao && !selected.aptidao.apto ? (
            <span className="cliente-combo-warn"> · cadastro incompleto</span>
          ) : null}
        </p>
      ) : null}
    </div>
  )
}

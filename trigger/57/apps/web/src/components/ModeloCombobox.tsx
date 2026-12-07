import {
  useEffect,
  useId,
  useMemo,
  useRef,
  useState,
  type KeyboardEvent,
} from 'react'

export type ModeloOpt = { id: number; codigo: string; nome: string }

/** Mesmo contrato do itemConf do Receber NF (ADR-016). */
export type ModeloSelecao = number | '' | '__novo__'

type ModeloComboboxProps = {
  modelos: ModeloOpt[]
  value: ModeloSelecao
  modeloNovo: string
  /** Default / sugestão desta linha (SKU ou prep). */
  suggestedId?: number | null
  /** Modelos relacionados ao SKU / mesma NF — sobem após a sugestão. */
  priorityIds?: number[]
  disabled?: boolean
  onChange: (next: { modelo_id: ModeloSelecao; modelo_novo: string }) => void
}

type ListRow =
  | { kind: 'empty'; key: string; label: string }
  | { kind: 'modelo'; key: string; modelo: ModeloOpt; destaque?: boolean }
  | { kind: 'novo'; key: string; label: string; prefill: string }

type GroupBlock = { name: string; rows: ListRow[] }

function normalizeQuery(s: string): string {
  return s
    .normalize('NFD')
    .replace(/\p{M}/gu, '')
    .toLowerCase()
    .trim()
}

function matchesModelo(m: ModeloOpt, q: string): boolean {
  if (!q) return true
  const nq = normalizeQuery(q)
  return (
    normalizeQuery(m.nome).includes(nq) ||
    normalizeQuery(m.codigo).includes(nq) ||
    String(m.id) === nq
  )
}

function buildGroups(
  modelos: ModeloOpt[],
  query: string,
  suggestedId: number | null | undefined,
  priorityIds: number[],
): GroupBlock[] {
  const byId = new Map(modelos.map((m) => [m.id, m]))
  const prioritySet = new Set(priorityIds.filter((id) => id > 0 && id !== (suggestedId ?? 0)))
  const suggested = suggestedId && byId.has(suggestedId) ? byId.get(suggestedId)! : null

  const filtered = modelos.filter((m) => matchesModelo(m, query))
  const filteredIds = new Set(filtered.map((m) => m.id))
  const blocks: GroupBlock[] = []

  if (!query) {
    blocks.push({
      name: 'Ações',
      rows: [{ kind: 'empty', key: 'empty', label: '— Sem modelo —' }],
    })
  }

  if (suggested && filteredIds.has(suggested.id)) {
    blocks.push({
      name: 'Sugestão',
      rows: [
        {
          kind: 'modelo',
          key: `sug-${suggested.id}`,
          modelo: suggested,
          destaque: true,
        },
      ],
    })
  }

  const related = filtered
    .filter((m) => prioritySet.has(m.id))
    .sort((a, b) => a.nome.localeCompare(b.nome, 'pt-BR'))
  if (related.length > 0) {
    blocks.push({
      name: 'Deste SKU / NF',
      rows: related.map((m) => ({
        kind: 'modelo' as const,
        key: `rel-${m.id}`,
        modelo: m,
      })),
    })
  }

  const rest = filtered
    .filter((m) => m.id !== suggested?.id && !prioritySet.has(m.id))
    .sort((a, b) => a.nome.localeCompare(b.nome, 'pt-BR'))
  if (rest.length > 0) {
    blocks.push({
      name: query ? 'Resultados' : 'Todos os modelos',
      rows: rest.map((m) => ({
        kind: 'modelo' as const,
        key: `all-${m.id}`,
        modelo: m,
      })),
    })
  }

  const prefill = query.trim()
  blocks.push({
    name: 'Criar',
    rows: [
      {
        kind: 'novo',
        key: 'novo',
        label: prefill ? `+ Cadastrar “${prefill}”…` : '+ Cadastrar novo…',
        prefill,
      },
    ],
  })

  return blocks
}

export function ModeloCombobox({
  modelos,
  value,
  modeloNovo,
  suggestedId,
  priorityIds = [],
  disabled,
  onChange,
}: ModeloComboboxProps) {
  const listId = useId()
  const rootRef = useRef<HTMLDivElement>(null)
  const blurTimer = useRef<number | null>(null)
  const [open, setOpen] = useState(false)
  const [query, setQuery] = useState('')
  const [highlight, setHighlight] = useState(0)

  const selected = typeof value === 'number' ? modelos.find((m) => m.id === value) : null

  const groups = useMemo(
    () => buildGroups(modelos, open ? query : '', suggestedId, priorityIds),
    [modelos, open, query, suggestedId, priorityIds],
  )
  const rows = useMemo(() => groups.flatMap((g) => g.rows), [groups])

  useEffect(() => {
    return () => {
      if (blurTimer.current) window.clearTimeout(blurTimer.current)
    }
  }, [])

  useEffect(() => {
    setHighlight(0)
  }, [query, open])

  const displayValue = open
    ? query
    : value === '__novo__'
      ? modeloNovo.trim()
        ? `Novo: ${modeloNovo.trim()}`
        : 'Cadastrar novo…'
      : selected
        ? selected.nome
        : ''

  const openList = (initial = '') => {
    if (disabled) return
    setOpen(true)
    setQuery(initial)
    setHighlight(0)
  }

  const selectEmpty = () => {
    onChange({ modelo_id: '', modelo_novo: '' })
    setOpen(false)
    setQuery('')
  }

  const selectModelo = (m: ModeloOpt) => {
    onChange({ modelo_id: m.id, modelo_novo: '' })
    setOpen(false)
    setQuery('')
  }

  const selectNovo = (prefill: string) => {
    onChange({ modelo_id: '__novo__', modelo_novo: prefill || modeloNovo })
    setOpen(false)
    setQuery('')
  }

  const applyHighlight = (row: ListRow | undefined) => {
    if (!row) return
    if (row.kind === 'empty') selectEmpty()
    else if (row.kind === 'modelo') selectModelo(row.modelo)
    else selectNovo(row.prefill)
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
      setHighlight((h) => Math.min(h + 1, Math.max(rows.length - 1, 0)))
    } else if (e.key === 'ArrowUp') {
      e.preventDefault()
      setHighlight((h) => Math.max(h - 1, 0))
    } else if (e.key === 'Enter') {
      e.preventDefault()
      applyHighlight(rows[highlight])
    } else if (e.key === 'Escape') {
      e.preventDefault()
      setOpen(false)
      setQuery('')
    }
  }

  let flatIndex = -1

  return (
    <div className={`fiscal-combo modelo-combo${disabled ? ' is-disabled' : ''}`} ref={rootRef}>
      <div
        className={`fiscal-combo-control${open ? ' is-open' : ''}${disabled ? ' is-disabled' : ''}`}
      >
        <input
          role="combobox"
          aria-expanded={open}
          aria-controls={listId}
          aria-autocomplete="list"
          aria-label="Modelo comercial"
          disabled={disabled}
          placeholder="Buscar modelo ou cadastrar…"
          value={displayValue}
          onFocus={() => {
            if (blurTimer.current) window.clearTimeout(blurTimer.current)
            openList('')
          }}
          onBlur={() => {
            blurTimer.current = window.setTimeout(() => {
              setOpen(false)
              setQuery('')
            }, 160)
          }}
          onChange={(e) => {
            setQuery(e.target.value)
            setOpen(true)
          }}
          onKeyDown={onKeyDown}
        />
        <div className="fiscal-combo-actions">
          {value !== '' && !disabled ? (
            <button
              type="button"
              className="fiscal-combo-icon-btn"
              title="Sem modelo"
              aria-label="Limpar modelo"
              onMouseDown={(e) => e.preventDefault()}
              onClick={selectEmpty}
            >
              ×
            </button>
          ) : null}
          <button
            type="button"
            className="fiscal-combo-icon-btn"
            disabled={disabled}
            aria-label="Abrir lista de modelos"
            onMouseDown={(e) => e.preventDefault()}
            onClick={() => (open ? setOpen(false) : openList(''))}
          >
            ▾
          </button>
        </div>
      </div>

      {open && (
        <ul id={listId} role="listbox" className="fiscal-combo-list modelo-combo-list">
          {rows.length === 0 ? (
            <li className="fiscal-combo-empty">Nenhum modelo encontrado.</li>
          ) : (
            groups.map((block) => (
              <li key={block.name} className="modelo-combo-group" role="presentation">
                <div className="modelo-combo-group-label">{block.name}</div>
                <ul className="modelo-combo-group-list" role="group" aria-label={block.name}>
                  {block.rows.map((row) => {
                    flatIndex += 1
                    const idx = flatIndex
                    const active = highlight === idx
                    if (row.kind === 'empty') {
                      return (
                        <li key={row.key} role="option" aria-selected={active}>
                          <button
                            type="button"
                            className={`fiscal-combo-option modelo-combo-option${active ? ' is-active' : ''}`}
                            onMouseDown={(e) => e.preventDefault()}
                            onMouseEnter={() => setHighlight(idx)}
                            onClick={selectEmpty}
                          >
                            <span className="fiscal-combo-desc">{row.label}</span>
                          </button>
                        </li>
                      )
                    }
                    if (row.kind === 'novo') {
                      return (
                        <li key={row.key} role="option" aria-selected={active}>
                          <button
                            type="button"
                            className={`fiscal-combo-option modelo-combo-option is-novo${active ? ' is-active' : ''}`}
                            onMouseDown={(e) => e.preventDefault()}
                            onMouseEnter={() => setHighlight(idx)}
                            onClick={() => selectNovo(row.prefill)}
                          >
                            <span className="fiscal-combo-desc">{row.label}</span>
                          </button>
                        </li>
                      )
                    }
                    return (
                      <li key={row.key} role="option" aria-selected={active}>
                        <button
                          type="button"
                          className={`fiscal-combo-option modelo-combo-option${active ? ' is-active' : ''}${row.destaque ? ' is-destaque' : ''}`}
                          onMouseDown={(e) => e.preventDefault()}
                          onMouseEnter={() => setHighlight(idx)}
                          onClick={() => selectModelo(row.modelo)}
                        >
                          <span className="fiscal-combo-desc">{row.modelo.nome}</span>
                          <span className="fiscal-combo-meta">{row.modelo.codigo}</span>
                        </button>
                      </li>
                    )
                  })}
                </ul>
              </li>
            ))
          )}
        </ul>
      )}

      {value === '__novo__' ? (
        <input
          type="text"
          className="modelo-combo-novo-input"
          placeholder="Nome do novo modelo"
          value={modeloNovo}
          disabled={disabled}
          onChange={(e) => onChange({ modelo_id: '__novo__', modelo_novo: e.target.value })}
        />
      ) : null}

      {value === '' && suggestedId && !disabled ? (
        <span className="fiscal-combo-hint">
          Sugestão:{' '}
          {modelos.find((m) => m.id === suggestedId)?.nome ?? `#${suggestedId}`}
        </span>
      ) : null}
    </div>
  )
}

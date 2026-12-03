type Props = {
  tabs: string[]
  active: string
  onChange: (tab: string) => void
  counts?: Record<string, number>
}

export function CadastroTabs({ tabs, active, onChange, counts }: Props) {
  return (
    <div className="cadastro-tabs" role="tablist">
      {tabs.map((t) => {
        const count = counts?.[t]
        return (
          <button
            key={t}
            type="button"
            role="tab"
            aria-selected={active === t}
            className={active === t ? 'cadastro-tab is-active' : 'cadastro-tab'}
            onClick={() => onChange(t)}
          >
            {t}
            {count != null && count > 0 ? ` · ${count}` : ''}
          </button>
        )
      })}
    </div>
  )
}

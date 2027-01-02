import {
  createContext,
  useCallback,
  useContext,
  useEffect,
  useRef,
  useState,
  type ReactNode,
} from 'react'

export type ConfirmacaoPedido = {
  titulo: string
  mensagem: string
  tom?: 'primary' | 'danger'
}

type ConfirmarFn = (pedido: ConfirmacaoPedido) => Promise<boolean>

const ConfirmacaoContext = createContext<ConfirmarFn | null>(null)

export function ConfirmacaoProvider({ children }: { children: ReactNode }) {
  const [pedido, setPedido] = useState<ConfirmacaoPedido | null>(null)
  const resolverRef = useRef<((ok: boolean) => void) | null>(null)
  const dialogRef = useRef<HTMLDialogElement>(null)
  const naoRef = useRef<HTMLButtonElement>(null)

  const fechar = useCallback((ok: boolean) => {
    const resolve = resolverRef.current
    resolverRef.current = null
    setPedido(null)
    resolve?.(ok)
  }, [])

  const confirmar = useCallback<ConfirmarFn>((proximo) => {
    return new Promise<boolean>((resolve) => {
      if (resolverRef.current) resolverRef.current(false)
      resolverRef.current = resolve
      setPedido(proximo)
    })
  }, [])

  useEffect(() => {
    const dialog = dialogRef.current
    if (!dialog) return
    if (pedido) {
      if (!dialog.open) dialog.showModal()
      naoRef.current?.focus()
      return
    }
    if (dialog.open) dialog.close()
  }, [pedido])

  return (
    <ConfirmacaoContext.Provider value={confirmar}>
      {children}
      <dialog
        ref={dialogRef}
        className="confirmacao-dialog"
        aria-labelledby="confirmacao-titulo"
        aria-describedby="confirmacao-mensagem"
        onCancel={(event) => {
          event.preventDefault()
          fechar(false)
        }}
        onKeyDown={(event) => {
          if (event.key === 'Escape') {
            event.preventDefault()
            fechar(false)
          }
        }}
        onClick={(event) => {
          if (event.target === dialogRef.current) fechar(false)
        }}
      >
        {pedido ? (
          <>
            <h2 id="confirmacao-titulo">{pedido.titulo}</h2>
            <p id="confirmacao-mensagem">{pedido.mensagem}</p>
            <div className="confirmacao-acoes">
              <button
                ref={naoRef}
                type="button"
                className="btn secondary"
                onClick={() => fechar(false)}
              >
                Não
              </button>
              <button
                type="button"
                className={pedido.tom === 'danger' ? 'btn danger' : 'btn'}
                onClick={() => fechar(true)}
              >
                Sim
              </button>
            </div>
          </>
        ) : null}
      </dialog>
    </ConfirmacaoContext.Provider>
  )
}

export function useConfirmacao(): ConfirmarFn {
  const confirmar = useContext(ConfirmacaoContext)
  if (!confirmar) {
    throw new Error('useConfirmacao precisa do ConfirmacaoProvider')
  }
  return confirmar
}

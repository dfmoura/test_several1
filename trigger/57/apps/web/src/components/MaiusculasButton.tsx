type Props = {
  acao: { desfazer: boolean; disponivel: boolean; alternar: () => void }
  disabled?: boolean
}

export function MaiusculasButton({ acao, disabled }: Props) {
  const label = acao.desfazer ? 'Desfazer maiúsculas' : 'Deixar textos em maiúsculas'
  return (
    <button
      type="button"
      className="nf-icon-btn cadastro-maiusculas"
      title={label}
      aria-label={label}
      disabled={disabled || !acao.disponivel}
      onClick={acao.alternar}
    >
      {acao.desfazer ? (
        <svg viewBox="0 0 24 24" width="15" height="15" aria-hidden>
          <path
            fill="currentColor"
            d="M12.5 8c-2.65 0-5.05 1-6.9 2.6L2 7v9h9l-3.62-3.62A7.46 7.46 0 0 1 12.5 11c3.31 0 6.13 2.13 7.21 5.1l2.28-.76C20.55 11.14 16.89 8 12.5 8z"
          />
        </svg>
      ) : (
        <span aria-hidden>AA</span>
      )}
    </button>
  )
}

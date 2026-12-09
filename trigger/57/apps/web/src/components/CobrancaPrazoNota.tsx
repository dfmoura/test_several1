/**
 * Expectativa Pix × boleto (Bolepix) — mesmo contrato na mensalidade e no checkout de venda.
 * Só copy/UX; não altera webhook nem regra de PAGA.
 */

export const COBRANCA_PRAZO_PIX =
  'Pix: a liberação costuma ser imediata após a confirmação do banco.'

export const COBRANCA_PRAZO_BOLETO =
  'Boleto: aguarde a compensação — fora do expediente bancário pode levar mais de um dia útil.'

/** Hint curto para o operador (Vendas), sem repetir o bloco do pagador. */
export const COBRANCA_PRAZO_OPERADOR =
  'Pix libera na hora; boleto só após compensação (pode passar de 1 dia útil fora do expediente).'

type Props = {
  /** Quando false, omite a linha do boleto (ex.: só Pix visível). */
  showBoleto?: boolean
  className?: string
}

export function CobrancaPrazoNota({ showBoleto = true, className }: Props) {
  const extra = className ? ` ${className}` : ''
  return (
    <div className={`cobranca-prazo-nota${extra}`} role="note">
      <p className="cobranca-prazo-nota-line">{COBRANCA_PRAZO_PIX}</p>
      {showBoleto ? <p className="cobranca-prazo-nota-line">{COBRANCA_PRAZO_BOLETO}</p> : null}
    </div>
  )
}

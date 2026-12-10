import type { SelectHTMLAttributes } from 'react';
import { FORMAS_PAGAMENTO, isFormaPagamentoCanonica } from '../lib/condicoesComerciais';

type Props = Omit<SelectHTMLAttributes<HTMLSelectElement>, 'value' | 'onChange'> & {
  value: string;
  onChange: (value: string) => void;
  /** Hint curto abaixo do select (default true). */
  showHint?: boolean;
};

/**
 * Select canônico curto — PIX · Boleto · Transferência · Cartão.
 * Lista fixa (não precisa de typeahead). Legado preservado na edição.
 * ADR: docs/ADR_CONDICOES_COMERCIAIS_PAR.md · docs/ADR_FATURAMENTO_COBRANCA.md
 */
export function FormaPagamentoSelect({
  value,
  onChange,
  disabled,
  showHint = true,
  className,
  id,
  name,
  required,
  ...rest
}: Props) {
  return (
    <div className={`forma-pagamento-field${className ? ` ${className}` : ''}`}>
      <select
        {...rest}
        id={id}
        name={name}
        required={required}
        value={value}
        disabled={disabled}
        onChange={(e) => onChange(e.target.value)}
      >
        <option value="">Selecione…</option>
        {value && !isFormaPagamentoCanonica(value) ? (
          <option value={value}>{value} (legado)</option>
        ) : null}
        {FORMAS_PAGAMENTO.map((f) => (
          <option key={f.value} value={f.value}>
            {f.label}
          </option>
        ))}
      </select>
      {showHint ? (
        <span className="form-hint">
          PIX e boleto emitem cobrança bancária · transferência e cartão geram título sem COB.
        </span>
      ) : null}
    </div>
  );
}

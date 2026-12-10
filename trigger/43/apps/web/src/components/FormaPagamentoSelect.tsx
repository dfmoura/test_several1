import { FORMAS_PAGAMENTO, isFormaPagamentoCanonica } from '../lib/condicoesComerciais';

type Props = {
  value: string;
  onChange: (value: string) => void;
  disabled?: boolean;
  /** Hint curto abaixo do controle (default true). */
  showHint?: boolean;
  className?: string;
  id?: string;
  'aria-label'?: string;
};

/**
 * Forma de pagamento — só PIX · Boleto (emitem COB).
 * Duas opções: segmented control (mesmo padrão de Entrega no ORC).
 * Transferência/Cartão: não oferecidos; se já gravados, aviso legado + troca limpa.
 * ADR: docs/ADR_CONDICOES_COMERCIAIS_PAR.md · docs/ADR_FATURAMENTO_COBRANCA.md
 */
export function FormaPagamentoSelect({
  value,
  onChange,
  disabled = false,
  showHint = true,
  className,
  id,
  'aria-label': ariaLabel = 'Forma de pagamento',
}: Props) {
  const legado = Boolean(value && !isFormaPagamentoCanonica(value));

  return (
    <div className={`forma-pagamento-field${className ? ` ${className}` : ''}`}>
      <div
        id={id}
        className="orc-modo-tabs orc-modo-tabs-sub forma-pagamento-tabs"
        role="radiogroup"
        aria-label={ariaLabel}
        style={{ margin: 0 }}
      >
        {FORMAS_PAGAMENTO.map((f) => (
          <button
            key={f.value}
            type="button"
            role="radio"
            aria-checked={value === f.value}
            className={value === f.value ? 'active' : ''}
            disabled={disabled}
            onClick={() => onChange(f.value)}
          >
            {f.label}
          </button>
        ))}
      </div>
      {legado ? (
        <span className="form-hint">
          Atual: <strong>{value}</strong> (legado) — escolha PIX ou Boleto para atualizar.
        </span>
      ) : null}
      {showHint && !legado ? (
        <span className="form-hint">PIX ou boleto — cobrança bancária no faturamento.</span>
      ) : null}
    </div>
  );
}

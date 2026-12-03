import { useEffect, type MutableRefObject } from 'react'
import {
  formatCepInput,
  mensagemCepImportado,
  onlyDigitsCep,
  type CepConsulta,
} from '../lib/cepConsulta'
import { useCepConsulta } from '../hooks/useCepConsulta'

type Props = {
  value: string
  disabled?: boolean
  onCepChange: (cep: string) => void
  /** Payload da API free — o pai mescla com patchEnderecoFromCep(d, prev). */
  onConsulta: (d: CepConsulta) => void
  onOk?: (msg: string) => void
  onErr?: (msg: string) => void
  /** Após CNPJ preencher CEP, marque para não reconsultar o mesmo. */
  markRef?: MutableRefObject<((cep: string) => void) | null>
}

/**
 * CEP com busca automática ao completar 8 dígitos + botão manual (padrão 43).
 */
export function CepLookupField({
  value,
  disabled,
  onCepChange,
  onConsulta,
  onOk,
  onErr,
  markRef,
}: Props) {
  const { consulting, consultar, markConsultado, onCepDigitsChange } = useCepConsulta()

  useEffect(() => {
    if (!markRef) return
    markRef.current = markConsultado
    return () => {
      markRef.current = null
    }
  }, [markRef, markConsultado])

  function apply(data: CepConsulta) {
    onConsulta(data)
    onOk?.(mensagemCepImportado(data))
  }

  async function buscarManual() {
    onErr?.('')
    const digits = onlyDigitsCep(value)
    if (digits.length !== 8) {
      onErr?.('Informe um CEP com 8 dígitos para buscar o endereço.')
      return
    }
    try {
      const data = await consultar(digits, { force: true })
      if (!data) return
      apply(data)
    } catch (err) {
      onErr?.(err instanceof Error ? err.message : 'CEP não encontrado.')
    }
  }

  return (
    <div className="row cnpj-row">
      <label>
        CEP
        <input
          value={value}
          disabled={disabled || consulting}
          inputMode="numeric"
          autoComplete="postal-code"
          placeholder="00000-000"
          onChange={(e) => {
            const digits = onlyDigitsCep(e.target.value)
            onCepChange(formatCepInput(digits))
            if (digits.length !== 8) return
            onCepDigitsChange(digits, (_d, data) => {
              apply(data)
            })
          }}
          onBlur={() => {
            const digits = onlyDigitsCep(value)
            if (digits.length !== 8) return
            void consultar(digits)
              .then((data) => {
                if (data) apply(data)
              })
              .catch((err) => {
                onErr?.(err instanceof Error ? err.message : 'CEP não encontrado.')
              })
          }}
        />
      </label>
      <button
        type="button"
        className="btn secondary"
        disabled={disabled || consulting || onlyDigitsCep(value).length !== 8}
        onClick={() => void buscarManual()}
      >
        {consulting ? 'Buscando…' : 'Buscar CEP'}
      </button>
    </div>
  )
}

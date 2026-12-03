import { useCallback, useRef, useState } from 'react'
import {
  fetchCep,
  onlyDigitsCep,
  type CepConsulta,
} from '../lib/cepConsulta'

/**
 * Consulta CEP com anti-duplicata (8 dígitos) — padrão trigger/43.
 * markConsultado evita reconsulta imediata após CNPJ já ter preenchido o CEP.
 */
export function useCepConsulta() {
  const lastRef = useRef('')
  const seqRef = useRef(0)
  const [consulting, setConsulting] = useState(false)

  const markConsultado = useCallback((cep: string) => {
    lastRef.current = onlyDigitsCep(cep)
  }, [])

  const consultar = useCallback(
    async (raw: string, opts?: { force?: boolean }): Promise<CepConsulta | null> => {
      const digits = onlyDigitsCep(raw)
      if (digits.length !== 8) {
        return null
      }
      if (!opts?.force && lastRef.current === digits) {
        return null
      }
      if (consulting && lastRef.current === digits) {
        return null
      }

      const seq = ++seqRef.current
      lastRef.current = digits
      setConsulting(true)
      try {
        const data = await fetchCep(digits)
        if (seq !== seqRef.current) return null
        return data
      } catch (err) {
        if (seq !== seqRef.current) return null
        lastRef.current = ''
        throw err
      } finally {
        if (seq === seqRef.current) setConsulting(false)
      }
    },
    [consulting],
  )

  const onCepDigitsChange = useCallback(
    (raw: string, onReady: (digits: string, data: CepConsulta) => void) => {
      const digits = onlyDigitsCep(raw)
      if (digits.length !== 8) {
        lastRef.current = ''
        return digits
      }
      if (digits === lastRef.current) {
        return digits
      }
      void consultar(digits)
        .then((data) => {
          if (data) onReady(digits, data)
        })
        .catch(() => {
          /* botão manual / blur reportam erro */
        })
      return digits
    },
    [consultar],
  )

  return { consulting, consultar, markConsultado, onCepDigitsChange }
}

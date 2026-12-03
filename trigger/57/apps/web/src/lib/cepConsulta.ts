import { api } from './api'

export type CepConsulta = {
  cep?: string
  logradouro?: string
  complemento?: string
  bairro?: string
  localidade?: string
  uf?: string
  ibge?: string
  fonte?: string
}

export type EnderecoCepPatch = {
  cep: string
  logradouro: string
  bairro: string
  municipio: string
  municipio_ibge: string
  uf: string
}

export function onlyDigitsCep(v: string): string {
  return v.replace(/\D+/g, '').slice(0, 8)
}

export function formatCepInput(digits: string): string {
  const d = onlyDigitsCep(digits)
  if (d.length <= 5) return d
  return `${d.slice(0, 5)}-${d.slice(5)}`
}

/**
 * Preenche endereço sem apagar o que o operador já digitou quando a API omite o campo.
 * Complemento do CEP é anotação da rua — não sobrescreve sala/apto do cadastro.
 */
export function patchEnderecoFromCep(
  d: CepConsulta,
  current: {
    cep?: string
    logradouro?: string
    bairro?: string
    municipio?: string
    municipio_ibge?: string
    uf?: string
  },
): EnderecoCepPatch {
  const cepDigits = onlyDigitsCep(d.cep || current.cep || '')
  return {
    cep: cepDigits ? formatCepInput(cepDigits) : current.cep || '',
    logradouro: d.logradouro?.trim() || current.logradouro || '',
    bairro: d.bairro?.trim() || current.bairro || '',
    municipio: d.localidade?.trim() || current.municipio || '',
    municipio_ibge: d.ibge?.trim() || current.municipio_ibge || '',
    uf: (d.uf?.trim() || current.uf || '').toUpperCase(),
  }
}

export function mensagemCepImportado(d: CepConsulta): string {
  const prefix = 'Endereço importado via CEP'
  if (!d.logradouro?.trim() || !d.bairro?.trim()) {
    return `${prefix} — complete logradouro e bairro se estiverem vazios. Informe o número.`
  }
  if (!d.ibge?.trim()) {
    return `${prefix} — confira o código IBGE.`
  }
  return `${prefix}. Informe o número.`
}

export async function fetchCep(cep: string): Promise<CepConsulta> {
  const digits = onlyDigitsCep(cep)
  const res = await api<{ data: CepConsulta }>(`/api/v1/consulta/cep/${digits}`)
  return res.data
}

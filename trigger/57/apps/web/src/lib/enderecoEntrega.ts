import { formatCepInput, onlyDigitsCep } from './cepConsulta'

export type EnderecoEntrega = {
  id?: number | null
  apelido: string
  recebedor?: string | null
  telefone?: string | null
  cep: string
  logradouro: string
  numero: string
  complemento?: string | null
  bairro: string
  municipio: string
  municipio_ibge: string
  uf: string
  preferido?: boolean
}

export type EnderecoEntregaForm = {
  chave: string
  id: number | null
  apelido: string
  recebedor: string
  telefone: string
  cep: string
  logradouro: string
  numero: string
  complemento: string
  bairro: string
  municipio: string
  municipio_ibge: string
  uf: string
  preferido: boolean
}

export type EnderecoResumo = {
  cep?: string | null
  logradouro?: string | null
  numero?: string | null
  complemento?: string | null
  bairro?: string | null
  municipio?: string | null
  uf?: string | null
}

const CAMPOS_TEXTO = ['apelido', 'recebedor', 'logradouro', 'numero', 'complemento', 'bairro', 'municipio', 'uf'] as const

let seq = 0

export function novoEnderecoEntrega(uf = ''): EnderecoEntregaForm {
  seq += 1
  return {
    chave: `novo-${seq}`,
    id: null,
    apelido: '',
    recebedor: '',
    telefone: '',
    cep: '',
    logradouro: '',
    numero: '',
    complemento: '',
    bairro: '',
    municipio: '',
    municipio_ibge: '',
    uf: uf.toUpperCase(),
    preferido: false,
  }
}

export function formEnderecoEntrega(e: EnderecoEntrega): EnderecoEntregaForm {
  const base = novoEnderecoEntrega()
  return {
    ...base,
    chave: e.id ? `id-${e.id}` : base.chave,
    id: e.id ?? null,
    apelido: e.apelido ?? '',
    recebedor: e.recebedor ?? '',
    telefone: e.telefone ?? '',
    cep: e.cep ? formatCepInput(e.cep) : '',
    logradouro: e.logradouro ?? '',
    numero: e.numero ?? '',
    complemento: e.complemento ?? '',
    bairro: e.bairro ?? '',
    municipio: e.municipio ?? '',
    municipio_ibge: e.municipio_ibge ?? '',
    uf: e.uf ?? '',
    preferido: Boolean(e.preferido),
  }
}

export function payloadEnderecoEntrega(e: EnderecoEntregaForm): EnderecoEntrega {
  const resto: Partial<EnderecoEntregaForm> = { ...e }
  delete resto.chave
  return {
    ...(resto as Omit<EnderecoEntregaForm, 'chave'>),
    recebedor: e.recebedor.trim() || null,
    telefone: e.telefone.trim() || null,
    complemento: e.complemento.trim() || null,
  }
}

export function resumoEndereco(e: EnderecoResumo): string {
  const cep = onlyDigitsCep(e.cep ?? '')
  return [
    [e.logradouro, e.numero].filter(Boolean).join(', '),
    e.complemento,
    e.bairro,
    [e.municipio, e.uf].filter(Boolean).join('/'),
    cep ? `CEP ${formatCepInput(cep)}` : '',
  ]
    .filter(Boolean)
    .join(' · ')
}

export function faltaNoEnderecoEntrega(e: EnderecoEntregaForm, ufCliente: string): string | null {
  const nome = e.apelido.trim() || 'novo endereço'
  const obrig: Array<[string, string]> = [
    [e.apelido, 'apelido'],
    [e.logradouro, 'logradouro'],
    [e.numero, 'número'],
    [e.bairro, 'bairro'],
    [e.municipio, 'município'],
    [e.municipio_ibge, 'IBGE'],
    [e.uf, 'UF'],
  ]
  const faltam = obrig.filter(([v]) => !v.trim()).map(([, r]) => r)
  if (onlyDigitsCep(e.cep).length !== 8) faltam.unshift('CEP')
  if (faltam.length) return `Endereço de entrega (${nome}): preencha ${faltam.join(', ')}.`
  const uf = ufCliente.trim().toUpperCase()
  if (uf && e.uf.trim().toUpperCase() !== uf) {
    return `Endereço de entrega (${nome}): use um endereço em ${uf}, o mesmo estado do cliente.`
  }
  return null
}

export function enderecoMaiusculas(e: EnderecoEntregaForm): EnderecoEntregaForm {
  const out = { ...e }
  for (const k of CAMPOS_TEXTO) out[k] = e[k].toLocaleUpperCase('pt-BR')
  return out
}

export function enderecoTemMinusculas(e: EnderecoEntregaForm): boolean {
  return CAMPOS_TEXTO.some((k) => e[k] !== e[k].toLocaleUpperCase('pt-BR'))
}

function readCookie(name: string): string | null {
  const match = document.cookie.match(new RegExp('(?:^|; )' + name.replace(/([.$?*|{}()[\]\\/+^])/g, '\\$1') + '=([^;]*)'))
  return match ? decodeURIComponent(match[1]) : null
}

async function ensureCsrf(): Promise<void> {
  await fetch('/sanctum/csrf-cookie', {
    method: 'GET',
    credentials: 'same-origin',
  })
}

export async function api<T>(
  path: string,
  options: RequestInit = {},
): Promise<T> {
  const method = (options.method ?? 'GET').toUpperCase()
  if (method !== 'GET' && method !== 'HEAD') {
    await ensureCsrf()
  }

  const headers = new Headers(options.headers)
  headers.set('Accept', 'application/json')
  const isFormData = typeof FormData !== 'undefined' && options.body instanceof FormData
  if (!isFormData && !headers.has('Content-Type') && options.body) {
    headers.set('Content-Type', 'application/json')
  }
  const xsrf = readCookie('XSRF-TOKEN')
  if (xsrf) {
    headers.set('X-XSRF-TOKEN', xsrf)
  }

  const res = await fetch(path, {
    ...options,
    headers,
    credentials: 'same-origin',
  })

  const text = await res.text()
  const data = text ? JSON.parse(text) : null

  if (!res.ok) {
    const message =
      (data && (data.message || data.errors)) ||
      `Erro HTTP ${res.status}`
    const err = new Error(typeof message === 'string' ? message : JSON.stringify(message))
    ;(err as Error & { status?: number; data?: unknown }).status = res.status
    ;(err as Error & { status?: number; data?: unknown }).data = data
    throw err
  }

  return data as T
}

export type User = {
  id: number
  name: string
  email: string
  role?: string | null
  role_nome?: string | null
  is_admin?: boolean
  permissions?: string[]
}

export function can(user: User | null | undefined, ...perms: string[]): boolean {
  if (!user) return false
  if (user.is_admin) return true
  const set = new Set(user.permissions ?? [])
  return perms.some((p) => set.has(p))
}
export type CnaeSecundario = {
  codigo: string
  descricao?: string | null
}

export type SocioQsa = {
  nome_socio?: string
  qualificacao_socio?: string
  cnpj_cpf_do_socio?: string
  data_entrada_sociedade?: string
  faixa_etaria?: string
  pais?: string | null
  nome_representante_legal?: string
  qualificacao_representante_legal?: string
}

/** Resposta enriquecida da consulta CNPJ (BrasilAPI) — inclui subníveis. */
export type CnpjConsultaDados = {
  cnpj?: string
  documento?: string
  razao_social?: string
  nome?: string
  nome_fantasia?: string | null
  cnae?: string | null
  cnae_descricao?: string | null
  cnaes_secundarios?: CnaeSecundario[] | null
  qsa?: SocioQsa[]
  situacao_rfb?: string | null
  natureza_juridica?: string | null
  porte?: string | null
  capital_social?: number | string | null
  regime_sugerido?: string | null
  crt_sugerido?: number | string | null
  email?: string | null
  telefone?: string | null
  cep?: string | null
  logradouro?: string | null
  numero?: string | null
  complemento?: string | null
  bairro?: string | null
  municipio?: string | null
  municipio_ibge?: string | null
  uf?: string | null
  fonte?: string
}

export type Empresa = {
  id: number
  codigo: string
  cnpj: string
  razao_social: string
  nome_fantasia?: string | null
  crt?: number | null
  ie?: string | null
  im?: string | null
  cnae?: string | null
  cnae_descricao?: string | null
  cnaes_secundarios?: CnaeSecundario[] | null
  suframa?: string | null
  email?: string | null
  telefone?: string | null
  cep?: string | null
  logradouro?: string | null
  numero?: string | null
  complemento?: string | null
  bairro?: string | null
  municipio?: string | null
  municipio_ibge?: string | null
  uf?: string | null
  serie_nfe_default?: number
}
export type Aptidao = {
  apto: boolean
  ficha_ok?: boolean
  itens: Record<string, boolean>
  proximo: string
  certificado?: {
    status?: string
    dias_para_vencer?: number | null
    apto?: boolean
  } | null
}

export type FiscalCatalogItem = {
  codigo: string
  descricao: string
  meta?: string | null
  observacao?: string | null
  destaque?: boolean
  fonte?: string
  vinculado_ncm?: boolean
  segmento?: string | null
  tipo?: string
  regime?: string
  grupo?: string
}

/** Consulta de catálogos fiscais (NCM/CEST/CSOSN/CFOP/CST/CBS). */
export const fiscalConsulta = {
  ncm: (q = '', limit = 20) =>
    api<{ data: FiscalCatalogItem[] }>(
      `/api/v1/consulta/ncm?q=${encodeURIComponent(q)}&limit=${limit}`,
    ),
  cest: (q = '', ncm = '', limit = 20) => {
    const params = new URLSearchParams({ limit: String(limit) })
    if (q) params.set('q', q)
    if (ncm) params.set('ncm', ncm)
    return api<{ data: FiscalCatalogItem[] }>(`/api/v1/consulta/cest?${params}`)
  },
  csosn: (q = '', limit = 20) =>
    api<{ data: FiscalCatalogItem[] }>(
      `/api/v1/consulta/csosn?q=${encodeURIComponent(q)}&limit=${limit}`,
    ),
  cfop: (q = '', tipo?: 'ENTRADA' | 'SAIDA', limit = 20) => {
    const params = new URLSearchParams({ limit: String(limit) })
    if (q) params.set('q', q)
    if (tipo) params.set('tipo', tipo)
    return api<{ data: FiscalCatalogItem[] }>(`/api/v1/consulta/cfop?${params}`)
  },
  cstIcms: (q = '', limit = 20) =>
    api<{ data: FiscalCatalogItem[] }>(
      `/api/v1/consulta/cst-icms?q=${encodeURIComponent(q)}&limit=${limit}`,
    ),
  cstPisCofins: (q = '', limit = 20) =>
    api<{ data: FiscalCatalogItem[] }>(
      `/api/v1/consulta/cst-pis-cofins?q=${encodeURIComponent(q)}&limit=${limit}`,
    ),
  cstCbs: (q = '', limit = 20) =>
    api<{ data: FiscalCatalogItem[] }>(
      `/api/v1/consulta/cst-cbs?q=${encodeURIComponent(q)}&limit=${limit}`,
    ),
  cClassTrib: (q = '', limit = 20) =>
    api<{ data: FiscalCatalogItem[] }>(
      `/api/v1/consulta/cclass-trib?q=${encodeURIComponent(q)}&limit=${limit}`,
    ),
  origens: () => api<{ data: FiscalCatalogItem[] }>('/api/v1/consulta/origens-mercadoria'),
}

import { markSessaoServerTouch } from './sessaoTouch'

function readCookie(name: string): string | null {
  const match = document.cookie.match(new RegExp('(?:^|; )' + name.replace(/([.$?*|{}()[\]\\/+^])/g, '\\$1') + '=([^;]*)'))
  return match ? decodeURIComponent(match[1]) : null
}

export const AUTH_EXPIRED_EVENT = 'literp-auth-expired'
export const AUTH_EXPIRED_MSG_KEY = 'literp_auth_msg'

/** Cookie Sanctum: marca se o SPA considera o usuário logado (App controla via listener). */
let sessionLive = false

export function setAuthenticatedSession(live: boolean): void {
  sessionLive = live
}

export function isAuthenticatedSession(): boolean {
  return sessionLive
}

export class ApiError extends Error {
  status: number
  details?: Record<string, string[]>
  payload?: Record<string, unknown>

  constructor(
    message: string,
    status: number,
    details?: Record<string, string[]>,
    payload?: Record<string, unknown>,
  ) {
    super(message)
    this.name = 'ApiError'
    this.status = status
    this.details = details
    this.payload = payload
  }

  get code(): string | undefined {
    const code = this.payload?.code
    return typeof code === 'string' ? code : undefined
  }
}

function notifyAuthExpired(message: string, code?: string): void {
  if (!sessionLive) return
  try {
    sessionStorage.setItem(AUTH_EXPIRED_MSG_KEY, message)
  } catch {
    /* ignore */
  }
  sessionLive = false
  window.dispatchEvent(
    new CustomEvent(AUTH_EXPIRED_EVENT, { detail: { message, code } }),
  )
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
  let data: unknown = null
  if (text) {
    try {
      data = JSON.parse(text)
    } catch {
      // Nginx 504 / HTML de proxy — não quebrar com "Unexpected token <".
      if (!res.ok) {
        const err = new ApiError(
          res.status === 504
            ? 'Tempo esgotado no servidor (504). Se for etiqueta, aguarde e use Reimprimir.'
            : `Erro HTTP ${res.status} (resposta não-JSON).`,
          res.status,
        )
        throw err
      }
      throw new ApiError('Resposta inválida do servidor (não-JSON).', res.status || 500)
    }
  }

  if (!res.ok) {
    let message: string = `Erro HTTP ${res.status}`
    let details: Record<string, string[]> | undefined
    let payload: Record<string, unknown> | undefined
    if (data && typeof data === 'object' && data !== null) {
      const obj = data as Record<string, unknown>
      payload = obj
      if (typeof obj.message === 'string' && obj.message) {
        message = obj.message
      } else if (obj.errors && typeof obj.errors === 'object') {
        details = obj.errors as Record<string, string[]>
        const first = Object.values(details)[0]
        message = Array.isArray(first) ? String(first[0]) : JSON.stringify(obj.errors)
      }
    }

    const authPath =
      path.includes('/auth/login') ||
      path.includes('/auth/mfa/challenge') ||
      path.includes('/auth/mfa/enroll/') ||
      path.includes('/auth/me')
    if (res.status === 401 && sessionLive && !authPath) {
      notifyAuthExpired(message, payload && typeof payload.code === 'string' ? payload.code : undefined)
    }

    throw new ApiError(message, res.status, details, payload)
  }

  if (sessionLive || path.includes('/auth/ping') || path.includes('/auth/me') || path.includes('/auth/login')) {
    markSessaoServerTouch()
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
  is_plataforma?: boolean
  permissions?: string[]
  mfa_enabled?: boolean
}

export function can(user: User | null | undefined, ...perms: string[]): boolean {
  if (!user) return false
  const set = new Set(user.permissions ?? [])
  const plataforma = perms.some((p) => p.startsWith('plataforma.'))
  if (plataforma) {
    return perms.some((p) => set.has(p))
  }
  if (user.is_admin) return true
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
  cst?: string
  ind_nfe?: boolean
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
  cstCbs: (q = '', limit = 40) =>
    api<{ data: FiscalCatalogItem[] }>(
      `/api/v1/consulta/cst-cbs?q=${encodeURIComponent(q)}&limit=${limit}`,
    ),
  cClassTrib: (q = '', limit = 40, cst = '') => {
    const params = new URLSearchParams({ limit: String(limit) })
    if (q) params.set('q', q)
    if (cst) params.set('cst', cst)
    return api<{ data: FiscalCatalogItem[] }>(`/api/v1/consulta/cclass-trib?${params}`)
  },
  cstIpi: (q = '', limit = 40, tipo: 'ENTRADA' | 'SAIDA' = 'SAIDA', modo?: 'tributado' | 'nao_tributado') => {
    const params = new URLSearchParams({ limit: String(limit), tipo })
    if (q) params.set('q', q)
    if (modo) params.set('modo', modo)
    return api<{ data: FiscalCatalogItem[] }>(`/api/v1/consulta/cst-ipi?${params}`)
  },
  cEnq: (q = '', limit = 40, cstIpi = '') => {
    const params = new URLSearchParams({ limit: String(limit) })
    if (q) params.set('q', q)
    if (cstIpi) params.set('cst_ipi', cstIpi)
    return api<{ data: FiscalCatalogItem[] }>(`/api/v1/consulta/c-enq?${params}`)
  },
  origens: () => api<{ data: FiscalCatalogItem[] }>('/api/v1/consulta/origens-mercadoria'),
}

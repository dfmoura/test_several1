/**
 * Identidade canônica LITERP (instalação TRIGGER).
 * Norma espelhada de trigger/43 · docs/IDENTIDADE_TRIGGER.md · padrão de nó trigger/12.
 *
 * Camadas (não misturar):
 *   TRIGGER (fornecedor, atribuição discreta, favicon)
 *     → LITERP (produto = herói da UI)
 *       → EMP (contexto operacional, nunca marca)
 *
 * Não hardcode paths/labels de marca espalhados — consuma este módulo.
 */

export const BRAND = {
  vendor: {
    shortName: 'TRIGGER',
    fullName: 'TRIGGER Data Intelligence',
    legalName: 'TRIGGER DESENVOLVIMENTO PROFISSIONAL LTDA',
    url: 'https://www.triggerti.com',
    colors: {
      navy: '#1a3568',
      green: '#7cb518',
    },
    assets: {
      logo: '/branding/trigger/logo-trigger-mark.svg',
      mark: '/branding/trigger/logo-trigger-mark.svg',
      header: '/branding/trigger/logo-trigger-mark.svg',
    },
  },
  product: {
    name: 'LITERP',
    label: 'Produto',
    tagline: 'Compra · estoque · venda · NF-e',
    logoAlt: 'LITERP',
    byline: 'por Trigger Data Intelligence',
  },
  attribution: {
    /** UI (login, sidebar) — rótulo acima do nome legível */
    interactiveLabel: 'Desenvolvido por',
    /** Documentos/impressos — compacto + marca */
    printLabel: 'Powered by',
    /** PDF / texto puro (sem imagem) */
    printText: 'Powered by TRIGGER',
  },
} as const

export type Brand = typeof BRAND

/** `<title>` canônico: `{produto} · TRIGGER`. */
export function brandDocumentTitle(page?: string): string {
  const base = `${BRAND.product.name} · ${BRAND.vendor.shortName}`
  return page ? `${page} · ${base}` : base
}

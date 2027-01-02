/** Contatos provisórios sugeridos em novos cadastros de cliente. */
export const CONTATO_PADRAO = {
  telefone: '(34) 9880-1651',
  email: 'robertofcarvalho1980@gmail.com',
} as const

type Contato = { email?: string | null; email_xml?: string | null; telefone?: string | null }

const email = (v?: string | null) => (v ?? '').trim().toLowerCase()
const fone = (v?: string | null) => (v ?? '').replace(/\D+/g, '')

/** O e-mail XML / DANFE acompanha o e-mail enquanto ambos forem o padrão. */
export function xmlAcompanhaEmail(c: Contato): boolean {
  return email(c.email) === CONTATO_PADRAO.email && email(c.email_xml) === CONTATO_PADRAO.email
}

/** Contatos reais de um cliente existente que seriam trocados pelo padrão. */
export function contatosSubstituidos(atual: Contato, novo: Contato): string[] {
  const out: string[] = []
  const trocaEmail = (k: 'email' | 'email_xml') =>
    email(novo[k]) === CONTATO_PADRAO.email && email(atual[k]) !== '' && email(atual[k]) !== CONTATO_PADRAO.email
  if (trocaEmail('email')) out.push('E-mail')
  if (trocaEmail('email_xml')) out.push('E-mail XML / DANFE')
  const padrao = fone(CONTATO_PADRAO.telefone)
  if (fone(novo.telefone) === padrao && fone(atual.telefone) !== '' && fone(atual.telefone) !== padrao) {
    out.push('Telefone')
  }
  return out
}

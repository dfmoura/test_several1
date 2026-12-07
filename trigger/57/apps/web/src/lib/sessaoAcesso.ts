/** Política canônica (espelho servidor — ADR-020). */
export const SESSAO_ACESSO = {
  idleMinutes: 30,
  maxUsuariosSimultaneos: 1,
} as const

export function sessaoAcessoLoginHint(): string {
  const teto = SESSAO_ACESSO.maxUsuariosSimultaneos
  const quem = teto === 1 ? '1 conectado' : `até ${teto} conectados`
  return `1 sessão por usuário · ${quem} · inatividade de ${SESSAO_ACESSO.idleMinutes} minutos encerra o acesso (uso contínuo na tela mantém a sessão).`
}

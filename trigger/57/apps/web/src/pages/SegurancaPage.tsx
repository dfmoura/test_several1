import { useCallback, useEffect, useState, type FormEvent } from 'react'
import { useConfirmacao } from '../components/Confirmacao'
import { OtpQr } from '../components/OtpQr'
import { PageHeader } from '../components/PageHeader'
import { api, can, type User } from '../lib/api'

type Props = {
  user: User
  onUserPatch: (patch: Partial<User>) => void
}

type Setup = {
  secret: string
  otpauth_uri: string
}

type SessaoViva = {
  id: number
  name: string
  email: string
  role?: string | null
  visto_em?: string | null
}

export function SegurancaPage({ user, onUserPatch }: Props) {
  const pedirConfirmacao = useConfirmacao()
  const [enabled, setEnabled] = useState(!!user.mfa_enabled)
  const [mfaRequired, setMfaRequired] = useState(false)
  const [recoveryRemaining, setRecoveryRemaining] = useState(0)
  const [setup, setSetup] = useState<Setup | null>(null)
  const [confirmCode, setConfirmCode] = useState('')
  const [recoveryCodes, setRecoveryCodes] = useState<string[] | null>(null)
  const [disablePassword, setDisablePassword] = useState('')
  const [disableCode, setDisableCode] = useState('')
  const [error, setError] = useState<string | null>(null)
  const [okMsg, setOkMsg] = useState<string | null>(null)
  const [busy, setBusy] = useState(false)
  const podeGerirSessoes = can(user, 'usuarios.gerir')
  const [sessoes, setSessoes] = useState<SessaoViva[]>([])
  const [sessaoPolitica, setSessaoPolitica] = useState<{
    idle_minutes?: number
    max_usuarios_simultaneos?: number
    ocupados?: number
  } | null>(null)
  const [sessaoBusy, setSessaoBusy] = useState(false)

  const carregarSessoes = useCallback(async () => {
    if (!podeGerirSessoes) return
    try {
      const res = await api<{
        politica?: {
          idle_minutes?: number
          max_usuarios_simultaneos?: number
          ocupados?: number
        }
        sessoes: SessaoViva[]
      }>('/api/v1/usuarios/sessoes')
      setSessoes(res.sessoes)
      setSessaoPolitica(res.politica ?? null)
    } catch {
      /* sem perm / rede */
    }
  }, [podeGerirSessoes])

  useEffect(() => {
    api<{ mfa_enabled: boolean; mfa_required?: boolean; recovery_remaining: number }>(
      '/api/v1/auth/mfa',
    )
      .then((res) => {
        setEnabled(res.mfa_enabled)
        setMfaRequired(!!res.mfa_required)
        setRecoveryRemaining(res.recovery_remaining)
        onUserPatch({ mfa_enabled: res.mfa_enabled })
      })
      .catch(() => {
        /* ignore */
      })
    void carregarSessoes()
    // sync once on mount
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [])

  async function liberarSessao(id: number, email: string) {
    const ok = await pedirConfirmacao({
      titulo: 'Encerrar sessão',
      mensagem: `Encerrar a sessão ativa de ${email}?`,
      tom: 'danger',
    })
    if (!ok) return
    setSessaoBusy(true)
    setError(null)
    try {
      await api(`/api/v1/usuarios/${id}/liberar-sessao`, { method: 'POST' })
      setOkMsg(`Sessão de ${email} liberada.`)
      await carregarSessoes()
    } catch (err) {
      setError(err instanceof Error ? err.message : 'Falha ao liberar sessão')
    } finally {
      setSessaoBusy(false)
    }
  }

  async function startSetup() {
    setBusy(true)
    setError(null)
    setOkMsg(null)
    setRecoveryCodes(null)
    try {
      const res = await api<Setup>('/api/v1/auth/mfa/setup', { method: 'POST' })
      setSetup(res)
      setConfirmCode('')
    } catch (err) {
      setError(err instanceof Error ? err.message : 'Falha ao iniciar MFA')
    } finally {
      setBusy(false)
    }
  }

  async function confirmSetup(e: FormEvent) {
    e.preventDefault()
    setBusy(true)
    setError(null)
    try {
      const res = await api<{
        mfa_enabled: boolean
        recovery_codes: string[]
        message?: string
      }>('/api/v1/auth/mfa/confirm', {
        method: 'POST',
        body: JSON.stringify({ code: confirmCode }),
      })
      setEnabled(true)
      setSetup(null)
      setRecoveryCodes(res.recovery_codes)
      setRecoveryRemaining(res.recovery_codes.length)
      setOkMsg(res.message ?? 'Authenticator ativado.')
      onUserPatch({ mfa_enabled: true })
    } catch (err) {
      setError(err instanceof Error ? err.message : 'Código inválido')
    } finally {
      setBusy(false)
    }
  }

  async function disableMfa(e: FormEvent) {
    e.preventDefault()
    setBusy(true)
    setError(null)
    setOkMsg(null)
    try {
      await api('/api/v1/auth/mfa/disable', {
        method: 'POST',
        body: JSON.stringify({
          password: disablePassword,
          code: disableCode,
        }),
      })
      setEnabled(false)
      setRecoveryRemaining(0)
      setDisablePassword('')
      setDisableCode('')
      setRecoveryCodes(null)
      setOkMsg('Authenticator desativado. O login volta a ser só e-mail e senha.')
      onUserPatch({ mfa_enabled: false })
    } catch (err) {
      setError(err instanceof Error ? err.message : 'Falha ao desativar')
    } finally {
      setBusy(false)
    }
  }

  const secretGrouped = setup
    ? setup.secret.replace(/(.{4})/g, '$1 ').trim()
    : ''

  return (
    <div className="page desk-page desk-scroll">
      <PageHeader
        title="Segurança"
        description="Dois fatores com Google Authenticator (TOTP) — grátis e compatível com Authy, 1Password e similares."
      />

      <section className="panel">
        <h2>Authenticator</h2>
        <p className="muted">
          Status:{' '}
          <strong data-ok={enabled ? 'true' : undefined}>
            {enabled ? 'Ativo' : 'Desligado'}
          </strong>
          {enabled ? ` · ${recoveryRemaining} código(s) de recuperação restantes` : null}
          {mfaRequired ? ' · obrigatório neste ambiente' : null}
        </p>

        {okMsg && <p className="ok">{okMsg}</p>}
        {error && <p className="err">{error}</p>}

        {!enabled && !setup && (
          <div className="mfa-stack">
            <p>
              {mfaRequired
                ? 'Neste ambiente o Authenticator é obrigatório no login. Se você chegou aqui sem ativá-lo, use a tela de entrada para concluir o cadastro.'
                : 'Recomendado para quem acessa certificado A1, faturamento e administração. Enquanto estiver desligado, o login permanece exatamente como hoje.'}
            </p>
            {!mfaRequired ? (
              <button type="button" disabled={busy} onClick={startSetup}>
                {busy ? 'Preparando…' : 'Ativar Authenticator'}
              </button>
            ) : null}
          </div>
        )}

        {setup && (
          <form className="mfa-stack" onSubmit={confirmSetup}>
            <ol className="mfa-steps">
              <li>
                No Google Authenticator: <strong>+</strong> →{' '}
                <strong>Ler código QR</strong> (ou “Inserir chave de configuração”).
              </li>
              <li>Se o QR falhar, use a chave manual (tipo: baseada em tempo).</li>
              <li>Volte aqui e digite o código de 6 dígitos do app.</li>
            </ol>

            <div className="mfa-setup-grid">
              <OtpQr otpauthUri={setup.otpauth_uri} />
              <div>
                <p className="subhead">Chave manual (sem espaços no app)</p>
                <code className="mfa-secret">{secretGrouped}</code>
                <div className="mfa-actions">
                  <button
                    type="button"
                    className="secondary"
                    onClick={async () => {
                      try {
                        await navigator.clipboard.writeText(setup.secret)
                        setOkMsg('Chave copiada. Cole no Authenticator (tipo: tempo).')
                      } catch {
                        setError('Não foi possível copiar. Selecione a chave e copie manualmente.')
                      }
                    }}
                  >
                    Copiar chave
                  </button>
                </div>
                <p className="muted tiny">
                  Conta: <strong>LITERP</strong> · Chave: cole a copiada · Tipo:{' '}
                  <strong>Baseada em tempo</strong>
                </p>
                <p className="muted tiny">E-mail da conta: {user.email}</p>
              </div>
            </div>

            <label>
              Código de confirmação
              <input
                type="text"
                inputMode="numeric"
                autoComplete="one-time-code"
                maxLength={8}
                value={confirmCode}
                onChange={(e) => setConfirmCode(e.target.value)}
                placeholder="000000"
                required
              />
            </label>

            <div className="mfa-actions">
              <button type="submit" disabled={busy}>
                {busy ? 'Confirmando…' : 'Confirmar e ativar'}
              </button>
              <button
                type="button"
                className="linkish"
                disabled={busy}
                onClick={() => {
                  setSetup(null)
                  setConfirmCode('')
                  setError(null)
                }}
              >
                Cancelar
              </button>
            </div>
          </form>
        )}

        {recoveryCodes && (
          <div className="mfa-recovery-box">
            <h3>Códigos de recuperação</h3>
            <p className="muted">
              Guarde agora — só são mostrados uma vez. Cada código vale uma única vez se
              você perder o celular.
            </p>
            <ul className="mfa-recovery-list">
              {recoveryCodes.map((c) => (
                <li key={c}>
                  <code>{c}</code>
                </li>
              ))}
            </ul>
          </div>
        )}

        {enabled && mfaRequired ? (
          <div className="mfa-stack mfa-disable">
            <h3>Política do ambiente</h3>
            <p className="muted">
              O Authenticator é obrigatório neste ambiente. A desativação self-service
              está bloqueada. Em emergência, use um código de recuperação no login e
              acione o administrador.
            </p>
          </div>
        ) : null}

        {enabled && !mfaRequired ? (
          <form className="mfa-stack mfa-disable" onSubmit={disableMfa}>
            <h3>Desativar</h3>
            <p className="muted">Exige senha da conta e um código atual do app.</p>
            <label>
              Senha
              <input
                type="password"
                autoComplete="current-password"
                value={disablePassword}
                onChange={(e) => setDisablePassword(e.target.value)}
                required
              />
            </label>
            <label>
              Código do Authenticator
              <input
                type="text"
                inputMode="numeric"
                autoComplete="one-time-code"
                value={disableCode}
                onChange={(e) => setDisableCode(e.target.value)}
                required
              />
            </label>
            <button type="submit" className="danger-outline" disabled={busy}>
              {busy ? 'Desativando…' : 'Desativar Authenticator'}
            </button>
          </form>
        ) : null}
      </section>

      {podeGerirSessoes ? (
        <section className="panel">
          <div className="nf-lista-head">
            <h2>Sessões ativas</h2>
            <p className="muted nf-lista-meta">
              {sessaoPolitica
                ? `${sessaoPolitica.ocupados ?? sessoes.length}/${sessaoPolitica.max_usuarios_simultaneos ?? '—'} assento(s) · idle ${sessaoPolitica.idle_minutes ?? '—'} min`
                : 'Liberação administrativa (P2-05)'}
            </p>
          </div>
          {sessoes.length === 0 ? (
            <p className="muted">Nenhuma sessão viva no momento.</p>
          ) : (
            <table className="itens">
              <thead>
                <tr>
                  <th>Usuário</th>
                  <th>Papel</th>
                  <th>Visto</th>
                  <th />
                </tr>
              </thead>
              <tbody>
                {sessoes.map((s) => (
                  <tr key={s.id}>
                    <td>
                      <strong>{s.name}</strong>
                      <div className="muted tiny">{s.email}</div>
                    </td>
                    <td>{s.role ?? '—'}</td>
                    <td className="muted tiny">
                      {s.visto_em ? new Date(s.visto_em).toLocaleString('pt-BR') : '—'}
                    </td>
                    <td>
                      <button
                        type="button"
                        className="secondary"
                        disabled={sessaoBusy || s.id === user.id}
                        title={s.id === user.id ? 'Sua sessão atual' : 'Encerrar sessão'}
                        onClick={() => void liberarSessao(s.id, s.email)}
                      >
                        Liberar
                      </button>
                    </td>
                  </tr>
                ))}
              </tbody>
            </table>
          )}
          <div className="mfa-actions" style={{ marginTop: '0.75rem' }}>
            <button type="button" className="linkish" disabled={sessaoBusy} onClick={() => void carregarSessoes()}>
              Atualizar lista
            </button>
          </div>
        </section>
      ) : null}
    </div>
  )
}

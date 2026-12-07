import { useEffect, useState, type FormEvent } from 'react'
import {
  api,
  ApiError,
  AUTH_EXPIRED_MSG_KEY,
  setAuthenticatedSession,
  type User,
} from '../lib/api'
import { BRAND } from '../lib/brand'
import { sessaoAcessoLoginHint } from '../lib/sessaoAcesso'
import { TriggerAttribution, TriggerByline } from '../components/TriggerAttribution'

type Props = {
  onLoggedIn: (user: User) => void
}

type Step = 'credentials' | 'mfa'

type SessaoInfo = {
  idle_minutes?: number
  max_usuarios_simultaneos?: number
}

export function LoginPage({ onLoggedIn }: Props) {
  const [step, setStep] = useState<Step>('credentials')
  const [email, setEmail] = useState('admin@literp.local')
  const [password, setPassword] = useState('Admin@Literp57')
  const [code, setCode] = useState('')
  const [recoveryCode, setRecoveryCode] = useState('')
  const [useRecovery, setUseRecovery] = useState(false)
  const [error, setError] = useState<string | null>(null)
  const [errorTone, setErrorTone] = useState<'error' | 'warning'>('error')
  const [takeover, setTakeover] = useState(false)
  const [busy, setBusy] = useState(false)

  useEffect(() => {
    try {
      const msg = sessionStorage.getItem(AUTH_EXPIRED_MSG_KEY)
      if (msg) {
        sessionStorage.removeItem(AUTH_EXPIRED_MSG_KEY)
        setError(msg)
        setErrorTone('warning')
      }
    } catch {
      /* ignore */
    }
  }, [])

  function handleConflict(err: unknown): boolean {
    if (err instanceof ApiError && err.status === 409) {
      const pode =
        err.code === 'SESSAO_OCUPADA' || err.payload?.pode_encerrar_anterior === true
      if (pode) {
        setTakeover(true)
        setErrorTone('warning')
        setError(err.message)
        return true
      }
      setTakeover(false)
      setErrorTone(err.code === 'SESSOES_LIMITE' ? 'warning' : 'error')
      setError(err.message)
      return true
    }
    return false
  }

  async function entrar(encerrarSessaoAnterior: boolean) {
    setBusy(true)
    setError(null)
    setErrorTone('error')
    try {
      const res = await api<{ user?: User; mfa_required?: boolean; sessao?: SessaoInfo }>(
        '/api/v1/auth/login',
        {
          method: 'POST',
          body: JSON.stringify({
            email,
            password,
            encerrar_sessao_anterior: encerrarSessaoAnterior,
          }),
        },
      )
      if (res.mfa_required) {
        setStep('mfa')
        setCode('')
        setRecoveryCode('')
        setUseRecovery(false)
        setTakeover(false)
        return
      }
      if (res.user) {
        setAuthenticatedSession(true)
        setTakeover(false)
        onLoggedIn(res.user)
      }
    } catch (err) {
      if (handleConflict(err)) return
      setTakeover(false)
      setError(err instanceof Error ? err.message : 'Falha no login')
    } finally {
      setBusy(false)
    }
  }

  async function submitCredentials(e: FormEvent) {
    e.preventDefault()
    await entrar(takeover)
  }

  async function submitMfa(e: FormEvent) {
    e.preventDefault()
    setBusy(true)
    setError(null)
    setErrorTone('error')
    try {
      const body = useRecovery
        ? { recovery_code: recoveryCode, encerrar_sessao_anterior: takeover }
        : { code, encerrar_sessao_anterior: takeover }
      const res = await api<{ user: User }>('/api/v1/auth/mfa/challenge', {
        method: 'POST',
        body: JSON.stringify(body),
      })
      setAuthenticatedSession(true)
      setTakeover(false)
      onLoggedIn(res.user)
    } catch (err) {
      if (handleConflict(err)) return
      setTakeover(false)
      setError(err instanceof Error ? err.message : 'Código inválido')
    } finally {
      setBusy(false)
    }
  }

  function backToCredentials() {
    setStep('credentials')
    setError(null)
    setErrorTone('error')
    setTakeover(false)
    setCode('')
    setRecoveryCode('')
  }

  if (step === 'mfa') {
    return (
      <div className="login-wrap">
        <div className="login-stack">
          <form className="login-card" onSubmit={submitMfa}>
            <p className="brand">{BRAND.product.name}</p>
            <TriggerByline className="login-product-byline" />
            <h1>Authenticator</h1>
            <p className="muted">
              Digite o código de 6 dígitos do Google Authenticator (ou app compatível).
            </p>

            {!useRecovery ? (
              <label>
                Código
                <input
                  type="text"
                  inputMode="numeric"
                  autoComplete="one-time-code"
                  pattern="[0-9 ]*"
                  maxLength={8}
                  value={code}
                  onChange={(e) => {
                    setCode(e.target.value)
                    setTakeover(false)
                  }}
                  placeholder="000000"
                  required
                  autoFocus
                />
              </label>
            ) : (
              <label>
                Código de recuperação
                <input
                  type="text"
                  autoComplete="off"
                  value={recoveryCode}
                  onChange={(e) => {
                    setRecoveryCode(e.target.value)
                    setTakeover(false)
                  }}
                  placeholder="XXXX-XXXX"
                  required
                  autoFocus
                />
              </label>
            )}

            {error && (
              <p className={errorTone === 'warning' ? 'warn' : 'err'} role="status">
                {error}
              </p>
            )}

            {takeover && (
              <p className="login-takeover" role="status">
                Há uma sessão aberta com este usuário. Confirme para encerrar a anterior e
                entrar aqui.
              </p>
            )}

            <button type="submit" disabled={busy}>
              {busy
                ? takeover
                  ? 'Encerrando sessão anterior…'
                  : 'Verificando…'
                : takeover
                  ? 'Encerrar sessão anterior e entrar'
                  : 'Confirmar'}
            </button>

            <div className="mfa-login-actions">
              <button
                type="button"
                className="linkish"
                onClick={() => {
                  setUseRecovery((v) => !v)
                  setError(null)
                  setTakeover(false)
                }}
              >
                {useRecovery ? 'Usar código do app' : 'Usar código de recuperação'}
              </button>
              <button type="button" className="linkish" onClick={backToCredentials}>
                Voltar
              </button>
            </div>
          </form>
          <TriggerAttribution variant="interactive" className="login-trigger-footer" />
        </div>
      </div>
    )
  }

  return (
    <div className="login-wrap">
      <div className="login-stack">
        <form className="login-card" onSubmit={submitCredentials}>
          <p className="brand">{BRAND.product.name}</p>
          <TriggerByline className="login-product-byline" />
          <h1>Entrar</h1>
          <p className="muted">{BRAND.product.tagline}</p>
          <label>
            E-mail
            <input
              type="email"
              value={email}
              onChange={(e) => {
                setEmail(e.target.value)
                setTakeover(false)
              }}
              autoComplete="username"
              required
            />
          </label>
          <label>
            Senha
            <input
              type="password"
              value={password}
              onChange={(e) => {
                setPassword(e.target.value)
                setTakeover(false)
              }}
              autoComplete="current-password"
              required
            />
          </label>
          {error && (
            <p className={errorTone === 'warning' ? 'warn' : 'err'} role="status">
              {error}
            </p>
          )}
          {takeover && (
            <p className="login-takeover" role="status">
              Há uma sessão aberta com este usuário (outro computador, outra aba ou um acesso
              que não foi encerrado). Confirme acima para encerrar a anterior e entrar aqui.
            </p>
          )}
          <button type="submit" disabled={busy}>
            {busy
              ? takeover
                ? 'Encerrando sessão anterior…'
                : 'Entrando…'
              : takeover
                ? 'Encerrar sessão anterior e entrar'
                : 'Entrar'}
          </button>
          <p className="login-idle-hint">{sessaoAcessoLoginHint()}</p>
        </form>
        <TriggerAttribution variant="interactive" className="login-trigger-footer" />
      </div>
    </div>
  )
}

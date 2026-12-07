import { useEffect, useState, type FormEvent } from 'react'
import { OtpQr } from '../components/OtpQr'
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

type LicencaSnap = {
  enforce?: boolean
  status?: string
  dias_restantes?: number | null
  mensagem?: string | null
}

type Props = {
  onLoggedIn: (user: User, licenca?: LicencaSnap | null) => void
}

type Step = 'credentials' | 'mfa' | 'enroll' | 'recovery'

type SessaoInfo = {
  idle_minutes?: number
  max_usuarios_simultaneos?: number
}

type EnrollSetup = {
  secret: string
  otpauth_uri: string
  account?: string
}

export function LoginPage({ onLoggedIn }: Props) {
  const [step, setStep] = useState<Step>('credentials')
  const [email, setEmail] = useState('admin@literp.local')
  const [password, setPassword] = useState('Admin@Literp57')
  const [code, setCode] = useState('')
  const [recoveryCode, setRecoveryCode] = useState('')
  const [useRecovery, setUseRecovery] = useState(false)
  const [enrollSetup, setEnrollSetup] = useState<EnrollSetup | null>(null)
  const [enrollCode, setEnrollCode] = useState('')
  const [recoveryCodes, setRecoveryCodes] = useState<string[] | null>(null)
  const [pendingUser, setPendingUser] = useState<User | null>(null)
  const [pendingLicenca, setPendingLicenca] = useState<LicencaSnap | null>(null)
  const [error, setError] = useState<string | null>(null)
  const [errorTone, setErrorTone] = useState<'error' | 'warning'>('error')
  const [okMsg, setOkMsg] = useState<string | null>(null)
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

  useEffect(() => {
    if (step !== 'enroll' || enrollSetup) return
    let cancelled = false
    ;(async () => {
      setBusy(true)
      setError(null)
      try {
        const res = await api<EnrollSetup>('/api/v1/auth/mfa/enroll/setup', {
          method: 'POST',
        })
        if (!cancelled) {
          setEnrollSetup(res)
          setEnrollCode('')
        }
      } catch (err) {
        if (!cancelled) {
          setError(
            err instanceof Error
              ? err.message
              : 'Não foi possível iniciar o Authenticator. Faça login novamente.',
          )
          setStep('credentials')
        }
      } finally {
        if (!cancelled) setBusy(false)
      }
    })()
    return () => {
      cancelled = true
    }
  }, [step, enrollSetup])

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
    setOkMsg(null)
    try {
      const res = await api<{
        user?: User
        mfa_required?: boolean
        mfa_enrollment_required?: boolean
        sessao?: SessaoInfo
        licenca?: LicencaSnap
      }>('/api/v1/auth/login', {
        method: 'POST',
        body: JSON.stringify({
          email,
          password,
          encerrar_sessao_anterior: encerrarSessaoAnterior,
        }),
      })
      if (res.mfa_required) {
        setStep('mfa')
        setCode('')
        setRecoveryCode('')
        setUseRecovery(false)
        setTakeover(false)
        return
      }
      if (res.mfa_enrollment_required) {
        setStep('enroll')
        setEnrollSetup(null)
        setEnrollCode('')
        setRecoveryCodes(null)
        setPendingUser(null)
        setTakeover(false)
        return
      }
      if (res.user) {
        setAuthenticatedSession(true)
        setTakeover(false)
        onLoggedIn(res.user, res.licenca ?? null)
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
      const res = await api<{ user: User; licenca?: LicencaSnap }>(
        '/api/v1/auth/mfa/challenge',
        {
          method: 'POST',
          body: JSON.stringify(body),
        },
      )
      setAuthenticatedSession(true)
      setTakeover(false)
      onLoggedIn(res.user, res.licenca ?? null)
    } catch (err) {
      if (handleConflict(err)) return
      setTakeover(false)
      setError(err instanceof Error ? err.message : 'Código inválido')
    } finally {
      setBusy(false)
    }
  }

  async function submitEnroll(e: FormEvent) {
    e.preventDefault()
    setBusy(true)
    setError(null)
    setErrorTone('error')
    setOkMsg(null)
    try {
      const res = await api<{
        user: User
        recovery_codes: string[]
        message?: string
        licenca?: LicencaSnap
      }>('/api/v1/auth/mfa/enroll/confirm', {
        method: 'POST',
        body: JSON.stringify({
          code: enrollCode,
          encerrar_sessao_anterior: takeover,
        }),
      })
      setAuthenticatedSession(true)
      setTakeover(false)
      setPendingUser(res.user)
      setPendingLicenca(res.licenca ?? null)
      setRecoveryCodes(res.recovery_codes)
      setOkMsg(res.message ?? 'Authenticator ativado.')
      setStep('recovery')
    } catch (err) {
      if (handleConflict(err)) return
      setTakeover(false)
      setError(err instanceof Error ? err.message : 'Código inválido')
    } finally {
      setBusy(false)
    }
  }

  function finishRecovery() {
    if (pendingUser) {
      onLoggedIn(pendingUser, pendingLicenca)
    }
  }

  function backToCredentials() {
    setStep('credentials')
    setError(null)
    setErrorTone('error')
    setOkMsg(null)
    setTakeover(false)
    setCode('')
    setRecoveryCode('')
    setEnrollSetup(null)
    setEnrollCode('')
    setRecoveryCodes(null)
    setPendingUser(null)
  }

  const secretGrouped = enrollSetup
    ? enrollSetup.secret.replace(/(.{4})/g, '$1 ').trim()
    : ''

  if (step === 'recovery' && recoveryCodes && pendingUser) {
    return (
      <div className="login-wrap">
        <div className="login-stack">
          <div className="login-card">
            <p className="brand">{BRAND.product.name}</p>
            <TriggerByline className="login-product-byline" />
            <h1>Códigos de recuperação</h1>
            <p className="muted">
              Guarde agora — só são mostrados uma vez. Cada código vale uma única vez se
              você perder o celular.
            </p>
            {okMsg && <p className="ok">{okMsg}</p>}
            <ul className="mfa-recovery-list">
              {recoveryCodes.map((c) => (
                <li key={c}>
                  <code>{c}</code>
                </li>
              ))}
            </ul>
            <button type="button" onClick={finishRecovery}>
              Entendi — entrar no sistema
            </button>
          </div>
          <TriggerAttribution variant="interactive" className="login-trigger-footer" />
        </div>
      </div>
    )
  }

  if (step === 'enroll') {
    return (
      <div className="login-wrap">
        <div className="login-stack">
          <form className="login-card login-card--enroll" onSubmit={submitEnroll}>
            <p className="brand">{BRAND.product.name}</p>
            <TriggerByline className="login-product-byline" />
            <h1>Ativar Authenticator</h1>
            <p className="muted">
              Neste ambiente o segundo fator é obrigatório. Escaneie o QR no Google
              Authenticator (ou app compatível) e confirme o código para entrar.
            </p>

            {enrollSetup ? (
              <>
                <ol className="mfa-steps">
                  <li>
                    No app: <strong>+</strong> → <strong>Ler código QR</strong> (ou inserir
                    chave).
                  </li>
                  <li>Se o QR falhar, use a chave manual (tipo: baseada em tempo).</li>
                  <li>Digite o código de 6 dígitos gerado pelo app.</li>
                </ol>

                <div className="mfa-setup-grid">
                  <OtpQr otpauthUri={enrollSetup.otpauth_uri} size={200} />
                  <div>
                    <p className="subhead">Chave manual</p>
                    <code className="mfa-secret">{secretGrouped}</code>
                    <div className="mfa-actions">
                      <button
                        type="button"
                        className="secondary"
                        onClick={async () => {
                          try {
                            await navigator.clipboard.writeText(enrollSetup.secret)
                            setOkMsg('Chave copiada. Cole no Authenticator (tipo: tempo).')
                          } catch {
                            setError(
                              'Não foi possível copiar. Selecione a chave e copie manualmente.',
                            )
                          }
                        }}
                      >
                        Copiar chave
                      </button>
                    </div>
                    <p className="muted tiny">
                      Conta: <strong>LITERP</strong>
                      {enrollSetup.account ? ` · ${enrollSetup.account}` : null}
                    </p>
                  </div>
                </div>

                <label>
                  Código de confirmação
                  <input
                    type="text"
                    inputMode="numeric"
                    autoComplete="one-time-code"
                    pattern="[0-9 ]*"
                    maxLength={8}
                    value={enrollCode}
                    onChange={(e) => {
                      setEnrollCode(e.target.value)
                      setTakeover(false)
                    }}
                    placeholder="000000"
                    required
                    autoFocus
                  />
                </label>
              </>
            ) : (
              <p className="muted">Preparando QR do Authenticator…</p>
            )}

            {okMsg && <p className="ok">{okMsg}</p>}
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

            <button type="submit" disabled={busy || !enrollSetup}>
              {busy
                ? takeover
                  ? 'Encerrando sessão anterior…'
                  : 'Confirmando…'
                : takeover
                  ? 'Encerrar sessão anterior e entrar'
                  : 'Confirmar e entrar'}
            </button>

            <div className="mfa-login-actions">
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

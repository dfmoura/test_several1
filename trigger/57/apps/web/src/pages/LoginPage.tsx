import { useState, type FormEvent } from 'react'
import { api, type User } from '../lib/api'

type Props = {
  onLoggedIn: (user: User) => void
}

export function LoginPage({ onLoggedIn }: Props) {
  const [email, setEmail] = useState('admin@literp.local')
  const [password, setPassword] = useState('Admin@Literp57')
  const [error, setError] = useState<string | null>(null)
  const [busy, setBusy] = useState(false)

  async function submit(e: FormEvent) {
    e.preventDefault()
    setBusy(true)
    setError(null)
    try {
      const res = await api<{ user: User }>('/api/v1/auth/login', {
        method: 'POST',
        body: JSON.stringify({ email, password }),
      })
      onLoggedIn(res.user)
    } catch (err) {
      setError(err instanceof Error ? err.message : 'Falha no login')
    } finally {
      setBusy(false)
    }
  }

  return (
    <div className="login-wrap">
      <form className="login-card" onSubmit={submit}>
        <p className="brand">LITERP</p>
        <h1>Entrar no ERP lite</h1>
        <p className="muted">
          Receber NF de compra, controlar estoque, vender e emitir NF-e — uma empresa por instalação.
        </p>
        <label>
          E-mail
          <input
            type="email"
            value={email}
            onChange={(e) => setEmail(e.target.value)}
            autoComplete="username"
            required
          />
        </label>
        <label>
          Senha
          <input
            type="password"
            value={password}
            onChange={(e) => setPassword(e.target.value)}
            autoComplete="current-password"
            required
          />
        </label>
        {error && <p className="err">{error}</p>}
        <button type="submit" disabled={busy}>
          {busy ? 'Entrando…' : 'Entrar'}
        </button>
      </form>
    </div>
  )
}

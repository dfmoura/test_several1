import { useEffect, useState } from 'react'
import { BrowserRouter, Navigate, Route, Routes } from 'react-router-dom'
import { SessaoIdleBanner } from './components/SessaoIdleBanner'
import { Shell } from './components/Shell'
import {
  api,
  AUTH_EXPIRED_EVENT,
  setAuthenticatedSession,
  type User,
} from './lib/api'
import { brandDocumentTitle } from './lib/brand'
import { resolveSessaoPolitica } from './lib/sessaoPresenca'
import { CertificadoA1Page } from './pages/CertificadoA1Page'
import { ClientesPage } from './pages/ClientesPage'
import { EmpresaPage } from './pages/EmpresaPage'
import { IntegracoesPage } from './pages/IntegracoesPage'
import { EntradasPage } from './pages/EntradasPage'
import { EstoquePage } from './pages/EstoquePage'
import { FornecedoresPage } from './pages/FornecedoresPage'
import { LoginPage } from './pages/LoginPage'
import { PainelPage } from './pages/PainelPage'
import { SegurancaPage } from './pages/SegurancaPage'
import { AuditoriaPage } from './pages/AuditoriaPage'
import { DanfePage } from './pages/DanfePage'
import { ProdutosPage } from './pages/ProdutosPage'
import { CheckoutPublicPage } from './pages/CheckoutPublicPage'
import { TitulosPage } from './pages/TitulosPage'
import { VendasPage } from './pages/VendasPage'
import './App.css'

type SessaoInfo = {
  idle_minutes?: number
  max_usuarios_simultaneos?: number
}

export default function App() {
  const [user, setUser] = useState<User | null>(null)
  const [sessao, setSessao] = useState<SessaoInfo | null>(null)
  const [booting, setBooting] = useState(true)

  useEffect(() => {
    document.title = brandDocumentTitle()
  }, [])

  useEffect(() => {
    api<{ user: User | null; sessao?: SessaoInfo }>('/api/v1/auth/me')
      .then((res) => {
        setUser(res.user)
        setSessao(res.sessao ?? null)
        setAuthenticatedSession(!!res.user)
      })
      .catch(() => {
        setUser(null)
        setAuthenticatedSession(false)
      })
      .finally(() => setBooting(false))
  }, [])

  useEffect(() => {
    function onExpired() {
      setUser(null)
      setAuthenticatedSession(false)
    }
    window.addEventListener(AUTH_EXPIRED_EVENT, onExpired)
    return () => window.removeEventListener(AUTH_EXPIRED_EVENT, onExpired)
  }, [])

  async function logout() {
    try {
      await api('/api/v1/auth/logout', { method: 'POST' })
    } catch {
      /* ignore */
    }
    setAuthenticatedSession(false)
    setUser(null)
  }

  function handleLoggedIn(next: User) {
    setAuthenticatedSession(true)
    setUser(next)
    api<{ user: User | null; sessao?: SessaoInfo }>('/api/v1/auth/me')
      .then((res) => setSessao(res.sessao ?? null))
      .catch(() => setSessao(null))
  }

  function patchUser(patch: Partial<User>) {
    setUser((prev) => (prev ? { ...prev, ...patch } : prev))
  }

  const politica = resolveSessaoPolitica(sessao)

  if (booting) {
    return (
      <div className="login-wrap">
        <p className="muted">Carregando LITERP…</p>
      </div>
    )
  }

  return (
    <BrowserRouter>
      {user && (
        <SessaoIdleBanner enabled idleMinutes={politica.idleMinutes} />
      )}
      <Routes>
        <Route path="p/:token" element={<CheckoutPublicPage />} />
        {!user ? (
          <Route path="*" element={<LoginPage onLoggedIn={handleLoggedIn} />} />
        ) : (
          <Route element={<Shell user={user} onLogout={logout} />}>
            <Route index element={<PainelPage user={user} />} />
            <Route path="empresa" element={<EmpresaPage />} />
            <Route path="certificado-a1" element={<CertificadoA1Page />} />
            <Route path="integracoes" element={<IntegracoesPage />} />
            <Route path="entradas" element={<EntradasPage />} />
            <Route path="estoque" element={<EstoquePage user={user} />} />
            <Route path="produtos" element={<ProdutosPage user={user} />} />
            <Route path="clientes" element={<ClientesPage />} />
            <Route path="fornecedores" element={<FornecedoresPage />} />
            <Route path="vendas" element={<VendasPage />} />
            <Route path="titulos" element={<TitulosPage user={user} />} />
            <Route path="titulos/:fatId/danfe" element={<DanfePage />} />
            <Route path="auditoria" element={<AuditoriaPage />} />
            <Route
              path="seguranca"
              element={<SegurancaPage user={user} onUserPatch={patchUser} />}
            />
            <Route path="*" element={<Navigate to="/" replace />} />
          </Route>
        )}
      </Routes>
    </BrowserRouter>
  )
}

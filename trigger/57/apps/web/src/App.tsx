import { useCallback, useEffect, useState } from 'react'
import { BrowserRouter, Navigate, Route, Routes } from 'react-router-dom'
import { ConfirmacaoProvider } from './components/Confirmacao'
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
import { FinanceiroPage } from './pages/FinanceiroPage'
import { NfsePage } from './pages/NfsePage'
import { FornecedoresPage } from './pages/FornecedoresPage'
import { LoginPage } from './pages/LoginPage'
import { FaturamentoPage } from './pages/FaturamentoPage'
import { PainelPage } from './pages/PainelPage'
import { SegurancaPage } from './pages/SegurancaPage'
import { AuditoriaPage } from './pages/AuditoriaPage'
import { BacklogPage } from './pages/BacklogPage'
import { DanfePage } from './pages/DanfePage'
import { SetupFiscalFichaPage } from './pages/SetupFiscalFichaPage'
import { ProdutosPage } from './pages/ProdutosPage'
import { CheckoutPublicPage } from './pages/CheckoutPublicPage'
import { TitulosPage } from './pages/TitulosPage'
import { VendasPage } from './pages/VendasPage'
import {
  LicencaQuitacaoPage,
  type LicencaSnap,
} from './pages/LicencaQuitacaoPage'
import { PlataformaLicencaPage } from './pages/PlataformaLicencaPage'
import './App.css'

type SessaoInfo = {
  idle_minutes?: number
  max_usuarios_simultaneos?: number
}

export default function App() {
  const [user, setUser] = useState<User | null>(null)
  const [sessao, setSessao] = useState<SessaoInfo | null>(null)
  const [licenca, setLicenca] = useState<LicencaSnap | null>(null)
  const [booting, setBooting] = useState(true)

  useEffect(() => {
    document.title = brandDocumentTitle()
  }, [])

  useEffect(() => {
    api<{ user: User | null; sessao?: SessaoInfo; licenca?: LicencaSnap }>('/api/v1/auth/me')
      .then((res) => {
        setUser(res.user)
        setSessao(res.sessao ?? null)
        setLicenca(res.licenca ?? null)
        setAuthenticatedSession(!!res.user)
      })
      .catch(() => {
        setUser(null)
        setLicenca(null)
        setAuthenticatedSession(false)
      })
      .finally(() => setBooting(false))
  }, [])

  useEffect(() => {
    function onExpired() {
      setUser(null)
      setLicenca(null)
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
    setLicenca(null)
  }

  function handleLoggedIn(next: User, snap?: LicencaSnap | null) {
    setAuthenticatedSession(true)
    setUser(next)
    if (snap) setLicenca(snap)
    api<{ user: User | null; sessao?: SessaoInfo; licenca?: LicencaSnap }>('/api/v1/auth/me')
      .then((res) => {
        setSessao(res.sessao ?? null)
        setLicenca(res.licenca ?? null)
      })
      .catch(() => setSessao(null))
  }

  function patchUser(patch: Partial<User>) {
    setUser((prev) => (prev ? { ...prev, ...patch } : prev))
  }

  const onLicenca = useCallback((snap: LicencaSnap) => {
    setLicenca(snap)
  }, [])

  const politica = resolveSessaoPolitica(sessao)
  const bloqueado = !!user && licenca?.status === 'bloqueado' && !user.is_plataforma

  if (booting) {
    return (
      <div className="login-wrap">
        <p className="muted">Carregando LITERP…</p>
      </div>
    )
  }

  return (
    <ConfirmacaoProvider>
      <BrowserRouter>
      {user && !bloqueado && (
        <SessaoIdleBanner enabled idleMinutes={politica.idleMinutes} />
      )}
      <Routes>
        <Route path="p/:token" element={<CheckoutPublicPage />} />
        {!user ? (
          <Route
            path="*"
            element={
              <LoginPage
                onLoggedIn={(u, snap) => handleLoggedIn(u, snap ?? null)}
              />
            }
          />
        ) : bloqueado ? (
          <Route
            path="*"
            element={
              <LicencaQuitacaoPage
                user={user}
                licenca={licenca ?? { status: 'bloqueado' }}
                onLicenca={onLicenca}
                onLogout={logout}
              />
            }
          />
        ) : (
          <Route
            element={
              <Shell user={user} onLogout={logout} licenca={licenca} />
            }
          >
            <Route index element={<PainelPage user={user} />} />
            <Route path="faturamento" element={<FaturamentoPage />} />
            <Route path="empresa" element={<EmpresaPage />} />
            <Route path="empresa/setup-fiscal/ficha" element={<SetupFiscalFichaPage />} />
            <Route path="certificado-a1" element={<CertificadoA1Page />} />
            <Route path="integracoes" element={<IntegracoesPage />} />
            <Route path="entradas" element={<EntradasPage />} />
            <Route path="nfse" element={<NfsePage user={user} />} />
            <Route path="financeiro" element={<FinanceiroPage user={user} />} />
            <Route path="estoque" element={<EstoquePage user={user} />} />
            <Route path="produtos" element={<ProdutosPage user={user} />} />
            <Route path="clientes" element={<ClientesPage />} />
            <Route path="fornecedores" element={<FornecedoresPage />} />
            <Route path="vendas" element={<VendasPage user={user} />} />
            <Route path="titulos" element={<TitulosPage user={user} />} />
            <Route path="titulos/:fatId/danfe" element={<DanfePage />} />
            <Route path="entradas/:entradaId/danfe" element={<DanfePage />} />
            <Route path="auditoria" element={<AuditoriaPage />} />
            <Route path="backlog" element={<BacklogPage />} />
            <Route
              path="seguranca"
              element={<SegurancaPage user={user} onUserPatch={patchUser} />}
            />
            <Route
              path="licenca"
              element={
                <LicencaQuitacaoPage
                  user={user}
                  licenca={licenca ?? { status: 'aviso' }}
                  onLicenca={onLicenca}
                  onLogout={logout}
                  variant="aviso"
                />
              }
            />
            <Route
              path="plataforma/licenca"
              element={<PlataformaLicencaPage user={user} />}
            />
            <Route path="*" element={<Navigate to="/" replace />} />
          </Route>
        )}
      </Routes>
      </BrowserRouter>
    </ConfirmacaoProvider>
  )
}

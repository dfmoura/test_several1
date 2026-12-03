import { useEffect, useState } from 'react'
import { BrowserRouter, Navigate, Route, Routes } from 'react-router-dom'
import { Shell } from './components/Shell'
import { api, type User } from './lib/api'
import { CertificadoA1Page } from './pages/CertificadoA1Page'
import { ClientesPage } from './pages/ClientesPage'
import { EmpresaPage } from './pages/EmpresaPage'
import { EntradasPage } from './pages/EntradasPage'
import { EstoquePage } from './pages/EstoquePage'
import { FornecedoresPage } from './pages/FornecedoresPage'
import { LoginPage } from './pages/LoginPage'
import { PainelPage } from './pages/PainelPage'
import { AuditoriaPage } from './pages/AuditoriaPage'
import { DanfePage } from './pages/DanfePage'
import { ProdutosPage } from './pages/ProdutosPage'
import { TitulosPage } from './pages/TitulosPage'
import { VendasPage } from './pages/VendasPage'
import './App.css'

export default function App() {
  const [user, setUser] = useState<User | null>(null)
  const [booting, setBooting] = useState(true)

  useEffect(() => {
    api<{ user: User | null }>('/api/v1/auth/me')
      .then((res) => setUser(res.user))
      .catch(() => setUser(null))
      .finally(() => setBooting(false))
  }, [])

  async function logout() {
    try {
      await api('/api/v1/auth/logout', { method: 'POST' })
    } catch {
      /* ignore */
    }
    setUser(null)
  }

  if (booting) {
    return (
      <div className="login-wrap">
        <p className="muted">Carregando LITERP…</p>
      </div>
    )
  }

  if (!user) {
    return <LoginPage onLoggedIn={setUser} />
  }

  return (
    <BrowserRouter>
      <Routes>
        <Route element={<Shell user={user} onLogout={logout} />}>
          <Route index element={<PainelPage user={user} />} />
          <Route path="empresa" element={<EmpresaPage />} />
          <Route path="certificado-a1" element={<CertificadoA1Page />} />
          <Route path="entradas" element={<EntradasPage />} />
          <Route path="estoque" element={<EstoquePage user={user} />} />
          <Route path="produtos" element={<ProdutosPage user={user} />} />
          <Route path="clientes" element={<ClientesPage />} />
          <Route path="fornecedores" element={<FornecedoresPage />} />
          <Route path="vendas" element={<VendasPage />} />
          <Route path="titulos" element={<TitulosPage />} />
          <Route path="titulos/:fatId/danfe" element={<DanfePage />} />
          <Route path="auditoria" element={<AuditoriaPage />} />
          <Route path="*" element={<Navigate to="/" replace />} />
        </Route>
      </Routes>
    </BrowserRouter>
  )
}

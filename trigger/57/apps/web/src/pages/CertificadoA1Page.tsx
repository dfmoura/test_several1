import { useEffect, useState, type FormEvent } from 'react'
import { useConfirmacao } from '../components/Confirmacao'
import { api } from '../lib/api'

type Certificado = {
  presente: boolean
  arquivo_nome?: string
  subject_cn?: string
  issuer_cn?: string
  fingerprint_sha256?: string
  cnpj_certificado_formatado?: string | null
  cnpj_identico?: boolean
  valido_de?: string
  valido_ate?: string
  status?: string
  dias_para_vencer?: number | null
  tem_cadeia?: boolean
  aviso_cadeia?: string | null
  aviso_cnpj?: string | null
  aviso?: string
  apto?: boolean
  uploaded_at?: string
}

export function CertificadoA1Page() {
  const pedirConfirmacao = useConfirmacao()
  const [cert, setCert] = useState<Certificado | null>(null)
  const [senha, setSenha] = useState('')
  const [arquivo, setArquivo] = useState<File | null>(null)
  const [busy, setBusy] = useState(false)
  const [msg, setMsg] = useState<string | null>(null)
  const [error, setError] = useState<string | null>(null)

  async function load() {
    const res = await api<{ certificado: Certificado | null }>('/api/v1/empresa/certificado-a1')
    setCert(res.certificado)
  }

  useEffect(() => {
    load().catch((err) => setError(err instanceof Error ? err.message : 'Erro'))
  }, [])

  async function enviar(e: FormEvent) {
    e.preventDefault()
    if (!arquivo) {
      setError('Selecione o arquivo .pfx/.p12.')
      return
    }
    setBusy(true)
    setError(null)
    setMsg(null)
    try {
      const body = new FormData()
      body.append('arquivo', arquivo)
      body.append('senha', senha)
      const res = await api<{ certificado: Certificado }>('/api/v1/empresa/certificado-a1', {
        method: 'POST',
        body,
      })
      setCert(res.certificado)
      setSenha('')
      setArquivo(null)
      setMsg(
        res.certificado.apto
          ? 'Certificado A1 armazenado no cofre (apto).'
          : 'Certificado armazenado — confira avisos de CNPJ/vigência.',
      )
    } catch (err) {
      const anyErr = err as Error & { data?: { message?: string; errors?: Record<string, string[]> } }
      if (anyErr.data?.errors) {
        setError(Object.values(anyErr.data.errors).flat().join(' · '))
      } else {
        setError(anyErr.message || 'Falha no upload')
      }
    } finally {
      setBusy(false)
    }
  }

  async function remover() {
    const ok = await pedirConfirmacao({
      titulo: 'Remover certificado A1',
      mensagem: 'Remover o certificado A1 do cofre? A emissão e a consulta ao fisco ficam indisponíveis até enviar outro.',
      tom: 'danger',
    })
    if (!ok) return
    setBusy(true)
    setError(null)
    try {
      await api('/api/v1/empresa/certificado-a1', { method: 'DELETE' })
      setCert(null)
      setMsg('Certificado removido.')
    } catch (err) {
      setError(err instanceof Error ? err.message : 'Falha ao remover')
    } finally {
      setBusy(false)
    }
  }

  return (
    <div className="page desk-page">
      <header className="page-head">
        <h1>Certificado A1</h1>
        <p className="muted">Sem download do certificado · validade visível.</p>
      </header>

      <div className="desk-stack">
      {cert && (
        <section className="panel">
          <h2>Situação do certificado</h2>
          <dl className="meta">
            <div>
              <dt>Status</dt>
              <dd data-ok={cert.apto === true}>{cert.status}</dd>
            </div>
            <div>
              <dt>CN</dt>
              <dd>{cert.subject_cn || '—'}</dd>
            </div>
            <div>
              <dt>Emissor</dt>
              <dd>{cert.issuer_cn || '—'}</dd>
            </div>
            <div>
              <dt>CNPJ no cert</dt>
              <dd>{cert.cnpj_certificado_formatado || '—'}</dd>
            </div>
            <div>
              <dt>Validade</dt>
              <dd>
                {cert.valido_de?.slice(0, 10)} → {cert.valido_ate?.slice(0, 10)}
                {cert.dias_para_vencer != null ? ` (${cert.dias_para_vencer}d)` : ''}
              </dd>
            </div>
            <div>
              <dt>Fingerprint</dt>
              <dd className="mono">{cert.fingerprint_sha256 || '—'}</dd>
            </div>
            <div>
              <dt>Arquivo</dt>
              <dd>{cert.arquivo_nome || '—'}</dd>
            </div>
          </dl>
          {cert.aviso_cnpj && <p className="err">{cert.aviso_cnpj}</p>}
          {cert.aviso_cadeia && <p className="muted">{cert.aviso_cadeia}</p>}
          {cert.aviso && <p className="err">{cert.aviso}</p>}
          <button type="button" className="btn secondary" onClick={remover} disabled={busy}>
            Remover do cofre
          </button>
        </section>
      )}

      <form className="panel form-grid single" onSubmit={enviar}>
        <h2>{cert ? 'Substituir A1' : 'Enviar A1'}</h2>
        <label>
          Arquivo .pfx / .p12
          <input
            type="file"
            accept=".pfx,.p12"
            onChange={(e) => setArquivo(e.target.files?.[0] ?? null)}
            required
          />
        </label>
        <label>
          Senha do certificado
          <input
            type="password"
            value={senha}
            onChange={(e) => setSenha(e.target.value)}
            autoComplete="off"
            required
          />
        </label>
        {msg && <p className="ok">{msg}</p>}
        {error && <p className="err">{error}</p>}
        <button type="submit" className="btn" disabled={busy}>
          {busy ? 'Enviando…' : 'Guardar no cofre'}
        </button>
      </form>
      </div>
    </div>
  )
}

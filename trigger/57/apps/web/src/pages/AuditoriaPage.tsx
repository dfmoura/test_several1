import { useEffect, useState } from 'react'
import { api } from '../lib/api'

type Evento = {
  id: number
  acao: string
  actor_email?: string | null
  ip?: string | null
  alvo_tipo?: string | null
  alvo_id?: number | null
  meta?: Record<string, unknown> | null
  created_at?: string
}

export function AuditoriaPage() {
  const [eventos, setEventos] = useState<Evento[]>([])
  const [error, setError] = useState<string | null>(null)

  useEffect(() => {
    api<{ eventos: Evento[] }>('/api/v1/auditoria?limit=80')
      .then((res) => setEventos(res.eventos))
      .catch((err) => setError(err instanceof Error ? err.message : 'Erro'))
  }, [])

  return (
    <div className="page desk-page">
      <header className="page-head">
        <h1>Auditoria</h1>
        <p className="muted">Trilha de atos sensíveis (sem senhas ou certificado).</p>
      </header>
      {error && <p className="err">{error}</p>}
      <section className="panel nf-lista-panel desk-lista">
        {eventos.length === 0 ? (
          <p className="muted">Nenhum evento ainda.</p>
        ) : (
          <div className="nf-lista-scroll">
            <table className="itens nf-lista-table">
              <thead>
                <tr>
                  <th>Quando</th>
                  <th>Ação</th>
                  <th>Ator</th>
                  <th>Alvo</th>
                  <th>IP</th>
                </tr>
              </thead>
              <tbody>
                {eventos.map((e) => (
                  <tr key={e.id}>
                    <td className="mono">{e.created_at}</td>
                    <td className="mono">{e.acao}</td>
                    <td>{e.actor_email ?? '—'}</td>
                    <td className="mono">
                      {e.alvo_tipo ?? '—'}
                      {e.alvo_id != null ? `#${e.alvo_id}` : ''}
                    </td>
                    <td className="mono">{e.ip ?? '—'}</td>
                  </tr>
                ))}
              </tbody>
            </table>
          </div>
        )}
      </section>
    </div>
  )
}

import { useEffect, useState } from 'react'
import { api } from '../lib/api'

type Linha = {
  id: string
  quando: string
  o_que: string
  quem: string
  resumo: string
}

type Historico = {
  linhas: Linha[]
  aviso?: string | null
}

function formatQuando(iso: string): string {
  if (!iso) return '—'
  const d = new Date(iso)
  if (Number.isNaN(d.getTime())) return iso
  return d.toLocaleString('pt-BR', {
    day: '2-digit',
    month: '2-digit',
    year: 'numeric',
    hour: '2-digit',
    minute: '2-digit',
  })
}

export function SetupFiscalHistoricoPanel() {
  const [dados, setDados] = useState<Historico | null>(null)
  const [error, setError] = useState<string | null>(null)

  useEffect(() => {
    api<Historico>('/api/v1/empresa/setup-fiscal/historico')
      .then(setDados)
      .catch((err) => setError(err instanceof Error ? err.message : 'Erro ao carregar o histórico.'))
  }, [])

  return (
    <div className="setup-fiscal setup-historico">
      <div className="panel-title">
        <h3>Histórico do setup fiscal</h3>
        <span className="form-hint">Só leitura. Não altera a NF nem o setup vigente.</span>
      </div>
      {error && <p className="err">{error}</p>}
      {!dados && !error ? <p className="muted">Carregando histórico…</p> : null}
      {dados?.aviso ? <p className="muted">{dados.aviso}</p> : null}
      {dados && dados.linhas.length === 0 ? (
        <div className="empty-panel">Nenhum ato de setup fiscal registrado.</div>
      ) : null}
      {dados && dados.linhas.length > 0 ? (
        <div className="table-wrap">
          <table className="data-table">
            <thead>
              <tr>
                <th>Quando</th>
                <th>O que aconteceu</th>
                <th>Quem</th>
                <th>Resumo</th>
              </tr>
            </thead>
            <tbody>
              {dados.linhas.map((linha) => (
                <tr key={linha.id}>
                  <td className="mono">{formatQuando(linha.quando)}</td>
                  <td>{linha.o_que}</td>
                  <td>{linha.quem}</td>
                  <td>{linha.resumo}</td>
                </tr>
              ))}
            </tbody>
          </table>
        </div>
      ) : null}
    </div>
  )
}

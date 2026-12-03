import { useEffect, useState } from 'react'
import { Link } from 'react-router-dom'
import { PageHeader } from '../components/PageHeader'
import { StatusPill } from '../components/StatusPill'
import { api } from '../lib/api'

type Fat = {
  id: number
  codigo: string
  status: string
  total: string
  cliente?: { nome: string } | null
  dfs?: {
    id: number
    codigo: string
    status: string
    chave_acesso?: string | null
    numero?: number | null
    serie?: number | null
    tem_xml?: boolean
    tem_danfe?: boolean
    protocolo?: string | null
    origem?: string | null
    pode_cancelar?: boolean
    pode_cce?: boolean
  } | null
}

type FiscalCap = {
  stage: string
  nfe_driver?: string
  tp_amb?: number
  uf_autorizador?: string | null
  sefaz_disponivel: boolean
  pronto_emitir_sefaz?: boolean
  a1_apto: boolean
  lab_disponivel: boolean
  modo_padrao: string
  rotulo_emitir: string
  aviso: string
}

export function TitulosPage() {
  const [fats, setFats] = useState<Fat[]>([])
  const [cap, setCap] = useState<FiscalCap | null>(null)
  const [error, setError] = useState<string | null>(null)
  const [msg, setMsg] = useState<string | null>(null)
  const [busy, setBusy] = useState(false)
  const [cancelFatId, setCancelFatId] = useState<number | null>(null)
  const [justCancel, setJustCancel] = useState('')
  const [cceFatId, setCceFatId] = useState<number | null>(null)
  const [textoCce, setTextoCce] = useState('')

  async function refresh() {
    const [f, c] = await Promise.all([
      api<{ faturamentos: Fat[] }>('/api/v1/faturamentos'),
      api<FiscalCap>('/api/v1/fiscal/status').catch(() => null),
    ])
    setFats(f.faturamentos)
    if (c) setCap(c)
  }

  useEffect(() => {
    refresh().catch((err) => setError(err instanceof Error ? err.message : 'Erro'))
  }, [])

  async function estornar(id: number) {
    setBusy(true)
    setError(null)
    setMsg(null)
    try {
      await api(`/api/v1/faturamentos/${id}/estornar`, {
        method: 'POST',
        body: JSON.stringify({ motivo: 'Estorno lab' }),
      })
      setMsg('Faturamento estornado — venda volta a CONFIRMADA.')
      await refresh()
    } catch (err) {
      setError(err instanceof Error ? err.message : 'Falha ao estornar')
    } finally {
      setBusy(false)
    }
  }

  async function emitir(id: number, modo: 'auto' | 'stub' | 'lab_oficial' | 'sefaz' = 'auto') {
    setBusy(true)
    setError(null)
    setMsg(null)
    try {
      const res = await api<{
        dfs: { codigo: string; status: string; chave_acesso?: string | null; numero?: number | null }
        movimentos: Array<{ codigo: string; produto_codigo?: string; qtde: string; saldo: string }>
        avisos?: string[]
        modo?: string
      }>(`/api/v1/faturamentos/${id}/emitir-nf`, {
        method: 'POST',
        body: JSON.stringify({ modo }),
      })
      const movHint =
        res.movimentos.length > 0
          ? ` · estoque ${res.movimentos.map((m) => m.codigo).join(', ')}`
          : ''
      setMsg(
        `${res.dfs.codigo} → ${res.dfs.status}${res.dfs.numero ? ` NF ${res.dfs.numero}` : ''}${movHint}. ${(res.avisos ?? []).join(' ')}`,
      )
      await refresh()
    } catch (err) {
      setError(err instanceof Error ? err.message : 'Falha ao emitir')
    } finally {
      setBusy(false)
    }
  }

  async function consultarSefaz(id: number) {
    setBusy(true)
    setError(null)
    setMsg(null)
    try {
      const res = await api<{
        c_stat?: string | null
        status: string
        mensagem: string
        protocolo?: string | null
        chave: string
        autorizado: boolean
        aviso_portal?: string | null
        xml_atualizado?: boolean
      }>(`/api/v1/faturamentos/${id}/consultar-sefaz`, { method: 'POST' })
      setMsg(
        [
          res.autorizado ? 'SEFAZ confirma: AUTORIZADA' : `SEFAZ: ${res.status}`,
          res.c_stat ? `cStat ${res.c_stat}` : null,
          res.mensagem || null,
          res.protocolo ? `protocolo ${res.protocolo}` : null,
          res.xml_atualizado ? 'XML sincronizado com protocolo oficial' : null,
          res.aviso_portal || null,
        ]
          .filter(Boolean)
          .join(' · '),
      )
    } catch (err) {
      setError(err instanceof Error ? err.message : 'Falha ao consultar SEFAZ')
    } finally {
      setBusy(false)
    }
  }

  async function cancelarNf(id: number) {
    setBusy(true)
    setError(null)
    setMsg(null)
    try {
      const res = await api<{
        dfs: { status: string }
        evento?: { protocolo?: string | null; mensagem?: string | null }
        avisos?: string[]
      }>(`/api/v1/faturamentos/${id}/cancelar-nf`, {
        method: 'POST',
        body: JSON.stringify({ justificativa: justCancel.trim() }),
      })
      setMsg(
        [
          res.dfs.status === 'CANCELADO' ? 'NF-e cancelada' : 'Resposta do cancelamento',
          res.evento?.protocolo ? `protocolo ${res.evento.protocolo}` : null,
          ...(res.avisos ?? []),
        ]
          .filter(Boolean)
          .join(' · '),
      )
      setCancelFatId(null)
      setJustCancel('')
      await refresh()
    } catch (err) {
      setError(err instanceof Error ? err.message : 'Falha ao cancelar NF-e')
    } finally {
      setBusy(false)
    }
  }

  async function cartaCorrecao(id: number) {
    setBusy(true)
    setError(null)
    setMsg(null)
    try {
      const res = await api<{
        evento?: { status?: string; protocolo?: string | null; mensagem?: string | null }
        avisos?: string[]
      }>(`/api/v1/faturamentos/${id}/carta-correcao`, {
        method: 'POST',
        body: JSON.stringify({ texto: textoCce.trim() }),
      })
      setMsg(
        [
          res.evento?.status === 'AUTORIZADO' ? 'CC-e registrada' : 'Resposta da CC-e',
          res.evento?.protocolo ? `protocolo ${res.evento.protocolo}` : null,
          ...(res.avisos ?? []),
        ]
          .filter(Boolean)
          .join(' · '),
      )
      setCceFatId(null)
      setTextoCce('')
      await refresh()
    } catch (err) {
      setError(err instanceof Error ? err.message : 'Falha ao enviar CC-e')
    } finally {
      setBusy(false)
    }
  }

  return (
    <div className="page">
      <PageHeader
        title="Emitir NF"
        description="Fature a venda, autorize a NF-e, baixe o XML e imprima o DANFE. Em local = lab; em homolog = SEFAZ."
        actions={
          <Link className="btn secondary" to="/vendas">
            Ir às vendas
          </Link>
        }
      />
      {error && <p className="err">{error}</p>}
      {msg && <p className="ok">{msg}</p>}

      {cap && (
        <section className="panel">
          <h2>Como emitir agora</h2>
          <p>
            <strong>{cap.rotulo_emitir}</strong>
            {cap.pronto_emitir_sefaz ? ' · pronto' : ''}
          </p>
          <p className="muted">
            Ambiente <code>{cap.stage}</code>
            {cap.nfe_driver ? (
              <>
                {' '}
                · driver <code>{cap.nfe_driver}</code>
              </>
            ) : null}
            {cap.tp_amb ? <> · tpAmb {cap.tp_amb}</> : null}
            {cap.uf_autorizador ? <> · UF {cap.uf_autorizador}</> : null}
            {cap.sefaz_disponivel ? ' · SEFAZ ligada' : ' · SEFAZ desligada (local)'}
            {cap.a1_apto ? ' · A1 ok' : ' · A1 pendente'}
          </p>
          <p className="muted">{cap.aviso}</p>
          {cap.stage === 'homolog' || cap.tp_amb === 2 ? (
            <p className="muted">
              Homologação: a fonte da verdade é <strong>Consultar SEFAZ</strong> (NFeConsultaProtocolo4).
              O formulário público{' '}
              <a
                href="https://hportalsped.fazenda.mg.gov.br/portalnfe/sistema/consultaarg.xhtml"
                target="_blank"
                rel="noopener noreferrer"
              >
                hportalsped · consultaarg
              </a>{' '}
              pode listar “inexistente” mesmo com cStat 100 (já verificado: FAT-00001 indexa; notas
              de 01/12 com o mesmo WS não).
            </p>
          ) : null}
        </section>
      )}

      <section className="panel">
        <h2>Notas a emitir</h2>
        {fats.length === 0 ? (
          <p className="muted">
            Nenhum faturamento. <Link to="/vendas">Confirme e fature uma venda</Link>.
          </p>
        ) : (
          <ul className="list-plain">
            {fats.map((f) => (
              <li key={f.id}>
                <div>
                  <strong className="mono">{f.codigo}</strong> · {f.cliente?.nome} · R$ {f.total}{' '}
                  <StatusPill status={f.status} />{' '}
                  {f.dfs && <StatusPill status={f.dfs.status} />}
                  {f.dfs?.numero ? ` · NF ${f.dfs.numero}` : ''}
                </div>
                {f.dfs?.chave_acesso ? <div className="mono muted">{f.dfs.chave_acesso}</div> : null}
                {f.dfs?.protocolo ? (
                  <div className="muted">Protocolo {f.dfs.protocolo}</div>
                ) : null}
                <div className="fat-actions">
                  {f.status === 'CONFIRMADO' && f.dfs && f.dfs.status !== 'AUTORIZADO' && (
                    <>
                      <button
                        type="button"
                        className="btn"
                        disabled={busy}
                        onClick={() => emitir(f.id, 'auto')}
                      >
                        {cap?.rotulo_emitir ?? 'Emitir NF-e'}
                      </button>
                      {cap?.stage === 'local' && (
                        <button
                          type="button"
                          className="linkish"
                          disabled={busy}
                          onClick={() => emitir(f.id, 'stub')}
                        >
                          Só prévia
                        </button>
                      )}
                      <button
                        type="button"
                        className="linkish"
                        disabled={busy}
                        onClick={() => estornar(f.id)}
                      >
                        Estornar
                      </button>
                    </>
                  )}
                  {(f.dfs?.status === 'AUTORIZADO' || f.dfs?.status === 'CANCELADO') && (
                    <>
                      {f.dfs.tem_danfe ? (
                        <Link className="btn" to={`/titulos/${f.id}/danfe`}>
                          Ver DANFE
                        </Link>
                      ) : null}
                      {f.dfs.tem_xml ? (
                        <a className="btn secondary" href={`/api/v1/faturamentos/${f.id}/xml`}>
                          Baixar XML
                        </a>
                      ) : null}
                      {f.dfs.status === 'AUTORIZADO' && f.dfs.chave_acesso ? (
                        <button
                          type="button"
                          className="btn secondary"
                          disabled={busy}
                          onClick={() => consultarSefaz(f.id)}
                        >
                          Consultar SEFAZ
                        </button>
                      ) : null}
                      {f.dfs.pode_cce ? (
                        <button
                          type="button"
                          className="btn secondary"
                          disabled={busy}
                          onClick={() => {
                            setCceFatId((v) => (v === f.id ? null : f.id))
                            setCancelFatId(null)
                          }}
                        >
                          Carta de correção
                        </button>
                      ) : null}
                      {f.dfs.pode_cancelar ? (
                        <button
                          type="button"
                          className="btn"
                          disabled={busy}
                          onClick={() => {
                            setCancelFatId((v) => (v === f.id ? null : f.id))
                            setCceFatId(null)
                          }}
                        >
                          Cancelar NF-e
                        </button>
                      ) : null}
                      {f.status === 'CONFIRMADO' && f.dfs.status === 'CANCELADO' ? (
                        <button
                          type="button"
                          className="linkish"
                          disabled={busy}
                          onClick={() => estornar(f.id)}
                        >
                          Estornar FAT
                        </button>
                      ) : null}
                    </>
                  )}
                </div>
                {cancelFatId === f.id ? (
                  <div className="fat-evento" style={{ marginTop: '0.75rem' }}>
                    <label className="field">
                      <span>Justificativa do cancelamento (mín. 15 caracteres · prazo 24h)</span>
                      <textarea
                        rows={3}
                        value={justCancel}
                        onChange={(e) => setJustCancel(e.target.value)}
                        disabled={busy}
                        placeholder="Motivo do cancelamento perante a SEFAZ…"
                      />
                    </label>
                    <p className="muted">
                      Após autorização, a NF-e fica cancelada e a saída de estoque é estornada. O
                      faturamento permanece até você estornar.
                    </p>
                    <div className="fat-actions">
                      <button
                        type="button"
                        className="btn"
                        disabled={busy || justCancel.trim().length < 15}
                        onClick={() => void cancelarNf(f.id)}
                      >
                        Confirmar cancelamento
                      </button>
                      <button
                        type="button"
                        className="btn secondary"
                        disabled={busy}
                        onClick={() => setCancelFatId(null)}
                      >
                        Fechar
                      </button>
                    </div>
                  </div>
                ) : null}
                {cceFatId === f.id ? (
                  <div className="fat-evento" style={{ marginTop: '0.75rem' }}>
                    <label className="field">
                      <span>Texto da carta de correção (mín. 15 caracteres)</span>
                      <textarea
                        rows={3}
                        value={textoCce}
                        onChange={(e) => setTextoCce(e.target.value)}
                        disabled={busy}
                        placeholder="Correção a registrar na SEFAZ (sem alterar valores/destinatário)…"
                      />
                    </label>
                    <div className="fat-actions">
                      <button
                        type="button"
                        className="btn"
                        disabled={busy || textoCce.trim().length < 15}
                        onClick={() => void cartaCorrecao(f.id)}
                      >
                        Enviar CC-e
                      </button>
                      <button
                        type="button"
                        className="btn secondary"
                        disabled={busy}
                        onClick={() => setCceFatId(null)}
                      >
                        Fechar
                      </button>
                    </div>
                  </div>
                ) : null}
              </li>
            ))}
          </ul>
        )}
      </section>
    </div>
  )
}

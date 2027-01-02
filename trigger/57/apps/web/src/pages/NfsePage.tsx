import { useEffect, useMemo, useState, type FormEvent, type ReactNode } from 'react'
import { useConfirmacao } from '../components/Confirmacao'
import { PageHeader } from '../components/PageHeader'
import { StatusPill } from '../components/StatusPill'
import { api, can, type User } from '../lib/api'

type Nota = {
  id: number
  codigo: string
  numero?: string | null
  emitido_em?: string | null
  prestador_nome?: string | null
  prestador_documento?: string | null
  valor_total?: string | null
  status: string
}

type Natureza = { id: number; nome: string; grupo: string; codigo: string; ativo?: boolean }

const LISTA_PAGE_SIZE = 10
type ListaSortKey = 'codigo' | 'prestador' | 'emissao' | 'valor' | 'status'

function sortValueNota(n: Nota, key: ListaSortKey): string | number {
  if (key === 'codigo') return n.codigo || ''
  if (key === 'prestador') return n.prestador_nome || ''
  if (key === 'emissao') return n.emitido_em || ''
  if (key === 'valor') return Number(n.valor_total || 0)
  return n.status || ''
}

function IconHelp() {
  return (
    <svg viewBox="0 0 24 24" width="16" height="16" aria-hidden>
      <path
        fill="currentColor"
        d="M12 2a10 10 0 1 0 0 20 10 10 0 0 0 0-20zm0 15.2a1.1 1.1 0 1 1 0-2.2 1.1 1.1 0 0 1 0 2.2zm1.3-4.35c-.55.32-.8.55-.8 1.05v.3h-1.5v-.4c0-1.05.55-1.6 1.2-1.98.58-.34.9-.55.9-1.07 0-.58-.47-1-1.1-1-.72 0-1.18.4-1.35 1.02l-1.45-.4C9.5 8.6 10.55 7.5 12 7.5c1.55 0 2.7 1 2.7 2.4 0 .95-.55 1.55-1.4 2.05z"
      />
    </svg>
  )
}

function IconBuscar() {
  return (
    <svg viewBox="0 0 24 24" width="16" height="16" aria-hidden>
      <path
        fill="currentColor"
        d="M12 5V2L8 6l4 4V7a5 5 0 1 1-5 5H5a7 7 0 1 0 7-7z"
      />
    </svg>
  )
}

function IconEnviar() {
  return (
    <svg viewBox="0 0 24 24" width="16" height="16" aria-hidden>
      <path fill="currentColor" d="M12 16V5.8L8.4 9.4 7 8l5-5 5 5-1.4 1.4L13 5.8V16zM5 19h14v2H5z" />
    </svg>
  )
}

function IconLancar() {
  return (
    <svg viewBox="0 0 24 24" width="16" height="16" aria-hidden>
      <path
        fill="currentColor"
        d="M12 2a10 10 0 1 0 0 20 10 10 0 0 0 0-20zm-1 14.2-3.7-3.7 1.4-1.4 2.3 2.3 5-5 1.4 1.4L11 16.2z"
      />
    </svg>
  )
}

function IconSemInteresse() {
  return (
    <svg viewBox="0 0 24 24" width="16" height="16" aria-hidden>
      <path
        fill="currentColor"
        d="M12 2a10 10 0 1 0 0 20 10 10 0 0 0 0-20zm3.5 13.1L14.1 16.5 12 14.4l-2.1 2.1-1.4-1.4L10.6 13 8.5 10.9l1.4-1.4L12 11.6l2.1-2.1 1.4 1.4L13.4 13l2.1 2.1z"
      />
    </svg>
  )
}

function IconDownload() {
  return (
    <svg viewBox="0 0 24 24" width="16" height="16" aria-hidden>
      <path fill="currentColor" d="M12 3v10.2l3.6-3.6L17 11l-5 5-5-5 1.4-1.4 3.6 3.6V3zM5 19h14v2H5z" />
    </svg>
  )
}

function IconDanfe() {
  return (
    <svg viewBox="0 0 24 24" width="16" height="16" aria-hidden>
      <path
        fill="currentColor"
        d="M8 2h8a2 2 0 0 1 2 2v16a2 2 0 0 1-2 2H8a2 2 0 0 1-2-2V4a2 2 0 0 1 2-2zm1 4v2h6V6zm0 4v2h6v-2zm0 4v2h4v-2z"
      />
    </svg>
  )
}

function IconDesfazer() {
  return (
    <svg viewBox="0 0 24 24" width="16" height="16" aria-hidden>
      <path
        fill="currentColor"
        d="M12.5 8c-2.65 0-5.05 1-6.9 2.6L2 7v9h9l-3.62-3.62A7.46 7.46 0 0 1 12.5 11c3.31 0 6.13 2.13 7.21 5.1l2.28-.76C20.55 11.14 16.89 8 12.5 8z"
      />
    </svg>
  )
}

function HintIcon({
  id,
  aberto,
  titulo,
  texto,
  onToggle,
  alinhar = 'left',
}: {
  id: string
  aberto: boolean
  titulo: string
  texto: string
  onToggle: () => void
  alinhar?: 'left' | 'right'
}) {
  return (
    <span className="nf-ajuda-wrap">
      <button
        type="button"
        className="nf-icon-btn nfse-hint-btn"
        title={titulo}
        aria-label={titulo}
        aria-expanded={aberto}
        aria-controls={id}
        onClick={onToggle}
      >
        <IconHelp />
      </button>
      {aberto ? (
        <span id={id} className={`nf-ajuda-popover${alinhar === 'right' ? ' is-right' : ''}`} role="dialog" aria-label={titulo}>
          <span className="nf-ajuda-title">
            <strong>{titulo}</strong>
          </span>
          <span className="muted">{texto}</span>
        </span>
      ) : null}
    </span>
  )
}

function dataBr(iso?: string | null) {
  if (!iso) return '—'
  const [ano, mes, dia] = iso.slice(0, 10).split('-')
  return dia && mes && ano ? `${dia}/${mes}/${ano}` : iso
}

function reais(valor?: string | null) {
  if (valor == null || valor === '') return '—'
  return Number(valor).toLocaleString('pt-BR', { style: 'currency', currency: 'BRL' })
}

function documentoBr(valor?: string | null) {
  const d = (valor || '').replace(/\D/g, '')
  if (d.length === 14) return d.replace(/^(\d{2})(\d{3})(\d{3})(\d{4})(\d{2})$/, '$1.$2.$3/$4-$5')
  if (d.length === 11) return d.replace(/^(\d{3})(\d{3})(\d{3})(\d{2})$/, '$1.$2.$3-$4')
  return valor || ''
}

function statusNota(status: string) {
  if (status === 'CAIXA') return { label: 'Na caixa', tone: 'warn' as const }
  if (status === 'VINCULADA') return { label: 'Lançada', tone: 'ok' as const }
  if (status === 'IGNORADA') return { label: 'Sem interesse', tone: 'muted' as const }
  return { label: status, tone: 'muted' as const }
}

function ActionIcon({
  label,
  onClick,
  disabled,
  tone = 'default',
  children,
}: {
  label: string
  onClick?: () => void
  disabled?: boolean
  tone?: 'default' | 'primary' | 'danger'
  children: ReactNode
}) {
  return (
    <button
      type="button"
      className={`nf-icon-btn${tone === 'primary' ? ' is-primary' : ''}${tone === 'danger' ? ' is-danger' : ''}`}
      title={label}
      aria-label={label}
      disabled={disabled}
      onClick={onClick}
    >
      {children}
    </button>
  )
}

export function NfsePage({ user }: { user?: User | null }) {
  const confirmar = useConfirmacao()
  const pode = can(user, 'entradas.conferir', 'financeiro.escrever')
  const [notas, setNotas] = useState<Nota[]>([])
  const [naturezas, setNaturezas] = useState<Natureza[]>([])
  const [naturezaId, setNaturezaId] = useState('')
  const [vencimento, setVencimento] = useState('')
  const [error, setError] = useState<string | null>(null)
  const [msg, setMsg] = useState<string | null>(null)
  const [busy, setBusy] = useState(false)
  const [ajuda, setAjuda] = useState<string | null>(null)
  const [listaSort, setListaSort] = useState<{ key: ListaSortKey; dir: 'asc' | 'desc' }>({
    key: 'emissao',
    dir: 'desc',
  })
  const [listaPage, setListaPage] = useState(1)

  const listaOrdenada = useMemo(() => {
    const rows = [...notas]
    const mul = listaSort.dir === 'asc' ? 1 : -1
    rows.sort((a, b) => {
      const va = sortValueNota(a, listaSort.key)
      const vb = sortValueNota(b, listaSort.key)
      if (typeof va === 'number' && typeof vb === 'number') return (va - vb) * mul
      return String(va).localeCompare(String(vb), 'pt-BR', { numeric: true }) * mul
    })
    return rows
  }, [notas, listaSort])

  const listaTotalPages = Math.max(1, Math.ceil(listaOrdenada.length / LISTA_PAGE_SIZE) || 1)
  const paginaAtual = Math.min(Math.max(1, listaPage), listaTotalPages)
  const listaPagina = useMemo(() => {
    const start = (paginaAtual - 1) * LISTA_PAGE_SIZE
    return listaOrdenada.slice(start, start + LISTA_PAGE_SIZE)
  }, [listaOrdenada, paginaAtual])

  useEffect(() => {
    setListaPage((p) => Math.min(p, listaTotalPages))
  }, [listaTotalPages])

  function toggleListaSort(key: ListaSortKey) {
    setListaSort((prev) =>
      prev.key === key ? { key, dir: prev.dir === 'asc' ? 'desc' : 'asc' } : { key, dir: key === 'emissao' || key === 'valor' ? 'desc' : 'asc' },
    )
    setListaPage(1)
  }

  function sortMark(key: ListaSortKey): string {
    if (listaSort.key !== key) return ''
    return listaSort.dir === 'asc' ? ' ↑' : ' ↓'
  }

  async function refresh() {
    const [n, nat] = await Promise.all([
      api<{ notas: Nota[] }>('/api/v1/nfse-tomadas'),
      api<{ naturezas: Natureza[] }>('/api/v1/financeiro/naturezas'),
    ])
    setNotas(n.notas)
    const desp = nat.naturezas.filter((x) => x.grupo === 'DESPESA' && x.ativo !== false)
    setNaturezas(desp)
    const serv = desp.find((x) => x.codigo === 'DESP-SERV')
    if (!naturezaId && serv) setNaturezaId(String(serv.id))
  }

  async function buscarAdn() {
    setBusy(true)
    setError(null)
    try {
      const res = await api<{ importadas: number; mensagem: string; notas: Nota[] }>('/api/v1/nfse-tomadas/sincronizar', {
        method: 'POST',
        body: '{}',
      })
      setNotas(res.notas)
      setMsg(res.mensagem)
    } catch (err) {
      setError(err instanceof Error ? err.message : 'Não foi possível buscar as NFS-e')
    } finally {
      setBusy(false)
    }
  }

  useEffect(() => {
    refresh()
      .then(() => {
        if (pode) return buscarAdn()
      })
      .catch((err) => setError(err instanceof Error ? err.message : 'Erro'))
  }, [])

  async function onUpload(e: FormEvent<HTMLFormElement>) {
    e.preventDefault()
    const form = e.currentTarget
    const input = form.elements.namedItem('arquivo') as HTMLInputElement
    if (!input.files?.[0]) return
    setBusy(true)
    setError(null)
    setMsg(null)
    try {
      const body = new FormData()
      body.append('arquivo', input.files[0])
      await api('/api/v1/nfse-tomadas/upload', { method: 'POST', body })
      form.reset()
      setMsg('NFS-e na caixa. Confira e lance o contas a pagar.')
      await refresh()
    } catch (err) {
      setError(err instanceof Error ? err.message : 'Falha no upload')
    } finally {
      setBusy(false)
    }
  }

  async function lancar(id: number) {
    const nota = notas.find((n) => n.id === id)
    const ok = await confirmar({
      titulo: 'Lançar NFS-e',
      mensagem: `Lançar ${nota?.codigo || 'esta NFS-e'}${nota?.valor_total ? ` · ${reais(nota.valor_total)}` : ''}? Gera contas a pagar. A nota não entra no estoque.`,
    })
    if (!ok) return
    setBusy(true)
    setError(null)
    try {
      await api(`/api/v1/nfse-tomadas/${id}/lancar`, {
        method: 'POST',
        body: JSON.stringify({
          natureza_id: Number(naturezaId),
          vencimento: vencimento || undefined,
        }),
      })
      setMsg('Contas a pagar gerado. A nota não entra no estoque.')
      await refresh()
    } catch (err) {
      setError(err instanceof Error ? err.message : 'Falha ao lançar')
    } finally {
      setBusy(false)
    }
  }

  async function baixar(id: number, tipo: 'xml' | 'danfe', nome: string) {
    setError(null)
    try {
      const res = await fetch(`/api/v1/nfse-tomadas/${id}/${tipo}`, {
        credentials: 'same-origin',
        headers: { Accept: tipo === 'xml' ? 'application/xml' : 'text/html' },
      })
      if (!res.ok) {
        throw new Error(tipo === 'xml' ? 'Não foi possível baixar o XML.' : 'Não foi possível baixar o DANFE.')
      }
      const blob = await res.blob()
      const url = URL.createObjectURL(blob)
      const a = document.createElement('a')
      a.href = url
      a.download = nome
      document.body.appendChild(a)
      a.click()
      a.remove()
      URL.revokeObjectURL(url)
    } catch (err) {
      setError(err instanceof Error ? err.message : 'Falha no download')
    }
  }

  async function acao(id: number, path: 'ignorar' | 'desfazer') {
    const nota = notas.find((n) => n.id === id)
    const codigo = nota?.codigo || 'esta NFS-e'
    const ok = await confirmar(
      path === 'ignorar'
        ? {
            titulo: 'Sem interesse',
            mensagem: `Marcar ${codigo} sem interesse? A nota sai da caixa e esta tela não reabre.`,
            tom: 'danger',
          }
        : {
            titulo: 'Desfazer lançamento',
            mensagem: `Desfazer o lançamento de ${codigo}? O contas a pagar é cancelado se ainda estiver em aberto, e a nota volta para a caixa.`,
            tom: 'danger',
          },
    )
    if (!ok) return
    setBusy(true)
    setError(null)
    try {
      await api(`/api/v1/nfse-tomadas/${id}/${path}`, { method: 'POST' })
      await refresh()
    } catch (err) {
      setError(err instanceof Error ? err.message : 'Falha')
    } finally {
      setBusy(false)
    }
  }

  return (
    <div className="page nfse-page desk-page">
      <PageHeader
        title="Receber NFS-e"
        actions={
          <HintIcon
            id="nfse-ajuda-pagina"
            aberto={ajuda === 'pagina'}
            titulo="Sobre Receber NFS-e"
            texto="Busca as NFS-e tomadas no Ambiente de Dados Nacional com o certificado A1. A conferência gera contas a pagar e não movimenta estoque."
            alinhar="right"
            onToggle={() => setAjuda((v) => (v === 'pagina' ? null : 'pagina'))}
          />
        }
      />
      {error && <p className="err">{error}</p>}

      {pode ? (
        <section className="panel nfse-toolbar">
          <div className="nfse-toolbar-acoes">
            <ActionIcon
              label={busy ? 'Buscando NFS-e…' : 'Buscar NFS-e com o A1'}
              tone="primary"
              disabled={busy}
              onClick={() => void buscarAdn()}
            >
              <IconBuscar />
            </ActionIcon>
            <HintIcon
              id="nfse-ajuda-busca"
              aberto={ajuda === 'busca'}
              titulo="Buscar com o A1"
              texto="Consulta o Ambiente de Dados Nacional com o certificado da empresa e traz as NFS-e em que ela é tomadora."
              onToggle={() => setAjuda((v) => (v === 'busca' ? null : 'busca'))}
            />
          </div>
          <form className="nfse-upload" onSubmit={onUpload}>
            <label className="nfse-file">
              XML
              <input name="arquivo" type="file" accept=".xml,text/xml" required disabled={busy} />
            </label>
            <button
              type="submit"
              className="nf-icon-btn"
              title="Enviar para a caixa"
              aria-label="Enviar para a caixa"
              disabled={busy}
            >
              <IconEnviar />
            </button>
            <HintIcon
              id="nfse-ajuda-xml"
              aberto={ajuda === 'xml'}
              titulo="XML da NFS-e"
              texto="Envie o XML só quando a nota não vier pela busca com o A1. Ela entra na caixa para conferência."
              onToggle={() => setAjuda((v) => (v === 'xml' ? null : 'xml'))}
            />
          </form>
          <label className="nfse-field">
            Natureza
            <select value={naturezaId} onChange={(e) => setNaturezaId(e.target.value)}>
              {naturezas.map((n) => (
                <option key={n.id} value={n.id}>
                  {n.nome}
                </option>
              ))}
            </select>
          </label>
          <label className="nfse-field nfse-field-data">
            Vencimento
            <input type="date" lang="pt-BR" value={vencimento} onChange={(e) => setVencimento(e.target.value)} />
          </label>
          <HintIcon
            id="nfse-ajuda-lancar"
            aberto={ajuda === 'lancar'}
            titulo="Natureza e vencimento"
            texto="Usados ao lançar a nota. Sem vencimento, vale a data de hoje. O lançamento gera contas a pagar."
            alinhar="right"
            onToggle={() => setAjuda((v) => (v === 'lancar' ? null : 'lancar'))}
          />
          {msg ? <p className="nfse-status">{msg}</p> : null}
        </section>
      ) : null}

      <section className="panel nf-lista-panel desk-lista">
        <div className="nf-lista-head">
          <div className="nf-lista-title-row">
            <h2>Caixa</h2>
            <HintIcon
              id="nfse-ajuda-caixa"
              aberto={ajuda === 'caixa'}
              titulo="Caixa de NFS-e"
              texto="Baixe o XML ou o DANFE. Na caixa, lance o contas a pagar ou marque sem interesse. Serviço tomado não entra no estoque."
              onToggle={() => setAjuda((v) => (v === 'caixa' ? null : 'caixa'))}
            />
          </div>
          <p className="muted nf-lista-meta">{notas.length} nota(s)</p>
        </div>
        {notas.length === 0 ? (
          <p className="muted">Nenhuma NFS-e recebida.</p>
        ) : (
          <div className="nf-lista-scroll">
            <table className="itens nf-lista-table">
              <thead>
                <tr>
                  {(
                    [
                      ['codigo', 'Código'],
                      ['prestador', 'Prestador'],
                      ['emissao', 'Emissão'],
                      ['valor', 'Valor'],
                      ['status', 'Status'],
                    ] as [ListaSortKey, string][]
                  ).map(([key, label]) => (
                    <th key={key} className={key === 'valor' ? 'num' : undefined} aria-sort={listaSort.key === key ? (listaSort.dir === 'asc' ? 'ascending' : 'descending') : 'none'}>
                      <button type="button" className="nf-th-btn" onClick={() => toggleListaSort(key)}>
                        {label}
                        {sortMark(key)}
                      </button>
                    </th>
                  ))}
                  <th className="nf-col-acoes">Ações</th>
                </tr>
              </thead>
              <tbody>
                {listaPagina.map((n) => (
                  <tr key={n.id}>
                    <td className="mono">{n.codigo}</td>
                    <td>
                      {n.prestador_nome || '—'}
                      {n.prestador_documento ? <div className="muted tiny">{documentoBr(n.prestador_documento)}</div> : null}
                    </td>
                    <td className="nf-cell-data">{dataBr(n.emitido_em)}</td>
                    <td className="num">{reais(n.valor_total)}</td>
                    <td>
                      <StatusPill status={statusNota(n.status).label} tone={statusNota(n.status).tone} />
                    </td>
                    <td className="nf-col-acoes">
                      <div className="nf-icon-actions">
                        <ActionIcon
                          label="Baixar XML"
                          disabled={busy}
                          onClick={() => void baixar(n.id, 'xml', `${n.numero || n.codigo}.xml`)}
                        >
                          <IconDownload />
                        </ActionIcon>
                        <ActionIcon
                          label="Baixar DANFE"
                          disabled={busy}
                          onClick={() => void baixar(n.id, 'danfe', `DANFSe-${n.numero || n.codigo}.html`)}
                        >
                          <IconDanfe />
                        </ActionIcon>
                        {pode && n.status === 'CAIXA' ? (
                          <>
                            <ActionIcon
                              label="Lançar"
                              tone="primary"
                              disabled={busy || !naturezaId}
                              onClick={() => void lancar(n.id)}
                            >
                              <IconLancar />
                            </ActionIcon>
                            <ActionIcon
                              label="Sem interesse"
                              tone="danger"
                              disabled={busy}
                              onClick={() => void acao(n.id, 'ignorar')}
                            >
                              <IconSemInteresse />
                            </ActionIcon>
                          </>
                        ) : null}
                        {pode && n.status === 'VINCULADA' ? (
                          <ActionIcon label="Desfazer" disabled={busy} onClick={() => void acao(n.id, 'desfazer')}>
                            <IconDesfazer />
                          </ActionIcon>
                        ) : null}
                      </div>
                    </td>
                  </tr>
                ))}
              </tbody>
            </table>
          </div>
        )}
        {notas.length > 0 ? (
          <div className="nf-lista-pager nfse-pager">
            <button
              type="button"
              className="btn secondary"
              disabled={paginaAtual <= 1}
              onClick={() => setListaPage((p) => Math.max(1, p - 1))}
            >
              Anterior
            </button>
            <span className="muted">
              {(paginaAtual - 1) * LISTA_PAGE_SIZE + 1}–{Math.min(paginaAtual * LISTA_PAGE_SIZE, listaOrdenada.length)} de{' '}
              {listaOrdenada.length}
            </span>
            <button
              type="button"
              className="btn secondary"
              disabled={paginaAtual >= listaTotalPages}
              onClick={() => setListaPage((p) => Math.min(listaTotalPages, p + 1))}
            >
              Próxima
            </button>
          </div>
        ) : null}
      </section>
    </div>
  )
}

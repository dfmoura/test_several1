import { useEffect, useRef, useState, type ReactNode } from 'react'
import { Link } from 'react-router-dom'
import { useConfirmacao } from './Confirmacao'
import { api } from '../lib/api'
import { brl, centavos, diaBr, somaLiquida, somaMovs, valorAssinado, type MovResumo } from '../lib/extrato'

type TituloCandidato = {
  titulo_id: number
  codigo: string
  parceiro?: string | null
  descricao?: string | null
  faturamento?: string | null
  nota?: string | null
  valor: string
  status: string
  tipo?: string | null
  vencimento?: string | null
  motivo?: string | null
}

function Dialogo({ titulo, onFechar, children }: { titulo: string; onFechar: () => void; children: ReactNode }) {
  const ref = useRef<HTMLDialogElement>(null)
  useEffect(() => {
    const d = ref.current
    if (d && !d.open) d.showModal()
    return () => d?.close()
  }, [])
  return (
    <dialog
      ref={ref}
      className="vinc-dialog"
      aria-label={titulo}
      onCancel={(e) => {
        e.preventDefault()
        onFechar()
      }}
    >
      <div className="vinc-head">
        <h2>{titulo}</h2>
        <button type="button" className="btn secondary" onClick={onFechar}>
          Fechar
        </button>
      </div>
      {children}
    </dialog>
  )
}

function useBusca<T>(url: string, chave: string) {
  const [q, setQ] = useState('')
  const alvo = `${url}?q=${encodeURIComponent(q.trim())}`
  const [res, setRes] = useState<{ alvo: string; rows: T[]; erro: string | null }>({ alvo: '', rows: [], erro: null })
  useEffect(() => {
    let vivo = true
    const t = window.setTimeout(
      () => {
        api<Record<string, T[]>>(alvo)
          .then((r) => vivo && setRes({ alvo, rows: r[chave] ?? [], erro: null }))
          .catch((err) => vivo && setRes({ alvo, rows: [], erro: err instanceof Error ? err.message : 'Falha ao buscar' }))
      },
      alvo.endsWith('=') ? 0 : 250,
    )
    return () => {
      vivo = false
      window.clearTimeout(t)
    }
  }, [alvo, chave])
  return { q, setQ, rows: res.rows, carregando: res.alvo !== alvo, erro: res.erro }
}

function Total({ alvo, soma }: { alvo: number; soma: number }) {
  const dif = alvo - soma
  return (
    <p className={dif === 0 ? 'ok vinc-total' : 'warn-text vinc-total'} role="status">
      Selecionado {brl(soma / 100)} de {brl(alvo / 100)}
      {dif > 0 ? ` · faltam ${brl(dif / 100)}` : dif < 0 ? ` · sobram ${brl(-dif / 100)}` : ' · valores fecham'}
    </p>
  )
}

function LinhaMov({
  m,
  marcado,
  onAlternar,
  devolucao = true,
}: {
  m: MovResumo
  marcado: boolean
  onAlternar: () => void
  devolucao?: boolean
}) {
  const saida = m.sentido === 'SAIDA' || valorAssinado(m) < 0
  return (
    <label className={marcado ? 'vinc-item is-on' : 'vinc-item'}>
      <input type="checkbox" checked={marcado} onChange={onAlternar} />
      <span className="vinc-txt">
        <strong>{m.descricao || 'Lançamento do banco'}</strong>
        <span className="muted">
          {saida && devolucao ? 'Devolução · ' : ''}
          {diaBr(m.data)} · {m.conta || 'Banco'}
          {m.motivo ? ` · ${m.motivo}` : ''}
        </span>
      </span>
      <span className="num">{brl(saida ? -Math.abs(Number(m.valor)) : m.valor)}</span>
    </label>
  )
}

function alternar<T extends { id: number }>(lista: T[], item: T): T[] {
  return lista.some((x) => x.id === item.id) ? lista.filter((x) => x.id !== item.id) : [...lista, item]
}

function comSelecionados(rows: MovResumo[], sel: MovResumo[]): MovResumo[] {
  const ids = new Set(rows.map((r) => r.id))
  return [...sel.filter((s) => !ids.has(s.id)), ...rows]
}

/** Escolhe um ou mais lançamentos do banco que somam um valor. */
export function EscolherExtrato({
  titulo,
  resumo,
  url,
  valor,
  iniciais = [],
  acao,
  onConfirmar,
  onFechar,
  extra,
  liquido = false,
  devolucao = liquido,
}: {
  titulo: string
  resumo: string
  url: string
  valor: string
  iniciais?: MovResumo[]
  acao: string
  onConfirmar: (ids: number[]) => Promise<void>
  onFechar: () => void
  extra?: ReactNode
  liquido?: boolean
  devolucao?: boolean
}) {
  const busca = useBusca<MovResumo>(url, 'movimentos')
  const [sel, setSel] = useState<MovResumo[]>(iniciais)
  const [busy, setBusy] = useState(false)
  const [erro, setErro] = useState<string | null>(null)
  const alvo = liquido ? Math.round(Number(valor) * 100) : centavos(valor)
  const soma = liquido ? Math.round(somaLiquida(sel) * 100) : centavos(somaMovs(sel))
  const pode = sel.length > 0 && soma === alvo && (!liquido || sel.some((m) => valorAssinado(m) > 0) && soma > 0)

  async function confirmar() {
    setBusy(true)
    setErro(null)
    try {
      await onConfirmar(sel.map((s) => s.id))
    } catch (err) {
      setErro(err instanceof Error ? err.message : 'Não foi possível vincular')
      setBusy(false)
    }
  }

  return (
    <Dialogo titulo={titulo} onFechar={onFechar}>
      <p className="muted">{resumo}</p>
      <input
        className="vinc-busca"
        type="search"
        autoFocus
        aria-label="Buscar no extrato"
        placeholder="Buscar por nome, valor, data ou banco"
        value={busca.q}
        onChange={(e) => busca.setQ(e.target.value)}
      />
      <div className="vinc-lista">
        {comSelecionados(busca.rows, sel).map((m) => (
          <LinhaMov
            key={m.id}
            m={m}
            marcado={sel.some((s) => s.id === m.id)}
            onAlternar={() => setSel((s) => alternar(s, m))}
            devolucao={devolucao}
          />
        ))}
        {busca.carregando ? <p className="muted">Buscando…</p> : null}
        {!busca.carregando && busca.rows.length === 0 && !busca.erro ? (
          <p className="muted">Nenhum lançamento a conferir encontrado. Atualize o extrato em Financeiro → Bancos.</p>
        ) : null}
      </div>
      <Total alvo={alvo} soma={soma} />
      {erro || busca.erro ? <p className="err">{erro || busca.erro}</p> : null}
      <div className="vinc-acoes">
        {extra}
        <button type="button" className="btn" disabled={busy || !pode} onClick={() => void confirmar()}>
          {acao}
        </button>
      </div>
    </Dialogo>
  )
}

/** Baixa ou vincula um título a partir do extrato. */
export function VincularTituloAoExtrato({
  titulo,
  onConcluir,
  onFechar,
}: {
  titulo: { id: number; codigo: string; valor: string; status: string; parceiro?: string | null; tipo?: string }
  onConcluir: (msg: string) => void
  onFechar: () => void
}) {
  const pedirConfirmacao = useConfirmacao()
  const aberto = titulo.status === 'ABERTO'
  const receber = titulo.tipo !== 'PAGAR'
  const [busy, setBusy] = useState(false)
  const [erro, setErro] = useState<string | null>(null)

  async function semExtrato() {
    const ok = await pedirConfirmacao({
      titulo: 'Baixar sem extrato',
      mensagem: `Baixar ${titulo.codigo} sem vínculo com o extrato? Use só quando o pagamento não passou pelo banco ou o extrato ainda não chegou.`,
    })
    if (!ok) return
    setBusy(true)
    setErro(null)
    try {
      await api(`/api/v1/financeiro/titulos/${titulo.id}/baixar`, { method: 'POST', body: '{}' })
      onConcluir(`${titulo.codigo} baixado sem vínculo com o extrato.`)
    } catch (err) {
      setErro(err instanceof Error ? err.message : 'Falha ao baixar')
      setBusy(false)
    }
  }

  return (
    <EscolherExtrato
      titulo={aberto ? `Baixar ${titulo.codigo}` : `Vincular ${titulo.codigo} ao extrato`}
      resumo={
        receber
          ? `${titulo.parceiro ? `${titulo.parceiro} · ` : ''}${brl(titulo.valor)}. Marque a entrada e, se houve devolução, a saída. O líquido precisa fechar com o título. Se o pagamento veio em partes, marque todas.`
          : `${titulo.parceiro ? `${titulo.parceiro} · ` : ''}${brl(titulo.valor)}. Marque o lançamento do banco correspondente. Se o pagamento veio em partes, marque todas.`
      }
      url={`/api/v1/financeiro/titulos/${titulo.id}/extrato`}
      valor={titulo.valor}
      acao={aberto ? 'Baixar e vincular' : 'Vincular'}
      liquido={receber}
      devolucao={receber}
      onFechar={onFechar}
      onConfirmar={async (ids) => {
        await api(`/api/v1/financeiro/titulos/${titulo.id}/vincular`, {
          method: 'POST',
          body: JSON.stringify({ movimento_ids: ids }),
        })
        onConcluir(aberto ? `${titulo.codigo} baixado e vinculado ao extrato.` : `${titulo.codigo} vinculado ao extrato.`)
      }}
      extra={
        aberto ? (
          <>
            {erro ? <span className="err">{erro}</span> : null}
            <button type="button" className="btn secondary" disabled={busy} onClick={() => void semExtrato()}>
              Baixar sem extrato
            </button>
          </>
        ) : null
      }
    />
  )
}

/** A partir de um lançamento do banco, escolhe o(s) título(s). */
export function VincularExtratoAoTitulo({
  mov,
  naturezaId,
  podeVender,
  onConcluir,
  onFechar,
}: {
  mov: MovResumo & { entrada: boolean }
  naturezaId?: number | null
  podeVender: boolean
  onConcluir: (msg: string) => void
  onFechar: () => void
}) {
  const busca = useBusca<TituloCandidato>(`/api/v1/financeiro/movimentos/${mov.id}/titulos`, 'titulos')
  const [sel, setSel] = useState<TituloCandidato[]>([])
  const [extras, setExtras] = useState<MovResumo[]>([])
  const [busy, setBusy] = useState(false)
  const [erro, setErro] = useState<string | null>(null)

  const valorMov = centavos(mov.valor)
  const somaTit = sel.reduce((acc, t) => acc + centavos(t.valor), 0)
  const unico = sel.length === 1 ? sel[0] : null
  const receber = mov.entrada
  const precisaComplemento = unico !== null && (receber ? somaTit !== valorMov || extras.length > 0 : somaTit > valorMov)
  const somaBanco = receber
    ? Math.round((Number(mov.valor_assinado ?? mov.valor) + somaLiquida(extras)) * 100)
    : valorMov + centavos(somaMovs(extras))

  async function confirmar() {
    setBusy(true)
    setErro(null)
    try {
      if (precisaComplemento && unico) {
        await api(`/api/v1/financeiro/titulos/${unico.titulo_id}/vincular`, {
          method: 'POST',
          body: JSON.stringify({ movimento_ids: [mov.id, ...extras.map((e) => e.id)], natureza_id: naturezaId || null }),
        })
      } else {
        await api(`/api/v1/financeiro/movimentos/${mov.id}/conciliar`, {
          method: 'POST',
          body: JSON.stringify({ titulo_ids: sel.map((t) => t.titulo_id), natureza_id: naturezaId || null }),
        })
      }
      onConcluir(`Lançamento vinculado a ${sel.map((t) => t.codigo).join(', ')}.`)
    } catch (err) {
      setErro(err instanceof Error ? err.message : 'Não foi possível vincular')
      setBusy(false)
    }
  }

  const ids = new Set(busca.rows.map((r) => r.titulo_id))
  const lista = [...sel.filter((s) => !ids.has(s.titulo_id)), ...busca.rows]

  return (
    <Dialogo titulo="Vincular título" onFechar={onFechar}>
      <p className="muted">
        {diaBr(mov.data)} · {mov.conta || 'Banco'} · {mov.descricao || 'Lançamento do banco'} · <strong>{brl(valorMov / 100)}</strong>
      </p>
      <input
        className="vinc-busca"
        type="search"
        autoFocus
        aria-label="Buscar título"
        placeholder="Buscar por cliente, fornecedor, título, FAT ou NF"
        value={busca.q}
        onChange={(e) => busca.setQ(e.target.value)}
      />
      <div className="vinc-lista">
        {lista.map((t) => {
          const marcado = sel.some((s) => s.titulo_id === t.titulo_id)
          return (
            <label key={t.titulo_id} className={marcado ? 'vinc-item is-on' : 'vinc-item'}>
              <input
                type="checkbox"
                checked={marcado}
                onChange={() => {
                  setExtras([])
                  setSel((s) => (marcado ? s.filter((x) => x.titulo_id !== t.titulo_id) : [...s, t]))
                }}
              />
              <span className="vinc-txt">
                <strong>
                  {t.codigo} · {t.parceiro || t.descricao || '—'}
                </strong>
                <span className="muted">
                  {[
                    `vence ${diaBr(t.vencimento)}`,
                    t.status === 'BAIXADO' ? 'já baixado' : 'em aberto',
                    t.faturamento,
                    t.nota ? `NF ${t.nota}` : null,
                    t.motivo,
                  ]
                    .filter(Boolean)
                    .join(' · ')}
                </span>
              </span>
              <span className="num">{brl(t.valor)}</span>
            </label>
          )
        })}
        {busca.carregando ? <p className="muted">Buscando…</p> : null}
        {!busca.carregando && busca.rows.length === 0 && !busca.erro ? (
          <p className="muted">Nenhum título sem vínculo encontrado.</p>
        ) : null}
      </div>
      {precisaComplemento && unico ? (
        <ComplementoBanco
          key={unico.titulo_id}
          tituloId={unico.titulo_id}
          movId={mov.id}
          extras={extras}
          liquido={receber}
          onAlternar={(m) => setExtras((s) => alternar(s, m))}
        />
      ) : null}
      {precisaComplemento ? <Total alvo={somaTit} soma={somaBanco} /> : <Total alvo={valorMov} soma={somaTit} />}
      {erro || busca.erro ? <p className="err">{erro || busca.erro}</p> : null}
      <div className="vinc-acoes">
        {mov.entrada && podeVender ? (
          <Link className="btn secondary" to={`/vendas?recebimento=${mov.id}`}>
            Criar venda com este recebimento
          </Link>
        ) : null}
        <button type="button" className="btn" disabled={busy || sel.length === 0 || somaBanco !== somaTit} onClick={() => void confirmar()}>
          Vincular
        </button>
      </div>
    </Dialogo>
  )
}

function ComplementoBanco({
  tituloId,
  movId,
  extras,
  liquido = false,
  onAlternar,
}: {
  tituloId: number
  movId: number
  extras: MovResumo[]
  liquido?: boolean
  onAlternar: (m: MovResumo) => void
}) {
  const busca = useBusca<MovResumo>(`/api/v1/financeiro/titulos/${tituloId}/extrato`, 'movimentos')
  return (
    <div className="vinc-complemento">
      <p className="muted">
        {liquido
          ? 'Marque os outros lançamentos do banco. Se houve devolução, marque a saída. O líquido precisa fechar com o título.'
          : 'O título é maior que este lançamento. Marque os outros lançamentos do banco que completam o valor.'}
      </p>
      <input
        className="vinc-busca"
        type="search"
        aria-label="Buscar outro lançamento do banco"
        placeholder="Buscar outro lançamento do banco"
        value={busca.q}
        onChange={(e) => busca.setQ(e.target.value)}
      />
      <div className="vinc-lista vinc-lista-curta">
        {comSelecionados(busca.rows, extras)
          .filter((m) => m.id !== movId)
          .map((m) => (
            <LinhaMov
              key={m.id}
              m={m}
              marcado={extras.some((e) => e.id === m.id)}
              onAlternar={() => onAlternar(m)}
              devolucao={liquido}
            />
          ))}
      </div>
    </div>
  )
}

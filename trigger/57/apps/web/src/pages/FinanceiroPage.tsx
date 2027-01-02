import { useEffect, useMemo, useState, type FormEvent, type ReactNode } from 'react'
import { CadastroTabs } from '../components/CadastroTabs'
import { useConfirmacao } from '../components/Confirmacao'
import { PageHeader } from '../components/PageHeader'
import { StatusIcone } from '../components/StatusIcone'
import { VincularExtratoAoTitulo, VincularTituloAoExtrato } from '../components/VinculoExtrato'
import type { MovResumo } from '../lib/extrato'
import { api, can, type User } from '../lib/api'
import { hojeIso, situacaoTitulo, tomTitulo } from '../lib/status'

type Titulo = {
  id: number
  codigo: string
  tipo: string
  status: string
  origem: string
  descricao?: string | null
  valor: string
  vencimento?: string | null
  parceiro?: string | null
  natureza?: string | null
  faturamento?: string | null
  baixa_origem?: string | null
  extrato?: MovResumo[]
}

type Natureza = { id: number; codigo: string; nome: string; grupo: string; ativo?: boolean; sistema?: boolean }
type Conta = { id: number; nome: string; banco?: string | null; origem: string; saldo: string }
type InterEmpresa = {
  configurado: boolean
  driver?: string | null
  implantado?: boolean
  fonte?: string | null
  client_id_hint?: string | null
  conta_corrente_hint?: string | null
  has_cert?: boolean
  has_key?: boolean
}
type Vinculo = {
  id: number
  codigo?: string | null
  parceiro?: string | null
  valor: string
  status?: string | null
  natureza?: string | null
}
type Mov = {
  id: number
  conta_id?: number
  conta?: string | null
  data: string
  valor: string
  descricao?: string | null
  origem: string
  status: string
  natureza?: string | null
  natureza_id?: number | null
  titulos?: number[]
  vinculos?: Vinculo[]
  sugestoes?: Sugestao[]
  venda_reservada?: string | null
}
type VisaoConferir = 'dia' | 'conciliado' | 'gerencial'
type ConcSortKey = 'data' | 'descricao' | 'conta' | 'valor' | 'natureza' | 'vinculo'
type TituloSortKey = 'codigo' | 'parceiro' | 'natureza' | 'origem' | 'vencimento' | 'valor' | 'status'
type NfePend = { id: number; codigo: string; numero?: string | null; emitente_nome?: string | null; valor_total: string }
type Sugestao = { titulo_id: number; codigo: string; parceiro?: string | null; valor: string; status?: string; motivo: string; movimento_ids?: number[] | null }
type Resultado = {
  receitas: string
  despesas: string
  resultado: string
  por_natureza: Array<{ natureza: string; grupo: string; valor: string }>
  fluxo: { previsto_receber: string; previsto_pagar: string; previsto_liquido: string; realizado_conciliado: string }
}

const TABS = ['Receber', 'Pagar', 'Bancos', 'Conferir extrato', 'Resultado', 'Naturezas']

const GRUPOS_NAT: Array<[string, string]> = [
  ['RECEITA', 'Receita'],
  ['DESPESA', 'Despesa'],
  ['TRANSFERENCIA', 'Transferência'],
]

const DIA_PAGE_SIZE = 6
const CONC_PAGE_SIZE = 10
const TITULO_PAGE_SIZE = 10

function reais(valor: string | number) {
  return Number(valor).toLocaleString('pt-BR', { style: 'currency', currency: 'BRL' })
}

/** Soma em centavos os saldos já formatados com 2 casas, para o total bater com cada linha. */
function somaSaldos(valores: string[]): string {
  let cents = 0
  for (const v of valores) {
    const m = /^(-?)(\d+)(?:\.(\d{1,2}))?$/.exec(v.trim())
    if (!m) continue
    const n = Number(m[2]) * 100 + Number((m[3] ?? '').padEnd(2, '0'))
    cents += m[1] === '-' ? -n : n
  }
  const sign = cents < 0 ? '-' : ''
  const abs = Math.abs(cents)
  return `${sign}${Math.floor(abs / 100)}.${String(abs % 100).padStart(2, '0')}`
}

function dataBr(iso: string) {
  const [ano, mes, dia] = iso.slice(0, 10).split('-')
  return dia && mes && ano ? `${dia}/${mes}/${ano}` : iso
}

function situacaoMov(status: string) {
  if (status === 'PENDENTE') return 'A conferir'
  if (status === 'CONCILIADO') return 'Conferido'
  if (status === 'IGNORADO') return 'Ignorado'
  return status
}

function situacaoTituloLista(status: string, vencimento?: string | null) {
  if (status === 'ABERTO' && vencimento && vencimento.slice(0, 10) < hojeIso()) return 'Vencido'
  return situacaoTitulo(status)
}

function tituloVencido(status: string, vencimento?: string | null) {
  return status === 'ABERTO' && Boolean(vencimento && vencimento.slice(0, 10) < hojeIso())
}

function tomSituacao(status: string): 'ok' | 'warn' | 'muted' {
  if (status === 'CONCILIADO') return 'ok'
  if (status === 'PENDENTE') return 'warn'
  return 'muted'
}

function tomGrupo(grupo: string): 'ok' | 'danger' | 'info' | 'muted' {
  if (grupo === 'RECEITA') return 'ok'
  if (grupo === 'DESPESA') return 'danger'
  if (grupo === 'TRANSFERENCIA') return 'info'
  return 'muted'
}

function vinculoTexto(m: Mov) {
  const ligados = (m.vinculos ?? [])
    .map((v) => [v.codigo, v.parceiro].filter(Boolean).join(' · '))
    .filter(Boolean)
  if (ligados.length > 0) return ligados.join(', ')
  if (m.venda_reservada) return `Reservado para ${m.venda_reservada}`
  if (m.status === 'PENDENTE' && (m.sugestoes?.length ?? 0) > 0) {
    const s = m.sugestoes![0]
    return `Sugestão: ${s.parceiro || s.codigo}`
  }
  return '—'
}

/** Tipo do lançamento: natureza própria ou a do título vinculado. */
function tipoTexto(m: Mov) {
  if (m.natureza) return m.natureza
  const doTitulo = (m.vinculos ?? []).map((v) => v.natureza).find(Boolean)
  if (doTitulo) return doTitulo
  if (m.status === 'CONCILIADO' && (m.vinculos ?? []).length > 0) return 'Conta vinculada'
  if (m.status === 'CONCILIADO' || m.status === 'IGNORADO') return 'Sem tipo'
  return '—'
}

function naturezaGerencial(m: Mov) {
  const tipo = tipoTexto(m)
  return tipo === '—' ? 'Sem tipo' : tipo
}

function naturezasAtivas(ns: Natureza[]) {
  return ns.filter((n) => n.ativo !== false)
}

function labelGrupoNat(grupo: string) {
  return GRUPOS_NAT.find(([g]) => g === grupo)?.[1] ?? grupo
}

function NaturezaSelect({
  naturezas,
  value,
  onChange,
  grupos,
  required,
  className,
  ariaLabel,
  title,
  emptyLabel,
}: {
  naturezas: Natureza[]
  value: string
  onChange: (valor: string) => void
  grupos?: string[]
  required?: boolean
  className?: string
  ariaLabel?: string
  title?: string
  emptyLabel?: string
}) {
  const ativas = naturezasAtivas(naturezas).filter((n) => !grupos || grupos.includes(n.grupo))
  return (
    <select
      className={className}
      aria-label={ariaLabel}
      title={title}
      required={required}
      value={value}
      onChange={(e) => onChange(e.target.value)}
    >
      {emptyLabel != null ? <option value="">{emptyLabel}</option> : null}
      {GRUPOS_NAT.filter(([g]) => ativas.some((n) => n.grupo === g)).map(([g, label]) => (
        <optgroup key={g} label={label}>
          {ativas
            .filter((n) => n.grupo === g)
            .map((n) => (
              <option key={n.id} value={n.id}>
                {n.nome}
              </option>
            ))}
        </optgroup>
      ))}
    </select>
  )
}

function totaisMov(rows: Mov[]) {
  let entrou = 0
  let saiu = 0
  for (const m of rows) {
    const v = Number(m.valor)
    if (v >= 0) entrou += v
    else saiu += Math.abs(v)
  }
  return { entrou, saiu, liquido: entrou - saiu, qtd: rows.length }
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

function IconConfirmar() {
  return (
    <svg viewBox="0 0 24 24" width="16" height="16" aria-hidden>
      <path fill="currentColor" d="M9.2 16.2 5.5 12.5l-1.4 1.4 5.1 5.1 10.7-10.7-1.4-1.4z" />
    </svg>
  )
}

function IconVincular() {
  return (
    <svg viewBox="0 0 24 24" width="16" height="16" aria-hidden>
      <path
        fill="currentColor"
        d="M3.9 12a3.1 3.1 0 0 1 3.1-3.1h4V7H7a5 5 0 0 0 0 10h4v-1.9H7A3.1 3.1 0 0 1 3.9 12zM8 13h8v-2H8v2zm9-6h-4v1.9h4a3.1 3.1 0 0 1 0 6.2h-4V17h4a5 5 0 0 0 0-10z"
      />
    </svg>
  )
}

function IconClassificar() {
  return (
    <svg viewBox="0 0 24 24" width="16" height="16" aria-hidden>
      <path fill="currentColor" d="M4 6h16v2H4V6zm0 5h10v2H4v-2zm0 5h16v2H4v-2z" />
    </svg>
  )
}

function IconIgnorar() {
  return (
    <svg viewBox="0 0 24 24" width="16" height="16" aria-hidden>
      <path fill="currentColor" d="M6.4 5 5 6.4 10.6 12 5 17.6 6.4 19 12 13.4 17.6 19 19 17.6 13.4 12 19 6.4 17.6 5 12 10.6z" />
    </svg>
  )
}

function IconPlus() {
  return (
    <svg viewBox="0 0 24 24" width="16" height="16" aria-hidden>
      <path fill="currentColor" d="M11 5h2v6h6v2h-6v6h-2v-6H5v-2h6z" />
    </svg>
  )
}

function IconEditar() {
  return (
    <svg viewBox="0 0 24 24" width="16" height="16" aria-hidden>
      <path fill="currentColor" d="M4 17.2V20h2.8L17.9 8.9l-2.8-2.8L4 17.2zM20.7 6.1a1 1 0 0 0 0-1.4L19.3 3.3a1 1 0 0 0-1.4 0l-1.1 1.1 2.8 2.8 1.1-1.1z" />
    </svg>
  )
}

function IconBaixar() {
  return (
    <svg viewBox="0 0 24 24" width="16" height="16" aria-hidden>
      <path fill="currentColor" d="M9.2 16.2 5.5 12.5l-1.4 1.4 5.1 5.1 10.7-10.7-1.4-1.4z" />
    </svg>
  )
}

function IconGerar() {
  return (
    <svg viewBox="0 0 24 24" width="16" height="16" aria-hidden>
      <path fill="currentColor" d="M7 3h8l4 4v14H7V3zm8 1.5V8h3.5L15 4.5zM9 11h8v1.6H9V11zm0 3.2h8v1.6H9v-1.6zm0 3.2h5v1.6H9v-1.6z" />
    </svg>
  )
}

function IconPuxar() {
  return (
    <svg viewBox="0 0 24 24" width="16" height="16" aria-hidden>
      <path fill="currentColor" d="M12 5V2L8 6l4 4V7a5 5 0 1 1-5 5H5a7 7 0 1 0 7-7z" />
    </svg>
  )
}

function IconImportar() {
  return (
    <svg viewBox="0 0 24 24" width="16" height="16" aria-hidden>
      <path fill="currentColor" d="M12 16V5.8L8.4 9.4 7 8l5-5 5 5-1.4 1.4L13 5.8V16zM5 19h14v2H5z" />
    </svg>
  )
}

function IconAtualizar() {
  return (
    <svg viewBox="0 0 24 24" width="16" height="16" aria-hidden>
      <path fill="currentColor" d="M12 5V2L8 6l4 4V7a5 5 0 1 1-5 5H5a7 7 0 1 0 7-7z" />
    </svg>
  )
}

function IconLimpar() {
  return (
    <svg viewBox="0 0 24 24" width="16" height="16" aria-hidden>
      <path fill="currentColor" d="M6.4 5 5 6.4 10.6 12 5 17.6 6.4 19 12 13.4 17.6 19 19 17.6 13.4 12 19 6.4 17.6 5 12 10.6z" />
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

function IconAnterior() {
  return (
    <svg viewBox="0 0 24 24" width="16" height="16" aria-hidden>
      <path fill="currentColor" d="M15.4 5.4 14 4l-8 8 8 8 1.4-1.4L8.8 12z" />
    </svg>
  )
}

function IconProxima() {
  return (
    <svg viewBox="0 0 24 24" width="16" height="16" aria-hidden>
      <path fill="currentColor" d="M8.6 5.4 10 4l8 8-8 8-1.4-1.4L15.2 12z" />
    </svg>
  )
}

function HintAjuda({
  id,
  aberto,
  titulo,
  onToggle,
  children,
}: {
  id: string
  aberto: boolean
  titulo: string
  onToggle: () => void
  children: ReactNode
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
        <span id={id} className="nf-ajuda-popover fin-ajuda-popover" role="dialog" aria-label={titulo}>
          <span className="nf-ajuda-title">
            <strong>{titulo}</strong>
          </span>
          {children}
        </span>
      ) : null}
    </span>
  )
}

function Pager({
  pagina,
  total,
  texto,
  onPrev,
  onNext,
}: {
  pagina: number
  total: number
  texto: string
  onPrev: () => void
  onNext: () => void
}) {
  return (
    <div className="nf-lista-pager fin-pager">
      <AcaoIcone label="Anterior" disabled={pagina <= 1} onClick={onPrev}>
        <IconAnterior />
      </AcaoIcone>
      <span className="muted">{texto}</span>
      <AcaoIcone label="Próxima" disabled={pagina >= total} onClick={onNext}>
        <IconProxima />
      </AcaoIcone>
    </div>
  )
}

function AcaoIcone({
  label,
  onClick,
  disabled,
  tone = 'default',
  type = 'button',
  children,
}: {
  label: string
  onClick?: () => void
  disabled?: boolean
  tone?: 'default' | 'primary' | 'danger'
  type?: 'button' | 'submit'
  children: ReactNode
}) {
  return (
    <button
      type={type}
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

function FragmentNaturezaGrupo({
  grupo,
  label,
  itens,
  escreve,
  busy,
  editNatId,
  editNatNome,
  colunas,
  onEdit,
  onCancel,
  onNome,
  onSalvar,
  onAlternar,
}: {
  grupo: string
  label: string
  itens: Natureza[]
  escreve: boolean
  busy: boolean
  editNatId: number | null
  editNatNome: string
  colunas: number
  onEdit: (n: Natureza) => void
  onCancel: () => void
  onNome: (valor: string) => void
  onSalvar: (id: number) => void
  onAlternar: (n: Natureza) => void
}) {
  return (
    <>
      <tr className="fin-dia">
        <td colSpan={colunas}>
          <strong>{label}</strong>
          <span>{itens.length} tipo(s)</span>
        </td>
      </tr>
      {itens.map((n) => {
        const editando = editNatId === n.id
        const ativa = n.ativo !== false
        return (
          <tr key={n.id}>
            <td className="mono">{n.codigo}</td>
            <td>
              {editando ? (
                <input
                  value={editNatNome}
                  onChange={(e) => onNome(e.target.value)}
                  maxLength={80}
                  aria-label={`Nome de ${n.codigo}`}
                />
              ) : (
                n.nome
              )}
            </td>
            <td>
              <StatusIcone label={label} tone={tomGrupo(grupo)} />
            </td>
            <td>
              <StatusIcone label={ativa ? 'Ativa' : 'Inativa'} tone={ativa ? 'ok' : 'muted'} />
              {n.sistema ? <span className="muted"> · sistema</span> : null}
            </td>
            {escreve ? (
              <td className="nf-col-acoes">
                {editando ? (
                  <>
                    <AcaoIcone label="Salvar nome" tone="primary" disabled={busy || !editNatNome.trim()} onClick={() => onSalvar(n.id)}>
                      <IconConfirmar />
                    </AcaoIcone>
                    <AcaoIcone label="Cancelar edição" disabled={busy} onClick={onCancel}>
                      <IconIgnorar />
                    </AcaoIcone>
                  </>
                ) : (
                  <>
                    <AcaoIcone label="Renomear" disabled={busy} onClick={() => onEdit(n)}>
                      <IconEditar />
                    </AcaoIcone>
                    {!n.sistema ? (
                      <AcaoIcone
                        label={ativa ? 'Desativar' : 'Reativar'}
                        tone={ativa ? 'danger' : 'primary'}
                        disabled={busy}
                        onClick={() => onAlternar(n)}
                      >
                        {ativa ? <IconIgnorar /> : <IconConfirmar />}
                      </AcaoIcone>
                    ) : null}
                  </>
                )}
              </td>
            ) : null}
          </tr>
        )
      })}
    </>
  )
}

function FragmentDia({
  grupo,
  escreve,
  busy,
  naturezas,
  naturezaMov,
  sugestaoMov,
  onNatureza,
  onSugestao,
  onConfirmar,
  onVincular,
  onClassificar,
  onIgnorar,
  onDesfazer,
}: {
  grupo: { dia: string; itens: Mov[]; totais: { entrou: number; saiu: number; liquido: number; qtd: number } }
  escreve: boolean
  busy: boolean
  naturezas: Natureza[]
  naturezaMov: Record<number, string>
  sugestaoMov: Record<number, string>
  onNatureza: (id: number, valor: string) => void
  onSugestao: (id: number, valor: string) => void
  onConfirmar: (movId: number, sugestao: Sugestao) => void
  onVincular: (mov: Mov) => void
  onClassificar: (movId: number) => void
  onIgnorar: (movId: number) => void
  onDesfazer: (movId: number) => void
}) {
  return (
    <>
      <tr className="fin-dia">
        <td colSpan={8}>
          <strong>{dataBr(grupo.dia)}</strong>
          <span>
            {grupo.totais.qtd} lançamento(s) · entrou {reais(grupo.totais.entrou)} · saiu {reais(grupo.totais.saiu)} · líquido{' '}
            {reais(grupo.totais.liquido)}
          </span>
        </td>
      </tr>
      {grupo.itens.map((m) => {
        const valor = Number(m.valor)
        const sugestoes = m.sugestoes ?? []
        const escolhida = Number(sugestaoMov[m.id] || sugestoes[0]?.titulo_id || 0)
        const sugestao = sugestoes.find((s) => s.titulo_id === escolhida) ?? sugestoes[0]
        return (
          <tr key={m.id}>
            <td className="nf-cell-clip" title={m.descricao || ''}>
              {m.descricao || 'Lançamento do banco'}
            </td>
            <td className="fin-col-conta" title={m.conta || undefined}>
              {m.conta || '—'}
            </td>
            <td className="num fin-entrou">{valor >= 0 ? reais(valor) : '—'}</td>
            <td className="num fin-saiu">{valor < 0 ? reais(Math.abs(valor)) : '—'}</td>
            <td>
              <StatusIcone label={situacaoMov(m.status)} tone={tomSituacao(m.status)} />
            </td>
            <td className="nf-cell-clip" title={tipoTexto(m)}>
              {tipoTexto(m)}
            </td>
            <td className="nf-cell-clip" title={vinculoTexto(m)}>
              {vinculoTexto(m)}
            </td>
            <td className="nf-col-acoes">
              {escreve && m.status === 'PENDENTE' && m.venda_reservada ? (
                <StatusIcone label={`Reservado para ${m.venda_reservada}. Será vinculado ao faturar.`} tone="info" />
              ) : escreve && m.status === 'PENDENTE' ? (
                <div className="fin-conf-acoes">
                  {sugestoes.length > 1 ? (
                    <select
                      className="fin-conf-sugestao"
                      aria-label="Conta sugerida"
                      title={(() => {
                        const s = sugestoes.find((x) => x.titulo_id === escolhida)
                        return s ? `${s.parceiro || s.codigo} · ${s.codigo}` : 'Conta sugerida'
                      })()}
                      value={String(escolhida)}
                      onChange={(e) => onSugestao(m.id, e.target.value)}
                    >
                      {sugestoes.map((s) => (
                        <option key={s.titulo_id} value={s.titulo_id}>
                          {s.parceiro || s.codigo} · {s.codigo}
                        </option>
                      ))}
                    </select>
                  ) : null}
                  {sugestao ? (
                    <AcaoIcone
                      label={`Confirmar ${sugestao.parceiro || sugestao.codigo} · ${sugestao.codigo} · ${reais(sugestao.valor)}${sugestao.status === 'BAIXADO' ? ' · já baixado' : ''} (${sugestao.motivo})`}
                      tone="primary"
                      disabled={busy || !escolhida}
                      onClick={() => onConfirmar(m.id, sugestao)}
                    >
                      <IconConfirmar />
                    </AcaoIcone>
                  ) : null}
                  <AcaoIcone label="Vincular título" disabled={busy} onClick={() => onVincular(m)}>
                    <IconVincular />
                  </AcaoIcone>
                  <NaturezaSelect
                    className="fin-conf-tipo"
                    ariaLabel="Tipo deste lançamento"
                    title={
                      naturezas.find((n) => String(n.id) === String(naturezaMov[m.id] ?? ''))?.nome ||
                      'Tipo deste lançamento'
                    }
                    naturezas={naturezas}
                    value={naturezaMov[m.id] ?? ''}
                    onChange={(valor) => onNatureza(m.id, valor)}
                    emptyLabel="Tipo"
                  />
                  <AcaoIcone
                    label="Classificar"
                    disabled={busy || !naturezaMov[m.id]}
                    onClick={() => onClassificar(m.id)}
                  >
                    <IconClassificar />
                  </AcaoIcone>
                  <AcaoIcone label="Ignorar" tone="danger" disabled={busy} onClick={() => onIgnorar(m.id)}>
                    <IconIgnorar />
                  </AcaoIcone>
                </div>
              ) : escreve && (m.status === 'CONCILIADO' || m.status === 'IGNORADO') ? (
                <AcaoIcone
                  label={m.status === 'IGNORADO' ? 'Reverter ignorado' : 'Reverter vínculo'}
                  disabled={busy}
                  onClick={() => onDesfazer(m.id)}
                >
                  <IconDesfazer />
                </AcaoIcone>
              ) : (
                <StatusIcone
                  label={m.status === 'PENDENTE' ? 'Somente leitura' : situacaoMov(m.status)}
                  tone={m.status === 'PENDENTE' ? 'muted' : tomSituacao(m.status)}
                />
              )}
            </td>
          </tr>
        )
      })}
    </>
  )
}

export function FinanceiroPage({ user }: { user?: User | null }) {
  const pedirConfirmacao = useConfirmacao()
  const escreve = can(user, 'financeiro.escrever')
  const [tab, setTab] = useState('Receber')
  const [titulos, setTitulos] = useState<Titulo[]>([])
  const [resumo, setResumo] = useState({ receber_aberto: '0.00', pagar_aberto: '0.00' })
  const [naturezas, setNaturezas] = useState<Natureza[]>([])
  const [contas, setContas] = useState<Conta[]>([])
  const [inter, setInter] = useState<InterEmpresa | null>(null)
  const [movs, setMovs] = useState<Mov[]>([])
  const [nfes, setNfes] = useState<NfePend[]>([])
  const [resultado, setResultado] = useState<Resultado | null>(null)
  const [naturezaMov, setNaturezaMov] = useState<Record<number, string>>({})
  const [sugestaoMov, setSugestaoMov] = useState<Record<number, string>>({})
  const [movVinculo, setMovVinculo] = useState<Mov | null>(null)
  const [tituloVinculo, setTituloVinculo] = useState<Titulo | null>(null)
  const [ajuda, setAjuda] = useState<string | null>(null)
  const [filtroTituloStatus, setFiltroTituloStatus] = useState('')
  const [filtroTituloBusca, setFiltroTituloBusca] = useState('')
  const [filtroTituloDe, setFiltroTituloDe] = useState('')
  const [filtroTituloAte, setFiltroTituloAte] = useState('')
  const [tituloSort, setTituloSort] = useState<{ key: TituloSortKey; dir: 'asc' | 'desc' }>({ key: 'vencimento', dir: 'asc' })
  const [paginaTitulo, setPaginaTitulo] = useState(1)
  const [visaoConferir, setVisaoConferir] = useState<VisaoConferir>('dia')
  const [filtroConta, setFiltroConta] = useState('')
  const [filtroDe, setFiltroDe] = useState('')
  const [filtroAte, setFiltroAte] = useState('')
  const [filtroStatus, setFiltroStatus] = useState('')
  const [filtroSentido, setFiltroSentido] = useState('')
  const [filtroBusca, setFiltroBusca] = useState('')
  const [paginaDia, setPaginaDia] = useState(1)
  const [paginaConc, setPaginaConc] = useState(1)
  const [concSort, setConcSort] = useState<{ key: ConcSortKey; dir: 'asc' | 'desc' }>({ key: 'data', dir: 'desc' })
  const [error, setError] = useState<string | null>(null)
  const [msg, setMsg] = useState<string | null>(null)
  const [busy, setBusy] = useState(false)

  const [tipoAvulso, setTipoAvulso] = useState<'RECEBER' | 'PAGAR'>('PAGAR')
  const [naturezaId, setNaturezaId] = useState('')
  const [valor, setValor] = useState('')
  const [vencimento, setVencimento] = useState('')
  const [descricao, setDescricao] = useState('')
  const [contaNome, setContaNome] = useState('')
  const [contaOrigem, setContaOrigem] = useState('OFX')
  const [contaId, setContaId] = useState('')
  const [novaNatNome, setNovaNatNome] = useState('')
  const [novaNatGrupo, setNovaNatGrupo] = useState('DESPESA')
  const [editNatId, setEditNatId] = useState<number | null>(null)
  const [editNatNome, setEditNatNome] = useState('')
  const [de, setDe] = useState(() => new Date().toISOString().slice(0, 8) + '01')
  const [ate, setAte] = useState(() => new Date().toISOString().slice(0, 10))

  async function refresh() {
    const [t, n, c, m, nf] = await Promise.all([
      api<{ titulos: Titulo[]; resumo: { receber_aberto: string; pagar_aberto: string } }>('/api/v1/financeiro/titulos'),
      api<{ naturezas: Natureza[] }>('/api/v1/financeiro/naturezas'),
      api<{ contas: Conta[]; inter?: InterEmpresa }>('/api/v1/financeiro/contas'),
      api<{ movimentos: Mov[] }>('/api/v1/financeiro/movimentos'),
      api<{ documentos: NfePend[] }>('/api/v1/financeiro/nfe-pendentes'),
    ])
    setTitulos(t.titulos)
    setResumo(t.resumo)
    setNaturezas(n.naturezas)
    setContas(c.contas)
    setInter(c.inter ?? null)
    setMovs(m.movimentos)
    setNfes(nf.documentos)
    const grupoAvulso = tipoAvulso === 'RECEBER' ? 'RECEITA' : 'DESPESA'
    const natAvulso = naturezasAtivas(n.naturezas).filter((item) => item.grupo === grupoAvulso)
    if (!naturezaId && natAvulso[0]) setNaturezaId(String(natAvulso[0].id))
    else if (naturezaId && !natAvulso.some((item) => String(item.id) === naturezaId) && natAvulso[0]) {
      setNaturezaId(String(natAvulso[0].id))
    }
    const contaInter = c.contas.find((item) => item.origem === 'INTER')
    if (!contaId && (contaInter || c.contas[0])) setContaId(String((contaInter ?? c.contas[0]).id))
  }

  useEffect(() => {
    refresh().catch((err) => setError(err instanceof Error ? err.message : 'Erro'))
  }, [])

  useEffect(() => {
    const grupo = tipoAvulso === 'RECEBER' ? 'RECEITA' : 'DESPESA'
    const lista = naturezasAtivas(naturezas).filter((n) => n.grupo === grupo)
    if (lista.length === 0) return
    if (!lista.some((n) => String(n.id) === naturezaId)) setNaturezaId(String(lista[0].id))
  }, [tipoAvulso, naturezas, naturezaId])

  async function concluirVinculo(mensagem: string) {
    setMovVinculo(null)
    setTituloVinculo(null)
    setError(null)
    setMsg(mensagem)
    try {
      await refresh()
    } catch (err) {
      setError(err instanceof Error ? err.message : 'Falha ao atualizar')
    }
  }

  async function criarAvulso(e: FormEvent) {
    e.preventDefault()
    setBusy(true)
    setError(null)
    try {
      await api('/api/v1/financeiro/titulos', {
        method: 'POST',
        body: JSON.stringify({
          tipo: tipoAvulso,
          natureza_id: Number(naturezaId),
          valor,
          vencimento,
          descricao: descricao || null,
        }),
      })
      setValor('')
      setDescricao('')
      setMsg('Lançamento incluído.')
      await refresh()
    } catch (err) {
      setError(err instanceof Error ? err.message : 'Falha ao lançar')
    } finally {
      setBusy(false)
    }
  }

  async function criarNatureza(e: FormEvent) {
    e.preventDefault()
    setBusy(true)
    setError(null)
    try {
      await api('/api/v1/financeiro/naturezas', {
        method: 'POST',
        body: JSON.stringify({ nome: novaNatNome, grupo: novaNatGrupo }),
      })
      setNovaNatNome('')
      setMsg('Natureza incluída.')
      await refresh()
    } catch (err) {
      setError(err instanceof Error ? err.message : 'Não foi possível incluir a natureza')
    } finally {
      setBusy(false)
    }
  }

  async function salvarNatureza(id: number) {
    setBusy(true)
    setError(null)
    try {
      await api(`/api/v1/financeiro/naturezas/${id}`, {
        method: 'PATCH',
        body: JSON.stringify({ nome: editNatNome }),
      })
      setEditNatId(null)
      setEditNatNome('')
      setMsg('Natureza atualizada.')
      await refresh()
    } catch (err) {
      setError(err instanceof Error ? err.message : 'Não foi possível atualizar a natureza')
    } finally {
      setBusy(false)
    }
  }

  async function alternarNatureza(n: Natureza) {
    if (n.sistema) return
    const desativar = n.ativo !== false
    const ok = await pedirConfirmacao({
      titulo: desativar ? 'Desativar natureza' : 'Reativar natureza',
      mensagem: desativar
        ? `Desativar ${n.codigo} · ${n.nome}? Ela sai dos selects novos. O histórico permanece.`
        : `Reativar ${n.codigo} · ${n.nome}? Ela volta a aparecer nos selects.`,
      tom: desativar ? 'danger' : 'primary',
    })
    if (!ok) return
    setBusy(true)
    setError(null)
    try {
      await api(`/api/v1/financeiro/naturezas/${n.id}`, {
        method: 'PATCH',
        body: JSON.stringify({ ativo: n.ativo === false }),
      })
      setMsg(n.ativo === false ? 'Natureza reativada.' : 'Natureza desativada. O histórico permanece.')
      await refresh()
    } catch (err) {
      setError(err instanceof Error ? err.message : 'Não foi possível alterar a natureza')
    } finally {
      setBusy(false)
    }
  }

  async function pagarNfe(id: number) {
    const nfe = nfes.find((d) => d.id === id)
    const ok = await pedirConfirmacao({
      titulo: 'Gerar a pagar',
      mensagem: `Gerar contas a pagar de ${nfe?.codigo || 'esta NF-e'}${nfe?.valor_total ? ` · ${reais(nfe.valor_total)}` : ''}?`,
    })
    if (!ok) return
    setBusy(true)
    setError(null)
    try {
      await api(`/api/v1/financeiro/nfe/${id}/pagar`, { method: 'POST', body: JSON.stringify({}) })
      setMsg('Contas a pagar da NF-e gerado.')
      await refresh()
    } catch (err) {
      setError(err instanceof Error ? err.message : 'Falha')
    } finally {
      setBusy(false)
    }
  }

  async function criarConta(e: FormEvent) {
    e.preventDefault()
    setBusy(true)
    try {
      await api('/api/v1/financeiro/contas', {
        method: 'POST',
        body: JSON.stringify({ nome: contaNome, origem: contaOrigem, banco: contaOrigem === 'INTER' ? 'Inter' : contaNome }),
      })
      setContaNome('')
      await refresh()
    } catch (err) {
      setError(err instanceof Error ? err.message : 'Falha ao criar conta')
    } finally {
      setBusy(false)
    }
  }

  async function importarOfx(e: FormEvent<HTMLFormElement>) {
    e.preventDefault()
    if (!contaId) return
    const input = e.currentTarget.elements.namedItem('ofx') as HTMLInputElement
    if (!input.files?.[0]) return
    setBusy(true)
    setError(null)
    try {
      const body = new FormData()
      body.append('arquivo', input.files[0])
      const res = await api<{ importados: number; repetidos: number }>(`/api/v1/financeiro/contas/${contaId}/ofx`, {
        method: 'POST',
        body,
      })
      setMsg(`OFX: ${res.importados} lançamento(s) novo(s). Abra Conferir extrato para confirmar cada um.`)
      await refresh()
    } catch (err) {
      setError(err instanceof Error ? err.message : 'Falha no OFX')
    } finally {
      setBusy(false)
    }
  }

  async function puxarInter() {
    if (!contaId) return
    setBusy(true)
    setError(null)
    try {
      const res = await api<{ importados: number; repetidos: number }>(`/api/v1/financeiro/contas/${contaId}/extrato-inter`, {
        method: 'POST',
        body: JSON.stringify({ de, ate }),
      })
      setMsg(`Extrato do Inter: ${res.importados} lançamento(s) novo(s). Abra Conferir extrato para confirmar cada um.`)
      await refresh()
    } catch (err) {
      setError(err instanceof Error ? err.message : 'Falha no extrato Inter')
    } finally {
      setBusy(false)
    }
  }

  async function conciliar(movId: number, sugestao?: Sugestao) {
    const natureza = Number(naturezaMov[movId] || 0)
    const tituloId = sugestao?.titulo_id
    const grupo = sugestao?.movimento_ids ?? []
    if (!tituloId && !natureza) {
      setError('Escolha o tipo deste lançamento antes de classificar.')
      return
    }
    const naturezaNome = naturezas.find((n) => n.id === natureza)?.nome
    const receitaSemTitulo = !tituloId && naturezas.find((n) => n.id === natureza)?.codigo === 'REC-VENDA'
    const ok = await pedirConfirmacao({
      titulo: tituloId ? 'Confirmar vínculo' : 'Classificar lançamento',
      mensagem: tituloId
        ? `${grupo.length > 1 ? `Vincular ${grupo.length} lançamentos deste dia` : 'Confirmar este lançamento'} a ${sugestao?.codigo || 'a conta'} (${reais(sugestao?.valor || 0)})? Se a conta ainda estiver em aberto, ela é baixada.`
        : receitaSemTitulo
          ? 'Classificar como receita de venda sem título? Se este recebimento for virar NF-e, prefira “Vincular título” ou “Criar venda”.'
          : `Classificar este lançamento${naturezaNome ? ` como ${naturezaNome}` : ''}? Ele sai da conferência.`,
    })
    if (!ok) return
    setBusy(true)
    setError(null)
    try {
      // Tipo escolhido no seletor tem prioridade; sem escolha, o backend herda do título.
      if (tituloId && grupo.length > 1) {
        await api(`/api/v1/financeiro/titulos/${tituloId}/vincular`, {
          method: 'POST',
          body: JSON.stringify({ movimento_ids: grupo, natureza_id: natureza > 0 ? natureza : null }),
        })
      } else {
        await api(`/api/v1/financeiro/movimentos/${movId}/conciliar`, {
          method: 'POST',
          body: JSON.stringify({
            titulo_ids: tituloId ? [tituloId] : [],
            natureza_id: natureza > 0 ? natureza : null,
          }),
        })
      }
      setMsg(tituloId ? 'Lançamento conferido com a conta.' : 'Lançamento classificado.')
      setNaturezaMov((prev) => {
        const next = { ...prev }
        delete next[movId]
        return next
      })
      await refresh()
    } catch (err) {
      setError(err instanceof Error ? err.message : 'Não foi possível conferir este lançamento')
    } finally {
      setBusy(false)
    }
  }

  async function desfazerMov(id: number) {
    const ok = await pedirConfirmacao({
      titulo: 'Reverter lançamento',
      mensagem: 'Reverter este lançamento? Ele volta para conferência. Se a baixa foi feita neste vínculo, a conta retorna para em aberto.',
      tom: 'danger',
    })
    if (!ok) return
    setBusy(true)
    setError(null)
    try {
      await api(`/api/v1/financeiro/movimentos/${id}/desfazer`, { method: 'POST', body: '{}' })
      setMsg('Lançamento revertido. Ele voltou para conferência.')
      await refresh()
    } catch (err) {
      setError(err instanceof Error ? err.message : 'Não foi possível reverter este lançamento')
    } finally {
      setBusy(false)
    }
  }

  async function ignorarMov(id: number) {
    const ok = await pedirConfirmacao({
      titulo: 'Ignorar lançamento',
      mensagem: 'Ignorar este lançamento? Ele não entra no resultado.',
      tom: 'danger',
    })
    if (!ok) return
    setBusy(true)
    setError(null)
    try {
      await api(`/api/v1/financeiro/movimentos/${id}/ignorar`, { method: 'POST', body: '{}' })
      setMsg('Lançamento ignorado. Ele não entra no resultado.')
      await refresh()
    } catch (err) {
      setError(err instanceof Error ? err.message : 'Não foi possível ignorar')
    } finally {
      setBusy(false)
    }
  }

  async function carregarResultado() {
    setBusy(true)
    try {
      const res = await api<Resultado>(`/api/v1/financeiro/resultado?de=${de}&ate=${ate}`)
      setResultado(res)
    } catch (err) {
      setError(err instanceof Error ? err.message : 'Falha no resultado')
    } finally {
      setBusy(false)
    }
  }

  const titulosDaAba = useMemo(
    () => titulos.filter((t) => (tab === 'Pagar' ? t.tipo === 'PAGAR' : t.tipo !== 'PAGAR')),
    [titulos, tab],
  )

  const titulosFiltrados = useMemo(() => {
    const busca = filtroTituloBusca.trim().toLocaleLowerCase('pt-BR')
    const rows = titulosDaAba.filter((t) => {
      if (filtroTituloStatus === 'SEM_EXTRATO') {
        if (t.status !== 'BAIXADO' || (t.extrato?.length ?? 0) > 0) return false
      } else if (filtroTituloStatus && t.status !== filtroTituloStatus) return false
      const venc = (t.vencimento || '').slice(0, 10)
      if (filtroTituloDe && venc && venc < filtroTituloDe) return false
      if (filtroTituloAte && venc && venc > filtroTituloAte) return false
      if (busca) {
        const texto = [t.codigo, t.parceiro, t.descricao, t.natureza, t.origem, t.faturamento, situacaoTitulo(t.status)]
          .filter(Boolean)
          .join(' ')
          .toLocaleLowerCase('pt-BR')
        if (!texto.includes(busca)) return false
      }
      return true
    })
    const mul = tituloSort.dir === 'asc' ? 1 : -1
    rows.sort((a, b) => {
      const valor = (t: Titulo): string | number => {
        if (tituloSort.key === 'valor') return Number(t.valor)
        if (tituloSort.key === 'parceiro') return t.parceiro || t.descricao || ''
        if (tituloSort.key === 'natureza') return t.natureza || ''
        if (tituloSort.key === 'origem') return t.origem || ''
        if (tituloSort.key === 'status') return t.status || ''
        if (tituloSort.key === 'codigo') return t.codigo || ''
        return t.vencimento || ''
      }
      const va = valor(a)
      const vb = valor(b)
      if (typeof va === 'number' && typeof vb === 'number') return (va - vb) * mul
      return String(va).localeCompare(String(vb), 'pt-BR', { numeric: true }) * mul
    })
    return rows
  }, [titulosDaAba, filtroTituloStatus, filtroTituloBusca, filtroTituloDe, filtroTituloAte, tituloSort])

  const tituloTotalPaginas = Math.max(1, Math.ceil(titulosFiltrados.length / TITULO_PAGE_SIZE) || 1)
  const paginaTituloAtual = Math.min(Math.max(1, paginaTitulo), tituloTotalPaginas)
  const titulosPagina = titulosFiltrados.slice((paginaTituloAtual - 1) * TITULO_PAGE_SIZE, paginaTituloAtual * TITULO_PAGE_SIZE)

  const resumoTitulos = useMemo(() => {
    const abertos = titulosFiltrados.filter((t) => t.status === 'ABERTO')
    const baixados = titulosFiltrados.filter((t) => t.status === 'BAIXADO' || t.status === 'QUITADO')
    const vencidos = abertos.filter((t) => t.vencimento && t.vencimento.slice(0, 10) < hojeIso())
    const soma = (rows: Titulo[]) => rows.reduce((acc, t) => acc + Number(t.valor || 0), 0)
    return {
      qtd: titulosFiltrados.length,
      abertos: abertos.length,
      abertoValor: soma(abertos),
      baixados: baixados.length,
      vencidos: vencidos.length,
    }
  }, [titulosFiltrados])

  useEffect(() => {
    setPaginaTitulo(1)
  }, [tab, filtroTituloStatus, filtroTituloBusca, filtroTituloDe, filtroTituloAte, tituloSort])

  useEffect(() => {
    if (tab !== 'Resultado') return
    carregarResultado().catch((err) => setError(err instanceof Error ? err.message : 'Falha no resultado'))
  }, [tab])

  function alternarTituloSort(key: TituloSortKey) {
    setTituloSort((prev) =>
      prev.key === key ? { key, dir: prev.dir === 'asc' ? 'desc' : 'asc' } : { key, dir: key === 'valor' || key === 'vencimento' ? 'desc' : 'asc' },
    )
  }

  function marcaTitulo(key: TituloSortKey) {
    if (tituloSort.key !== key) return ''
    return tituloSort.dir === 'asc' ? ' ↑' : ' ↓'
  }

  const movimentosBase = useMemo(() => {
    const busca = filtroBusca.trim().toLocaleLowerCase('pt-BR')
    return movs.filter((m) => {
      if (filtroConta && String(m.conta_id ?? '') !== filtroConta) return false
      if (filtroDe && m.data < filtroDe) return false
      if (filtroAte && m.data > filtroAte) return false
      if (filtroSentido === 'ENTROU' && Number(m.valor) < 0) return false
      if (filtroSentido === 'SAIU' && Number(m.valor) >= 0) return false
      if (busca) {
        const texto = [
          m.descricao,
          m.conta,
          m.natureza,
          m.origem,
          situacaoMov(m.status),
          ...(m.vinculos ?? []).flatMap((v) => [v.codigo, v.parceiro, v.natureza]),
        ]
          .filter(Boolean)
          .join(' ')
          .toLocaleLowerCase('pt-BR')
        if (!texto.includes(busca)) return false
      }
      return true
    })
  }, [movs, filtroConta, filtroDe, filtroAte, filtroSentido, filtroBusca])

  const movimentosFiltrados = useMemo(
    () => movimentosBase.filter((m) => !filtroStatus || m.status === filtroStatus),
    [movimentosBase, filtroStatus],
  )

  const movimentosResumo = visaoConferir === 'conciliado' ? movimentosBase : movimentosFiltrados

  const movimentosPorDia = useMemo(() => {
    const grupos = new Map<string, Mov[]>()
    for (const m of movimentosFiltrados) {
      const dia = m.data?.slice(0, 10) || ''
      const atual = grupos.get(dia) ?? []
      atual.push(m)
      grupos.set(dia, atual)
    }
    return [...grupos.entries()]
      .sort((a, b) => b[0].localeCompare(a[0]))
      .map(([dia, itens]) => ({
        dia,
        itens: [...itens].sort((a, b) => b.id - a.id),
        totais: totaisMov(itens),
      }))
  }, [movimentosFiltrados])

  const diasTotalPaginas = Math.max(1, Math.ceil(movimentosPorDia.length / DIA_PAGE_SIZE) || 1)
  const paginaDiaAtual = Math.min(Math.max(1, paginaDia), diasTotalPaginas)
  const diasPagina = movimentosPorDia.slice((paginaDiaAtual - 1) * DIA_PAGE_SIZE, paginaDiaAtual * DIA_PAGE_SIZE)

  const conciliados = useMemo(() => {
    const rows = movimentosBase.filter((m) => m.status === 'CONCILIADO')
    const mul = concSort.dir === 'asc' ? 1 : -1
    rows.sort((a, b) => {
      const valor = (m: Mov): string | number => {
        if (concSort.key === 'valor') return Number(m.valor)
        if (concSort.key === 'descricao') return m.descricao || ''
        if (concSort.key === 'conta') return m.conta || ''
        if (concSort.key === 'natureza') return m.natureza || naturezaGerencial(m)
        if (concSort.key === 'vinculo') return vinculoTexto(m)
        return m.data || ''
      }
      const va = valor(a)
      const vb = valor(b)
      if (typeof va === 'number' && typeof vb === 'number') return (va - vb) * mul
      return String(va).localeCompare(String(vb), 'pt-BR', { numeric: true }) * mul
    })
    return rows
  }, [movimentosBase, concSort])

  const concTotalPaginas = Math.max(1, Math.ceil(conciliados.length / CONC_PAGE_SIZE) || 1)
  const paginaConcAtual = Math.min(Math.max(1, paginaConc), concTotalPaginas)
  const conciliadosPagina = conciliados.slice((paginaConcAtual - 1) * CONC_PAGE_SIZE, paginaConcAtual * CONC_PAGE_SIZE)

  const gerencial = useMemo(() => {
    const pendentes = movimentosResumo.filter((m) => m.status === 'PENDENTE')
    const conferidos = movimentosResumo.filter((m) => m.status === 'CONCILIADO')
    const ignorados = movimentosResumo.filter((m) => m.status === 'IGNORADO')
    const porNatureza = new Map<string, Mov[]>()
    for (const m of conferidos) {
      const nome = naturezaGerencial(m)
      const atual = porNatureza.get(nome) ?? []
      atual.push(m)
      porNatureza.set(nome, atual)
    }
    return {
      totais: totaisMov(movimentosResumo),
      pendentes: totaisMov(pendentes),
      conferidos: totaisMov(conferidos),
      ignorados: totaisMov(ignorados),
      percentual: movimentosResumo.length
        ? Math.round((conferidos.length / movimentosResumo.length) * 100)
        : 0,
      dias: movimentosPorDia,
      naturezas: [...porNatureza.entries()]
        .map(([natureza, itens]) => ({ natureza, ...totaisMov(itens) }))
        .sort((a, b) => b.qtd - a.qtd || a.natureza.localeCompare(b.natureza, 'pt-BR')),
    }
  }, [movimentosResumo, movimentosFiltrados, movimentosPorDia])

  useEffect(() => {
    setPaginaDia(1)
    setPaginaConc(1)
  }, [filtroConta, filtroDe, filtroAte, filtroStatus, filtroSentido, filtroBusca, visaoConferir])

  function alternarConcSort(key: ConcSortKey) {
    setConcSort((prev) =>
      prev.key === key ? { key, dir: prev.dir === 'asc' ? 'desc' : 'asc' } : { key, dir: key === 'data' || key === 'valor' ? 'desc' : 'asc' },
    )
    setPaginaConc(1)
  }

  function marcaConc(key: ConcSortKey) {
    if (concSort.key !== key) return ''
    return concSort.dir === 'asc' ? ' ↑' : ' ↓'
  }

  function limparFiltros() {
    setFiltroConta('')
    setFiltroDe('')
    setFiltroAte('')
    setFiltroStatus('')
    setFiltroSentido('')
    setFiltroBusca('')
  }

  return (
    <div className="page fin-page desk-page">
      <PageHeader
        title="Financeiro"
        description={`Receber em aberto ${reais(resumo.receber_aberto)} · Pagar em aberto ${reais(resumo.pagar_aberto)}`}
      />
      {error && <p className="err">{error}</p>}
      {msg && <p className="ok">{msg}</p>}
      <CadastroTabs tabs={TABS} active={tab} onChange={setTab} />

      {(tab === 'Receber' || tab === 'Pagar') && (
        <>
          {escreve ? (
            <section className="panel fin-bloco">
              <div className="fin-conferir-head">
                <h2>Lançamento avulso</h2>
                <HintAjuda
                  id="fin-ajuda-avulso"
                  aberto={ajuda === 'avulso'}
                  titulo="Lançamento avulso"
                  onToggle={() => setAjuda((v) => (v === 'avulso' ? null : 'avulso'))}
                >
                  <span className="muted">Inclui uma conta a receber ou a pagar sem nota. O tipo, a natureza, o valor e o vencimento entram na lista abaixo.</span>
                </HintAjuda>
              </div>
              <form className="fin-filtros fin-form-linha" onSubmit={criarAvulso}>
                <label>
                  Tipo
                  <select value={tipoAvulso} onChange={(e) => setTipoAvulso(e.target.value as 'RECEBER' | 'PAGAR')}>
                    <option value="PAGAR">Pagar</option>
                    <option value="RECEBER">Receber</option>
                  </select>
                </label>
                <label>
                  Natureza
                  <NaturezaSelect
                    naturezas={naturezas}
                    value={naturezaId}
                    onChange={setNaturezaId}
                    grupos={tipoAvulso === 'RECEBER' ? ['RECEITA'] : ['DESPESA']}
                    required
                  />
                </label>
                <label>
                  Valor
                  <input value={valor} onChange={(e) => setValor(e.target.value)} required />
                </label>
                <label>
                  Vencimento
                  <input type="date" value={vencimento} onChange={(e) => setVencimento(e.target.value)} required />
                </label>
                <label className="fin-filtro-busca">
                  Descrição
                  <input value={descricao} onChange={(e) => setDescricao(e.target.value)} />
                </label>
                <AcaoIcone label="Incluir" tone="primary" type="submit" disabled={busy}>
                  <IconPlus />
                </AcaoIcone>
              </form>
            </section>
          ) : null}

          {tab === 'Pagar' && nfes.length > 0 ? (
            <section className="panel fin-bloco">
              <div className="fin-conferir-head">
                <h2>NF-e sem contas a pagar</h2>
                <HintAjuda
                  id="fin-ajuda-nfe"
                  aberto={ajuda === 'nfe'}
                  titulo="NF-e sem contas a pagar"
                  onToggle={() => setAjuda((v) => (v === 'nfe' ? null : 'nfe'))}
                >
                  <span className="muted">Notas lançadas que ainda não geraram o título a pagar.</span>
                </HintAjuda>
              </div>
              <div className="nf-lista-scroll fin-extrato-scroll">
                <table className="itens nf-lista-table">
                  <thead>
                    <tr>
                      <th>Código</th>
                      <th>Emitente</th>
                      <th className="num">Valor</th>
                      <th className="nf-col-acoes">Ações</th>
                    </tr>
                  </thead>
                  <tbody>
                    {nfes.map((d) => (
                      <tr key={d.id}>
                        <td className="mono">{d.codigo}</td>
                        <td>{d.emitente_nome || '—'}</td>
                        <td className="num">{reais(d.valor_total)}</td>
                        <td className="nf-col-acoes">
                          {escreve ? (
                            <AcaoIcone label="Gerar a pagar" tone="primary" disabled={busy} onClick={() => void pagarNfe(d.id)}>
                              <IconGerar />
                            </AcaoIcone>
                          ) : null}
                        </td>
                      </tr>
                    ))}
                  </tbody>
                </table>
              </div>
            </section>
          ) : null}

          <section className="panel fin-bloco nf-lista-panel desk-lista">
            <div className="fin-conferir-head">
              <h2>{tab === 'Pagar' ? 'Contas a pagar' : 'Contas a receber'}</h2>
              <HintAjuda
                id="fin-ajuda-titulos"
                aberto={ajuda === 'titulos'}
                titulo={tab === 'Pagar' ? 'Contas a pagar' : 'Contas a receber'}
                onToggle={() => setAjuda((v) => (v === 'titulos' ? null : 'titulos'))}
              >
                <span className="muted">O relógio marca conta em aberto. O alerta marca conta vencida. O visto marca conta baixada. Use o ícone de confirmação para baixar uma conta em aberto pelo extrato. Contas baixadas sem extrato podem ser vinculadas depois pelo ícone de vínculo.</span>
              </HintAjuda>
            </div>
            <div className="fin-filtros">
              <label>
                Situação
                <select value={filtroTituloStatus} onChange={(e) => setFiltroTituloStatus(e.target.value)}>
                  <option value="">Todas</option>
                  <option value="ABERTO">Em aberto</option>
                  <option value="BAIXADO">Baixado</option>
                  <option value="SEM_EXTRATO">Baixado sem extrato</option>
                  <option value="CANCELADO">Cancelado</option>
                </select>
              </label>
              <label>
                De
                <input type="date" value={filtroTituloDe} onChange={(e) => setFiltroTituloDe(e.target.value)} />
              </label>
              <label>
                Até
                <input type="date" value={filtroTituloAte} onChange={(e) => setFiltroTituloAte(e.target.value)} />
              </label>
              <label className="fin-filtro-busca">
                Busca
                <input
                  value={filtroTituloBusca}
                  onChange={(e) => setFiltroTituloBusca(e.target.value)}
                  placeholder="Código, parceiro ou natureza"
                />
              </label>
              <AcaoIcone
                label="Limpar filtros"
                onClick={() => {
                  setFiltroTituloStatus('')
                  setFiltroTituloBusca('')
                  setFiltroTituloDe('')
                  setFiltroTituloAte('')
                }}
              >
                <IconLimpar />
              </AcaoIcone>
            </div>
            <div className="fin-kpis fin-kpis-5">
              <div>
                <span>Lançamentos</span>
                <strong>{resumoTitulos.qtd}</strong>
              </div>
              <div>
                <span>Em aberto</span>
                <strong>{resumoTitulos.abertos}</strong>
              </div>
              <div>
                <span>Valor em aberto</span>
                <strong>{reais(resumoTitulos.abertoValor)}</strong>
              </div>
              <div>
                <span>Vencidos</span>
                <strong>{resumoTitulos.vencidos}</strong>
              </div>
              <div>
                <span>Baixados</span>
                <strong>{resumoTitulos.baixados}</strong>
              </div>
            </div>
            <div className="nf-lista-scroll">
              <table className="itens nf-lista-table">
                <thead>
                  <tr>
                    {(
                      [
                        ['codigo', 'Código'],
                        ['parceiro', 'Parceiro'],
                        ['natureza', 'Natureza'],
                        ['origem', 'Origem'],
                        ['vencimento', 'Vencimento'],
                        ['valor', 'Valor'],
                        ['status', 'Situação'],
                      ] as [TituloSortKey, string][]
                    ).map(([key, label]) => (
                      <th
                        key={key}
                        className={key === 'valor' ? 'num' : key === 'status' ? 'fin-col-situacao' : undefined}
                        aria-sort={tituloSort.key === key ? (tituloSort.dir === 'asc' ? 'ascending' : 'descending') : 'none'}
                      >
                        <button type="button" className="nf-th-btn" onClick={() => alternarTituloSort(key)}>
                          {label}
                          {marcaTitulo(key)}
                        </button>
                      </th>
                    ))}
                    <th className="nf-col-acoes">Ações</th>
                  </tr>
                </thead>
                <tbody>
                  {titulosPagina.length === 0 ? (
                    <tr>
                      <td colSpan={8} className="muted">
                        Nenhum lançamento neste filtro.
                      </td>
                    </tr>
                  ) : (
                    titulosPagina.map((t) => (
                      <tr key={t.id}>
                        <td className="mono">{t.codigo}</td>
                        <td className="nf-cell-clip" title={t.parceiro || t.descricao || ''}>
                          {t.parceiro || t.descricao || '—'}
                        </td>
                        <td>{t.natureza || '—'}</td>
                        <td>
                          {t.origem}
                          {t.faturamento ? ` · ${t.faturamento}` : ''}
                          {t.baixa_origem === 'PRE_RECEBIMENTO' ? ' · Inter' : ''}
                        </td>
                        <td className="nf-cell-data">{t.vencimento ? dataBr(t.vencimento) : '—'}</td>
                        <td className="num">{reais(t.valor)}</td>
                        <td className="fin-col-situacao">
                          <span className="fin-situacao">
                            <StatusIcone
                              label={
                                tituloVencido(t.status, t.vencimento)
                                  ? 'Em aberto e vencido'
                                  : situacaoTitulo(t.status)
                              }
                              tone={tomTitulo(t.status, t.vencimento)}
                            />
                            <span className="fin-situacao-texto">{situacaoTituloLista(t.status, t.vencimento)}</span>
                            {t.status === 'BAIXADO' ? (
                              (t.extrato?.length ?? 0) > 0 ? (
                                <span
                                  className="vinc-selo"
                                  title={t.extrato!.map((m) => `${dataBr(m.data)} · ${m.conta || 'Banco'} · ${m.descricao || ''} · ${reais(m.valor)}`).join('\n')}
                                >
                                  Extrato {dataBr(t.extrato![0].data)}
                                  {t.extrato!.length > 1 ? ` +${t.extrato!.length - 1}` : ''}
                                </span>
                              ) : (
                                <span className="vinc-selo is-falta">Sem extrato</span>
                              )
                            ) : null}
                          </span>
                        </td>
                        <td className="nf-col-acoes">
                          {escreve && t.status === 'ABERTO' ? (
                            <AcaoIcone label="Baixar" tone="primary" disabled={busy} onClick={() => setTituloVinculo(t)}>
                              <IconBaixar />
                            </AcaoIcone>
                          ) : escreve && t.status === 'BAIXADO' && (t.extrato?.length ?? 0) === 0 ? (
                            <AcaoIcone label="Vincular ao extrato" disabled={busy} onClick={() => setTituloVinculo(t)}>
                              <IconVincular />
                            </AcaoIcone>
                          ) : (
                            <StatusIcone label={situacaoTitulo(t.status)} tone={tomTitulo(t.status, t.vencimento)} />
                          )}
                        </td>
                      </tr>
                    ))
                  )}
                </tbody>
              </table>
            </div>
            {titulosFiltrados.length > 0 ? (
              <Pager
                pagina={paginaTituloAtual}
                total={tituloTotalPaginas}
                texto={`${(paginaTituloAtual - 1) * TITULO_PAGE_SIZE + 1}–${Math.min(paginaTituloAtual * TITULO_PAGE_SIZE, titulosFiltrados.length)} de ${titulosFiltrados.length}`}
                onPrev={() => setPaginaTitulo((p) => Math.max(1, p - 1))}
                onNext={() => setPaginaTitulo((p) => Math.min(tituloTotalPaginas, p + 1))}
              />
            ) : null}
          </section>
        </>
      )}

      {tab === 'Bancos' && (
        <section className="panel fin-bloco desk-lista">
          <div className="fin-conferir-head">
            <h2>Bancos</h2>
            <HintAjuda
              id="fin-ajuda-bancos"
              aberto={ajuda === 'bancos'}
              titulo="Bancos"
              onToggle={() => setAjuda((v) => (v === 'bancos' ? null : 'bancos'))}
            >
              <span className="muted">
                {inter?.configurado
                  ? `Inter da empresa já cadastrado em Integrações${inter.client_id_hint ? ` · ID ${inter.client_id_hint}` : ''}${inter.conta_corrente_hint ? ` · conta ${inter.conta_corrente_hint}` : ''}${inter.driver ? ` · ${inter.driver}` : ''}${inter.implantado ? ' · implantado' : ''}${inter.has_cert && inter.has_key ? ' · certificado presente' : ''}. A conta Inter (API) já está pronta para o extrato.`
                  : 'Inter da empresa ainda não está cadastrado em Integrações. Outros bancos entram por OFX.'}
              </span>
            </HintAjuda>
            <StatusIcone
              label={inter?.configurado ? 'Inter pronto para o extrato' : 'Inter ainda não cadastrado'}
              tone={inter?.configurado ? 'ok' : 'warn'}
            />
          </div>
          {escreve ? (
            <form className="fin-filtros fin-form-linha" onSubmit={criarConta}>
              <label>
                Nome da conta
                <input value={contaNome} onChange={(e) => setContaNome(e.target.value)} required />
              </label>
              <label>
                Origem
                <select value={contaOrigem} onChange={(e) => setContaOrigem(e.target.value)}>
                  <option value="OFX">Outro banco (OFX)</option>
                  <option value="MANUAL">Manual</option>
                  {!contas.some((c) => c.origem === 'INTER') ? <option value="INTER">Inter (API)</option> : null}
                </select>
              </label>
              <AcaoIcone label="Adicionar conta" tone="primary" type="submit" disabled={busy}>
                <IconPlus />
              </AcaoIcone>
            </form>
          ) : null}
          <div className="nf-lista-scroll">
            <table className="itens nf-lista-table">
              <thead>
                <tr>
                  <th>Conta</th>
                  <th>Origem</th>
                  <th>Situação</th>
                  <th className="num">Saldo</th>
                </tr>
              </thead>
              <tbody>
                {contas.length === 0 ? (
                  <tr>
                    <td colSpan={4} className="muted">
                      Nenhuma conta cadastrada.
                    </td>
                  </tr>
                ) : (
                  contas.map((c) => (
                    <tr key={c.id}>
                      <td>{c.nome}</td>
                      <td>{c.origem}</td>
                      <td>
                        <StatusIcone
                          label={c.origem === 'INTER' ? 'Conta Inter' : c.origem === 'OFX' ? 'Conta OFX' : 'Conta manual'}
                          tone={c.origem === 'INTER' ? 'ok' : 'info'}
                        />
                      </td>
                      <td className="num">{reais(c.saldo)}</td>
                    </tr>
                  ))
                )}
              </tbody>
              {contas.length > 0 ? (
                <tfoot>
                  <tr className="fin-bancos-total">
                    <td colSpan={3}>Total</td>
                    <td className="num">{reais(somaSaldos(contas.map((c) => c.saldo)))}</td>
                  </tr>
                </tfoot>
              ) : null}
            </table>
          </div>
          {escreve ? (
            <>
              <div className="fin-filtros fin-form-linha">
                <label>
                  Conta do extrato
                  <select value={contaId} onChange={(e) => setContaId(e.target.value)}>
                    {contas.map((c) => (
                      <option key={c.id} value={c.id}>
                        {c.nome}
                      </option>
                    ))}
                  </select>
                </label>
                <label>
                  De
                  <input type="date" value={de} onChange={(e) => setDe(e.target.value)} />
                </label>
                <label>
                  Até
                  <input type="date" value={ate} onChange={(e) => setAte(e.target.value)} />
                </label>
                <AcaoIcone label="Puxar extrato Inter" tone="primary" disabled={busy || !contaId} onClick={() => void puxarInter()}>
                  <IconPuxar />
                </AcaoIcone>
              </div>
              <form className="fin-filtros fin-form-linha" onSubmit={importarOfx}>
                <label>
                  Arquivo OFX
                  <input name="ofx" type="file" accept=".ofx,.OFX,text/plain" />
                </label>
                <AcaoIcone label="Importar OFX" type="submit" disabled={busy || !contaId}>
                  <IconImportar />
                </AcaoIcone>
              </form>
            </>
          ) : null}
        </section>
      )}

      {tab === 'Conferir extrato' && (
        <section className="panel fin-conferir desk-lista">
          <div className="fin-conferir-head">
            <h2>Conferir extrato</h2>
            <HintAjuda
              id="fin-ajuda-conferir"
              aberto={ajuda === 'conferir'}
              titulo="Como conferir o extrato"
              onToggle={() => setAjuda((v) => (v === 'conferir' ? null : 'conferir'))}
            >
              <ol>
                <li>Em Bancos, puxe o extrato do Inter ou importe o arquivo OFX.</li>
                <li>Cada linha do banco aparece aqui.</li>
                <li>Se o sistema achar a conta certa, clique em Confirmar. Se a conta ainda estiver em aberto, ela é baixada.</li>
                <li>Se a sugestão não aparecer, use Vincular título para procurar a conta. Por ali também dá para somar pagamentos em partes ou criar uma venda a partir do recebimento.</li>
                <li>Se não houver conta e não haverá nota, escolha o tipo do lançamento e clique em Classificar.</li>
                <li>Se a linha não deve entrar no financeiro, clique em Ignorar.</li>
                <li>Se um vínculo ou uma classificação ficou errado, use Reverter. A linha volta para conferência.</li>
              </ol>
            </HintAjuda>
            <div className="fin-visoes" role="tablist" aria-label="Visões do extrato">
              {(
                [
                  ['dia', 'Por dia'],
                  ['conciliado', 'Conciliados'],
                  ['gerencial', 'Gerencial'],
                ] as [VisaoConferir, string][]
              ).map(([id, label]) => (
                <button
                  key={id}
                  type="button"
                  role="tab"
                  aria-selected={visaoConferir === id}
                  className={visaoConferir === id ? 'fin-visao is-active' : 'fin-visao'}
                  onClick={() => setVisaoConferir(id)}
                >
                  {label}
                </button>
              ))}
            </div>
          </div>

          <div className="fin-filtros">
            <label>
              Conta
              <select value={filtroConta} onChange={(e) => setFiltroConta(e.target.value)}>
                <option value="">Todas</option>
                {contas.map((c) => (
                  <option key={c.id} value={c.id}>
                    {c.nome}
                  </option>
                ))}
              </select>
            </label>
            <label>
              De
              <input type="date" value={filtroDe} onChange={(e) => setFiltroDe(e.target.value)} />
            </label>
            <label>
              Até
              <input type="date" value={filtroAte} onChange={(e) => setFiltroAte(e.target.value)} />
            </label>
            <label>
              Situação
              <select value={filtroStatus} onChange={(e) => setFiltroStatus(e.target.value)} disabled={visaoConferir === 'conciliado'}>
                <option value="">Todas</option>
                <option value="PENDENTE">A conferir</option>
                <option value="CONCILIADO">Conferido</option>
                <option value="IGNORADO">Ignorado</option>
              </select>
            </label>
            <label>
              Movimento
              <select value={filtroSentido} onChange={(e) => setFiltroSentido(e.target.value)}>
                <option value="">Todos</option>
                <option value="ENTROU">Entrou</option>
                <option value="SAIU">Saiu</option>
              </select>
            </label>
            <label className="fin-filtro-busca">
              Busca
              <input
                value={filtroBusca}
                onChange={(e) => setFiltroBusca(e.target.value)}
                placeholder="Descrição, conta ou vínculo"
              />
            </label>
            <AcaoIcone label="Limpar filtros" onClick={limparFiltros}>
              <IconLimpar />
            </AcaoIcone>
          </div>

          <div className="fin-kpis">
            <div>
              <span>Lançamentos</span>
              <strong>{movimentosResumo.length}</strong>
            </div>
            <div>
              <span>A conferir</span>
              <strong>{gerencial.pendentes.qtd}</strong>
            </div>
            <div>
              <span>Conferidos</span>
              <strong>{gerencial.conferidos.qtd}</strong>
            </div>
            <div>
              <span>Entradas</span>
              <strong>{reais(gerencial.totais.entrou)}</strong>
            </div>
            <div>
              <span>Saídas</span>
              <strong>{reais(gerencial.totais.saiu)}</strong>
            </div>
            <div>
              <span>Líquido</span>
              <strong>{reais(gerencial.totais.liquido)}</strong>
            </div>
          </div>

          {movs.length === 0 ? (
            <p className="muted">Ainda não há lançamento do banco. Vá em Bancos e puxe o extrato do Inter.</p>
          ) : null}

          {visaoConferir === 'dia' ? (
            movimentosPorDia.length === 0 && movs.length > 0 ? (
              <p className="muted">Nenhum lançamento neste filtro.</p>
            ) : (
              <>
                <div className="nf-lista-scroll fin-extrato-scroll">
                  <table className="itens nf-lista-table">
                    <thead>
                      <tr>
                        <th>Descrição</th>
                        <th className="fin-col-conta">Conta</th>
                        <th className="num">Entrou</th>
                        <th className="num">Saiu</th>
                        <th>Situação</th>
                        <th>Tipo</th>
                        <th>Vínculo</th>
                        <th className="nf-col-acoes">Ações</th>
                      </tr>
                    </thead>
                    <tbody>
                      {diasPagina.map((grupo) => (
                        <FragmentDia
                          key={grupo.dia}
                          grupo={grupo}
                          escreve={escreve}
                          busy={busy}
                          naturezas={naturezas}
                          naturezaMov={naturezaMov}
                          sugestaoMov={sugestaoMov}
                          onNatureza={(id, valor) => setNaturezaMov((prev) => ({ ...prev, [id]: valor }))}
                          onSugestao={(id, valor) => setSugestaoMov((prev) => ({ ...prev, [id]: valor }))}
                          onConfirmar={(movId, sugestao) => void conciliar(movId, sugestao)}
                          onVincular={setMovVinculo}
                          onClassificar={(movId) => void conciliar(movId)}
                          onIgnorar={(movId) => void ignorarMov(movId)}
                          onDesfazer={(movId) => void desfazerMov(movId)}
                        />
                      ))}
                    </tbody>
                  </table>
                </div>
                {movimentosPorDia.length > 0 ? (
                  <Pager
                    pagina={paginaDiaAtual}
                    total={diasTotalPaginas}
                    texto={`${paginaDiaAtual} de ${diasTotalPaginas} · ${movimentosPorDia.length} dia(s)`}
                    onPrev={() => setPaginaDia((p) => Math.max(1, p - 1))}
                    onNext={() => setPaginaDia((p) => Math.min(diasTotalPaginas, p + 1))}
                  />
                ) : null}
              </>
            )
          ) : null}

          {visaoConferir === 'conciliado' ? (
            conciliados.length === 0 ? (
              <p className="muted">Nenhum lançamento conciliado neste filtro.</p>
            ) : (
              <>
                <div className="nf-lista-scroll fin-extrato-scroll">
                  <table className="itens nf-lista-table">
                    <thead>
                      <tr>
                        {(
                          [
                            ['data', 'Data'],
                            ['descricao', 'Descrição'],
                            ['conta', 'Conta'],
                            ['valor', 'Valor'],
                            ['natureza', 'Tipo'],
                            ['vinculo', 'Vínculo'],
                          ] as [ConcSortKey, string][]
                        ).map(([key, label]) => (
                          <th
                            key={key}
                            className={key === 'valor' ? 'num' : undefined}
                            aria-sort={concSort.key === key ? (concSort.dir === 'asc' ? 'ascending' : 'descending') : 'none'}
                          >
                            <button type="button" className="nf-th-btn" onClick={() => alternarConcSort(key)}>
                              {label}
                              {marcaConc(key)}
                            </button>
                          </th>
                        ))}
                        <th>Situação</th>
                        <th>Origem</th>
                        <th className="nf-col-acoes">Ações</th>
                      </tr>
                    </thead>
                    <tbody>
                      {conciliadosPagina.map((m) => (
                        <tr key={m.id}>
                          <td className="nf-cell-data">{dataBr(m.data)}</td>
                          <td className="nf-cell-clip" title={m.descricao || ''}>
                            {m.descricao || 'Lançamento do banco'}
                          </td>
                          <td>{m.conta || '—'}</td>
                          <td className={`num${Number(m.valor) < 0 ? ' fin-saiu' : ' fin-entrou'}`}>{reais(m.valor)}</td>
                          <td className="nf-cell-clip" title={tipoTexto(m)}>
                            {tipoTexto(m)}
                          </td>
                          <td className="nf-cell-clip" title={vinculoTexto(m)}>
                            {vinculoTexto(m)}
                          </td>
                          <td>
                            <StatusIcone label={situacaoMov(m.status)} tone={tomSituacao(m.status)} />
                          </td>
                          <td>{m.origem}</td>
                          <td className="nf-col-acoes">
                            {escreve ? (
                              <AcaoIcone label="Reverter vínculo" disabled={busy} onClick={() => void desfazerMov(m.id)}>
                                <IconDesfazer />
                              </AcaoIcone>
                            ) : (
                              <StatusIcone label={situacaoMov(m.status)} tone={tomSituacao(m.status)} />
                            )}
                          </td>
                        </tr>
                      ))}
                    </tbody>
                  </table>
                </div>
                <Pager
                  pagina={paginaConcAtual}
                  total={concTotalPaginas}
                  texto={`${(paginaConcAtual - 1) * CONC_PAGE_SIZE + 1}–${Math.min(paginaConcAtual * CONC_PAGE_SIZE, conciliados.length)} de ${conciliados.length}`}
                  onPrev={() => setPaginaConc((p) => Math.max(1, p - 1))}
                  onNext={() => setPaginaConc((p) => Math.min(concTotalPaginas, p + 1))}
                />
              </>
            )
          ) : null}

          {visaoConferir === 'gerencial' ? (
            <div className="fin-gerencial">
              <div className="fin-kpis">
                <div>
                  <span>Ignorados</span>
                  <strong>{gerencial.ignorados.qtd}</strong>
                </div>
                <div>
                  <span>Conferido</span>
                  <strong>{gerencial.percentual}%</strong>
                </div>
                <div>
                  <span>Valor a conferir</span>
                  <strong>{reais(gerencial.pendentes.entrou + gerencial.pendentes.saiu)}</strong>
                </div>
                <div>
                  <span>Valor conferido</span>
                  <strong>{reais(gerencial.conferidos.entrou - gerencial.conferidos.saiu)}</strong>
                </div>
              </div>
              <div className="fin-gerencial-grid">
                <div>
                  <h3>Por dia</h3>
                  <div className="nf-lista-scroll fin-extrato-scroll">
                    <table className="itens nf-lista-table">
                      <thead>
                        <tr>
                          <th>Dia</th>
                          <th className="num">Qtd</th>
                          <th className="num">Entradas</th>
                          <th className="num">Saídas</th>
                          <th className="num">Líquido</th>
                          <th className="num">A conferir</th>
                          <th className="num">Conferidos</th>
                        </tr>
                      </thead>
                      <tbody>
                        {gerencial.dias.length === 0 ? (
                          <tr>
                            <td colSpan={7} className="muted">
                              Nenhum lançamento neste filtro.
                            </td>
                          </tr>
                        ) : (
                          gerencial.dias.map((grupo) => (
                            <tr key={grupo.dia}>
                              <td className="nf-cell-data">{dataBr(grupo.dia)}</td>
                              <td className="num">{grupo.totais.qtd}</td>
                              <td className="num">{reais(grupo.totais.entrou)}</td>
                              <td className="num">{reais(grupo.totais.saiu)}</td>
                              <td className="num">{reais(grupo.totais.liquido)}</td>
                              <td className="num">{grupo.itens.filter((m) => m.status === 'PENDENTE').length}</td>
                              <td className="num">{grupo.itens.filter((m) => m.status === 'CONCILIADO').length}</td>
                            </tr>
                          ))
                        )}
                      </tbody>
                    </table>
                  </div>
                </div>
                <div>
                  <h3>Por tipo conferido</h3>
                  <div className="nf-lista-scroll fin-extrato-scroll">
                    <table className="itens nf-lista-table">
                      <thead>
                        <tr>
                          <th>Tipo</th>
                          <th className="num">Qtd</th>
                          <th className="num">Entradas</th>
                          <th className="num">Saídas</th>
                          <th className="num">Líquido</th>
                        </tr>
                      </thead>
                      <tbody>
                        {gerencial.naturezas.length === 0 ? (
                          <tr>
                            <td colSpan={5} className="muted">
                              Ainda não há lançamento conferido neste filtro.
                            </td>
                          </tr>
                        ) : (
                          gerencial.naturezas.map((row) => (
                            <tr key={row.natureza}>
                              <td>{row.natureza}</td>
                              <td className="num">{row.qtd}</td>
                              <td className="num">{reais(row.entrou)}</td>
                              <td className="num">{reais(row.saiu)}</td>
                              <td className="num">{reais(row.liquido)}</td>
                            </tr>
                          ))
                        )}
                      </tbody>
                    </table>
                  </div>
                </div>
              </div>
            </div>
          ) : null}
        </section>
      )}

      {tab === 'Resultado' && (
        <section className="panel fin-bloco desk-lista desk-ficha">
          <div className="fin-conferir-head">
            <h2>Resultado</h2>
            <HintAjuda
              id="fin-ajuda-resultado"
              aberto={ajuda === 'resultado'}
              titulo="Resultado"
              onToggle={() => setAjuda((v) => (v === 'resultado' ? null : 'resultado'))}
            >
              <span className="muted">Leitura dedutiva: receitas, depois despesas, depois o resultado. O Tipo e a data vêm do extrato quando houver vínculo; senão, da conta baixada. Transferências não entram no resultado.</span>
            </HintAjuda>
          </div>
          <div className="fin-filtros fin-form-linha">
            <label>
              De
              <input type="date" value={de} onChange={(e) => setDe(e.target.value)} />
            </label>
            <label>
              Até
              <input type="date" value={ate} onChange={(e) => setAte(e.target.value)} />
            </label>
            <AcaoIcone label="Atualizar resultado" tone="primary" disabled={busy} onClick={() => void carregarResultado()}>
              <IconAtualizar />
            </AcaoIcone>
          </div>
          {resultado ? (
            <>
              <div className="fin-kpis">
                <div>
                  <span>Receitas</span>
                  <strong>{reais(resultado.receitas)}</strong>
                </div>
                <div>
                  <span>Despesas</span>
                  <strong>{reais(resultado.despesas)}</strong>
                </div>
                <div>
                  <span>Resultado</span>
                  <strong>{reais(resultado.resultado)}</strong>
                </div>
                <div>
                  <span>Previsto a receber</span>
                  <strong>{reais(resultado.fluxo.previsto_receber)}</strong>
                </div>
                <div>
                  <span>Previsto a pagar</span>
                  <strong>{reais(resultado.fluxo.previsto_pagar)}</strong>
                </div>
                <div>
                  <span>Conciliado</span>
                  <strong>{reais(resultado.fluxo.realizado_conciliado)}</strong>
                </div>
              </div>
              {resultado.por_natureza.length === 0 ? (
                <p className="muted">Nenhuma baixa neste período.</p>
              ) : (
                <div className="fin-dre">
                  {(['RECEITA', 'DESPESA'] as const).map((grupo) => {
                    const itens = resultado.por_natureza.filter((r) => r.grupo === grupo)
                    const total = grupo === 'RECEITA' ? resultado.receitas : resultado.despesas
                    return (
                      <div key={grupo} className="fin-dre-bloco">
                        <h3>
                          <StatusIcone label={labelGrupoNat(grupo)} tone={tomGrupo(grupo)} />
                        </h3>
                        <table className="itens nf-lista-table">
                          <thead>
                            <tr>
                              <th>Tipo</th>
                              <th className="num">Valor</th>
                            </tr>
                          </thead>
                          <tbody>
                            {itens.length === 0 ? (
                              <tr>
                                <td colSpan={2} className="muted">
                                  Nenhum lançamento neste grupo.
                                </td>
                              </tr>
                            ) : (
                              itens.map((r) => (
                                <tr key={`${r.grupo}|${r.natureza}`}>
                                  <td>{r.natureza}</td>
                                  <td className="num">{reais(r.valor)}</td>
                                </tr>
                              ))
                            )}
                            <tr className="fin-dre-total">
                              <td>Total de {grupo === 'RECEITA' ? 'receitas' : 'despesas'}</td>
                              <td className="num">{reais(total)}</td>
                            </tr>
                          </tbody>
                        </table>
                      </div>
                    )
                  })}
                  <div className="fin-dre-resultado">
                    <span>Resultado</span>
                    <strong>{reais(resultado.resultado)}</strong>
                  </div>
                </div>
              )}
            </>
          ) : (
            <p className="muted">Escolha o período e atualize.</p>
          )}
        </section>
      )}

      {tab === 'Naturezas' && (
        <section className="panel fin-bloco desk-lista">
          <div className="fin-conferir-head">
            <h2>Naturezas</h2>
            <HintAjuda
              id="fin-ajuda-naturezas"
              aberto={ajuda === 'naturezas'}
              titulo="Naturezas"
              onToggle={() => setAjuda((v) => (v === 'naturezas' ? null : 'naturezas'))}
            >
              <span className="muted">
                Cadastro em dois níveis: grupo (Receita, Despesa, Transferência) e tipo. Títulos e o extrato continuam usando o tipo. Natureza de sistema não se desativa. Desativar só tira dos selects novos; o histórico permanece.
              </span>
            </HintAjuda>
          </div>
          {escreve ? (
            <form className="fin-filtros fin-form-linha" onSubmit={criarNatureza}>
              <label>
                Nome
                <input value={novaNatNome} onChange={(e) => setNovaNatNome(e.target.value)} required maxLength={80} />
              </label>
              <label>
                Grupo
                <select value={novaNatGrupo} onChange={(e) => setNovaNatGrupo(e.target.value)}>
                  {GRUPOS_NAT.map(([g, label]) => (
                    <option key={g} value={g}>
                      {label}
                    </option>
                  ))}
                </select>
              </label>
              <AcaoIcone label="Incluir natureza" tone="primary" type="submit" disabled={busy}>
                <IconPlus />
              </AcaoIcone>
            </form>
          ) : null}
          <div className="nf-lista-scroll">
            <table className="itens nf-lista-table">
              <thead>
                <tr>
                  <th>Código</th>
                  <th>Tipo</th>
                  <th>Grupo</th>
                  <th>Situação</th>
                  {escreve ? <th className="nf-col-acoes">Ações</th> : null}
                </tr>
              </thead>
              <tbody>
                {GRUPOS_NAT.map(([grupo, label]) => {
                  const itens = naturezas.filter((n) => n.grupo === grupo)
                  if (itens.length === 0) return null
                  return (
                    <FragmentNaturezaGrupo
                      key={grupo}
                      grupo={grupo}
                      label={label}
                      itens={itens}
                      escreve={escreve}
                      busy={busy}
                      editNatId={editNatId}
                      editNatNome={editNatNome}
                      colunas={escreve ? 5 : 4}
                      onEdit={(n) => {
                        setEditNatId(n.id)
                        setEditNatNome(n.nome)
                      }}
                      onCancel={() => {
                        setEditNatId(null)
                        setEditNatNome('')
                      }}
                      onNome={setEditNatNome}
                      onSalvar={(id) => void salvarNatureza(id)}
                      onAlternar={(n) => void alternarNatureza(n)}
                    />
                  )
                })}
              </tbody>
            </table>
          </div>
        </section>
      )}
      {movVinculo ? (
        <VincularExtratoAoTitulo
          mov={{ ...movVinculo, entrada: Number(movVinculo.valor) > 0 }}
          naturezaId={Number(naturezaMov[movVinculo.id] || 0) || null}
          podeVender={can(user, 'vendas.escrever')}
          onFechar={() => setMovVinculo(null)}
          onConcluir={(m) => void concluirVinculo(m)}
        />
      ) : null}
      {tituloVinculo ? (
        <VincularTituloAoExtrato
          titulo={tituloVinculo}
          onFechar={() => setTituloVinculo(null)}
          onConcluir={(m) => void concluirVinculo(m)}
        />
      ) : null}
    </div>
  )
}

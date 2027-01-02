import { useEffect, useState } from 'react'
import { Link } from 'react-router-dom'
import { api } from '../lib/api'
import { brandDocumentTitle } from '../lib/brand'

type PreviaLinha = {
  uf_dest: string
  cfop: string
  csosn?: string | null
  cst_icms?: string | null
  cst_pis: string
  cst_cofins: string
  usa_csosn: boolean
  incluir_ipi: boolean
  cst_ipi?: string | null
  c_enq?: string | null
  ipi_modo?: string | null
  cst_cbs?: string | null
  cclass_trib?: string | null
  incluir_ibscbs?: boolean
  incluir_simples_sn?: boolean
  c_ativ_sn?: string | null
  aliquota_ibs_sn?: string | null
  aliquota_cbs_sn?: string | null
  ibs_cbs?: {
    p_uf: string
    p_mun: string
    p_cbs: string
    cst?: string | null
    cclass_trib?: string | null
    pendente?: boolean
  } | null
  simples_sn?: {
    pendente?: boolean
    c_ativ_sn?: string | null
    cst?: string | null
    cclass_trib?: string | null
    p_ibs_sn?: string
    p_cbs_sn?: string
  } | null
}

type Ficha = {
  gerado_em: string
  situacao: { apto: boolean; frase: string; faltantes: string[] }
  emitente: {
    razao_social?: string | null
    nome_fantasia?: string | null
    cnpj?: string | null
    ie?: string | null
    cnae?: string | null
    municipio?: string | null
    uf?: string | null
    crt?: number | null
    crt_rotulo: string
  }
  setup: {
    status?: string | null
    vigente_de?: string | null
    nat_op: string
    operacao: string
    rascunho_pendente: boolean
  }
  previa_saida: {
    nat_op: string
    rascunho_pendente: boolean
    interna: PreviaLinha | null
    interestadual: PreviaLinha | null
    aviso: string
  }
  ibs_cbs: { entra_na_nf: boolean; frase: string }
  compra: { frase: string }
  produtos: {
    total: number
    usam_setup: number
    excecoes_total: number
    excecoes: Array<{ codigo: string; descricao: string; campos: string }>
  }
  a1: { frase: string }
  limites: Array<{ item: string; situacao: string }>
  leitura: string
}

function dash(v: string | number | null | undefined): string {
  const s = String(v ?? '').trim()
  return s === '' ? '—' : s
}

function dataHoraBr(iso: string): string {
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

function icmsLinha(l: PreviaLinha): string {
  return l.usa_csosn ? `CSOSN ${dash(l.csosn)}` : `CST ${dash(l.cst_icms)}`
}

function ipiLinha(l: PreviaLinha): string {
  if (!l.incluir_ipi) return 'Sem IPI'
  if (!l.cst_ipi || !l.c_enq) return 'Pendente'
  return `${l.ipi_modo === 'tributado' ? 'Tributado' : 'Não tributado'} · ${l.cst_ipi}/${l.c_enq}`
}

function ibsLinha(l: PreviaLinha): string {
  if (l.incluir_simples_sn) {
    if (l.simples_sn?.pendente) return 'Pendente'
    return `cAtivSN ${dash(l.simples_sn?.c_ativ_sn || l.c_ativ_sn)} · ${dash(l.simples_sn?.cst || l.cst_cbs)}/${dash(l.simples_sn?.cclass_trib || l.cclass_trib)}`
  }
  if (l.incluir_ibscbs) {
    if (l.ibs_cbs?.pendente) return 'Pendente'
    return `${dash(l.cst_cbs)}/${dash(l.cclass_trib)}`
  }
  return 'Fora da NF'
}

export function SetupFiscalFichaPage() {
  const [ficha, setFicha] = useState<Ficha | null>(null)
  const [error, setError] = useState<string | null>(null)
  const [loading, setLoading] = useState(true)

  useEffect(() => {
    document.body.classList.add('ficha-print-mode')
    const prev = document.title
    document.title = 'Ficha fiscal · LITERP'
    return () => {
      document.body.classList.remove('ficha-print-mode')
      document.title = prev || brandDocumentTitle()
    }
  }, [])

  useEffect(() => {
    let cancelled = false
    api<Ficha>('/api/v1/empresa/setup-fiscal/ficha')
      .then((res) => {
        if (!cancelled) setFicha(res)
      })
      .catch(() => {
        if (!cancelled) setError('Não foi possível carregar a ficha fiscal.')
      })
      .finally(() => {
        if (!cancelled) setLoading(false)
      })
    return () => {
      cancelled = true
    }
  }, [])

  return (
    <div className="page ficha-page">
      <div className="ficha-toolbar no-print">
        <Link className="btn secondary" to="/empresa?aba=setup-fiscal">
          Voltar ao setup
        </Link>
        <button type="button" className="btn" disabled={!ficha} onClick={() => window.print()}>
          Imprimir / PDF
        </button>
      </div>
      {loading ? <p className="muted no-print">Carregando ficha fiscal…</p> : null}
      {error ? <p className="err no-print">{error}</p> : null}
      {ficha ? <FichaSheet ficha={ficha} /> : null}
    </div>
  )
}

function FichaSheet({ ficha }: { ficha: Ficha }) {
  const e = ficha.emitente
  const interna = ficha.previa_saida.interna
  const outra = ficha.previa_saida.interestadual

  return (
    <article className="ficha-sheet" aria-label="Ficha fiscal do setup vigente">
      <header className="ficha-masthead">
        <div>
          <p className="ficha-kicker">LITERP · posição atual do setup fiscal</p>
          <h1>{dash(e.razao_social)}</h1>
          {e.nome_fantasia ? <p className="ficha-fantasia">{e.nome_fantasia}</p> : null}
        </div>
        <div className="ficha-masthead-id">
          <span className={`ficha-chip ${ficha.situacao.apto ? 'ok' : 'pendente'}`}>
            {ficha.situacao.apto ? 'Pode emitir' : 'Pendente'}
          </span>
          <span>{dataHoraBr(ficha.gerado_em)}</span>
        </div>
      </header>

      <p className="ficha-frase">{ficha.situacao.frase}</p>
      {ficha.setup.rascunho_pendente ? (
        <p className="ficha-aviso">Há rascunho não ativado. A NF continua no setup ativo.</p>
      ) : null}

      <section>
        <h2>Quem emite</h2>
        <dl className="ficha-kv">
          <div>
            <dt>CNPJ</dt>
            <dd>{dash(e.cnpj)}</dd>
          </div>
          <div>
            <dt>IE</dt>
            <dd>{dash(e.ie)}</dd>
          </div>
          <div>
            <dt>Município / UF</dt>
            <dd>{[e.municipio, e.uf].filter(Boolean).join(' / ') || '—'}</dd>
          </div>
          <div>
            <dt>CRT</dt>
            <dd>{e.crt_rotulo}</dd>
          </div>
          <div>
            <dt>CNAE</dt>
            <dd>{dash(e.cnae)}</dd>
          </div>
          <div>
            <dt>Setup ativo desde</dt>
            <dd>{dash(ficha.setup.vigente_de)}</dd>
          </div>
        </dl>
      </section>

      <section>
        <h2>O que a próxima NF leva</h2>
        <p className="ficha-nota">{ficha.leitura}</p>
        <p className="ficha-nota">Natureza: {dash(ficha.previa_saida.nat_op)}</p>
        {interna && outra ? (
          <table className="ficha-table">
            <thead>
              <tr>
                <th>Destino</th>
                <th>CFOP</th>
                <th>ICMS</th>
                <th>PIS / COFINS</th>
                <th>IPI</th>
                <th>IBS/CBS</th>
              </tr>
            </thead>
            <tbody>
              <tr>
                <td>Dentro do estado · {interna.uf_dest}</td>
                <td>{interna.cfop}</td>
                <td>{icmsLinha(interna)}</td>
                <td>
                  {interna.cst_pis} / {interna.cst_cofins}
                </td>
                <td>{ipiLinha(interna)}</td>
                <td>{ibsLinha(interna)}</td>
              </tr>
              <tr>
                <td>Outra UF · ex. {outra.uf_dest}</td>
                <td>{outra.cfop}</td>
                <td>{icmsLinha(outra)}</td>
                <td>
                  {outra.cst_pis} / {outra.cst_cofins}
                </td>
                <td>{ipiLinha(outra)}</td>
                <td>{ibsLinha(outra)}</td>
              </tr>
            </tbody>
          </table>
        ) : (
          <p className="ficha-nota">{ficha.previa_saida.aviso}</p>
        )}
      </section>

      <section>
        <h2>IBS/CBS nesta data</h2>
        <p className="ficha-frase">{ficha.ibs_cbs.frase}</p>
      </section>

      <section>
        <h2>Compra</h2>
        <p className="ficha-frase">{ficha.compra.frase}</p>
      </section>

      <section>
        <h2>Produtos</h2>
        <p className="ficha-frase">
          {ficha.produtos.usam_setup} de {ficha.produtos.total} produtos ativos usam este setup.
          {ficha.produtos.excecoes_total > 0
            ? ` ${ficha.produtos.excecoes_total} com exceção.`
            : ' Nenhuma exceção.'}
        </p>
        {ficha.produtos.excecoes.length > 0 ? (
          <table className="ficha-table">
            <thead>
              <tr>
                <th>Código</th>
                <th>Produto</th>
                <th>O que muda</th>
              </tr>
            </thead>
            <tbody>
              {ficha.produtos.excecoes.map((p) => (
                <tr key={p.codigo}>
                  <td>{p.codigo}</td>
                  <td>{p.descricao}</td>
                  <td>{p.campos}</td>
                </tr>
              ))}
            </tbody>
          </table>
        ) : null}
      </section>

      <section>
        <h2>Certificado A1</h2>
        <p className="ficha-frase">{ficha.a1.frase}</p>
      </section>

      <section>
        <h2>O que este setup ainda não faz</h2>
        <table className="ficha-table">
          <thead>
            <tr>
              <th>Item</th>
              <th>Situação</th>
            </tr>
          </thead>
          <tbody>
            {ficha.limites.map((l) => (
              <tr key={l.item}>
                <td>{l.item}</td>
                <td>{l.situacao}</td>
              </tr>
            ))}
          </tbody>
        </table>
      </section>

      <footer className="ficha-footer">
        <span>Uso interno · foto do setup vigente · não altera a NF</span>
        <span>LITERP · Powered by TRIGGER</span>
      </footer>
    </article>
  )
}

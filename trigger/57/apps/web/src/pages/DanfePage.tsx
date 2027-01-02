import { useEffect, useMemo, useState } from 'react'
import { Link, useParams } from 'react-router-dom'
import { api } from '../lib/api'
import {
  code128CSvg,
  formatarChaveAcessoNfe,
  portalConsultaDanfe,
} from '../lib/code128'

type Pessoa = {
  nome?: string | null
  fantasia?: string | null
  cnpj?: string | null
  documento?: string | null
  ie?: string | null
  telefone?: string | null
  logradouro?: string | null
  numero?: string | null
  bairro?: string | null
  cep?: string | null
  municipio?: string | null
  uf?: string | null
  endereco?: string | null
}

type Danfe = {
  origem?: string
  ambiente?: string
  oficial?: boolean
  simulada?: boolean
  homolog?: boolean
  tp_nf?: number
  numero?: number | null
  serie?: number | null
  chave?: string | null
  protocolo?: string | null
  data_emissao?: string | null
  data_saida?: string | null
  hora_saida?: string | null
  autorizado_em?: string | null
  natureza?: string
  faturamento?: string
  venda?: string
  selo?: string | null
  cancelada?: boolean
  aviso_cancelamento?: string | null
  emitente?: Pessoa
  destinatario?: Pessoa
  duplicatas?: Array<{ numero?: string; vencimento?: string | null; valor?: string }>
  impostos?: Record<string, string | undefined>
  transporte?: {
    nome?: string | null
    documento?: string | null
    mod_frete?: string | null
    mod_frete_label?: string | null
    endereco?: string | null
    municipio?: string | null
    uf?: string | null
    ie?: string | null
  }
  volumes?: Array<{
    quantidade?: string | null
    especie?: string | null
    marca?: string | null
    numeracao?: string | null
    peso_bruto?: string | null
    peso_liquido?: string | null
  }>
  totais?: { produtos?: string; frete?: string; nf?: string }
  itens?: Array<{
    numero?: number
    codigo?: string | null
    descricao?: string | null
    modelo_nome?: string | null
    ncm?: string | null
    cfop?: string | null
    origem?: number
    csosn?: string | null
    cst?: string | null
    unidade?: string | null
    quantidade?: string
    valor_unitario?: string
    valor?: string
    bc_icms?: string
    v_icms?: string
    p_icms?: string
    v_ipi?: string
    p_ipi?: string
    cst_pis?: string
    cst_cofins?: string
    composicao_texto?: string | null
    inf_ad_prod?: string | null
  }>
  informacoes_adicionais?: string
}

function onlyDigits(v?: string | null) {
  return (v || '').replace(/\D/g, '')
}

function formatCnpjCpf(v?: string | null) {
  const d = onlyDigits(v)
  if (d.length === 14) {
    return d.replace(/^(\d{2})(\d{3})(\d{3})(\d{4})(\d{2})$/, '$1.$2.$3/$4-$5')
  }
  if (d.length === 11) {
    return d.replace(/^(\d{3})(\d{3})(\d{3})(\d{2})$/, '$1.$2.$3-$4')
  }
  return v || ' '
}

function formatCep(v?: string | null) {
  const d = onlyDigits(v)
  if (d.length !== 8) return v || ' '
  return `${d.slice(0, 5)}-${d.slice(5)}`
}

function formatDate(iso?: string | null) {
  if (!iso) return '—'
  const d = new Date(iso)
  if (Number.isNaN(d.getTime())) {
    const m = /^(\d{4})-(\d{2})-(\d{2})/.exec(iso)
    return m ? `${m[3]}/${m[2]}/${m[1]}` : iso
  }
  return d.toLocaleDateString('pt-BR')
}

function formatTime(v?: string | null) {
  if (!v) return '—'
  if (/^\d{2}:\d{2}/.test(v)) return v.slice(0, 8)
  const d = new Date(v)
  if (Number.isNaN(d.getTime())) return '—'
  return d.toLocaleTimeString('pt-BR', { hour: '2-digit', minute: '2-digit', second: '2-digit' })
}

function money(v?: string | number | null) {
  const n = Number(String(v ?? '0').replace(',', '.'))
  if (Number.isNaN(n)) return '0,00'
  return n.toLocaleString('pt-BR', { minimumFractionDigits: 2, maximumFractionDigits: 2 })
}

function qty(v?: string | number | null, digits = 4) {
  const n = Number(String(v ?? '0').replace(',', '.'))
  if (Number.isNaN(n)) return '0'.padEnd(digits + 2, '0')
  return n.toLocaleString('pt-BR', { minimumFractionDigits: digits, maximumFractionDigits: digits })
}

function nfeNumero(n?: number | null) {
  if (n == null) return '—'
  const digits = String(n).replace(/\D/g, '').padStart(9, '0').slice(-9)
  return `${digits.slice(0, 3)}.${digits.slice(3, 6)}.${digits.slice(6)}`
}

function serieFmt(s?: number | null) {
  if (s == null) return '—'
  return String(s).replace(/\D/g, '').padStart(3, '0') || '—'
}

function Cell({
  label,
  value,
  className,
  bold,
}: {
  label: string
  value?: string | null
  className?: string
  bold?: boolean
}) {
  return (
    <div className={`danfe-cell${className ? ` ${className}` : ''}`}>
      <span className="danfe-lbl">{label}</span>
      <span className={`danfe-val${bold ? ' is-bold' : ''}`}>
        {value && String(value).trim() !== '' ? value : ' '}
      </span>
    </div>
  )
}

function fretePorConta(t?: Danfe['transporte']) {
  const code = String(t?.mod_frete ?? '9')
  const label = (t?.mod_frete_label ?? '').trim()
  if (label) return `${code} — ${label}`
  if (code === '0') return '0 — CIF (emitente)'
  if (code === '1') return '1 — FOB (destinatário)'
  return '9 — Sem frete'
}

/** Padrão 43: junta volumes de transporte (qVol/esp/marca…). */
function volJunto(
  vols: Danfe['volumes'] | undefined,
  key: 'quantidade' | 'especie' | 'marca' | 'numeracao' | 'peso_bruto' | 'peso_liquido',
): string {
  const vals = (vols ?? [])
    .map((v) => String(v[key] ?? '').trim())
    .filter((v) => v !== '')
  return vals.length > 0 ? vals.join(' / ') : ' '
}

/** Peso kg com 3 casas (padrão 43 / MOC). */
function volPeso(
  vols: Danfe['volumes'] | undefined,
  key: 'peso_bruto' | 'peso_liquido',
): string {
  const vals = (vols ?? [])
    .map((v) => String(v[key] ?? '').trim())
    .filter((v) => v !== '')
    .map((v) => {
      const n = Number(String(v).replace(',', '.'))
      if (Number.isNaN(n)) return v
      return n.toLocaleString('pt-BR', { minimumFractionDigits: 3, maximumFractionDigits: 3 })
    })
  return vals.length > 0 ? vals.join(' / ') : ' '
}

function aliq(v?: string | number | null) {
  const n = Number(String(v ?? '0').replace(',', '.'))
  if (Number.isNaN(n)) return '0,00'
  return n.toLocaleString('pt-BR', { minimumFractionDigits: 2, maximumFractionDigits: 2 })
}

function tributosDoItem(it: NonNullable<Danfe['itens']>[number]) {
  const cst = it.csosn ? `${it.origem ?? 0}/${it.csosn}` : `${it.origem ?? 0}/${it.cst || '—'}`
  return [`ICMS ${cst}`, it.cst_pis ? `PIS ${it.cst_pis}` : '', it.cst_cofins ? `COFINS ${it.cst_cofins}` : '']
    .filter(Boolean)
    .join(' · ')
}

/** Bloco direito do cabeçalho DANFE (MOC / padrão 43): barras → rótulo → chave → portal → selo. */
function DanfeChaveBlock({
  chave,
  selo,
  homolog,
}: {
  chave?: string | null
  selo?: string | null
  homolog?: boolean
}) {
  const digits = onlyDigits(chave)
  const ok = digits.length === 44
  const portal = portalConsultaDanfe(homolog)
  // Altura ~9mm no papel (padrão 43); module fino para caber a chave 44 no box.
  const svg = useMemo(
    () => (ok ? code128CSvg(digits, { height: 34, module: 1.05, className: 'danfe-barcode-svg' }) : null),
    [digits, ok],
  )

  return (
    <div className="danfe-chave">
      {ok && svg ? (
        <>
          <div className="danfe-barcode" aria-hidden dangerouslySetInnerHTML={{ __html: svg }} />
          <span className="danfe-lbl danfe-chave-lbl">Chave de acesso</span>
          <code className="danfe-chave-num">{formatarChaveAcessoNfe(digits)}</code>
          <p className="danfe-consulta">
            {homolog ? (
              <>
                NF-e de homologação (tpAmb=2) — valide com <strong>Consultar SEFAZ</strong> em
                Emitir NF (web service oficial). O portal web público pode mostrar “inexistente”
                mesmo autorizada; não aparece no portal nacional de produção.
              </>
            ) : (
              <>
                Consulta de autenticidade no {portal.rotulo}{' '}
                <a
                  className="danfe-consulta-link"
                  href={portal.url}
                  target="_blank"
                  rel="noopener noreferrer"
                >
                  {portal.host}
                </a>{' '}
                ou no site da SEFAZ Autorizadora.
              </>
            )}
          </p>
        </>
      ) : (
        <>
          <span className="danfe-lbl">Chave de acesso</span>
          <p className="danfe-chave-empty">Chave indisponível — aguardando autorização na SEFAZ</p>
        </>
      )}
      {selo ? <p className="danfe-homolog">{selo}</p> : null}
    </div>
  )
}

export function DanfePage() {
  const { fatId, entradaId } = useParams()
  const daEntrada = Boolean(entradaId)
  const [danfe, setDanfe] = useState<Danfe | null>(null)
  const [meta, setMeta] = useState<{ codigo?: string; tem_xml?: boolean } | null>(null)
  const [error, setError] = useState<string | null>(null)
  const [msg, setMsg] = useState<string | null>(null)
  const [busy, setBusy] = useState(false)

  useEffect(() => {
    document.body.classList.add('danfe-print-mode')
    const prevTitle = document.title
    return () => {
      document.body.classList.remove('danfe-print-mode')
      document.title = prevTitle
    }
  }, [])

  useEffect(() => {
    if (entradaId) {
      api<{
        documento: { codigo: string; tem_xml?: boolean }
        danfe: Danfe
      }>(`/api/v1/entradas/${entradaId}/danfe`)
        .then((res) => {
          setDanfe(res.danfe)
          setMeta({ codigo: res.documento.codigo, tem_xml: res.documento.tem_xml })
          document.title = `DANFE ${res.documento.codigo}`
        })
        .catch((err) => setError(err instanceof Error ? err.message : 'Erro'))
      return
    }
    if (!fatId) return
    api<{
      faturamento: { codigo: string }
      dfs: { tem_xml?: boolean }
      danfe: Danfe
    }>(`/api/v1/faturamentos/${fatId}/danfe`)
      .then((res) => {
        setDanfe(res.danfe)
        setMeta({ codigo: res.faturamento.codigo, tem_xml: res.dfs.tem_xml })
        document.title = `DANFE ${res.faturamento.codigo}`
      })
      .catch((err) => setError(err instanceof Error ? err.message : 'Erro'))
  }, [fatId, entradaId])

  async function consultarSefaz() {
    if (!fatId) return
    setBusy(true)
    setError(null)
    setMsg(null)
    try {
      const res = await api<{
        c_stat?: string | null
        status: string
        mensagem: string
        protocolo?: string | null
        autorizado: boolean
        aviso_portal?: string | null
      }>(`/api/v1/faturamentos/${fatId}/consultar-sefaz`, { method: 'POST' })
      setMsg(
        [
          res.autorizado ? 'SEFAZ confirma: AUTORIZADA' : `SEFAZ: ${res.status}`,
          res.c_stat ? `cStat ${res.c_stat}` : null,
          res.mensagem || null,
          res.protocolo ? `protocolo ${res.protocolo}` : null,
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

  if (error && !danfe) {
    return (
      <div className="page danfe-page">
        <p className="err">{error}</p>
        <Link to={entradaId ? '/entradas' : '/titulos'}>Voltar</Link>
      </div>
    )
  }

  if (!danfe) {
    return (
      <div className="page danfe-page">
        <p className="muted">Carregando DANFE…</p>
      </div>
    )
  }

  const emit = danfe.emitente || {}
  const dest = danfe.destinatario || {}
  const imp = danfe.impostos || {}
  const numero = nfeNumero(danfe.numero)
  const serie = serieFmt(danfe.serie)
  const total = danfe.totais?.nf ?? imp.v_nf ?? '0'
  const watermark =
    danfe.selo ||
    (danfe.cancelada
      ? 'NF-e CANCELADA'
      : danfe.homolog || danfe.simulada
        ? danfe.simulada
          ? 'LAB / SIMULADA — SEM VALOR FISCAL'
          : 'HOMOLOGAÇÃO — SEM VALOR FISCAL'
        : null)
  // Endereço emitente: preferir campos estruturados (padrão 43); fallback no blob.
  const emitLinha = [
    [emit.logradouro, emit.numero].filter(Boolean).join(', '),
    [emit.bairro, emit.cep ? formatCep(emit.cep) : ''].filter(Boolean).join(' — '),
    [
      emit.municipio && emit.uf ? `${emit.municipio} — ${emit.uf}` : emit.municipio,
      emit.telefone ? `Fone ${emit.telefone}` : '',
    ]
      .filter(Boolean)
      .join(' '),
  ]
    .filter((l) => l && String(l).trim())
    .join('\n') || (emit.endereco || '')

  return (
    <div className="page danfe-page">
      <div className="danfe-toolbar no-print">
        <Link className="btn secondary" to={daEntrada ? '/entradas' : '/titulos'}>
          Voltar
        </Link>
        <button type="button" className="btn" onClick={() => window.print()}>
          Imprimir / PDF
        </button>
        {meta?.tem_xml && daEntrada && entradaId ? (
          <a className="btn secondary" href={`/api/v1/entradas/${entradaId}/xml`}>
            Baixar XML
          </a>
        ) : null}
        {meta?.tem_xml && !daEntrada && fatId ? (
          <a className="btn secondary" href={`/api/v1/faturamentos/${fatId}/xml`}>
            Baixar XML
          </a>
        ) : null}
        {!daEntrada && fatId && danfe.chave ? (
          <button type="button" className="btn secondary" disabled={busy} onClick={consultarSefaz}>
            Consultar SEFAZ
          </button>
        ) : null}
      </div>
      {error ? <p className="err no-print">{error}</p> : null}
      {msg ? <p className="ok no-print">{msg}</p> : null}

      <article
        className={`danfe-sheet${watermark ? ' is-homolog' : ''}`}
        aria-label="DANFE — Documento Auxiliar da NF-e"
      >
        {watermark ? (
          <div className="danfe-watermark" aria-hidden>
            {watermark}
          </div>
        ) : null}

        <div className="danfe-topo">
          <div className="danfe-canhoto">
            <div className="danfe-canhoto-main">
              <p className="danfe-canhoto-txt">
                RECEBEMOS DE {(emit.nome ?? '').toUpperCase()} OS PRODUTOS E/OU SERVIÇOS CONSTANTES DA
                NOTA FISCAL ELETRÔNICA INDICADA AO LADO.
              </p>
              <p className="danfe-canhoto-meta">
                EMISSÃO: {formatDate(danfe.data_emissao)} · VALOR TOTAL: {money(total)} · DESTINATÁRIO:{' '}
                {dest.nome ?? '—'}
              </p>
              <div className="danfe-canhoto-sign">
                <span>DATA DE RECEBIMENTO</span>
                <span>IDENTIFICAÇÃO E ASSINATURA DO RECEBEDOR</span>
              </div>
            </div>
            <div className="danfe-canhoto-nf">
              <strong>NF-e</strong>
              <span>Nº {numero}</span>
              <span>Série {serie}</span>
            </div>
          </div>
          <div className="danfe-cut">
            · · · · · · · · · · · · · · · · · · · · · · · · · · · · · · · · · · · ·
          </div>

          <div className="danfe-head">
            <div className="danfe-emit">
              <span className="danfe-lbl">Identificação do emitente</span>
              <strong>{emit.nome}</strong>
              {emit.fantasia && emit.fantasia !== emit.nome ? (
                <div className="danfe-fantasia">{emit.fantasia}</div>
              ) : null}
              <pre className="danfe-addr">{emitLinha}</pre>
            </div>
            <div className="danfe-title">
              <strong>DANFE</strong>
              <span>Documento Auxiliar da Nota Fiscal Eletrônica</span>
              <span className={`danfe-io${danfe.tp_nf === 0 ? ' is-out' : ''}`}>0 — ENTRADA</span>
              <span className={`danfe-io${danfe.tp_nf === 0 ? '' : ' is-out'}`}>
                1 — SAÍDA · {danfe.tp_nf === 0 ? '0' : '1'}
              </span>
              <span>Nº {numero}</span>
              <span>Série {serie}</span>
            </div>
            <DanfeChaveBlock
              chave={danfe.chave}
              selo={danfe.selo}
              homolog={Boolean(danfe.homolog || danfe.simulada)}
            />
          </div>

          <div className="danfe-row">
            <Cell label="Natureza da operação" value={danfe.natureza} className="w-58" />
            <Cell
              label="Protocolo de autorização de uso"
              value={danfe.protocolo || '—'}
              className="w-42"
            />
          </div>
          <div className="danfe-row">
            <Cell label="Inscrição estadual" value={emit.ie || 'ISENTO'} className="w-34" />
            <Cell label="Inscr. est. do subst. tributário" value=" " className="w-33" />
            <Cell
              label="CNPJ"
              value={emit.cnpj ? formatCnpjCpf(emit.cnpj) : ' '}
              className="w-33"
            />
          </div>

          <h3 className="danfe-sec">Destinatário / remetente</h3>
          <div className="danfe-row danfe-dest">
            <Cell label="Nome / razão social" value={dest.nome} className="w-60" />
            <Cell
              label="CNPJ / CPF"
              value={dest.documento ? formatCnpjCpf(dest.documento) : ' '}
              className="w-24"
            />
            <Cell
              label="Data da emissão"
              value={formatDate(danfe.data_emissao)}
              className="danfe-dest-data"
            />
          </div>
          <div className="danfe-row danfe-dest">
            <Cell label="Endereço" value={dest.endereco || dest.logradouro} className="w-48" />
            <Cell label="Bairro / distrito" value={dest.bairro} className="w-22" />
            <Cell label="CEP" value={dest.cep ? formatCep(dest.cep) : ' '} className="w-14" />
            <Cell
              label="Data da saída"
              value={formatDate(danfe.data_saida || danfe.data_emissao)}
              className="danfe-dest-data"
            />
          </div>
          <div className="danfe-row danfe-dest">
            <Cell label="Município" value={dest.municipio} className="w-38" />
            <Cell label="UF" value={dest.uf} className="w-08" />
            <Cell label="Fone / fax" value={dest.telefone || ' '} className="w-18" />
            <Cell label="Inscrição estadual" value={dest.ie || ' '} className="w-20" />
            <Cell
              label="Hora da saída"
              value={formatTime(danfe.hora_saida || danfe.data_saida)}
              className="danfe-dest-data"
            />
          </div>

          <h3 className="danfe-sec">Fatura / duplicata</h3>
          <div className="danfe-dups">
            {(danfe.duplicatas || []).length === 0 ? (
              <Cell label="Duplicata" value="—" />
            ) : (
              (danfe.duplicatas || []).slice(0, 6).map((d) => (
                <div key={d.numero} className="danfe-dup">
                  <span>Num. {d.numero}</span>
                  <span>Venc. {formatDate(d.vencimento)}</span>
                  <strong>Valor {money(d.valor)}</strong>
                </div>
              ))
            )}
          </div>

          <h3 className="danfe-sec">Cálculo do imposto</h3>
          <div className="danfe-row danfe-tax">
            <Cell label="Base cálc. ICMS" value={money(imp.v_bc_icms)} />
            <Cell label="Valor do ICMS" value={money(imp.v_icms)} />
            <Cell label="Base ICMS S.T." value={money(imp.v_bc_st)} />
            <Cell label="Valor ICMS subst." value={money(imp.v_st)} />
            <Cell label="V. total produtos" value={money(imp.v_prod ?? total)} bold />
          </div>
          <div className="danfe-row danfe-tax">
            <Cell label="Valor do frete" value={money(imp.v_frete)} />
            <Cell label="Valor do seguro" value={money(imp.v_seguro)} />
            <Cell label="Desconto" value={money(imp.v_desc)} />
            <Cell label="Outras despesas" value={money(imp.v_outro)} />
            <Cell label="Valor do IPI" value={money(imp.v_ipi)} />
            <Cell label="V. total da nota" value={money(imp.v_nf ?? total)} bold />
          </div>

          <h3 className="danfe-sec">Transportador / volumes</h3>
          <div className="danfe-row">
            <Cell label="Nome / razão social" value={danfe.transporte?.nome} className="w-40" />
            <Cell
              label="Frete por conta"
              value={fretePorConta(danfe.transporte)}
              className="w-20"
            />
            <Cell label="Código ANTT" value=" " className="w-12" />
            <Cell label="Placa" value=" " className="w-08" />
            <Cell label="UF" value=" " className="w-06" />
            <Cell
              label="CNPJ / CPF"
              value={
                danfe.transporte?.documento
                  ? formatCnpjCpf(danfe.transporte.documento)
                  : ' '
              }
              className="w-14"
            />
          </div>
          <div className="danfe-row">
            <Cell label="Endereço" value={danfe.transporte?.endereco} className="w-48" />
            <Cell label="Município" value={danfe.transporte?.municipio} className="w-24" />
            <Cell label="UF" value={danfe.transporte?.uf} className="w-08" />
            <Cell label="Inscrição estadual" value={danfe.transporte?.ie} className="w-20" />
          </div>
          <div className="danfe-row">
            <Cell
              label="Quantidade"
              value={volJunto(danfe.volumes, 'quantidade')}
              className="w-16"
            />
            <Cell
              label="Espécie"
              value={volJunto(danfe.volumes, 'especie')}
              className="w-20"
            />
            <Cell
              label="Marca"
              value={volJunto(danfe.volumes, 'marca')}
              className="w-16 danfe-vol-marca"
            />
            <Cell
              label="Numeração"
              value={volJunto(danfe.volumes, 'numeracao')}
              className="w-16"
            />
            <Cell
              label="Peso bruto"
              value={volPeso(danfe.volumes, 'peso_bruto')}
              className="w-16"
            />
            <Cell
              label="Peso líquido"
              value={volPeso(danfe.volumes, 'peso_liquido')}
              className="w-16"
            />
          </div>
        </div>

        <div className="danfe-miolo">
          <h3 className="danfe-sec">Dados dos produtos / serviços</h3>
          <table className="danfe-items">
            <colgroup>
              <col className="c-cod" />
              <col className="c-desc" />
              <col className="c-ncm" />
              <col className="c-cst" />
              <col className="c-cfop" />
              <col className="c-un" />
              <col className="c-qtd" />
              <col className="c-vu" />
              <col className="c-vt" />
              <col className="c-bc" />
              <col className="c-vicms" />
              <col className="c-vipi" />
              <col className="c-alicms" />
              <col className="c-alipi" />
            </colgroup>
            <thead>
              <tr className="danfe-items-id">
                <th colSpan={14}>
                  NF-e Nº {numero} · Série {serie}
                </th>
              </tr>
              <tr>
                <th rowSpan={2} className="danfe-th-cod">
                  Cód.
                </th>
                <th rowSpan={2} className="danfe-th-desc">
                  Descrição do produto / serviço
                </th>
                <th rowSpan={2}>NCM/SH</th>
                <th rowSpan={2}>CST</th>
                <th rowSpan={2}>CFOP</th>
                <th rowSpan={2}>Un</th>
                <th rowSpan={2}>Quant.</th>
                <th rowSpan={2}>V. unit.</th>
                <th rowSpan={2}>V. total</th>
                <th rowSpan={2} className="danfe-th-stack">
                  B.CALC.
                  <br />
                  ICMS
                </th>
                <th rowSpan={2} className="danfe-th-stack">
                  Valor
                  <br />
                  ICMS
                </th>
                <th rowSpan={2} className="danfe-th-stack">
                  Valor
                  <br />
                  IPI
                </th>
                <th colSpan={2}>Alíquotas</th>
              </tr>
              <tr>
                <th>ICMS</th>
                <th>IPI</th>
              </tr>
            </thead>
            {(danfe.itens || []).map((it, i) => (
              <tbody key={`${it.numero ?? i}`} className="danfe-item-block">
                <tr>
                  <td className="danfe-td-cod">{it.codigo || ' '}</td>
                  <td className="desc">{it.descricao}</td>
                  <td>{it.ncm}</td>
                  <td className="num">
                    {it.origem ?? 0}/{it.csosn || it.cst || '—'}
                  </td>
                  <td>{it.cfop}</td>
                  <td>{it.unidade}</td>
                  <td className="num">{qty(it.quantidade, 4)}</td>
                  <td className="num">{qty(it.valor_unitario, 4)}</td>
                  <td className="num">{money(it.valor)}</td>
                  <td className="num">{money(it.bc_icms)}</td>
                  <td className="num">{money(it.v_icms)}</td>
                  <td className="num">{money(it.v_ipi)}</td>
                  <td className="num">{aliq(it.p_icms)}</td>
                  <td className="num">{aliq(it.p_ipi)}</td>
                </tr>
                <tr className="danfe-item-extra">
                  <td colSpan={14}>
                    <span className="danfe-trib">Tributos: {tributosDoItem(it)}</span>
                    {it.inf_ad_prod ? (
                      <span className="danfe-trib"> · {it.inf_ad_prod}</span>
                    ) : (
                      <>
                        {it.modelo_nome ? (
                          <span className="danfe-trib"> · MODELO {it.modelo_nome}</span>
                        ) : null}
                        {it.composicao_texto ? (
                          <span className="danfe-trib"> · {it.composicao_texto}</span>
                        ) : null}
                      </>
                    )}
                  </td>
                </tr>
              </tbody>
            ))}
          </table>
        </div>

        <div className="danfe-base">
          <h3 className="danfe-sec">Dados adicionais</h3>
          <div className="danfe-adic">
            <div>
              <span className="danfe-lbl">Informações complementares</span>
              <p>Inf. contribuinte: {danfe.informacoes_adicionais || '—'}</p>
            </div>
            <div>
              <span className="danfe-lbl">Reservado ao fisco</span>
              <p>
                {danfe.oficial
                  ? ' '
                  : danfe.simulada || danfe.homolog
                    ? 'Autorização de teste — sem valor fiscal.'
                    : 'Prévia — ainda sem autorização SEFAZ.'}
              </p>
            </div>
          </div>

          <footer className="danfe-foot">
            <span>
              {danfe.oficial ? 'DANFE' : danfe.simulada ? 'DANFE de teste' : 'DANFE'} ·{' '}
              {meta?.codigo || danfe.faturamento} · {danfe.origem} ·{' '}
              {danfe.autorizado_em
                ? new Date(danfe.autorizado_em).toLocaleString('pt-BR')
                : ''}
            </span>
            <span>LITERP · Powered by TRIGGER</span>
          </footer>
        </div>
      </article>
    </div>
  )
}

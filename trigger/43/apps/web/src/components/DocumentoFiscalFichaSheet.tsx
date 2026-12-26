import { DanfseNacionalSheet } from './DanfseNacionalSheet';
import { TriggerAttribution } from './TriggerAttribution';
import type {
  DocumentoFiscalPrevia,
  DocumentoFiscalPreviaItem,
  DocumentoFiscalSaida,
  Faturamento,
} from '../lib/api';
import { BRAND } from '../lib/brand';
import {
  code128CSvg,
  formatarChaveAcessoNfe,
  NFE_PORTAL_CONSULTA_HOST,
  NFE_PORTAL_CONSULTA_URL,
} from '../lib/code128';
import {
  formatCep,
  formatCnpjCpf,
  formatDate,
  formatDecimalBr,
  formatQtyCompact,
  formatTime,
} from '../lib/format';
import { useMemo } from 'react';

type Props = {
  fat?: Faturamento | null;
  /** Código de origem quando a nota não nasce no FAT (ex.: AMO- da remessa). */
  referencia?: string;
  doc: DocumentoFiscalSaida;
  empresaNome: string;
  emitidoPor: string;
  emitidoEm: Date;
};

function codigoOrigem(fat: Faturamento | null | undefined, referencia?: string): string {
  const ref = (referencia ?? '').trim();
  if (ref !== '') return ref;
  return (fat?.codigo ?? '').trim();
}

function Cell({
  label,
  value,
  className,
  bold,
}: {
  label: string;
  value?: string | null;
  className?: string;
  bold?: boolean;
}) {
  return (
    <div className={`danfe-cell${className ? ` ${className}` : ''}`}>
      <span className="danfe-lbl">{label}</span>
      <span className={`danfe-val${bold ? ' is-bold' : ''}`}>{value && String(value).trim() !== '' ? value : ' '}</span>
    </div>
  );
}

function money(v: string | number | null | undefined): string {
  const n = formatDecimalBr(v, 2);
  return n === '—' ? '0,00' : n;
}

function pct(v: string | number | null | undefined): string {
  const n = formatDecimalBr(v, 2);
  return n === '—' ? '0,00%' : `${n}%`;
}

function tributosDoItem(it: DocumentoFiscalPreviaItem): string {
  // BC/ICMS/IPI/alíq. ficam nas colunas da grade (layout DANFE). Aqui só o restante.
  const cst = `${it.origem ?? 0}/${it.csosn || '—'}`;
  const partes = [
    `ICMS ${cst}`,
    it.cst_pis ? `PIS ${it.cst_pis}` : '',
    it.cst_cofins ? `COFINS ${it.cst_cofins}` : '',
  ];
  if (it.v_cbs != null) {
    partes.push(`IBS UF ${pct(it.p_ibs_uf)} ${money(it.v_ibs_uf)}`);
    partes.push(`IBS mun ${pct(it.p_ibs_mun)} ${money(it.v_ibs_mun)}`);
    partes.push(`CBS ${pct(it.p_cbs)} ${money(it.v_cbs)}`);
  }
  return partes.filter(Boolean).join(' · ');
}

/** Caixa “Frete por conta”: código SEFAZ + rótulo já gravado no faturamento. */
function fretePorConta(
  transporte: { mod_frete?: string | null; mod_frete_label?: string | null } | null | undefined,
): string {
  const raw = String(transporte?.mod_frete ?? '9');
  const code = raw === '0' || raw === '1' || raw === '9' ? raw : '9';
  const label = (transporte?.mod_frete_label ?? '').trim();
  if (label !== '') return `${code} — ${label}`;
  if (code === '0') return '0 — CIF (emitente)';
  if (code === '1') return '1 — FOB (destinatário)';
  return '9 — Sem frete';
}

function volJunto(
  vols: Array<Record<string, string | null | undefined>> | undefined,
  key: string,
): string {
  const vals = (vols ?? [])
    .map((v) => String(v[key] ?? '').trim())
    .filter((v) => v !== '');
  return vals.length > 0 ? vals.join(' / ') : ' ';
}

function volPeso(
  vols: Array<Record<string, string | null | undefined>> | undefined,
  key: string,
): string {
  const vals = (vols ?? [])
    .map((v) => String(v[key] ?? '').trim())
    .filter((v) => v !== '')
    .map((v) => formatDecimalBr(v, 3));
  return vals.length > 0 ? vals.join(' / ') : ' ';
}

function nfeNumero(n: number | null | undefined): string {
  if (n == null) return '—';
  const digits = String(n).replace(/\D/g, '').padStart(9, '0').slice(-9);
  return `${digits.slice(0, 3)}.${digits.slice(3, 6)}.${digits.slice(6)}`;
}

function serieFmt(s: number | null | undefined): string {
  if (s == null) return '—';
  return String(s).replace(/\D/g, '').padStart(3, '0') || '—';
}

/**
 * Dados adicionais · Inf. contribuinte:
 * somente Pedido · Ped. cliente · Fatura · fiscais (blob da prévia / fallback).
 */
function infContribuinteDanfe(
  p: DocumentoFiscalPrevia | null | undefined,
  fat: Faturamento | null | undefined,
  referencia?: string,
): string {
  const blob = (p?.informacoes_adicionais ?? '').trim();
  if (blob !== '') {
    return blob;
  }
  const ped = (p?.pedido ?? fat?.pedido?.codigo ?? '').trim();
  const oc = (p?.pedido_cliente ?? fat?.pedido?.pedido_cliente ?? '').trim();
  const origem = (p?.faturamento ?? codigoOrigem(fat, referencia)).trim();
  const parts = [
    ped !== '' ? `Pedido ${ped}` : null,
    oc !== '' ? `Ped. cliente: ${oc}` : null,
    origem !== '' ? origem : null,
  ].filter(Boolean);
  return parts.join(' · ');
}

/** Bloco direito do cabeçalho DANFE (MOC): barras → rótulo/chave → portal. */
function DanfeChaveAcessoBlock({
  chave,
  selo,
}: {
  chave: string | null | undefined;
  selo: string | null;
}) {
  const digits = (chave ?? '').replace(/\D/g, '');
  const ok = digits.length === 44;
  const svg = useMemo(
    () => (ok ? code128CSvg(digits, { height: 34, module: 1.05, className: 'danfe-barcode-svg' }) : null),
    [digits, ok],
  );
  const chaveFmt = ok ? formatarChaveAcessoNfe(digits) : '';

  return (
    <div className="danfe-chave">
      {ok && svg ? (
        <>
          <div className="danfe-barcode" aria-hidden dangerouslySetInnerHTML={{ __html: svg }} />
          <span className="danfe-lbl danfe-chave-lbl">Chave de acesso</span>
          <code className="danfe-chave-num">{chaveFmt}</code>
          <p className="danfe-consulta">
            Consulta de autenticidade no portal nacional da NF-e{' '}
            <a
              className="danfe-consulta-link"
              href={NFE_PORTAL_CONSULTA_URL}
              target="_blank"
              rel="noopener noreferrer"
            >
              {NFE_PORTAL_CONSULTA_HOST}
            </a>{' '}
            ou no site da SEFAZ Autorizadora.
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
  );
}

/**
 * Documento auxiliar da nota (DANFE / DANFSe) — layout do 28 + exemplo 32/nfe_venda.
 * Sem hub: imprime a nota com marca de prévia. Não inventa chave/número/protocolo.
 */
export function DocumentoFiscalFichaSheet({
  fat,
  referencia,
  doc,
  empresaNome,
  emitidoPor,
  emitidoEm,
}: Props) {
  const p = doc.previa;
  const oficial = p?.oficial === true;
  const simulada = p?.simulada === true;
  const nfse = doc.tipo === 'NFSE';

  if (nfse && doc.previa?.danfse) {
    const cancelada =
      doc.status === 'CANCELADO' ||
      doc.previa.danfse.cancelada === true ||
      doc.previa.cancelada === true;
    const marca = cancelada
      ? null
      : doc.previa.danfse.layout_oficial
        ? null
        : simulada
          ? 'SIMULADA SEM VALOR FISCAL'
          : oficial
            ? 'SEM VALOR FISCAL'
            : 'PRÉVIA SEM VALOR FISCAL';
    return (
      <DanfseNacionalSheet
        danfse={{ ...doc.previa.danfse, cancelada }}
        watermark={marca}
        rodape={`${cancelada ? 'DANFSe cancelada' : doc.previa.danfse.layout_oficial ? 'DANFSe' : simulada ? 'DANFSe de teste' : 'Prévia DANFSe'} · ${codigoOrigem(fat, referencia)} · ${emitidoPor} · ${emitidoEm.toLocaleString('pt-BR')}`}
      />
    );
  }

  return nfse ? (
    <DanfseLayout
      fat={fat}
      referencia={referencia}
      doc={doc}
      empresaNome={empresaNome}
      emitidoPor={emitidoPor}
      emitidoEm={emitidoEm}
      oficial={oficial}
      simulada={simulada}
    />
  ) : (
    <DanfeLayout
      fat={fat}
      referencia={referencia}
      doc={doc}
      empresaNome={empresaNome}
      emitidoPor={emitidoPor}
      emitidoEm={emitidoEm}
      oficial={oficial}
      simulada={simulada}
    />
  );
}

function homologacao(doc: DocumentoFiscalSaida): boolean {
  return (doc.ambiente ?? '').toLowerCase() === 'homologacao';
}

function seloFiscal({
  oficial,
  simulada,
  cancelada,
  homolog,
}: {
  oficial: boolean;
  simulada: boolean;
  cancelada: boolean;
  homolog: boolean;
}): string | null {
  if (cancelada) return 'NF-E CANCELADA NA SEFAZ';
  if (simulada) return 'SIMULADA — SEM VALOR FISCAL (SEM CERTIFICADO A1)';
  if (!oficial) return 'PRÉVIA — SEM VALOR FISCAL';
  if (homolog) return 'AMBIENTE DE HOMOLOGAÇÃO — SEM VALOR FISCAL';
  return null;
}

function DanfeLayout({
  fat,
  referencia,
  doc,
  emitidoPor,
  emitidoEm,
  oficial,
  simulada,
}: Props & { oficial: boolean; simulada: boolean }) {
  const p = doc.previa;
  const emit = p?.emitente;
  const dest = p?.destinatario;
  const itens = p?.itens ?? [];
  const dups = p?.duplicatas ?? [];
  const total = p?.valor_total ?? doc.valor;
  const cancelada =
    p?.cancelada === true ||
    (doc.status === 'CANCELADO' && (doc.chave ?? '').replace(/\D/g, '').length === 44);
  const layoutCheio = oficial || cancelada;
  const comNumeracao =
    oficial ||
    simulada ||
    cancelada ||
    (doc.chave ?? '').replace(/\D/g, '').length === 44;
  const chave = comNumeracao ? doc.chave ?? p?.chave : null;
  const numero = comNumeracao ? nfeNumero(doc.numero) : '—';
  const serie = comNumeracao ? serieFmt(doc.serie) : '—';
  const selo = seloFiscal({
    oficial: layoutCheio,
    simulada,
    cancelada,
    homolog: homologacao(doc),
  });
  const emitLinha = [
    [emit?.logradouro, emit?.numero].filter(Boolean).join(', '),
    [emit?.bairro, emit?.cep ? formatCep(emit.cep) : ''].filter(Boolean).join(' — '),
    [emit?.municipio && emit?.uf ? `${emit.municipio} — ${emit.uf}` : emit?.municipio, emit?.telefone ? `Fone ${emit.telefone}` : '']
      .filter(Boolean)
      .join(' '),
  ]
    .filter((l) => l && String(l).trim())
    .join('\n');

  return (
    <article
      className={`ficha-sheet danfe-sheet${layoutCheio ? '' : ' danfe-sheet-rascunho'}${cancelada ? ' danfe-sheet-cancelada' : ''}`}
      aria-label="DANFE — Documento Auxiliar da NF-e"
    >
      {cancelada ? (
        <div className="danfe-watermark danfe-watermark-cancelada" aria-hidden>
          CANCELADA
        </div>
      ) : !layoutCheio ? (
        <div className="danfe-watermark" aria-hidden>
          {simulada ? 'SIMULADA SEM VALOR FISCAL' : 'PRÉVIA SEM VALOR FISCAL'}
        </div>
      ) : null}

      {/* Topo fixo da 1ª folha (até transportador). Não se repete na continuação. */}
      <div className="danfe-topo">
        <div className="danfe-canhoto">
          <div className="danfe-canhoto-main">
            <p className="danfe-canhoto-txt">
              RECEBEMOS DE {(emit?.nome ?? '').toUpperCase()} OS PRODUTOS E/OU SERVIÇOS CONSTANTES DA
              NOTA FISCAL ELETRÔNICA INDICADA AO LADO.
            </p>
            <p className="danfe-canhoto-meta">
              EMISSÃO: {comNumeracao ? formatDate(p?.data_emissao) : '—'} · VALOR TOTAL: {money(total)} ·
              DESTINATÁRIO: {dest?.nome ?? '—'}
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
        <div className="danfe-cut">· · · · · · · · · · · · · · · · · · · · · · · · · · · · · · · · · · · ·</div>

        <div className="danfe-head">
          <div className="danfe-emit">
            <span className="danfe-lbl">Identificação do emitente</span>
            <img src={BRAND.licensee.logo} alt="" className="danfe-logo" />
            <strong>{emit?.nome}</strong>
            <pre className="danfe-addr">{emitLinha || emit?.endereco}</pre>
          </div>
          <div className="danfe-title">
            <strong>DANFE</strong>
            <span>Documento Auxiliar da Nota Fiscal Eletrônica</span>
            <span className="danfe-io">0 — ENTRADA</span>
            <span className="danfe-io is-out">1 — SAÍDA · 1</span>
            <span>Nº {numero}</span>
            <span>Série {serie}</span>
          </div>
          <DanfeChaveAcessoBlock chave={chave} selo={selo} />
        </div>

        <div className="danfe-row">
          <Cell label="Natureza da operação" value={p?.natureza} className="w-58" />
          <Cell
            label="Protocolo de autorização de uso"
            value={comNumeracao && (doc.protocolo || p?.protocolo) ? String(doc.protocolo ?? p?.protocolo) : '—'}
            className="w-42"
          />
        </div>
        <div className="danfe-row">
          <Cell label="Inscrição estadual" value={emit?.ie || 'ISENTO'} className="w-34" />
          <Cell label="Inscr. est. do subst. tributário" value=" " className="w-33" />
          <Cell label="CNPJ" value={emit?.cnpj ? formatCnpjCpf(emit.cnpj) : ' '} className="w-33" />
        </div>

        <h3 className="danfe-sec">Destinatário / remetente</h3>
        <div className="danfe-row danfe-dest">
          <Cell label="Nome / razão social" value={dest?.nome} className="w-60" />
          <Cell label="CNPJ / CPF" value={dest?.documento ? formatCnpjCpf(dest.documento) : ' '} className="w-24" />
          <Cell
            label="Data da emissão"
            value={comNumeracao ? formatDate(p?.data_emissao) : '—'}
            className="danfe-dest-data"
          />
        </div>
        <div className="danfe-row danfe-dest">
          <Cell label="Endereço" value={dest?.endereco} className="w-48" />
          <Cell label="Bairro / distrito" value={dest?.bairro} className="w-22" />
          <Cell label="CEP" value={dest?.cep ? formatCep(dest.cep) : ' '} className="w-14" />
          <Cell
            label="Data da saída"
            value={comNumeracao ? formatDate(p?.data_saida || p?.data_emissao) : '—'}
            className="danfe-dest-data"
          />
        </div>
        <div className="danfe-row danfe-dest">
          <Cell label="Município" value={dest?.municipio} className="w-38" />
          <Cell label="UF" value={dest?.uf} className="w-08" />
          <Cell label="Fone / fax" value=" " className="w-18" />
          <Cell label="Inscrição estadual" value={dest?.ie} className="w-20" />
          <Cell
            label="Hora da saída"
            value={comNumeracao ? formatTime(p?.hora_saida) : '—'}
            className="danfe-dest-data"
          />
        </div>

        <h3 className="danfe-sec">Fatura / duplicata</h3>
        <div className="danfe-dups">
          {dups.length === 0 ? (
            <Cell label="Duplicata" value="—" />
          ) : (
            dups.slice(0, 4).map((d) => (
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
          <Cell label="Base cálc. ICMS" value={money(p?.impostos?.v_bc_icms)} />
          <Cell label="Valor do ICMS" value={money(p?.impostos?.v_icms)} />
          <Cell label="Base ICMS S.T." value="0,00" />
          <Cell label="Valor ICMS subst." value="0,00" />
          <Cell label="V. total produtos" value={money(total)} bold />
        </div>
        <div className="danfe-row danfe-tax">
          <Cell label="Valor do frete" value="0,00" />
          <Cell label="Valor do seguro" value="0,00" />
          <Cell label="Desconto" value={money(p?.valor_desconto ?? fat?.valor_desconto)} />
          <Cell label="Outras despesas" value="0,00" />
          <Cell label="V. total da nota" value={money(total)} bold />
        </div>
        <div className="danfe-row danfe-tax">
          <Cell label="IBS UF" value={money(p?.impostos?.v_ibs_uf)} />
          <Cell label="IBS município" value={money(p?.impostos?.v_ibs_mun)} />
          <Cell label="CBS" value={money(p?.impostos?.v_cbs)} />
          <Cell
            label="Total c/ IBS/CBS (destaque)"
            value={money(p?.impostos?.v_nf_tot ?? total)}
            bold
          />
        </div>

        <h3 className="danfe-sec">Transportador / volumes</h3>
        <div className="danfe-row">
          <Cell label="Nome / razão social" value={p?.transporte?.nome} className="w-40" />
          <Cell label="Frete por conta" value={fretePorConta(p?.transporte)} className="w-20" />
          <Cell label="Código ANTT" value=" " className="w-12" />
          <Cell label="Placa" value=" " className="w-08" />
          <Cell label="UF" value=" " className="w-06" />
          <Cell
            label="CNPJ / CPF"
            value={p?.transporte?.documento ? formatCnpjCpf(p.transporte.documento) : ' '}
            className="w-14"
          />
        </div>
        <div className="danfe-row">
          <Cell label="Endereço" value={p?.transporte?.endereco} className="w-48" />
          <Cell label="Município" value={p?.transporte?.municipio} className="w-24" />
          <Cell label="UF" value={p?.transporte?.uf} className="w-08" />
          <Cell label="Inscrição estadual" value={p?.transporte?.ie} className="w-20" />
        </div>
        <div className="danfe-row">
          <Cell label="Quantidade" value={volJunto(p?.volumes, 'quantidade')} className="w-16" />
          <Cell label="Espécie" value={volJunto(p?.volumes, 'especie')} className="w-20" />
          <Cell label="Marca" value={volJunto(p?.volumes, 'marca')} className="w-16" />
          <Cell label="Numeração" value={volJunto(p?.volumes, 'numeracao')} className="w-16" />
          <Cell label="Peso bruto" value={volPeso(p?.volumes, 'peso_bruto')} className="w-16" />
          <Cell label="Peso líquido" value={volPeso(p?.volumes, 'peso_liquido')} className="w-16" />
        </div>
      </div>

      {/* Miolo expansível: único bloco que continua nas folhas seguintes. */}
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
          {itens.map((it) => (
            <tbody key={`${doc.id}-${it.numero}`} className="danfe-item-block">
              <tr>
                <td className="danfe-td-cod">{it.codigo || ' '}</td>
                <td className="desc">{it.descricao}</td>
                <td>{it.ncm}</td>
                <td className="num">
                  {it.origem ?? 0}/{it.csosn || '—'}
                </td>
                <td>{it.cfop}</td>
                <td>{it.unidade}</td>
                <td className="num">{formatQtyCompact(it.quantidade)}</td>
                <td className="num">{formatDecimalBr(it.valor_unitario, 4)}</td>
                <td className="num">{money(it.valor)}</td>
                <td className="num">{money(it.bc_icms)}</td>
                <td className="num">{money(it.v_icms)}</td>
                <td className="num">{money(it.v_ipi)}</td>
                <td className="num">{formatDecimalBr(it.p_icms ?? '0', 2)}</td>
                <td className="num">{formatDecimalBr(it.p_ipi ?? '0', 2)}</td>
              </tr>
              <tr className="danfe-item-extra">
                <td colSpan={14}>
                  {it.informacoes_adicionais ? (
                    <span className="danfe-infad">Inf. adicionais: {it.informacoes_adicionais}</span>
                  ) : null}
                  <span className="danfe-trib">Tributos: {tributosDoItem(it)}</span>
                </td>
              </tr>
            </tbody>
          ))}
        </table>
      </div>

      {/* Base = rodapé de conteúdo: só no fim (última folha quando há continuação). */}
      <div className="danfe-base">
        <h3 className="danfe-sec">Dados adicionais</h3>
        <div className="danfe-adic">
          <div>
            <span className="danfe-lbl">Informações complementares</span>
            <p>Inf. contribuinte: {infContribuinteDanfe(p, fat, referencia)}</p>
          </div>
          <div>
            <span className="danfe-lbl">Reservado ao fisco</span>
            <p>
              {cancelada
                ? 'Evento de cancelamento autorizado na SEFAZ. Consulte a autenticidade no portal nacional da NF-e.'
                : oficial
                  ? ' '
                  : simulada
                    ? 'Autorização de teste — sem certificado A1. Sem valor fiscal. Não consultar no portal da NF-e.'
                    : 'Prévia operacional — ainda sem autorização SEFAZ. Sem valor fiscal. Numeração só da SEFAZ.'}
            </p>
          </div>
        </div>

        <footer className="danfe-foot">
          <span>
            {cancelada
              ? 'DANFE · NF-e CANCELADA'
              : oficial
                ? 'DANFE'
                : simulada
                  ? 'DANFE de teste'
                  : 'Prévia DANFE'}{' '}
            · {codigoOrigem(fat, referencia)} · {emitidoPor} · {emitidoEm.toLocaleString('pt-BR')}
          </span>
          <TriggerAttribution variant="print" className="ficha-powered" logoClassName="ficha-trigger" />
        </footer>
      </div>
    </article>
  );
}

function DanfseLayout({
  fat,
  referencia,
  doc,
  emitidoPor,
  emitidoEm,
  oficial,
  simulada,
}: Props & { oficial: boolean; simulada: boolean }) {
  const p = doc.previa;
  const emit = p?.emitente;
  const dest = p?.destinatario;
  const item = p?.itens?.[0];
  const total = p?.valor_total ?? doc.valor;
  const cancelada = doc.status === 'CANCELADO' || p?.cancelada === true;
  const comNumeracao = oficial || simulada || cancelada;
  const numero = comNumeracao && doc.numero != null ? String(doc.numero) : '—';
  const serie = comNumeracao && doc.serie != null ? String(doc.serie) : '—';
  const selo = cancelada
    ? 'NFS-E CANCELADA'
    : seloFiscal({ oficial, simulada, cancelada: false, homolog: homologacao(doc) });

  return (
    <article
      className={`ficha-sheet danfe-sheet danfse-sheet${oficial || cancelada ? '' : ' danfe-sheet-rascunho'}${cancelada ? ' danfe-sheet-cancelada' : ''}`}
      aria-label="DANFSe — Documento Auxiliar da NFS-e"
    >
      {cancelada ? (
        <div className="danfe-watermark danfe-watermark-cancelada" aria-hidden>
          CANCELADA
        </div>
      ) : !oficial ? (
        <div className="danfe-watermark" aria-hidden>
          {simulada ? 'SIMULADA SEM VALOR FISCAL' : 'PRÉVIA SEM VALOR FISCAL'}
        </div>
      ) : null}

      <div className="danfse-band">
        <img src={BRAND.licensee.logo} alt="" className="danfe-logo" />
        <div className="danfse-band-title">
          <strong>NFS-e</strong>
          <span>Documento Auxiliar da Nota Fiscal de Serviços Eletrônica Nacional</span>
        </div>
        <div className="danfse-band-num">
          <span className="danfe-lbl">Número / série</span>
          <strong>
            {numero} / {serie}
          </strong>
          {selo ? <span className="danfe-homolog">{selo}</span> : null}
        </div>
      </div>

      <h3 className="danfe-sec">Prestador de serviços</h3>
      <div className="danfe-row">
        <Cell label="Razão social" value={emit?.nome} className="w-58" />
        <Cell label="CNPJ" value={emit?.cnpj ? formatCnpjCpf(emit.cnpj) : ' '} className="w-24" />
        <Cell label="IM" value={emit?.im || '—'} className="w-18" />
      </div>
      <div className="danfe-row">
        <Cell label="Endereço" value={emit?.endereco} className="w-58" />
        <Cell
          label="Município / UF"
          value={[emit?.municipio, emit?.uf].filter(Boolean).join(' / ')}
          className="w-24"
        />
        <Cell label="CEP" value={emit?.cep ? formatCep(emit.cep) : ' '} className="w-18" />
      </div>

      <h3 className="danfe-sec">Tomador de serviços</h3>
      <div className="danfe-row">
        <Cell label="Nome / razão social" value={dest?.nome} className="w-58" />
        <Cell label="CNPJ / CPF" value={dest?.documento ? formatCnpjCpf(dest.documento) : ' '} className="w-24" />
        <Cell label="E-mail" value={dest?.email} className="w-18" />
      </div>
      <div className="danfe-row">
        <Cell label="Endereço" value={dest?.endereco} className="w-58" />
        <Cell
          label="Município / UF"
          value={[dest?.municipio, dest?.uf].filter(Boolean).join(' / ')}
          className="w-24"
        />
        <Cell label="CEP" value={dest?.cep ? formatCep(dest.cep) : ' '} className="w-18" />
      </div>

      <h3 className="danfe-sec">Discriminação dos serviços</h3>
      <div className="danfse-disc">{item?.descricao || p?.informacoes_adicionais || '—'}</div>
      <div className="danfe-row">
        <Cell label="Código tributação nacional ISS" value={item?.cfop} className="w-34" />
        <Cell label="NBS" value={item?.ncm} className="w-33" />
        <Cell label="Competência" value={oficial ? p?.competencia : '—'} className="w-33" />
      </div>
      <div className="danfe-row">
        <Cell label="Valor do serviço" value={money(total)} className="w-34" bold />
        <Cell label="Chave de acesso" value={oficial && doc.chave ? doc.chave : 'Aguardando autorização'} className="w-66" />
      </div>

      <div className="danfe-adic">
        <div>
          <span className="danfe-lbl">Informações complementares</span>
          <p>
            {p?.informacoes_adicionais ||
              `Pedido ${p?.pedido ?? fat?.pedido?.codigo ?? '—'} · ${p?.faturamento ?? (codigoOrigem(fat, referencia) || '—')}`}
          </p>
        </div>
        <div>
          <span className="danfe-lbl">Reservado ao fisco</span>
          <p>
            {oficial
              ? ' '
              : 'Prévia do DANFSe nacional — sem valor fiscal até a SEFIN autorizar.'}
          </p>
        </div>
      </div>

      <footer className="danfe-foot">
        <span>
          {oficial ? 'DANFSe' : simulada ? 'DANFSe de teste' : 'Prévia DANFSe'} · {codigoOrigem(fat, referencia)} · {emitidoPor} ·{' '}
          {emitidoEm.toLocaleString('pt-BR')}
        </span>
        <TriggerAttribution variant="print" className="ficha-powered" logoClassName="ficha-trigger" />
      </footer>
    </article>
  );
}

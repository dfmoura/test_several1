/**
 * Grão da Ficha da OP (satélite /ficha-chao) — impressão, acabamento e retirada.
 * Satélite da ficha flexo retrato. Sem R$. Sem writer (confirmação em A buscar).
 * Produção: 1 linha por modelo (mesmo grão da planilha PED).
 * Retirada: volume a volume (kit da OP), bobina em metro linear + m².
 * Material = nome de caminhada do kit. Descrição fiscal = SKU já escolhido.
 * Conferência manuscrita: `opFichaChaoConferencia.ts`.
 */
import type {
  OpRetiradaVolume,
  OrdemProducao,
  OrdemProducaoMaterial,
  Pedido,
  PedidoItem,
} from './api';
import { formatoLabel } from '../components/FacaShapeIcon';
import { formatDate, formatDecimalBr } from './format';
import { descricaoFromPedidoSpec } from './orcamentoPropostaItens';
import { etiquetasPorModeloDoItem, rateioFechado } from './pedidoFichaContrato';
import {
  linhasComerciaisPlanilha,
  linhasProducaoPlanilhaPorModelo,
  type PedidoPlanilhaComercialLinha,
  type PedidoPlanilhaProducaoModeloLinha,
  type PedidoPlanilhaVisual,
} from './pedidoFichaPlanilha';
import {
  formatNecessidadeOp,
  formatQtdePick,
  formatVolumeDimensao,
  larguraMmParaMetro,
  leituraBobinaDaQtde,
  modoRetirada,
  opKitLinhasOrdenadas,
  unidadeExibicao,
  volumesParaEscolha,
} from './producaoPick';
import { modelosDoSnap, snapInput, specOperacional } from './producaoFicha';
import { opKitEstado, opKitNome, opKitOnde } from './producaoUi';
import {
  isSaidaEtiqueta,
  saidaEtiquetaLabelCurto,
  type SaidaEtiquetaCodigo,
} from './saidaEtiqueta';

/** Arte visual do modelo para a página seguinte da Ficha da OP (só as que têm arquivo). */
export type OpFichaChaoArteLinha = {
  key: string;
  nome: string;
  arteUrl: string;
};

/**
 * Modelos do item da OP com `arte_url` — ordem canônica da composição.
 * Spec do item prevalece; se vazio, cai no snapshot do PED.
 */
export function artesModelosChao(
  pedido: Pedido | null | undefined,
  item: PedidoItem | null | undefined,
): OpFichaChaoArteLinha[] {
  if (!pedido || !item) return [];
  const spec = item.especificacao && typeof item.especificacao === 'object'
    ? (item.especificacao as Record<string, unknown>)
    : {};
  const fromItem = modelosDoSnap(spec);
  const modelos = fromItem.length > 0 ? fromItem : modelosDoSnap(snapInput(pedido));
  return modelos
    .filter((m) => Boolean((m.arte_url ?? '').trim()))
    .map((m) => ({
      key: `arte-${m.ordem}-${m.nome}`,
      nome: m.nome,
      arteUrl: (m.arte_url ?? '').trim(),
    }));
}

/**
 * Saída da bobina do item da OP — enum canônico, spec operacional.
 * Vale para todos os modelos da mesma OP (campo do item, não da arte).
 */
export function saidaCodigoChao(
  pedido: Pedido | null | undefined,
  item: PedidoItem | null | undefined,
): SaidaEtiquetaCodigo | null {
  if (!pedido || !item) return null;
  const spec = specOperacional(pedido, item);
  const raw = String(spec.saida_etiqueta ?? '').trim();
  return isSaidaEtiqueta(raw) ? raw : null;
}

export function itemPedidoDaOp(
  ordem: OrdemProducao,
  pedido: Pedido | null,
): PedidoItem | null {
  if (!pedido?.itens?.length) return null;
  const id = ordem.pedido_item?.id;
  if (id != null) {
    const found = pedido.itens.find((i) => i.id === id);
    if (found) return found;
  }
  /* Mesmo fallback da ficha flexo / materiais — OP quase sempre 1 item. */
  return pedido.itens[0] ?? null;
}

export function visualPlanilhaOf(pedido: Pedido, item: PedidoItem): PedidoPlanilhaVisual {
  const spec = specOperacional(pedido, item);
  const desc = descricaoFromPedidoSpec(spec);
  const saida = saidaEtiquetaLabelCurto(
    String(spec.saida_etiqueta ?? desc.saida_etiqueta ?? ''),
  );
  const formato = spec.formato_faca != null ? String(spec.formato_faca) : '';
  const faca = formato
    ? `${formatoLabel(formato)}${spec.faca_nova ? ' · nova' : ''}`
    : null;
  return { saida: saida || null, faca };
}

/** Identidade do item (1 linha por modelo) — sem colunas de dinheiro. */
export function linhasIdentidadeChao(
  pedido: Pedido,
  item: PedidoItem,
): PedidoPlanilhaComercialLinha[] {
  return linhasComerciaisPlanilha(pedido, [item], (it) => visualPlanilhaOf(pedido, it));
}

function somaPositiva(valores: Array<number | null | undefined>): number | null {
  let soma = 0;
  let algum = false;
  for (const v of valores) {
    if (v == null || !Number.isFinite(v) || v <= 0) continue;
    soma += v;
    algum = true;
  }
  return algum ? soma : null;
}

/**
 * Rateio de leitura da faixa pelos mesmos pesos dos Rolos (etiquetas do modelo).
 * Fecha no último; não recalcula R1/R2.
 */
function ratearFaixaPorModelo(
  total: number | null,
  pesos: number[],
): Array<number | null> {
  if (total == null || !(total > 0) || pesos.length === 0) {
    return pesos.map(() => null);
  }
  return rateioFechado(total, pesos, 2);
}

/**
 * Parâmetros de máquina / produção — 1 linha por modelo.
 * Setup de faixa (largura, colunas, faca, saída) repete.
 * Metragem linear e M² = fatia da faixa pelo peso de etiquetas do modelo.
 * Planilha PED permanece com o total da faixa repetido.
 */
export function linhasProducaoChao(
  pedido: Pedido,
  item: PedidoItem,
): PedidoPlanilhaProducaoModeloLinha[] {
  const linhas = linhasProducaoPlanilhaPorModelo(pedido, [item], (it) =>
    visualPlanilhaOf(pedido, it),
  );
  if (linhas.length === 0) return linhas;

  const pesos = etiquetasPorModeloDoItem(pedido, item).map((a) => a.etiquetas);
  if (pesos.length !== linhas.length) return linhas;

  const metragem = linhas[0]?.metragemLinear ?? null;
  const m2 = linhas[0]?.m2 ?? null;
  const metragens = ratearFaixaPorModelo(metragem, pesos);
  const m2s = ratearFaixaPorModelo(m2, pesos);

  return linhas.map((ln, i) => ({
    ...ln,
    metragemLinear: metragens[i] ?? null,
    m2: m2s[i] ?? null,
  }));
}

/** Totais da tabela Impressão — soma das fatias (fecha na faixa). */
export function totaisImpressaoChao(
  linhas: PedidoPlanilhaProducaoModeloLinha[],
): { metragemLinear: number | null; m2: number | null } {
  return {
    metragemLinear: somaPositiva(linhas.map((ln) => ln.metragemLinear)),
    m2: somaPositiva(linhas.map((ln) => ln.m2)),
  };
}

/** Situação na retirada impressa — perda ≠ volume bom a levar. */
export type OpFichaChaoRetiradaSituacao = 'levar' | 'saiu' | 'perda';

/** Linha plana para caminhada na prateleira (volume a volume). */
export type OpFichaChaoRetiradaLinha = {
  key: string;
  local: string;
  volume: string;
  material: string;
  /** Texto NF/SPED do SKU escolhido. Sem SKU = «—». */
  descricaoFiscal: string;
  dimensao: string;
  /** Metro linear (bobina) ou qtde+unidade (demais). Perda = «PERDA». */
  levar: string;
  m2: string;
  validade: string;
  situacao: OpFichaChaoRetiradaSituacao;
};

/**
 * Descrição fiscal do produto já amarrado à linha do kit.
 * Nome no estoque e origem do orçamento ficam fora desta coluna.
 */
export function descricaoFiscalRetiradaChao(m: {
  produto?: { descricao_fiscal?: string | null } | null;
}): string {
  return (m.produto?.descricao_fiscal ?? '').trim() || '—';
}

function fmtLevar(qtde: number | string | null | undefined, unidade: string | null | undefined): string {
  const n = Number(qtde);
  if (!Number.isFinite(n) || n <= 0) return '—';
  return formatQtdePick(n, unidadeExibicao(unidade));
}

function fmtNumChao(n: number): string {
  const scale = Math.abs(n - Math.round(n)) < 1e-6 ? 0 : 2;
  return formatDecimalBr(n, scale, { stripTrailingZeros: true });
}

function linhaRetiradaVazia(
  key: string,
  material: string,
  descricaoFiscal: string,
  local: string,
  levar: string,
  situacao: OpFichaChaoRetiradaSituacao = 'levar',
): OpFichaChaoRetiradaLinha {
  return {
    key,
    local,
    volume: '—',
    material,
    descricaoFiscal,
    dimensao: '—',
    levar,
    m2: '—',
    validade: '—',
    situacao,
  };
}

/**
 * Bobina (papel/filme): Levar = metro linear com sufixo "m";
 * M² = número puro (cabeçalho já diz a unidade — igual à coluna M² da impressão).
 * Tubete/caixa/UN: Levar = qtde + unidade de exibição; Dimensão/M² = —.
 */
function linhaRetiradaVolume(
  m: OrdemProducaoMaterial,
  v: OpRetiradaVolume,
  i: number,
  ordem: OrdemProducao,
  situacao: OpFichaChaoRetiradaSituacao,
): OpFichaChaoRetiradaLinha {
  const leitura = leituraBobinaDaQtde(v, v.qtde_retirar, larguraMmParaMetro(m, ordem));
  const bobina =
    modoRetirada(m) === 'volume' &&
    ((leitura.metros != null && leitura.metros > 0) || (leitura.m2 != null && leitura.m2 > 0));
  const levarBom = bobina
    ? leitura.metros != null && leitura.metros > 0
      ? formatQtdePick(leitura.metros, 'm')
      : '—'
    : fmtLevar(v.qtde_retirar, v.unidade ?? m.unidade);
  return {
    key: `${m.id}-${v.lote_id ?? v.codigo ?? i}`,
    local: (v.endereco?.codigo ?? '').trim() || '—',
    volume: (v.codigo ?? '').trim() || '—',
    material: opKitNome(m),
    descricaoFiscal: descricaoFiscalRetiradaChao(m),
    dimensao: bobina ? formatVolumeDimensao(v) ?? '—' : '—',
    levar: situacao === 'perda' ? 'PERDA' : levarBom,
    m2:
      situacao === 'perda'
        ? '—'
        : bobina && leitura.m2 != null && leitura.m2 > 0
          ? fmtNumChao(leitura.m2)
          : '—',
    validade: v.data_validade ? formatDate(v.data_validade) : '—',
    situacao,
  };
}

/**
 * Volumes a pegar (FEFO) ou já baixados — uma linha por volume.
 * Já saiu: perda marcada como PERDA; substituto/bom como saiu. Sem segundo writer.
 */
export function linhasRetiradaChao(ordem: OrdemProducao): OpFichaChaoRetiradaLinha[] {
  const out: OpFichaChaoRetiradaLinha[] = [];
  for (const m of opKitLinhasOrdenadas(ordem.materiais ?? [])) {
    const estado = opKitEstado(m);
    const nome = opKitNome(m);
    const fiscal = descricaoFiscalRetiradaChao(m);
    const vols =
      estado === 'ja_saiu'
        ? (m.retirada?.volumes_baixados ?? [])
        : volumesParaEscolha(m).filter((v) => Number(v.qtde_retirar) > 0 || v.sugerido);

    if (vols.length === 0) {
      if (estado === 'sem_estoque') {
        out.push(linhaRetiradaVazia(`${m.id}-sem`, nome, fiscal, '—', 'Sem saldo'));
        continue;
      }
      const onde = opKitOnde(m);
      out.push(
        linhaRetiradaVazia(
          `${m.id}-saldo`,
          nome,
          fiscal,
          onde === '—' ? 'Saldo' : onde,
          formatNecessidadeOp(m, ordem),
        ),
      );
      continue;
    }

    // Bom/substituto primeiro; perda no fim (auditoria, sem misturar com caminhada).
    const ordenados = [...vols].sort((a, b) => Number(Boolean(a.avariado)) - Number(Boolean(b.avariado)));
    ordenados.forEach((v, i) => {
      const situacao: OpFichaChaoRetiradaSituacao =
        estado === 'ja_saiu' ? (v.avariado ? 'perda' : 'saiu') : 'levar';
      out.push(linhaRetiradaVolume(m, v, i, ordem, situacao));
    });
  }
  return out;
}

export function opFichaChaoMeta(): {
  titulo: string;
  docLabel: string;
  secaoImpressao: string;
  hintImpressao: string;
  secaoAcabamento: string;
  secaoRetirada: string;
  hintRetirada: string;
  captionConfImpressao: string;
  hintConfImpressao: string;
  captionConfRebob: string;
  hintConfRebob: string;
  toolbarHint: string;
} {
  return {
    titulo: 'Ficha da OP',
    docLabel: 'Impressão · rebobinação · retirada · A4 paisagem',
    secaoImpressao: 'Impressão · máquina',
    hintImpressao:
      'Largura do papel = largura × colunas de produção · 1 linha por modelo · metragem e M² rateados · totais da faixa',
    secaoAcabamento: 'Acabamento · rebobinação',
    secaoRetirada: 'Retirada · prateleira',
    hintRetirada:
      'Bobina: Levar = metro linear. Marque Levado. Confirme a saída em A buscar. PERDA = volume estragado (não levar).',
    captionConfImpressao: 'Impressão · consumo, perda e volta por volume',
    hintConfImpressao:
      '1 linha por bobina · Cons. m = metros da pista do papel · previsto do plano após a saída · real à mão',
    captionConfRebob: 'Rebobinação · etiquetas e rolos por modelo',
    hintConfRebob:
      '1 linha por modelo · rolos previstos = contagem física · real à mão',
    toolbarHint: 'Máquina e prateleira · A4 paisagem · sem preço',
  };
}

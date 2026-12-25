/**
 * Conferência manuscrita da Ficha da OP.
 * Impressão: 1 linha por volume de bobina. Rebobinação: 1 linha por modelo.
 * Previsto impresso; real à mão. Sem campo no motor. Sem recalcular o plano.
 */
import type {
  OpRetiradaVolume,
  OrdemProducao,
  OrdemProducaoMaterial,
  Pedido,
  PedidoItem,
} from './api';
import { formatDecimalBr } from './format';
import { estimarRolos, formatRolosEstimados } from './modelosComposicaoQuantidades';
import { descricaoFromPedidoSpec } from './orcamentoPropostaItens';
import { etiquetasPorModeloDoItem } from './pedidoFichaContrato';
import {
  formatQtdePick,
  formatVolumeDimensao,
  larguraMmParaMetro,
  leituraBobinaDaQtde,
  modoRetirada,
  volumesParaEscolha,
} from './producaoPick';
import { specOperacional } from './producaoFicha';
import { opKitEstado, opKitNome, parseQtdeDigitada } from './producaoUi';

export type OpFichaChaoConfSituacao = 'levar' | 'saiu' | 'perda';

/** Conferência de Impressão — 1 linha por volume de bobina. Real em branco. */
export type OpFichaChaoConfImpressaoLinha = {
  key: string;
  volume: string;
  material: string;
  dimensao: string;
  saiu: string;
  consumoPrev: string;
  voltaPrev: string;
  situacao: OpFichaChaoConfSituacao;
  saiuM: number | null;
  consumoPrevM: number | null;
};

/** Conferência de Rebobinação — 1 linha por modelo. Real em branco. */
export type OpFichaChaoConfRebobLinha = {
  key: string;
  modelo: string;
  etiqPrev: string;
  etiqPorRoloPrev: string;
  rolosPrev: string;
  /** Resto físico (`2×1.000 + 1×500`); vazio quando fecha o rolo. */
  rolosPrevHint: string;
  etiqPrevN: number | null;
  rolosPrevN: number | null;
};

type PlanoPartidaChao = NonNullable<OrdemProducaoMaterial['partida_prevista']>[number];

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

function metrosPositivos(n: number | null | undefined): number | null {
  if (n == null || !Number.isFinite(n) || n < 0) return null;
  return n;
}

function fmtMetrosConf(n: number | null): string {
  if (n == null || !Number.isFinite(n) || n < 0) return '—';
  return formatQtdePick(n, 'm');
}

function fmtMetrosPlano(raw: string | null | undefined): { texto: string; metros: number | null } {
  if (raw == null || String(raw).trim() === '') return { texto: '—', metros: null };
  const n = parseQtdeDigitada(raw);
  if (!Number.isFinite(n) || n < 0) return { texto: '—', metros: null };
  return { texto: formatQtdePick(n, 'm'), metros: n };
}

function dimConf(
  larguraMm: string | number | null | undefined,
  comprimentoM: string | number | null | undefined,
): string {
  const L = parseQtdeDigitada(larguraMm);
  const C = parseQtdeDigitada(comprimentoM);
  const largura = L > 0 ? `${formatDecimalBr(L, 0)} mm` : null;
  const comp = C > 0 ? `${formatDecimalBr(C, 0)} m` : null;
  if (largura && comp) return `${largura} × ${comp}`;
  return largura || comp || '—';
}

function corposVoltaDoPlano(plano: PlanoPartidaChao): Array<{
  tipo: string;
  largura_mm: string;
  comprimento_m: string;
  qtde: string;
}> {
  if (plano.bobinas?.length) {
    return plano.bobinas.map((b) => ({
      tipo: String(b.tipo ?? 'sobra'),
      largura_mm: String(b.largura_mm ?? ''),
      comprimento_m: String(b.comprimento_m ?? ''),
      qtde: String(b.qtde ?? ''),
    }));
  }
  const out: Array<{ tipo: string; largura_mm: string; comprimento_m: string; qtde: string }> = [];
  if (plano.refile) {
    out.push({
      tipo: 'refile',
      largura_mm: String(plano.refile.largura_mm ?? ''),
      comprimento_m: String(plano.refile.comprimento_m ?? ''),
      qtde: String(plano.refile.qtde ?? ''),
    });
  }
  if (plano.sobra) {
    out.push({
      tipo: 'sobra',
      largura_mm: String(plano.sobra.largura_mm ?? ''),
      comprimento_m: String(plano.sobra.comprimento_m ?? ''),
      qtde: String(plano.sobra.qtde ?? ''),
    });
  }
  return out;
}

/** Volta prevista = corpos do plano (refile / sobra). Sem metro único na partida. */
export function textoVoltaPrevistaChao(plano: PlanoPartidaChao | null | undefined): string {
  if (!plano) return '—';
  const corpos = corposVoltaDoPlano(plano).filter((c) => parseQtdeDigitada(c.qtde) > 0);
  if (corpos.length === 0) return '—';
  return corpos
    .map((c) => {
      const rotulo = c.tipo === 'refile' ? 'Refile' : 'Sobra';
      return `${rotulo} ${dimConf(c.largura_mm, c.comprimento_m)}`;
    })
    .join(' · ');
}

function planoDoVolume(
  m: OrdemProducaoMaterial,
  loteId: number | null | undefined,
): PlanoPartidaChao | null {
  if (loteId == null || loteId <= 0) return null;
  const planos = m.partida_prevista ?? [];
  return planos.find((p) => Number(p.lote_pai_id) === Number(loteId)) ?? null;
}

function volumesConferenciaBobina(m: OrdemProducaoMaterial): OpRetiradaVolume[] {
  const estado = opKitEstado(m);
  if (estado === 'ja_saiu') return m.retirada?.volumes_baixados ?? [];
  return volumesParaEscolha(m).filter((v) => Number(v.qtde_retirar) > 0 || v.sugerido);
}

function ehBobinaComMetro(
  m: OrdemProducaoMaterial,
  v: OpRetiradaVolume,
  ordem: OrdemProducao,
): boolean {
  if (modoRetirada(m) !== 'volume') return false;
  const leitura = leituraBobinaDaQtde(v, v.qtde_retirar, larguraMmParaMetro(m, ordem));
  return (leitura.metros != null && leitura.metros > 0) || (leitura.m2 != null && leitura.m2 > 0);
}

/**
 * Conferência de Impressão: volumes de bobina na ordem do kit / da saída.
 * Cons. prev. = `C_u_previsto` do plano. Sem plano (antes da saída) = «—».
 * Não lê `C_u_real` nem recalcula a alocação de N bobinas.
 */
export function linhasConferenciaImpressaoChao(
  ordem: OrdemProducao,
): OpFichaChaoConfImpressaoLinha[] {
  const out: OpFichaChaoConfImpressaoLinha[] = [];
  for (const m of ordem.materiais ?? []) {
    const estado = opKitEstado(m);
    const vols = volumesConferenciaBobina(m);
    vols.forEach((v, i) => {
      if (!ehBobinaComMetro(m, v, ordem)) return;
      const leitura = leituraBobinaDaQtde(v, v.qtde_retirar, larguraMmParaMetro(m, ordem));
      const saiuM = metrosPositivos(leitura.metros);
      const perda = estado === 'ja_saiu' && Boolean(v.avariado);
      const plano = perda ? null : planoDoVolume(m, v.lote_id);
      const consumo = perda ? { texto: '—', metros: null } : fmtMetrosPlano(plano?.C_u_previsto);
      out.push({
        key: `conf-imp-${m.id}-${v.lote_id ?? v.codigo ?? i}`,
        volume: (v.codigo ?? '').trim() || '—',
        material: opKitNome(m),
        dimensao: formatVolumeDimensao(v) ?? '—',
        saiu: perda ? 'PERDA' : fmtMetrosConf(saiuM),
        consumoPrev: consumo.texto,
        voltaPrev: perda ? '—' : textoVoltaPrevistaChao(plano),
        situacao: perda ? 'perda' : estado === 'ja_saiu' ? 'saiu' : 'levar',
        saiuM: perda ? null : saiuM,
        consumoPrevM: consumo.metros,
      });
    });
  }
  return out;
}

export function totaisConferenciaImpressaoChao(linhas: OpFichaChaoConfImpressaoLinha[]): {
  saiu: string;
  consumoPrev: string;
} {
  const saiu = somaPositiva(linhas.map((ln) => ln.saiuM));
  let consumo = 0;
  let algumConsumo = false;
  for (const ln of linhas) {
    if (ln.consumoPrevM == null || !Number.isFinite(ln.consumoPrevM) || ln.consumoPrevM < 0) continue;
    consumo += ln.consumoPrevM;
    algumConsumo = true;
  }
  return {
    saiu: fmtMetrosConf(saiu),
    consumoPrev: algumConsumo ? fmtMetrosConf(consumo) : '—',
  };
}

function etiqPorRoloDaOp(
  pedido: Pedido | null | undefined,
  item: PedidoItem | null | undefined,
): number | null {
  if (!pedido || !item) return null;
  const spec = specOperacional(pedido, item);
  const desc = descricaoFromPedidoSpec(spec);
  const n = Number(desc.etiq_por_rolo ?? spec.etiq_por_rolo);
  return Number.isFinite(n) && n > 0 ? n : null;
}

function modelosConferenciaRebob(
  ordem: OrdemProducao,
  pedido: Pedido | null | undefined,
  item: PedidoItem | null | undefined,
): Array<{ key: string; modelo: string; etiquetas: number }> {
  const fecho = ordem.fecho_modelos ?? [];
  if (fecho.length > 0) {
    return fecho.map((ln) => ({
      key: `conf-reb-${ln.ordem}-${ln.nome}`,
      modelo: (ln.nome ?? '').trim() || '—',
      etiquetas: Math.max(0, Math.floor(parseQtdeDigitada(ln.qtde_planejada)) || 0),
    }));
  }
  if (pedido && item) {
    return etiquetasPorModeloDoItem(pedido, item).map((a, i) => ({
      key: `conf-reb-${i + 1}-${a.nome}`,
      modelo: (a.nome ?? '').trim() || '—',
      etiquetas: Math.max(0, Math.floor(a.etiquetas) || 0),
    }));
  }
  const qtde = Math.max(0, Math.floor(parseQtdeDigitada(ordem.qtde_planejada)) || 0);
  const nome = (ordem.pedido_item?.descricao ?? '').trim() || 'Item';
  return [{ key: 'conf-reb-item', modelo: nome, etiquetas: qtde }];
}

/**
 * Conferência de Rebobinação: 1 linha por modelo.
 * Etiq. prev. = fecho_modelos. Rolos prev. = contagem física (`estimarRolos`).
 */
export function linhasConferenciaRebobChao(
  ordem: OrdemProducao,
  pedido: Pedido | null | undefined,
  item: PedidoItem | null | undefined,
): OpFichaChaoConfRebobLinha[] {
  const etiqPorRolo = etiqPorRoloDaOp(pedido, item);
  return modelosConferenciaRebob(ordem, pedido, item).map((ln) => {
    const est = etiqPorRolo != null ? estimarRolos(ln.etiquetas, etiqPorRolo) : null;
    const parcial = Boolean(est && est.resto > 0);
    return {
      key: ln.key,
      modelo: ln.modelo,
      etiqPrev: ln.etiquetas > 0 ? formatDecimalBr(ln.etiquetas, 0) : '—',
      etiqPorRoloPrev: etiqPorRolo != null ? formatDecimalBr(etiqPorRolo, 0) : '—',
      rolosPrev: est && est.bobinas > 0 ? formatDecimalBr(est.bobinas, 0) : '—',
      rolosPrevHint: parcial && est ? formatRolosEstimados(est) : '',
      etiqPrevN: ln.etiquetas > 0 ? ln.etiquetas : null,
      rolosPrevN: est && est.bobinas > 0 ? est.bobinas : null,
    };
  });
}

export function totaisConferenciaRebobChao(linhas: OpFichaChaoConfRebobLinha[]): {
  etiqPrev: string;
  rolosPrev: string;
} {
  const etiq = somaPositiva(linhas.map((ln) => ln.etiqPrevN));
  const rolos = somaPositiva(linhas.map((ln) => ln.rolosPrevN));
  return {
    etiqPrev: etiq != null ? formatDecimalBr(etiq, 0) : '—',
    rolosPrev: rolos != null ? formatDecimalBr(rolos, 0) : '—',
  };
}

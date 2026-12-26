import type {
  DocumentoFiscalSaida,
  Faturamento,
  PaEmbalagemImprimivel,
  PaEmbalagemResumo,
  Titulo,
} from './api';

const COB_MORTA = new Set(['CANCELADA', 'ESTORNADA', 'FALHA']);

/** Superfície do FAT (não é carteira). Caminho antigo /financeiro/faturamentos redireciona. */
export function hrefFaturamentos(): string {
  return '/faturamentos';
}

export function hrefFaturamento(id: number | string): string {
  return `/faturamentos/${id}`;
}

export function hrefFichaCobranca(faturamentoId: number, tituloId: number): string {
  return `${hrefFaturamento(faturamentoId)}/cobranca/${tituloId}/ficha`;
}

export function hrefFichaNfe(faturamentoId: number, documentoId: number): string {
  return `${hrefFaturamento(faturamentoId)}/nf/${documentoId}/ficha`;
}

/** API path — download do nfeProc (não é rota de tela). */
export function apiPathXmlNfe(faturamentoId: number, documentoId: number): string {
  return `/faturamentos/${faturamentoId}/documentos/${documentoId}/xml`;
}

export function nomeArquivoXmlNfe(doc: {
  codigo: string;
  chave?: string | null;
}): string {
  const chave = (doc.chave ?? '').replace(/\D/g, '');
  if (chave.length === 44) {
    return `NFe-${chave}.xml`;
  }
  return `NFe-${doc.codigo}.xml`;
}

export function hrefEtiquetasEmbalagem(embalagemId: number): string {
  return `/pa-embalagens/${embalagemId}/etiquetas`;
}

/** Lote BOB/CX do PED no kit de saída (1 CTA → todas as faces). */
export function hrefEtiquetasEmbalagemPedido(pedidoId: number): string {
  return `/pedidos/${pedidoId}/embalagem/etiquetas`;
}

export function etiquetasEnvioImprimiveis(
  kit: { imprimivel?: boolean } | null | undefined,
): boolean {
  return Boolean(kit?.imprimivel);
}

function embalagemIdValido(id: unknown): id is number {
  return typeof id === 'number' && Number.isFinite(id) && id > 0;
}

/**
 * Embalagens com id para BOB/CX no kit de saída.
 * Preferência: `embalagens[]` do resumo; fallback ao `id` flat (1 embalagem).
 */
export function embalagensImprimiveis(
  emb: PaEmbalagemResumo | null | undefined,
): PaEmbalagemImprimivel[] {
  if (!emb) {
    return [];
  }
  const lista = emb.embalagens ?? [];
  if (lista.length > 0) {
    return lista.filter((e) => embalagemIdValido(e.id));
  }
  if (embalagemIdValido(emb.id) && emb.codigo) {
    return [{ id: emb.id, codigo: emb.codigo, resumo: emb.resumo }];
  }
  return [];
}

export function cobrancaVigente(titulo: Titulo): NonNullable<Titulo['cobrancas']>[number] | null {
  const rows = (titulo.cobrancas ?? []).filter((c) => !COB_MORTA.has(c.status));
  const comInstrumento = rows.find((c) => Boolean(c.pix_copia_cola || c.linha_digitavel));
  return comInstrumento ?? rows[0] ?? null;
}

export function tituloPreferidoFicha(titulos: Titulo[] | undefined): Titulo | null {
  const list = titulos ?? [];
  if (list.length === 0) return null;
  return (
    list.find((t) => t.status === 'ABERTO' || t.status === 'PARCIAL') ??
    list[0] ??
    null
  );
}

export function saldoAberto(titulo: Titulo): boolean {
  const n = Number.parseFloat(titulo.saldo ?? '0');
  return Number.isFinite(n) && n > 0;
}

export function nfeReferencia(fat: Faturamento): { chave: string | null; numero: string | null } | null {
  const docs = fat.documentos_fiscais ?? [];
  const oficial = docs.find((d: DocumentoFiscalSaida) => d.previa?.oficial === true && d.tipo === 'NFE');
  const doc = oficial ?? docs.find((d) => d.tipo === 'NFE');
  if (!doc) return null;
  const chave = doc.chave ?? null;
  const numero = doc.numero != null ? String(doc.numero) : null;
  if (!chave && !numero) return null;
  return { chave, numero };
}

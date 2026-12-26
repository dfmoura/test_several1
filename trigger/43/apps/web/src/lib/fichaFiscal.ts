/** Rótulos da ficha fiscal — posição atual do setup; códigos SEFAZ vêm da API. */

export type FichaFiscalEmissaoLinha = {
  finalidade: string;
  familia: string;
  destino: 'mesma_uf' | 'outra_uf' | string;
  uf_destino: string;
  fonte: 'perfil' | 'defaults' | string;
  operacao_codigo: string | null;
  nat_op: string;
  cfop: string;
  csosn: string | null;
  cst_icms: string | null;
  p_icms: string;
  cst_pis: string;
  p_pis: string;
  cst_cofins: string;
  p_cofins: string;
  cst_ipi: string | null;
  c_enq: string | null;
  p_ipi: string;
  base_legal_icms: string | null;
};

export function finalidadeFiscalLabel(finalidade: string | null | undefined): string {
  if (finalidade === 'VENDA_PA') return 'Venda de produção';
  if (finalidade === 'VENDA_REV') return 'Venda de revenda';
  if (finalidade === 'VENDA_MISTA') return 'Venda mista';
  if (finalidade === 'REMESSA_CONSERTO') return 'Remessa para conserto';
  return finalidade?.trim() || '—';
}

export function destinoFiscalLabel(destino: string, ufDestino: string): string {
  if (destino === 'mesma_uf') return `Mesma UF (${ufDestino})`;
  if (destino === 'outra_uf') return `Outra UF (ex.: ${ufDestino})`;
  return ufDestino || '—';
}

export function icmsFiscalLabel(linha: {
  csosn?: string | null;
  cst_icms?: string | null;
  p_icms?: string | null;
}): string {
  if (linha.csosn) return `CSOSN ${linha.csosn}`;
  if (linha.cst_icms) {
    const aliq = linha.p_icms != null && String(linha.p_icms).trim() !== '' ? ` · ${linha.p_icms}%` : '';
    return `CST ${linha.cst_icms}${aliq}`;
  }
  return '—';
}

export function regimeFiscalLabel(regime: string | null | undefined): string {
  const map: Record<string, string> = {
    SIMPLES_NACIONAL: 'Simples Nacional',
    LUCRO_PRESUMIDO: 'Lucro Presumido',
    LUCRO_REAL: 'Lucro Real',
    MEI: 'MEI',
    PRESUMIDO: 'Lucro Presumido',
    REAL: 'Lucro Real',
  };
  return regime ? (map[regime] ?? regime) : '—';
}

export function fonteEmissaoLabel(fonte: string, usaFallback: boolean): string {
  if (fonte === 'perfil') return 'Perfil da operação';
  if (fonte === 'defaults' && usaFallback) return 'Fallback — emissão CRT 3 bloqueada';
  if (fonte === 'defaults') return 'Defaults de Simples';
  if (fonte === 'pendente') return 'Perfil da remessa pendente — o ERP não inventa imposto';
  return fonte || '—';
}

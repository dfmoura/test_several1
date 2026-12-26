/** Presets de UX do perfil fiscal → payload do POST /perfis-fiscais/regime-normal. */

export type IcmsModo = 'tributado' | 'beneficio' | 'indefinido';
export type PisCofinsModo = 'cumulativo' | 'nao_cumulativo' | 'indefinido';
export type IpiModo = 'nao_tributado' | 'tributado' | 'indefinido';

export type PerfilFiscalRegimePayload = {
  finalidade: string;
  cst_icms: string;
  p_icms: string;
  cst_pis: string;
  p_pis: string;
  cst_cofins: string;
  p_cofins: string;
  cst_ipi: string;
  c_enq: string;
  p_ipi: string;
  base_legal_icms: string;
  cfop_interno: string;
  cfop_interestadual: string;
  nat_op: string;
};

export type PerfilFiscalOperacaoOpcao = {
  id: number;
  codigo: string;
  finalidade: string;
  nat_op: string;
  cfop_interno: string;
  cfop_interestadual: string;
};

export const PIS_COFINS_PRESETS: Record<
  Exclude<PisCofinsModo, 'indefinido'>,
  { label: string; cst_pis: string; p_pis: string; cst_cofins: string; p_cofins: string }
> = {
  cumulativo: {
    label: 'Cumulativo (0,65% / 3%)',
    cst_pis: '01',
    p_pis: '0.65',
    cst_cofins: '01',
    p_cofins: '3',
  },
  nao_cumulativo: {
    label: 'Não cumulativo (1,65% / 7,6%)',
    cst_pis: '01',
    p_pis: '1.65',
    cst_cofins: '01',
    p_cofins: '7.6',
  },
};

/** Sugestão de UX a partir do regime da EMP — contador pode alterar. */
export function sugerirPisCofinsModo(regime?: string | null): PisCofinsModo {
  const r = (regime ?? '').toUpperCase();
  if (r === 'LUCRO_REAL') return 'nao_cumulativo';
  return 'cumulativo';
}

export function defaultPerfilFiscalPayload(
  op?: Pick<PerfilFiscalOperacaoOpcao, 'cfop_interno' | 'cfop_interestadual' | 'nat_op'> | null,
  regime?: string | null,
): PerfilFiscalRegimePayload {
  return {
    finalidade: 'VENDA_PA',
    cst_icms: '00',
    p_icms: '',
    ...applyPisCofinsModo(sugerirPisCofinsModo(regime)),
    ...applyIpiModo('nao_tributado', '', '0'),
    base_legal_icms: '',
    cfop_interno: op?.cfop_interno ?? '5101',
    cfop_interestadual: op?.cfop_interestadual ?? '6101',
    nat_op: op?.nat_op ?? 'VENDA DE PRODUCAO DO ESTABELECIMENTO',
  };
}

export function applyPisCofinsModo(
  modo: PisCofinsModo,
): Pick<PerfilFiscalRegimePayload, 'cst_pis' | 'p_pis' | 'cst_cofins' | 'p_cofins'> {
  if (modo === 'indefinido') {
    return { cst_pis: '', p_pis: '', cst_cofins: '', p_cofins: '' };
  }
  const p = PIS_COFINS_PRESETS[modo];
  return {
    cst_pis: p.cst_pis,
    p_pis: p.p_pis,
    cst_cofins: p.cst_cofins,
    p_cofins: p.p_cofins,
  };
}

export function applyIpiModo(
  modo: IpiModo,
  cEnq: string,
  pIpi: string,
): Pick<PerfilFiscalRegimePayload, 'cst_ipi' | 'p_ipi' | 'c_enq'> {
  if (modo === 'indefinido') {
    return { cst_ipi: '', p_ipi: '', c_enq: '' };
  }
  if (modo === 'nao_tributado') {
    return { cst_ipi: '53', p_ipi: '0', c_enq: cEnq };
  }
  return { cst_ipi: '50', p_ipi: pIpi, c_enq: cEnq };
}

export function applyIcmsModo(
  modo: IcmsModo,
  pIcms: string,
  cstBeneficio: string,
  baseLegal: string,
): Pick<PerfilFiscalRegimePayload, 'cst_icms' | 'p_icms' | 'base_legal_icms'> {
  if (modo === 'indefinido') {
    return { cst_icms: '', p_icms: '', base_legal_icms: '' };
  }
  if (modo === 'tributado') {
    return { cst_icms: '00', p_icms: pIcms, base_legal_icms: '' };
  }
  return {
    cst_icms: cstIcmsBeneficio(cstBeneficio),
    p_icms: pIcms || '0',
    base_legal_icms: baseLegal,
  };
}

export function cstIcmsBeneficio(cst: string): string {
  const d = cst.replace(/\D/g, '');
  const last2 = d.length >= 2 ? d.slice(-2) : d;
  if (last2 === '40' || last2 === '41' || last2 === '50') return last2;
  return '40';
}

export function inferPisCofinsModo(
  pPis: string,
  pCofins: string,
  cstPis = '',
  finalidade = '',
): PisCofinsModo {
  if (finalidade === 'REMESSA_CONSERTO' && cstPis.replace(/\D/g, '').length !== 2) {
    return 'indefinido';
  }
  const pis = pPis.replace(',', '.');
  const cof = pCofins.replace(',', '.');
  if (pis === '1.65' || cof === '7.6' || cof === '7.60') return 'nao_cumulativo';
  return 'cumulativo';
}

export function inferIpiModo(cstIpi: string, finalidade = ''): IpiModo {
  const d = cstIpi.replace(/\D/g, '');
  if (finalidade === 'REMESSA_CONSERTO' && d.length !== 2) return 'indefinido';
  if (d === '50' || d === '00' || d === '49' || d === '99') return 'tributado';
  return 'nao_tributado';
}

export function inferIcmsModo(cstIcms: string, finalidade = ''): IcmsModo {
  const d = cstIcms.replace(/\D/g, '');
  if (finalidade === 'REMESSA_CONSERTO' && d.length < 2) return 'indefinido';
  const last2 = d.length >= 2 ? d.slice(-2) : d;
  if (last2 === '40' || last2 === '41' || last2 === '50') return 'beneficio';
  return 'tributado';
}

export function impostosRemessaEmBranco(): Pick<
  PerfilFiscalRegimePayload,
  | 'cst_icms'
  | 'p_icms'
  | 'base_legal_icms'
  | 'cst_pis'
  | 'p_pis'
  | 'cst_cofins'
  | 'p_cofins'
  | 'cst_ipi'
  | 'c_enq'
  | 'p_ipi'
> {
  return {
    cst_icms: '',
    p_icms: '',
    base_legal_icms: '',
    cst_pis: '',
    p_pis: '',
    cst_cofins: '',
    p_cofins: '',
    cst_ipi: '',
    c_enq: '',
    p_ipi: '',
  };
}

export function resumoPerfilFiscal(p: PerfilFiscalRegimePayload): string[] {
  const lines: string[] = [];
  lines.push(`ICMS CST ${p.cst_icms || '—'} · alíquota ${p.p_icms || '0'}%`);
  if (p.base_legal_icms.trim()) {
    lines.push(`Base legal ICMS: ${p.base_legal_icms.trim()}`);
  }
  lines.push(
    `PIS CST ${p.cst_pis} · ${p.p_pis || '0'}% · COFINS CST ${p.cst_cofins} · ${p.p_cofins || '0'}%`,
  );
  if (p.finalidade === 'VENDA_PA' || p.finalidade === 'REMESSA_CONSERTO' || p.cst_ipi || p.c_enq) {
    lines.push(
      `IPI CST ${p.cst_ipi || '—'} · cEnq ${p.c_enq || '—'} · alíquota ${p.p_ipi || '0'}%`,
    );
  }
  lines.push(`CFOP ${p.cfop_interno}/${p.cfop_interestadual} · ${p.nat_op}`);
  return lines;
}

/** Espelha as regras mínimas do PerfilFiscalService (UX antes do POST). */
export function validarPerfilFiscalAssistente(p: PerfilFiscalRegimePayload): string | null {
  const cst = p.cst_icms.replace(/\D/g, '');
  if (cst.length < 2 || cst.length > 3) {
    return p.finalidade === 'REMESSA_CONSERTO'
      ? 'Informe o CST ICMS da remessa conforme o parecer do contador. O ERP não copia o CST da venda.'
      : 'Informe o CST ICMS (2 ou 3 dígitos).';
  }
  const cst2 = cst.slice(-2).padStart(2, '0');
  if (['00', '10', '20'].includes(cst2)) {
    const aliq = Number(String(p.p_icms).replace(',', '.'));
    if (!Number.isFinite(aliq) || aliq <= 0) {
      return 'Informe a alíquota ICMS para CST ' + cst2 + '.';
    }
  }
  if (['40', '41', '50'].includes(cst2) && !p.base_legal_icms.trim()) {
    return 'CST ' + cst2 + ' exige a base legal (dispositivo RICMS).';
  }
  if (p.finalidade === 'REMESSA_CONSERTO') {
    const cstPis = p.cst_pis.replace(/\D/g, '');
    const cstCofins = p.cst_cofins.replace(/\D/g, '');
    if (cstPis.length !== 2 || cstCofins.length !== 2) {
      return 'Informe o CST PIS/COFINS da remessa conforme o parecer do contador. O ERP não copia o da venda.';
    }
  }
  if (p.finalidade === 'VENDA_PA' || p.finalidade === 'REMESSA_CONSERTO') {
    const cstIpi = p.cst_ipi.replace(/\D/g, '');
    if (cstIpi.length !== 2) {
      return 'Informe o CST IPI (2 dígitos). Para saída sem IPI use 53.';
    }
    const cEnq = p.c_enq.replace(/\D/g, '');
    if (cEnq.length !== 3) {
      return 'Informe o cEnq IPI (3 dígitos). Use 999 (Outros) só se o contador confirmar.';
    }
  }
  return null;
}

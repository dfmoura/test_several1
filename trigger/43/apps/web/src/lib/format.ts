export function formatCnpj(value: string | null | undefined): string {
  const digits = (value ?? '').replace(/\D/g, '');
  if (digits.length !== 14) return value ?? '';
  return digits.replace(/^(\d{2})(\d{3})(\d{3})(\d{4})(\d{2})$/, '$1.$2.$3/$4-$5');
}

export function formatCpf(value: string | null | undefined): string {
  const digits = (value ?? '').replace(/\D/g, '');
  if (digits.length !== 11) return value ?? '';
  return digits.replace(/^(\d{3})(\d{3})(\d{3})(\d{2})$/, '$1.$2.$3-$4');
}

export function formatCnpjCpf(value: string | null | undefined): string {
  const digits = (value ?? '').replace(/\D/g, '');
  if (digits.length === 14) return formatCnpj(digits);
  if (digits.length === 11) return formatCpf(digits);
  return value ?? '';
}

export function formatCep(value: string | null | undefined): string {
  const digits = (value ?? '').replace(/\D/g, '');
  if (digits.length !== 8) return value ?? '';
  return digits.replace(/^(\d{5})(\d{3})$/, '$1-$2');
}

/** Máscara de digitação CEP (#####-###). Armazena só dígitos. */
export function formatCepInput(value: string | null | undefined): string {
  const digits = (value ?? '').replace(/\D/g, '').slice(0, 8);
  if (digits.length <= 5) return digits;
  return `${digits.slice(0, 5)}-${digits.slice(5)}`;
}

/** Formata CNAE 7 dígitos como 0000-0/00 */
export function formatCnae(value: string | number | null | undefined): string {
  const digits = String(value ?? '').replace(/\D/g, '');
  if (digits.length !== 7) return value != null && value !== '' ? String(value) : '';
  return `${digits.slice(0, 4)}-${digits.slice(4, 5)}/${digits.slice(5)}`;
}

/** DDDs Anatel. 10/80/90 não entram — preserva 0800/0300/0500/0900. */
const DDD_BR = new Set([
  '11', '12', '13', '14', '15', '16', '17', '18', '19',
  '21', '22', '24', '27', '28',
  '31', '32', '33', '34', '35', '37', '38',
  '41', '42', '43', '44', '45', '46', '47', '48', '49',
  '51', '53', '54', '55',
  '61', '62', '63', '64', '65', '66', '67', '68', '69',
  '71', '73', '74', '75', '77', '79',
  '81', '82', '83', '84', '85', '86', '87', '88', '89',
  '91', '92', '93', '94', '95', '96', '97', '98', '99',
]);

function isServicoNacional(digits: string): boolean {
  return /^(0800|0300|0500|0900)/.test(digits);
}

function isServicoParcial(digits: string): boolean {
  return digits === '0' || /^(08|080|03|030|05|050|09|090)$/.test(digits);
}

/**
 * Telefone BR canônico: só dígitos, DDD + assinante.
 * Tira 55 (E.164) e o 0 de tronco da Receita (01938013437 → 1938013437).
 * Espelha App\Support\TelefoneBr.
 */
export function canonicalPhoneBr(value: string | null | undefined): string {
  let digits = (value ?? '').replace(/\D/g, '');
  if (!digits) return '';

  if ((digits.length === 12 || digits.length === 13) && digits.startsWith('55')) {
    digits = digits.slice(2);
  }

  if (isServicoNacional(digits)) {
    return digits;
  }

  if ((digits.length === 11 || digits.length === 12) && digits.startsWith('0')) {
    const ddd = digits.slice(1, 3);
    if (DDD_BR.has(ddd)) {
      digits = digits.slice(1);
    }
  }

  return digits;
}

/** Dígitos da digitação: aceita 0800, tira tronco/E.164 e limita ao número local. */
export function phoneInputDigits(value: string | null | undefined): string {
  let digits = (value ?? '').replace(/\D/g, '');
  if (!digits) return '';

  if (isServicoNacional(digits) || isServicoParcial(digits)) {
    return digits.slice(0, 11);
  }

  if ((digits.length === 12 || digits.length === 13) && digits.startsWith('55')) {
    digits = digits.slice(2);
  }

  while (
    digits.startsWith('0') &&
    digits.length > 1 &&
    !isServicoNacional(digits) &&
    !isServicoParcial(digits)
  ) {
    digits = digits.slice(1);
  }

  if ((digits.length === 12 || digits.length === 13) && digits.startsWith('55')) {
    digits = digits.slice(2);
  }

  return digits.slice(0, 11);
}

export function formatPhone(value: string | null | undefined): string {
  const digits = canonicalPhoneBr(value);
  // ViaZap / wa.me devolvem E.164 (55 + DDD). Exibir como telefone BR local.
  if (isServicoNacional(digits)) {
    return digits;
  }
  if (digits.length === 10) {
    return digits.replace(/^(\d{2})(\d{4})(\d{4})$/, '($1) $2-$3');
  }
  if (digits.length === 11) {
    return digits.replace(/^(\d{2})(\d{5})(\d{4})$/, '($1) $2-$3');
  }
  return value ?? '';
}

/**
 * Máscara de digitação do telefone BR.
 * Até 10 dígitos: fixo (XX) XXXX-XXXX. No 11º: celular (XX) XXXXX-XXXX.
 * Armazena só dígitos canônicos.
 */
export function formatPhoneInput(value: string | null | undefined): string {
  const digits = phoneInputDigits(value);
  if (!digits) return '';
  if (isServicoNacional(digits) || isServicoParcial(digits)) {
    return digits;
  }
  if (digits.length <= 2) return `(${digits}`;
  if (digits.length <= 6) return `(${digits.slice(0, 2)}) ${digits.slice(2)}`;
  if (digits.length <= 10) {
    return `(${digits.slice(0, 2)}) ${digits.slice(2, 6)}-${digits.slice(6)}`;
  }
  return `(${digits.slice(0, 2)}) ${digits.slice(2, 7)}-${digits.slice(7)}`;
}

/** Máscara de digitação WhatsApp (celular 11 dígitos). Armazena só dígitos. */
export function formatWhatsAppInput(value: string | null | undefined): string {
  const digits = (value ?? '').replace(/\D/g, '').slice(0, 11);
  if (!digits) return '';
  if (digits.length <= 2) return `(${digits}`;
  if (digits.length <= 7) return `(${digits.slice(0, 2)}) ${digits.slice(2)}`;
  return `(${digits.slice(0, 2)}) ${digits.slice(2, 7)}-${digits.slice(7)}`;
}

/** Escalas oficiais — PADRAO_DECIMAL_CALCULOS §2 (DOC-13). */
export const DECIMAL_SCALE = {
  money: 2,
  unitPrice: 6,
  nfUnit: 10,
  qty: 4,
  percent: 4,
  factor: 10,
  dim: 2,
  gramatura: 2,
  weight: 3,
  thickness: 4,
  distance: 3,
} as const;

/**
 * Limita casas decimais (half-up via toFixed) para payload/API.
 * Vazio permanece vazio; não força zeros à direita além do arredondamento.
 */
export function clampDecimalScale(
  value: string | number | null | undefined,
  scale: number,
): string {
  if (value === null || value === undefined) return '';
  const raw = String(value).trim().replace(',', '.');
  if (raw === '') return '';
  if (!/^-?\d+(\.\d+)?$/.test(raw)) return raw;
  const dot = raw.indexOf('.');
  if (dot === -1 || raw.length - dot - 1 <= scale) {
    return raw;
  }
  const n = Number(raw);
  if (!Number.isFinite(n)) return raw;
  return n.toFixed(scale);
}

/**
 * Comprimento (m) a partir de área (m²) e largura (mm) — escala dimensional.
 */
export function comprimentoFromAreaLargura(
  qtdeM2: string | number,
  larguraMm: string | number,
): string {
  const q = Number(String(qtdeM2).replace(',', '.'));
  const l = Number(String(larguraMm).replace(',', '.'));
  if (!(q > 0) || !(l > 0)) return '';
  return clampDecimalScale(q / (l / 1000), DECIMAL_SCALE.dim);
}

export function larguraFromAreaComprimento(
  qtdeM2: string | number,
  comprimentoM: string | number,
): string {
  const q = Number(String(qtdeM2).replace(',', '.'));
  const c = Number(String(comprimentoM).replace(',', '.'));
  if (!(q > 0) || !(c > 0)) return '';
  return clampDecimalScale((q / c) * 1000, DECIMAL_SCALE.dim);
}

export function normUnidadeVolume(raw: string | null | undefined): string {
  return String(raw ?? '')
    .trim()
    .toUpperCase()
    .replace('M²', 'M2')
    .replace(/\s/g, '');
}

/**
 * Conferência do volume. M2: qtde é área e o metro sai da largura.
 * M: qtde é o metro do rolo. RL não inventa comprimento.
 */
export function sugerirComprimentoVolume(input: {
  qtde: string | number;
  larguraMm: string | number;
  comprimentoM?: string | number | null;
  unidadeInterna?: string | null;
}): string {
  const informado = String(input.comprimentoM ?? '').trim();
  if (informado) return informado;
  const un = normUnidadeVolume(input.unidadeInterna);
  if (un === 'M') {
    const q = String(input.qtde ?? '').trim();
    return q ? clampDecimalScale(q, DECIMAL_SCALE.dim) : '';
  }
  if (un === 'RL') return '';
  return comprimentoFromAreaLargura(input.qtde, input.larguraMm);
}

/**
 * Área parcial (m²) = quantidade × (largura_mm/1000) × comprimento_m.
 * Espelha NfeExactDimensoes::areaM2 × quantidade (pedido OC).
 */
export function areaM2FromFaixaOc(
  larguraMm: string | number,
  quantidade: string | number,
  comprimentoM: string | number,
): string {
  const l = Number(String(larguraMm).replace(',', '.'));
  const q = Number(String(quantidade).replace(',', '.'));
  const c = Number(String(comprimentoM).replace(',', '.'));
  if (!(l > 0) || !(q > 0) || !(c > 0)) return '';
  return clampDecimalScale(q * (l / 1000) * c, DECIMAL_SCALE.qty);
}

/**
 * Exibição BR a partir de string canônica (sem float).
 * Formatação é só apresentação (§9) — nunca regrava o valor exibido.
 */
export function formatDecimalBr(
  value: string | number | null | undefined,
  scale: number,
  options?: { stripTrailingZeros?: boolean },
): string {
  if (value === null || value === undefined || value === '') return '—';
  const raw = String(value).trim().replace(',', '.');
  if (!/^-?\d+(\.\d+)?$/.test(raw)) return '—';

  const neg = raw.startsWith('-');
  const abs = neg ? raw.slice(1) : raw;
  const [intRaw, fracRaw = ''] = abs.split('.');
  const intPart = intRaw.replace(/\B(?=(\d{3})+(?!\d))/g, '.');
  let frac = fracRaw.padEnd(scale, '0').slice(0, scale);
  if (options?.stripTrailingZeros) {
    frac = frac.replace(/0+$/, '');
  }
  const body = frac.length ? `${intPart},${frac}` : intPart;
  return neg ? `-${body}` : body;
}

/** Valor monetário final (2 casas) — totais, limite, impostos. */
export function formatCurrency(value: string | number | null | undefined): string {
  const formatted = formatDecimalBr(value, DECIMAL_SCALE.money);
  if (formatted === '—') return '—';
  return `R$ ${formatted}`;
}

/** Preço/custo unitário (6 casas) — §9.3 mostra casas completas. */
export function formatUnitPrice(value: string | number | null | undefined): string {
  const formatted = formatDecimalBr(value, DECIMAL_SCALE.unitPrice);
  if (formatted === '—') return '—';
  return `R$ ${formatted}`;
}

/** Quantidade estoque (4 casas). */
export function formatQty(value: string | number | null | undefined): string {
  return formatDecimalBr(value, DECIMAL_SCALE.qty);
}

/** Qtde em célula densa (ex. consolidado volumes) — sem zeros à direita. */
export function formatQtyCompact(value: string | number | null | undefined): string {
  return formatDecimalBr(value, DECIMAL_SCALE.qty, { stripTrailingZeros: true });
}

/** Fator de conversão (10 casas) — §9.3. */
export function formatFactor(value: string | number | null | undefined): string {
  return formatDecimalBr(value, DECIMAL_SCALE.factor);
}

/** Percentual / alíquota (4 casas). */
export function formatPercent(value: string | number | null | undefined): string {
  const formatted = formatDecimalBr(value, DECIMAL_SCALE.percent);
  if (formatted === '—') return '—';
  return `${formatted}%`;
}

/** step HTML alinhado à escala oficial. */
export function decimalStep(scale: number): string {
  if (scale <= 0) return '1';
  return `0.${'0'.repeat(scale - 1)}1`;
}

/** WGS84 — notação canônica com ponto (GIS). Vazio se faltar um dos eixos. */
export function formatLatLng(
  lat: string | number | null | undefined,
  lng: string | number | null | undefined,
): string {
  if (lat === null || lat === undefined || lat === '' || lng === null || lng === undefined || lng === '') {
    return '';
  }
  const a = String(lat).trim();
  const b = String(lng).trim();
  if (!/^-?\d+(\.\d+)?$/.test(a) || !/^-?\d+(\.\d+)?$/.test(b)) {
    return '';
  }
  const trim = (v: string) => v.replace(/(\.\d*?)0+$/, '$1').replace(/\.$/, '');
  return `${trim(a)}, ${trim(b)}`;
}

/** Distância de carro (1 casa na UI). Zero sem rota real não se exibe — não é 0,0 km. */
export function kmCarroEhZero(km: string | number | null | undefined): boolean {
  if (km == null || km === '') return false;
  const n = Number(String(km).trim().replace(',', '.'));
  return Number.isFinite(n) && n === 0;
}

export function formatKmCarro(
  km: string | number | null | undefined,
  fonte?: string | null,
): string {
  if (fonte === 'mesmo_ponto' || kmCarroEhZero(km)) {
    return '';
  }
  const formatted = formatDecimalBr(km, 1);
  if (formatted === '—' || /^0,0+$/.test(formatted)) return '';
  return `${formatted} km de carro (OpenStreetMap)`;
}

/** Km é EMP×destino. Vazio se o valor for de outra empresa. */
export function formatKmCarroDaEmpresa(
  km: string | number | null | undefined,
  fonte: string | null | undefined,
  distanciaEmpresaId: number | null | undefined,
  empresaAtualId: number | null | undefined,
): string {
  if (
    distanciaEmpresaId != null &&
    empresaAtualId != null &&
    Number(distanciaEmpresaId) !== Number(empresaAtualId)
  ) {
    return '';
  }
  return formatKmCarro(km, fonte);
}

/** Lista PAR: ok | falta (acionável) | bloqueado (sem endereço). */
export function parceiroPosicaoStatus(
  p: {
    latitude?: string | null;
    longitude?: string | null;
    distancia_km?: string | null;
    distancia_fonte?: string | null;
    distancia_empresa_id?: number | null;
    logradouro?: string | null;
    municipio?: string | null;
    uf?: string | null;
    cep?: string | null;
  },
  empresaAtualId: number | null | undefined,
): 'ok' | 'faltando' | 'bloqueado' {
  const temPonto = Boolean(p.latitude && p.longitude);
  const kmDaEmp =
    Boolean(p.distancia_km) &&
    !kmCarroEhZero(p.distancia_km) &&
    p.distancia_fonte !== 'mesmo_ponto' &&
    p.distancia_empresa_id != null &&
    empresaAtualId != null &&
    Number(p.distancia_empresa_id) === Number(empresaAtualId);

  if (temPonto && kmDaEmp) return 'ok';

  const temEndereco = Boolean(p.logradouro && p.municipio && p.uf);
  const cepOk = onlyDigits(p.cep ?? '').length === 8;
  if (!temEndereco && !cepOk && !temPonto) return 'bloqueado';

  return 'faltando';
}

/**
 * Data civil de hoje no fuso local (YYYY-MM-DD).
 * Não usar toISOString().slice — vira dia anterior à noite em fusos a oeste de UTC.
 */
export function hojeLocalYmd(now: Date = new Date()): string {
  const y = now.getFullYear();
  const m = String(now.getMonth() + 1).padStart(2, '0');
  const d = String(now.getDate()).padStart(2, '0');
  return `${y}-${m}-${d}`;
}

export function formatDate(value: string | null | undefined): string {
  if (!value) return '—';
  // Datas ISO só com dia evitam shift de fuso (new Date('YYYY-MM-DD') = UTC).
  if (/^\d{4}-\d{2}-\d{2}$/.test(value)) {
    const [y, m, d] = value.split('-');
    return `${d}/${m}/${y}`;
  }
  const date = new Date(value);
  if (Number.isNaN(date.getTime())) return value;
  return date.toLocaleDateString('pt-BR');
}

/** Hora DANFE (H:i:s) a partir de string pura ou ISO datetime. */
export function formatTime(value: string | null | undefined): string {
  if (!value) return '—';
  const v = value.trim();
  if (/^\d{2}:\d{2}:\d{2}$/.test(v)) return v;
  if (/^\d{2}:\d{2}$/.test(v)) return `${v}:00`;
  const date = new Date(v);
  if (Number.isNaN(date.getTime())) return v;
  return date.toLocaleTimeString('pt-BR', {
    hour: '2-digit',
    minute: '2-digit',
    second: '2-digit',
    hour12: false,
  });
}

export function formatDateTime(value: string | null | undefined): string {
  if (!value) return '—';
  const date = new Date(value);
  if (Number.isNaN(date.getTime())) return value;
  return date.toLocaleString('pt-BR', {
    day: '2-digit',
    month: '2-digit',
    year: 'numeric',
    hour: '2-digit',
    minute: '2-digit',
  });
}

export function onlyDigits(value: string): string {
  return value.replace(/\D/g, '');
}

export function papelLabel(key: string): string {
  const labels: Record<string, string> = {
    cliente: 'Cliente',
    fornecedor: 'Fornecedor',
    colaborador: 'Colaborador',
    transportadora: 'Transportadora',
    banco: 'Banco',
    entidade: 'Entidade',
    vendedor: 'Vendedor',
    contador: 'Contador',
  };
  return labels[key] ?? key;
}

export function familiaLabel(familia: string): string {
  const labels: Record<string, string> = {
    MP: 'Matéria-prima',
    EMB: 'Embalagem',
    REV: 'Revenda',
    PA: 'Produto acabado',
    SVC: 'Serviço',
    FAC: 'Ferramental',
  };
  return labels[familia] ?? familia;
}

export function naturezaGrupoLabel(natureza: string): string {
  const labels: Record<string, string> = {
    COMPRA: 'Compra / estoque',
    VENDA: 'Venda / faturamento',
    AMBOS: 'Compra e venda',
  };
  return labels[natureza] ?? natureza;
}

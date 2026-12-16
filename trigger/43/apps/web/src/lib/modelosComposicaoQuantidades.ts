/**
 * Rateio de etiquetas por arte (matriz × equal-split inteiro × etiq/rolo).
 * Sem deps de formulário — testável e espelhado em App\Support\ModelosComposicao.
 */

export type PctRow = { percentual: number };

export type RolosEstimados = {
  etiqPorRolo: number;
  cheios: number;
  resto: number;
  /** Bobinas físicas (CEILING) — espelho da embalagem PA. */
  bobinas: number;
};

/** % equal-split canônico (2 casas nos primeiros; último fecha 100). */
export function equalSplitPercentuais(nModelos: number): number[] {
  const count = Math.max(1, Math.floor(nModelos) || 1);
  const base = Math.floor(10000 / count) / 100;
  const out: number[] = [];
  let acc = 0;
  for (let i = 0; i < count; i++) {
    const pct = i === count - 1 ? Math.round((100 - acc) * 10000) / 10000 : base;
    acc += pct;
    out.push(pct);
  }
  return out;
}

/** Equal-split inteiro puro; resto no último modelo. */
function alocarEqualSplitQuantidadesPlain(faixaTotal: number, nModelos: number): number[] {
  const total = Math.max(0, Math.floor(faixaTotal) || 0);
  const n = Math.max(1, Math.floor(nModelos) || 1);
  if (n === 1) return [total];
  const base = Math.floor(total / n);
  const qs = Array.from({ length: n }, () => base);
  qs[n - 1] = total - base * (n - 1);
  return qs;
}

/**
 * Equal-split de etiquetas.
 * Com `etiqPorRolo` ≥ 1 e rolos cheios ≥ N artes: reparte rolos cheios
 * (ex.: 25.000 ÷ 3 ÷ 1.000 → 8.000 / 8.000 / 9.000) e o resto parcial no último.
 * Sem rolos suficientes por arte → equal-split puro (ex.: 100 ÷ 3).
 */
export function alocarEqualSplitQuantidades(
  faixaTotal: number,
  nModelos: number,
  etiqPorRolo?: number | null,
): number[] {
  const total = Math.max(0, Math.floor(faixaTotal) || 0);
  const n = Math.max(1, Math.floor(nModelos) || 1);
  if (n === 1) return [total];

  const e = Math.max(0, Math.floor(Number(etiqPorRolo) || 0));
  if (e >= 1 && total > 0) {
    const nFullRolls = Math.floor(total / e);
    const partial = total % e;
    if (nFullRolls >= n) {
      const rolls = alocarEqualSplitQuantidadesPlain(nFullRolls, n);
      const qs = rolls.map((r) => r * e);
      qs[n - 1] += partial;
      if (qs.every((q) => q > 0)) return qs;
    }
  }

  return alocarEqualSplitQuantidadesPlain(total, n);
}

/** Estimativa de bobinas (mesma lógica de embalagem: CEILING). */
export function estimarRolos(qtd: number, etiqPorRolo: number): RolosEstimados {
  const e = Math.max(1, Math.floor(etiqPorRolo) || 1);
  const q = Math.max(0, Math.floor(qtd) || 0);
  if (q === 0) return { etiqPorRolo: e, cheios: 0, resto: 0, bobinas: 0 };
  const cheios = Math.floor(q / e);
  const resto = q % e;
  return {
    etiqPorRolo: e,
    cheios,
    resto,
    bobinas: resto === 0 ? cheios : cheios + 1,
  };
}

/** Texto curto para UX (eco embalagem). */
export function formatRolosEstimados(est: RolosEstimados): string {
  if (est.bobinas <= 0) return '0 rolos';
  if (est.resto === 0) {
    return `${est.bobinas.toLocaleString('pt-BR')} rolo${est.bobinas === 1 ? '' : 's'}`;
  }
  const cheiosTxt =
    est.cheios > 0
      ? `${est.cheios.toLocaleString('pt-BR')}×${est.etiqPorRolo.toLocaleString('pt-BR')}`
      : null;
  const parcial = `1×${est.resto.toLocaleString('pt-BR')}`;
  return cheiosTxt ? `${cheiosTxt} + ${parcial}` : parcial;
}

/** Faixa com resto parcial em relação a etiq/rolo. */
export function faixaTemRoloParcial(qtd: number, etiqPorRolo: number): boolean {
  const e = Math.max(0, Math.floor(etiqPorRolo) || 0);
  const q = Math.max(0, Math.floor(qtd) || 0);
  return e >= 1 && q > 0 && q % e !== 0;
}

/** % iguais ao equal-split canônico → preferir inteiros (evita 9999/9999/10002). */
export function isEqualSplitPercentuais(rows: PctRow[]): boolean {
  const n = rows.length;
  if (n <= 1) return true;
  const expected = equalSplitPercentuais(n);
  return rows.every((r, i) => Math.abs((Number(r.percentual) || 0) - (expected[i] ?? 0)) < 0.011);
}

/** Fecha a linha da matriz: último modelo = restante da faixa. */
export function reconciliarMatrizFaixaRow(quantidades: number[], faixaTotal: number): number[] {
  const total = Math.max(0, Math.floor(faixaTotal) || 0);
  const n = quantidades.length;
  if (n === 0) return [];
  if (n === 1) return [total];
  const qs = quantidades.map((q) => Math.max(0, Math.floor(q) || 0));
  const sumEditaveis = qs.slice(0, n - 1).reduce((s, q) => s + q, 0);
  qs[n - 1] = Math.max(0, total - sumEditaveis);
  return qs;
}

/**
 * Aloca Q sem matriz: equal-split (com etiq/rolo) se % canônicos iguais;
 * senão floor(Q×pct/100) + resto no último (rateio desigual legado).
 */
export function alocarQuantidadesPorPercentual(
  quantidadeTotal: number,
  rows: PctRow[],
  etiqPorRolo?: number | null,
): number[] {
  const q = Math.max(0, Math.floor(quantidadeTotal) || 0);
  const n = rows.length;
  if (n === 0) return [];
  if (isEqualSplitPercentuais(rows)) {
    return alocarEqualSplitQuantidades(q, n, etiqPorRolo);
  }
  const out: number[] = [];
  let alocado = 0;
  for (let i = 0; i < n; i++) {
    let qi: number;
    if (i === n - 1) {
      qi = q - alocado;
    } else {
      qi = Math.floor((q * (Number(rows[i].percentual) || 0)) / 100 + 1e-9);
      alocado += qi;
    }
    out.push(Math.max(0, qi));
  }
  return out;
}

/**
 * Sincroniza matriz faixas×modelos.
 * Linha com N correto: reconcilia. N mudou / ausente: equal-split (opcional etiq/rolo).
 */
export function syncMatrizQuantidades(
  prev: number[][] | undefined,
  faixaQuantidades: number[],
  nModelos: number,
  etiqPorRolo?: number | null,
): number[][] {
  const n = Math.max(1, Math.floor(nModelos) || 1);
  return faixaQuantidades.map((fq, fi) => {
    const total = Math.max(0, Math.floor(fq) || 0);
    const prevRow = prev?.[fi];
    if (Array.isArray(prevRow) && prevRow.length === n) {
      return reconciliarMatrizFaixaRow(prevRow, total);
    }
    return alocarEqualSplitQuantidades(total, n, etiqPorRolo);
  });
}

/** Equal-split em todas as faixas. */
export function equalizarMatrizTodasFaixasQtds(
  faixaQuantidades: number[],
  nModelos: number,
  etiqPorRolo?: number | null,
): number[][] {
  return faixaQuantidades.map((fq) =>
    alocarEqualSplitQuantidades(Math.max(0, Math.floor(fq) || 0), nModelos, etiqPorRolo),
  );
}

/** Percentuais a partir das quantidades de uma faixa (Σ = 100). */
export function percentuaisFromQuantidadesFaixa(
  quantidades: number[],
  faixaTotal: number,
): number[] {
  const total = Math.max(0, Math.floor(faixaTotal) || 0);
  const n = quantidades.length;
  if (n === 0) return [];
  if (n === 1) return [100];
  const pcts: number[] = [];
  let acc = 0;
  for (let i = 0; i < n; i++) {
    if (i === n - 1) {
      pcts.push(Math.round((100 - acc) * 10000) / 10000);
    } else {
      const q = Math.max(0, Math.floor(quantidades[i]) || 0);
      const pct = total > 0 ? Math.round((q / total) * 10000) / 100 : 0;
      pcts.push(pct);
      acc += pct;
    }
  }
  return pcts;
}

/**
 * Espelho UX da prioridade ADR (Sobra → Refile → Produção).
 * Só para preview no diálogo; o motor PHP é a fonte da verdade.
 */

export type BaldesAreaM2 = { sobra: number; refile: number; producao: number };

export type ImpactoPerdaPartida = {
  take: BaldesAreaM2;
  resto: BaldesAreaM2;
  feriuProducao: boolean;
};

export function impactoPerdaPartida(
  baldes: BaldesAreaM2,
  perdaM2: number,
): ImpactoPerdaPartida {
  let q = Number.isFinite(perdaM2) ? Math.max(0, perdaM2) : 0;

  const takeSobra = Math.min(q, Math.max(0, baldes.sobra));
  q = Math.max(0, q - takeSobra);

  const takeRefile = Math.min(q, Math.max(0, baldes.refile));
  q = Math.max(0, q - takeRefile);

  const takeProd = Math.min(q, Math.max(0, baldes.producao));

  return {
    take: { sobra: takeSobra, refile: takeRefile, producao: takeProd },
    resto: {
      sobra: Math.max(0, baldes.sobra - takeSobra),
      refile: Math.max(0, baldes.refile - takeRefile),
      producao: Math.max(0, baldes.producao - takeProd),
    },
    feriuProducao: takeProd > 1e-6,
  };
}

/** Soma baldes do plano pendente do pai (1 bobina → 1 plano típico). */
export function baldesDoPlanoPartida(plano: {
  area_consumida?: string | null;
  sobra?: { qtde?: string | null; area_m2?: string | null } | null;
  refile?: { qtde?: string | null; area_m2?: string | null } | null;
}): BaldesAreaM2 {
  const num = (v: string | null | undefined) => {
    if (v == null || v === '') return 0;
    const n = Number(String(v).replace(',', '.'));
    return Number.isFinite(n) ? n : 0;
  };
  return {
    sobra: num(plano.sobra?.qtde ?? plano.sobra?.area_m2),
    refile: num(plano.refile?.qtde ?? plano.refile?.area_m2),
    producao: num(plano.area_consumida),
  };
}

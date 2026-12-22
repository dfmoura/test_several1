import type { OrdemProducaoMaterial } from './api';
import { formatDecimalBr } from './format';
import { parseQtdeDigitada } from './producaoUi';

/** Uma bobina física a devolver (refile ou sobra) a partir do plano. */
export type BobinaRetornoUi = {
  chave: string;
  lote_pai_id: number;
  tipo: 'refile' | 'sobra' | string;
  largura_mm: string;
  comprimento_m: string;
  area_m2: string;
  qtde: string;
  status: string;
  lote_id?: number | null;
};

/** Metro efetivo do plano: real confirmado, senão o previsto. */
export function metrosConsumoDoPlano(p: {
  C_u_real?: string | null;
  C_u_previsto?: string | null;
}): string {
  const real = (p.C_u_real ?? '').trim();
  if (real !== '') return real;
  return String(p.C_u_previsto ?? '');
}

/** Plano ainda no chão (Passa pendente ou bobina já consumida por inteiro). */
export function planosConsumoNoChao<T extends { status?: string }>(
  planos: T[] | null | undefined,
): T[] {
  return (planos ?? []).filter((p) => p.status === 'pendente' || p.status === 'consumido');
}

/** Chave estável pai+tipo — mesma no preview Passa e no plano oficial (locais do devolver). */
export function chaveLocalRetorno(lotePaiId: number, tipo: string): string {
  const t = tipo.trim().toLowerCase() === 'refile' ? 'refile' : 'sobra';
  return `${lotePaiId}-${t}`;
}

export function enderecoLocalRetorno(
  escolha: Record<string, string | number | undefined>,
  lotePaiId: number,
  tipo: string,
): number {
  const chave = chaveLocalRetorno(lotePaiId, tipo);
  return Number(escolha[chave] ?? 0);
}

/** Há plano oficial pendente (mesmo sem corpo a devolver — ex.: Passa toda virada perda). */
export function temPartidaPendente(m: OrdemProducaoMaterial): boolean {
  return (m.partida_prevista ?? []).some((p) => p.status === 'pendente');
}

/**
 * Passa efetiva a devolver quando o plano existe: Σ area_retorno (não Saiu−Precisa).
 * `null` = ainda sem plano → UI usa o KPI do balanço.
 */
export function passaRetornoDoPlanoM2(m: OrdemProducaoMaterial): number | null {
  const pend = (m.partida_prevista ?? []).filter((p) => p.status === 'pendente');
  if (pend.length === 0) return null;
  return pend.reduce((acc, p) => acc + parseQtdeDigitada(p.area_retorno), 0);
}

/**
 * Desdobra partida_prevista pendente em 1 linha por corpo (refile e/ou sobra).
 * Fonte canônica da grade «O que volta» — nunca agrega as duas em um único volume.
 */
export function bobinasRetornoPendentes(m: OrdemProducaoMaterial): BobinaRetornoUi[] {
  const out: BobinaRetornoUi[] = [];
  for (const p of m.partida_prevista ?? []) {
    if (p.status !== 'pendente') continue;
    const lista = p.bobinas?.length
      ? p.bobinas
      : [
          ...(p.refile
            ? [
                {
                  chave: chaveLocalRetorno(p.lote_pai_id, 'refile'),
                  lote_pai_id: p.lote_pai_id,
                  tipo: 'refile',
                  largura_mm: String(p.refile.largura_mm ?? ''),
                  comprimento_m: String(p.refile.comprimento_m ?? ''),
                  area_m2: String(p.refile.area_m2 ?? p.refile.qtde ?? ''),
                  qtde: String(p.refile.qtde ?? ''),
                  status: p.status,
                },
              ]
            : []),
          ...(p.sobra
            ? [
                {
                  chave: chaveLocalRetorno(p.lote_pai_id, 'sobra'),
                  lote_pai_id: p.lote_pai_id,
                  tipo: 'sobra',
                  largura_mm: String(p.sobra.largura_mm ?? ''),
                  comprimento_m: String(p.sobra.comprimento_m ?? ''),
                  area_m2: String(p.sobra.area_m2 ?? p.sobra.qtde ?? ''),
                  qtde: String(p.sobra.qtde ?? ''),
                  status: p.status,
                },
              ]
            : []),
        ];
    for (const b of lista) {
      if (parseQtdeDigitada(b.qtde) <= 0) continue;
      const tipado = b as BobinaRetornoUi;
      out.push({
        ...tipado,
        chave: chaveLocalRetorno(tipado.lote_pai_id, tipado.tipo),
      });
    }
  }
  return out;
}

export function rotuloBobinaRetorno(tipo: string): string {
  return tipo === 'refile' ? 'Refile' : 'Sobra (Passa)';
}

/** Volumes VOL: nascidos no devolver (status devolvido) — fonte do CTA Imprimir etiquetas. */
export function volumesGeradosDevolvidos(m: OrdemProducaoMaterial): Array<{
  lote_id: number;
  tipo: string;
  qtde: string;
  largura_mm?: string;
  comprimento_m?: string;
  endereco_id?: number | null;
}> {
  return (m.partida_prevista ?? [])
    .filter((p) => p.status === 'devolvido')
    .flatMap((p) => p.volumes_gerados ?? [])
    .filter((g) => Number(g.lote_id) > 0);
}

export function resumoVolumeGerado(g: {
  tipo?: string;
  largura_mm?: string;
  comprimento_m?: string;
}): string {
  const tipo = rotuloBobinaRetorno(String(g.tipo ?? 'sobra'));
  const L = g.largura_mm
    ? `${formatDecimalBr(g.largura_mm, 1, { stripTrailingZeros: true })} mm`
    : '';
  const C = g.comprimento_m
    ? `${formatDecimalBr(g.comprimento_m, 1, { stripTrailingZeros: true })} m`
    : '';
  return [tipo, L, C].filter(Boolean).join(' · ');
}

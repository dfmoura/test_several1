import assert from 'node:assert/strict';
import { describe, it } from 'node:test';
import {
  alocarEqualSplitQuantidades,
  alocarQuantidadesPorPercentual,
  equalizarMatrizTodasFaixasQtds,
  equalSplitPercentuais,
  estimarRolos,
  faixaTemRoloParcial,
  formatRolosEstimados,
  isEqualSplitPercentuais,
  percentuaisFromQuantidadesFaixa,
  syncMatrizQuantidades,
} from '../src/lib/modelosComposicaoQuantidades.ts';

describe('equal-split inteiro · composição de modelos', () => {
  it('30000 ÷ 3 → 10000×3 (não 9999/9999/10002)', () => {
    assert.deepEqual(alocarEqualSplitQuantidades(30000, 3), [10000, 10000, 10000]);
  });

  it('% canônicos iguais disparam equal-split inteiro', () => {
    const pcts = equalSplitPercentuais(3);
    assert.deepEqual(pcts, [33.33, 33.33, 33.34]);
    const rows = pcts.map((percentual) => ({ percentual }));
    assert.equal(isEqualSplitPercentuais(rows), true);
    assert.deepEqual(alocarQuantidadesPorPercentual(30000, rows), [10000, 10000, 10000]);
  });

  it('30/70 permanece floor(Q×pct) + resto', () => {
    const rows = [{ percentual: 30 }, { percentual: 70 }];
    assert.equal(isEqualSplitPercentuais(rows), false);
    assert.deepEqual(alocarQuantidadesPorPercentual(30000, rows), [9000, 21000]);
  });

  it('mudar N recria matriz com equal-split (não pad+resto)', () => {
    const matriz = syncMatrizQuantidades([[30000]], [30000], 3);
    assert.deepEqual(matriz, [[10000, 10000, 10000]]);
  });

  it('Igualar artes em todas as faixas', () => {
    assert.deepEqual(equalizarMatrizTodasFaixasQtds([30000, 9000], 3), [
      [10000, 10000, 10000],
      [3000, 3000, 3000],
    ]);
  });

  it('linha com N correto só reconcilia resto', () => {
    const matriz = syncMatrizQuantidades([[9000, 10000, 11000]], [30000], 3);
    assert.deepEqual(matriz, [[9000, 10000, 11000]]);
  });

  it('eco % após equalize + intent igual → inteiros (sem regressão 9999)', () => {
    const qs = alocarEqualSplitQuantidades(30000, 3);
    const pcts = percentuaisFromQuantidadesFaixa(qs, 30000);
    assert.deepEqual(pcts, [33.33, 33.33, 33.34]);
    assert.deepEqual(
      alocarQuantidadesPorPercentual(
        30000,
        pcts.map((percentual) => ({ percentual })),
      ),
      [10000, 10000, 10000],
    );
  });
});

describe('equal-split alinhado a etiq/rolo', () => {
  it('30000 ÷ 3 ÷ 1000 → 10000×3 (10 rolos cada)', () => {
    assert.deepEqual(alocarEqualSplitQuantidades(30000, 3, 1000), [10000, 10000, 10000]);
  });

  it('25000 ÷ 3 ÷ 1000 → 8000/8000/9000 (rolos cheios)', () => {
    assert.deepEqual(alocarEqualSplitQuantidades(25000, 3, 1000), [8000, 8000, 9000]);
  });

  it('30500 ÷ 3 ÷ 1000 → 10000/10000/10500 (parcial no último)', () => {
    assert.deepEqual(alocarEqualSplitQuantidades(30500, 3, 1000), [10000, 10000, 10500]);
  });

  it('poucos rolos vs artes → fallback equal-split puro', () => {
    assert.deepEqual(alocarEqualSplitQuantidades(100, 3, 1000), [33, 33, 34]);
  });

  it('estimarRolos / aviso parcial', () => {
    assert.deepEqual(estimarRolos(30000, 1000), {
      etiqPorRolo: 1000,
      cheios: 30,
      resto: 0,
      bobinas: 30,
    });
    assert.deepEqual(estimarRolos(10500, 1000), {
      etiqPorRolo: 1000,
      cheios: 10,
      resto: 500,
      bobinas: 11,
    });
    assert.equal(formatRolosEstimados(estimarRolos(10000, 1000)), '10 rolos');
    assert.equal(formatRolosEstimados(estimarRolos(10500, 1000)), '10×1.000 + 1×500');
    assert.equal(faixaTemRoloParcial(30500, 1000), true);
    assert.equal(faixaTemRoloParcial(30000, 1000), false);
  });

  it('sync / igualar com etiq/rolo', () => {
    assert.deepEqual(syncMatrizQuantidades(undefined, [25000], 3, 1000), [
      [8000, 8000, 9000],
    ]);
    assert.deepEqual(equalizarMatrizTodasFaixasQtds([25000], 3, 1000), [[8000, 8000, 9000]]);
  });
});

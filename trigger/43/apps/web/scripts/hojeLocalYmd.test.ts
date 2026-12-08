import assert from 'node:assert/strict';
import { describe, it } from 'node:test';
import { hojeLocalYmd } from '../src/lib/format.ts';

describe('hojeLocalYmd', () => {
  it('formata YYYY-MM-DD no fuso local sem UTC shift', () => {
    // 2026-03-15 23:30 em UTC-3 → ainda 15/03 local; toISOString viraria 16/03.
    const localNoite = new Date(2026, 2, 15, 23, 30, 0);
    assert.equal(hojeLocalYmd(localNoite), '2026-03-15');
  });

  it('preenche zero à esquerda em mês e dia', () => {
    assert.equal(hojeLocalYmd(new Date(2026, 0, 5, 8, 0, 0)), '2026-01-05');
  });
});

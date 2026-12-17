import assert from 'node:assert/strict';
import { describe, it } from 'node:test';
import { formatQtyCompact } from '../src/lib/format.ts';

describe('formatQtyCompact — Quant. NF-e/DANFE', () => {
  it('omite zeros à direita em milheiro inteiro', () => {
    assert.equal(formatQtyCompact('5'), '5');
    assert.equal(formatQtyCompact('5.0000'), '5');
    assert.equal(formatQtyCompact(5), '5');
  });

  it('mantém fração legítima de milheiro', () => {
    assert.equal(formatQtyCompact('35.5000'), '35,5');
    assert.equal(formatQtyCompact('12.3456'), '12,3456');
  });

  it('agrupa milhar no padrão BR', () => {
    assert.equal(formatQtyCompact('1234.0000'), '1.234');
  });
});

import { describe, it } from 'node:test';
import assert from 'node:assert/strict';
import {
  DH_EMI_CLOCK_SKEW_MS,
  formatDataCompetenciaBr,
  formatDhEmiBr,
  instantForDhEmi,
} from './xml-utils.js';

describe('formatDataCompetenciaBr', () => {
  it('usa a mesma data civil de Brasília que dhEmi', () => {
    const date = new Date('2026-07-07T00:30:00.000Z');
    const dhEmi = formatDhEmiBr(date);
    const dCompet = formatDataCompetenciaBr(date);
    assert.equal(dhEmi.slice(0, 10), dCompet);
    assert.equal(dCompet, '2026-07-06');
  });

  it('não usa data UTC quando já é o dia seguinte em UTC', () => {
    const date = new Date('2026-07-07T02:00:00.000Z');
    assert.equal(formatDataCompetenciaBr(date), '2026-07-06');
    assert.notEqual(date.toISOString().slice(0, 10), formatDataCompetenciaBr(date));
  });
});

describe('instantForDhEmi', () => {
  it('atrasa o instante pela margem anti-E0008', () => {
    const now = new Date('2026-12-09T09:01:32.358Z');
    const skewed = instantForDhEmi(now);
    assert.equal(skewed.getTime(), now.getTime() - DH_EMI_CLOCK_SKEW_MS);
    assert.equal(formatDhEmiBr(skewed), '2026-12-09T06:00:32-03:00');
  });
});

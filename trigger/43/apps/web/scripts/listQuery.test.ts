import assert from 'node:assert/strict';
import { describe, it } from 'node:test';
import {
  hrefWithSearch,
  parseSortParam,
  patchSearchParams,
  periodPatch,
  readDateQuery,
  readQuery,
  resolvePeriodFromUrl,
  serializeSortParam,
} from '../src/lib/listQuery.ts';

describe('listQuery', () => {
  it('lê e apara a query', () => {
    const params = new URLSearchParams('q=%20abc%20&vazio=');
    assert.equal(readQuery(params, 'q'), 'abc');
    assert.equal(readQuery(params, 'vazio'), '');
    assert.equal(readQuery(params, 'ausente'), '');
  });

  it('aceita só data ISO', () => {
    const params = new URLSearchParams('de=2026-03-01&ate=ontem');
    assert.equal(readDateQuery(params, 'de'), '2026-03-01');
    assert.equal(readDateQuery(params, 'ate'), '');
  });

  it('patch remove chave vazia e preserva as demais', () => {
    const prev = new URLSearchParams('q=papel&status=ABERTO&sort=codigo:asc');
    const next = patchSearchParams(prev, { q: '  ', status: 'CANCELADO' });
    assert.equal(next.get('q'), null);
    assert.equal(next.get('status'), 'CANCELADO');
    assert.equal(next.get('sort'), 'codigo:asc');
  });

  it('período default quando a URL não traz recorte', () => {
    const fallback = { de: '2026-01-01', ate: '2026-12-31' };
    assert.deepEqual(resolvePeriodFromUrl(new URLSearchParams(), fallback), fallback);
  });

  it('periodo=tudo limpa o intervalo default', () => {
    const fallback = { de: '2026-12-01', ate: '2026-12-31' };
    assert.deepEqual(
      resolvePeriodFromUrl(new URLSearchParams('periodo=tudo'), fallback),
      { de: '', ate: '' },
    );
  });

  it('periodPatch grava o sentinela nas telas com mês/ano default', () => {
    assert.deepEqual(periodPatch({ de: '', ate: '' }, true), {
      de: null,
      ate: null,
      periodo: 'tudo',
    });
    assert.deepEqual(periodPatch({ de: '2026-03-01', ate: '2026-03-31' }, true), {
      de: '2026-03-01',
      ate: '2026-03-31',
      periodo: null,
    });
  });

  it('serializa e lê a cadeia de ordenação', () => {
    const sorts = parseSortParam('codigo:asc,nome:desc,lixo:asc', ['codigo', 'nome']);
    assert.deepEqual(sorts, [
      { key: 'codigo', dir: 'asc' },
      { key: 'nome', dir: 'desc' },
    ]);
    assert.equal(serializeSortParam(sorts ?? []), 'codigo:asc,nome:desc');
    assert.equal(parseSortParam('hack:asc', ['codigo']), null);
  });

  it('monta href com query', () => {
    assert.equal(hrefWithSearch('/pedidos', new URLSearchParams()), '/pedidos');
    assert.equal(
      hrefWithSearch('/pedidos', new URLSearchParams('status=ABERTO')),
      '/pedidos?status=ABERTO',
    );
  });
});

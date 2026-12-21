import assert from 'node:assert/strict';
import { describe, it } from 'node:test';
import {
  documentoMistoRevendaFabrica,
  documentoSomenteRevenda,
  indicePrimeiraFabrica,
  indicePrimeiraRevenda,
  itemResultadoEhRevenda,
  necessidadeItemOrc,
  snapsSomenteRevenda,
} from '../src/lib/orcamentoNecessidadeResultado.ts';

describe('necessidade por item do resultado ORC', () => {
  it('input do job manda sobre o result', () => {
    assert.equal(
      necessidadeItemOrc({ necessidade: 'PRODUCAO' }, { necessidade: 'REVENDA' }),
      'REVENDA',
    );
  });

  it('revenda no result identifica a posição mesmo sem input', () => {
    const rev = { necessidade: null, result: { necessidade: 'REVENDA' } };
    const etq = { necessidade: 'PRODUCAO', result: { necessidade: null } };
    assert.equal(itemResultadoEhRevenda(rev), true);
    assert.equal(itemResultadoEhRevenda(etq), false);
    assert.equal(documentoSomenteRevenda([rev, etq]), false);
  });

  it('documento só-revenda exige todas as posições REV', () => {
    assert.equal(
      documentoSomenteRevenda([
        { necessidade: 'REVENDA' },
        { result: { necessidade: 'REVENDA' } },
      ]),
      true,
    );
    assert.equal(documentoSomenteRevenda([]), false);
  });

  it('misto REV + etiqueta não é só-revenda, nas duas ordens', () => {
    assert.equal(
      snapsSomenteRevenda([{ necessidade: 'REVENDA' }, { necessidade: 'PRODUCAO' }]),
      false,
    );
    assert.equal(
      snapsSomenteRevenda([{ necessidade: 'PRODUCAO' }, { necessidade: 'REVENDA' }]),
      false,
    );
    assert.equal(snapsSomenteRevenda([{ necessidade: 'REVENDA' }]), true);
  });

  it('misto detecta fábrica + revenda e aponta a primeira de cada', () => {
    const misto = [
      { necessidade: 'REVENDA' },
      { necessidade: 'REVENDA' },
      { necessidade: 'PRODUCAO' },
    ];
    assert.equal(documentoMistoRevendaFabrica(misto), true);
    assert.equal(indicePrimeiraRevenda(misto), 0);
    assert.equal(indicePrimeiraFabrica(misto), 2);
    assert.equal(documentoMistoRevendaFabrica([{ necessidade: 'REVENDA' }]), false);
    assert.equal(
      documentoMistoRevendaFabrica([
        { necessidade: 'PRODUCAO' },
        { necessidade: 'PRODUCAO' },
      ]),
      false,
    );
  });
});

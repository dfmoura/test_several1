import assert from 'node:assert/strict';
import { describe, it } from 'node:test';
import {
  TIPO_TROCA_PRODUTO_DEFAULT,
  opcoesTipoTrocaProduto,
  tipoTrocaProdutoOuDefault,
} from '../src/lib/orcamentoTipoTroca.ts';

const catalogoOrdemInvertida = [
  'PRETO INTEIRO+BORDA+CALÇO',
  'SEM PARADA',
  'SÓ NOME',
];

describe('tipo troca produto default', () => {
  it('default comercial é SEM PARADA, sem depender da ordem do catálogo', () => {
    assert.equal(TIPO_TROCA_PRODUTO_DEFAULT, 'SEM PARADA');
    assert.equal(tipoTrocaProdutoOuDefault(undefined), 'SEM PARADA');
    assert.equal(tipoTrocaProdutoOuDefault(null), 'SEM PARADA');
    assert.equal(tipoTrocaProdutoOuDefault(''), 'SEM PARADA');
    assert.equal(tipoTrocaProdutoOuDefault('  '), 'SEM PARADA');
  });

  it('edição preserva o tipo gravado', () => {
    assert.equal(tipoTrocaProdutoOuDefault('PRETO INTEIRO'), 'PRETO INTEIRO');
    assert.equal(
      tipoTrocaProdutoOuDefault('PRETO INTEIRO+BORDA+CALÇO'),
      'PRETO INTEIRO+BORDA+CALÇO',
    );
  });

  it('select lista o catálogo e inclui o valor atual se ele saiu da lista ativa', () => {
    assert.deepEqual(
      opcoesTipoTrocaProduto(catalogoOrdemInvertida, 'SEM PARADA'),
      catalogoOrdemInvertida,
    );
    assert.deepEqual(
      opcoesTipoTrocaProduto(catalogoOrdemInvertida, 'TIPO LEGADO'),
      ['TIPO LEGADO', ...catalogoOrdemInvertida],
    );
    assert.deepEqual(opcoesTipoTrocaProduto([], 'SEM PARADA'), ['SEM PARADA']);
  });
});

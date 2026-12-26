import assert from 'node:assert/strict';
import { describe, it } from 'node:test';
import {
  destinoFiscalLabel,
  finalidadeFiscalLabel,
  fonteEmissaoLabel,
  icmsFiscalLabel,
} from '../src/lib/fichaFiscal.ts';

describe('fichaFiscal', () => {
  it('traduz finalidade e destino para leitura do setup', () => {
    assert.equal(finalidadeFiscalLabel('VENDA_PA'), 'Venda de produção');
    assert.equal(finalidadeFiscalLabel('VENDA_REV'), 'Venda de revenda');
    assert.equal(finalidadeFiscalLabel('VENDA_MISTA'), 'Venda mista');
    assert.equal(destinoFiscalLabel('mesma_uf', 'MG'), 'Mesma UF (MG)');
    assert.equal(destinoFiscalLabel('outra_uf', 'SP'), 'Outra UF (ex.: SP)');
  });

  it('mostra CSOSN no Simples e CST com alíquota no regime normal', () => {
    assert.equal(icmsFiscalLabel({ csosn: '102' }), 'CSOSN 102');
    assert.equal(icmsFiscalLabel({ cst_icms: '00', p_icms: '18' }), 'CST 00 · 18%');
  });

  it('não apresenta fallback de CRT 3 como parecer vigente', () => {
    assert.equal(fonteEmissaoLabel('perfil', false), 'Perfil da operação');
    assert.equal(
      fonteEmissaoLabel('defaults', true),
      'Fallback — emissão CRT 3 bloqueada',
    );
  });
});

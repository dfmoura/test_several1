import assert from 'node:assert/strict';
import { describe, it } from 'node:test';
import {
  atribuirCodigosVolumeLinhas,
  codigoVolumeCanonico,
  proximoCodigoVolume,
  reservarCodigoVolume,
} from '../src/lib/volumeCodigoSequencia.ts';

describe('volumeCodigoSequencia', () => {
  it('canonico segue AJU|VIR-SKU-n', () => {
    assert.equal(codigoVolumeCanonico('VIR', 'MP-PAP-013', 1), 'VIR-MP-PAP-013-1');
    assert.equal(codigoVolumeCanonico('AJU', 'MP-PAP-013', 4), 'AJU-MP-PAP-013-4');
  });

  it('reservar avança ocupado sem distinguir maiúsculas', () => {
    assert.equal(reservarCodigoVolume('BOB-01', ['OUTRO']), 'BOB-01');
    assert.equal(reservarCodigoVolume('BOB-01', ['bob-01']), 'BOB-02');
  });

  it('atribuir: auto preenche e respeita manuais já ocupados', () => {
    const codigos = atribuirCodigosVolumeLinhas(
      [
        { codigo_modo: 'auto', codigo: '' },
        { codigo_modo: 'manual', codigo: 'VIR-MP-PAP-013-2' },
        { codigo_modo: 'auto', codigo: '' },
      ],
      ['VIR-MP-PAP-013-1'],
      'VIR',
      'MP-PAP-013',
    );
    assert.deepEqual(codigos, ['VIR-MP-PAP-013-3', 'VIR-MP-PAP-013-2', 'VIR-MP-PAP-013-4']);
  });

  it('proximo preserva zeros à esquerda', () => {
    assert.equal(proximoCodigoVolume('BOB-01', []), 'BOB-02');
  });
});

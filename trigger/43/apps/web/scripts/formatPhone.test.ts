import assert from 'node:assert/strict';
import { describe, it } from 'node:test';
import {
  canonicalPhoneBr,
  formatPhone,
  formatPhoneInput,
  phoneInputDigits,
} from '../src/lib/format.ts';

describe('canonicalPhoneBr', () => {
  it('mantém fixo com 10 dígitos', () => {
    assert.equal(canonicalPhoneBr('3432383955'), '3432383955');
    assert.equal(canonicalPhoneBr('(34) 3238-3955'), '3432383955');
  });

  it('tira o 0 de tronco da Receita no fixo', () => {
    assert.equal(canonicalPhoneBr('01938013437'), '1938013437');
  });

  it('tira 55 do E.164 sem confundir DDD 55', () => {
    assert.equal(canonicalPhoneBr('553432383955'), '3432383955');
    assert.equal(canonicalPhoneBr('5534999999999'), '34999999999');
    assert.equal(canonicalPhoneBr('5533334444'), '5533334444');
  });

  it('preserva 0800', () => {
    assert.equal(canonicalPhoneBr('08001234567'), '08001234567');
  });
});

describe('formatPhone', () => {
  it('máscara de fixo em 10 dígitos', () => {
    assert.equal(formatPhone('3432383955'), '(34) 3238-3955');
  });

  it('máscara de fixo quando a Receita manda 0 + DDD', () => {
    assert.equal(formatPhone('01938013437'), '(19) 3801-3437');
  });

  it('máscara de celular em 11 dígitos', () => {
    assert.equal(formatPhone('31999994444'), '(31) 99999-4444');
  });
});

describe('formatPhoneInput', () => {
  it('digita fixo com máscara 4-4', () => {
    assert.equal(formatPhoneInput('193801'), '(19) 3801');
    assert.equal(formatPhoneInput('1938013437'), '(19) 3801-3437');
  });

  it('no 11º dígito passa para máscara de celular', () => {
    assert.equal(formatPhoneInput('19999999999'), '(19) 99999-9999');
  });

  it('colar número da Receita com 0 já mostra o fixo certo', () => {
    assert.equal(phoneInputDigits('01938013437'), '1938013437');
    assert.equal(formatPhoneInput('01938013437'), '(19) 3801-3437');
  });
});

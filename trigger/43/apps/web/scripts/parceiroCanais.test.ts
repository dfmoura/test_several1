import assert from 'node:assert/strict';
import { describe, it } from 'node:test';
import {
  aplicarCanalGeral,
  contatoSoRepeteCanais,
  vincularCanal,
  type CanalGeral,
  type ContatoCanais,
  type FichaCanais,
} from '../src/lib/parceiroCanais.ts';

function contato(patch: Partial<ContatoCanais> = {}): ContatoCanais {
  return { key: 'c1', principal: true, telefone: '', whatsapp: '', email: '', ...patch };
}

function ficha(patch: Partial<FichaCanais> = {}): FichaCanais {
  return { telefone: '', whatsapp: '', email: '', email_xml: '', contatos: [contato()], ...patch };
}

/** Uma edição: entra no campo e digita valor a valor. */
function digitar(inicial: FichaCanais, canal: CanalGeral, valores: string[]): FichaCanais {
  const vinculo = vincularCanal(inicial, canal);
  return valores.reduce<FichaCanais>((f, v) => aplicarCanalGeral(f, vinculo, v), inicial);
}

describe('canais gerais como padrão', () => {
  it('e-mail preenche XML/DANFE e contato principal', () => {
    const r = digitar(ficha(), 'email', ['a', 'a@x.com']);
    assert.equal(r.email, 'a@x.com');
    assert.equal(r.email_xml, 'a@x.com');
    assert.equal(r.contatos[0].email, 'a@x.com');
  });

  it('telefone e WhatsApp seguem só a própria finalidade', () => {
    const tel = digitar(ficha(), 'telefone', ['3432110000']);
    assert.equal(tel.contatos[0].telefone, '3432110000');
    assert.equal(tel.whatsapp, '');
    assert.equal(tel.contatos[0].whatsapp, '');

    const zap = digitar(ficha(), 'whatsapp', ['34999990000']);
    assert.equal(zap.contatos[0].whatsapp, '34999990000');
    assert.equal(zap.telefone, '');
    assert.equal(zap.contatos[0].telefone, '');
  });

  it('correção posterior acompanha, inclusive ao limpar', () => {
    const r = digitar(ficha(), 'email', ['a@x.com']);
    assert.equal(digitar(r, 'email', ['b@x.com']).email_xml, 'b@x.com');
    assert.equal(digitar(r, 'email', ['']).email_xml, '');
  });

  it('valor alterado manualmente não é trocado', () => {
    const r = digitar(
      ficha({ email: 'a@x.com', email_xml: 'nfe@x.com', contatos: [contato({ email: 'ana@x.com' })] }),
      'email',
      ['b@x.com'],
    );
    assert.equal(r.email_xml, 'nfe@x.com');
    assert.equal(r.contatos[0].email, 'ana@x.com');
  });

  it('coincidência no meio da digitação não captura valor próprio', () => {
    const r = digitar(ficha({ email: 'z@x.com', email_xml: 'a@x.com' }), 'email', [
      'a@x.com',
      'a@x.com.br',
    ]);
    assert.equal(r.email_xml, 'a@x.com');
  });

  it('só o contato principal recebe', () => {
    const r = digitar(
      ficha({ contatos: [contato({ principal: false }), contato({ key: 'c2' })] }),
      'telefone',
      ['3432110000'],
    );
    assert.deepEqual(r.contatos.map((c) => c.telefone), ['', '3432110000']);
  });
});

describe('contatoSoRepeteCanais', () => {
  const gerais = { telefone: '3432110000', whatsapp: '', email: 'a@x.com' };
  const espelho = { ...gerais, nome: '', funcao: '', autorizado_aprovar: true };

  it('reconhece o espelho sem pessoa', () => {
    assert.equal(contatoSoRepeteCanais([espelho], gerais), true);
    assert.equal(contatoSoRepeteCanais([{ ...espelho, whatsapp: '34999990000' }], gerais), true);
  });

  it('mantém contato com informação própria', () => {
    assert.equal(contatoSoRepeteCanais([{ ...espelho, nome: 'Ana' }], gerais), false);
    assert.equal(contatoSoRepeteCanais([{ ...espelho, funcao: 'Compras' }], gerais), false);
    assert.equal(contatoSoRepeteCanais([{ ...espelho, email: 'ana@x.com' }], gerais), false);
    assert.equal(contatoSoRepeteCanais([{ ...espelho, autorizado_aprovar: false }], gerais), false);
    assert.equal(contatoSoRepeteCanais([espelho, espelho], gerais), false);
    assert.equal(contatoSoRepeteCanais([], gerais), false);
  });
});

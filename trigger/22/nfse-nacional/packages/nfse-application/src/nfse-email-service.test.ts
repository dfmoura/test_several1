import { describe, it } from 'node:test';
import assert from 'node:assert/strict';
import { emailValido, montarMensagemNfseEmail } from './nfse-email-service.js';

describe('emailValido', () => {
  it('aceita e-mail válido', () => {
    assert.equal(emailValido('tomador@empresa.com.br'), 'tomador@empresa.com.br');
  });

  it('rejeita vazio e inválido', () => {
    assert.equal(emailValido(null), null);
    assert.equal(emailValido(''), null);
    assert.equal(emailValido('sem-arroba'), null);
    assert.equal(emailValido('  '), null);
  });

  it('trim espaços', () => {
    assert.equal(emailValido('  a@b.co  '), 'a@b.co');
  });
});

describe('montarMensagemNfseEmail', () => {
  const msg = montarMensagemNfseEmail({
    emitenteRazaoSocial: 'TRIGGER DESENVOLVIMENTO PROFISSIONAL LTDA',
    chaveAcesso: '31702062253369941000163000000000003426126733590679',
    valorServico: 700,
    situacao: 'AUTORIZADA',
  });

  it('assunto clean sem truncar chave', () => {
    assert.match(msg.subject, /^NFS-e · TRIGGER DESENVOLVIMENTO PROFISSIONAL LTDA · R\$\s*700/);
    assert.doesNotMatch(msg.subject, /31702062/);
  });

  it('corpo profissional com identidade TRIGGER', () => {
    assert.match(msg.text, /^Prezados,/);
    assert.match(msg.text, /DANFSe \(PDF\)/);
    assert.match(msg.text, /Powered by TRIGGER/);
    assert.match(msg.text, /triggerti\.com/);
    assert.match(msg.text, /Situação: Autorizada/);
    assert.doesNotMatch(msg.text, /Remetente:/);
    assert.match(msg.html, /#1a3568/);
    assert.match(msg.html, /www\.triggerti\.com/);
  });
});

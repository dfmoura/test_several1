# ADR-030 — IBS/CBS do Simples Nacional na NF-e (NT 2026.005)

**Status:** Aceito  
**Data:** 2027-01-01  
**Módulo:** Fiscal · NF-e saída  
**Relacionada:** ADR-013 · ADR-028 · NT 2026.005 v1.01 · Ato Conjunto RFB/CGIBS nº 4/2026 (redação do Ato nº 27/2026) · Resolução CGSN nº 200/2026

---

## Contexto

A instalação de produção é CRT 1 (Simples “puro”). O laboratório local é CRT 4 (MEI). Até 28/02/2027 o Simples sem regime regular não destaca IBS/CBS na NF-e. A partir de 01/03/2027 o CRT 1 informa `cAtivSN`, CST, cClassTrib e o grupo `gTribSN` com as alíquotas efetivas do Simples. O MEI não informa o grupo IBSCBS. Os valores do Simples “puro” ficam no DAS e não entram no total a pagar da nota.

A NT 2026.005 v1.01 é o leiaute vigente. O evento 412140 é gerado pelo fisco.

## Decisão

```
Até 28/02/2027: CRT 1 e CRT 4 emitem como hoje, sem IBSCBS
A partir de 01/03/2027:
  CRT 4  = continua sem IBSCBS e sem cAtivSN
  CRT 1  = cAtivSN + IBSCBS/CST/cClassTrib + gTribSN (sem gIBSCBS, sem tpRegimeIBSCBS)
           alíquotas efetivas gravadas pelo contador; o ERP não calcula RBT12
  CRT 2  = emissão bloqueada até o leiaute de sublimite ter ADR própria
Híbrido (Simples com regime regular) fica fora desta onda
vNF, FAT, pagamento e títulos continuam comerciais
```

| Escolha | Motivo |
|---------|--------|
| Corte por data de emissão em America/Sao_Paulo | Janeiro e fevereiro não podem mudar |
| Campos novos no setup, todos opcionais até 28/02 | Preparação sem travar a emissão atual |
| Sem seed de 0,0068% / 0,6132% | A alíquota efetiva depende da faixa e da RBT12 da empresa |
| Revenda não assume cAtivSN 01 em silêncio | O contador confirma o código |
| CRT 3 permanece no ADR-028 | Já destaca o regime regular |
| Evento 412140 fora do ERP | Autor = Administração Tributária |

### XML do CRT 1 a partir de 01/03/2027

1. `prod/cAtivSN` depois de `indTot`.  
2. `imposto/IBSCBS` com CST, cClassTrib e `gTribSN` (`gIBSSN` + `gCBSSN`). Sem `gIBSCBS`.  
3. `total/IBSCBSTot` com `vBCIBSCBS` e `gTribSN`. `vNFTot` igual ao `vNF` comercial.  
4. Base do item = valor do produto + frete + outras despesas − desconto rateados.

## Proibido

1. Destacar IBS/CBS no CRT 1 antes de 01/03/2027.  
2. Informar IBSCBS no MEI.  
3. Inventar alíquota efetiva do Simples.  
4. Somar `vIBSSN`/`vCBSSN` ao `vNF` ou aos títulos.  
5. Tratar Simples híbrido ou CRT 2 nesta onda.  
6. Gerar o evento 412140 pelo ERP.

## Fora de escopo

CRT 2 · Simples híbrido · compra governamental · combustível monofásico · cobrança de IBS/CBS no regime regular a partir de 01/03 · outras operações além da revenda.

## Aceite

- [ ] CRT 1 em janeiro/fevereiro emite sem IBSCBS  
- [ ] CRT 4 emite sem IBSCBS em qualquer data  
- [ ] CRT 1 a partir de 01/03 só emite com cAtivSN, CST, cClassTrib e alíquotas efetivas do contador  
- [ ] `vNF` e títulos permanecem comerciais  
- [ ] Dados operacionais intactos  

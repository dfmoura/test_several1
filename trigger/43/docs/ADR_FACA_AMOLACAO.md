# ADR — Amolação de faca (ciclo do ferramental)

**Status:** Aceito · **Data:** 2026-12-25  
**Norma:** `ADR_ORC_FACAS_COMPOSICAO.md` · `ADR_CAIXA_DFE_NFE_DESTINADAS.md` · `ADR_NFSE_NACIONAL_E_CAIXA.md` · `ADR_COMPRAS_ATE_ESTOQUE.md` · `ADR_PERFIL_FISCAL_OPERACAO.md` · `MODELO_INSTALACAO_MULTI_EMPRESA.md`  
**Superfície:** Mapa de facas. Sem menu novo. Sem slot no Painel.

---

## Contexto

A EMP envia faca física para retífica e afiação. A identidade do ferramental já é `orc_mapa_facas`. SKU `FAC` por faca, patrimônio e motor R1–R20 não descrevem esse ciclo.

O processo fiscal real da EMP, lido nos XML soberanos:

1. A EMP remete o bem (NF-e de saída). Os retornos citam essa remessa (ex.: NF 006.435 em 05/08/2026).
2. O prestador devolve com NF-e CFOP 6916 (outra UF), NCM do bem, valor simbólico. O imposto do XML é o do prestador — o ERP não copia CSOSN/CST dele para a remessa da EMP.
3. O serviço chega em NFS-e tomada (`cTribNac` 140501 no caso PERFIL) e só vira título na conferência humana.

A caixa de NF-e só entra estoque com OC. Retorno de conserto não é compra. Remessa não é venda e não passa pelo FAT.

## Decisão

```
Mapa de facas
  → envio AMO- (1..N facas, prestador/parceiro, OS, datas)
  → remessa: prévia DANFE → emitir NF-e 5915/6915 pelo perfil REMESSA_CONSERTO
             ou registrar NF já emitida fora
             DANFE/XML permanecem no AMO depois do retorno e do cancelamento
  → faca fica Em amolação
  → retorno físico: faca volta para Na casa
  → vínculo da NF-e de retorno (caixa DF-e) — XML soberano; lê CFOP/NCM/remessa citada
  → vínculo da NFS-e tomada — conferência e título continuam na Caixa de NFS-e
```

| Escolha | Motivo |
|---------|--------|
| Documento `AMO-` no mapa | Um envio pode levar várias facas, como a NF-e/NFS-e reais |
| Identidade = `mapa_faca_id` | Sem SKU, sem BEM, sem geometria nova |
| Remessa fora do FAT | Não é venda; sem TIT, sem `SAIDA_VENDA`. Prévia DANFE antes de emitir (sem reservar nNF); DANFE oficial ecoa o XML autorizado. Rotas `/mapa-facas/amolacoes/:id/remessa/danfe` |
| CFOP 5915/6915 na operação `REMESSA_CONSERTO` | Tabela oficial; UF do prestador define interno/interestadual |
| Imposto só do perfil da EMP | XML do prestador não vira perfil de saída; CRT 3 exige CST/PIS/IPI gravados pelo contador; Simples exige CSOSN próprio da remessa, sem copiar o 102 da venda |
| NCM sugerido só do retorno do mesmo prestador | XML 6916 de outro emitente não empresta NCM |
| XML autorizado no acervo de saída | Mesmo `nfe-saidas/{empresa}/{chave}` da venda; prévia, DANFE, download e cancelamento 110111 no AMO; sem FAT e sem `DocumentoFiscalSaida`. Documento continua imprimível após retorno |
| Sem perfil → não emite | ERP não inventa alíquota, CSOSN de venda nem CST 50 |
| NFS-e só vínculo | Pagamento já tem trilho |
| Retorno DF-e só vínculo | XML soberano; caixa permanece sem estoque |
| Recusar OC/`receber()` em retorno de conserto | Impede entrada de mercadoria que não foi comprada |
| Permissão do mapa (`orcamento.ler` / `escrever`) | Mesma casa operacional |

### Situações

- Envio: `ENVIADA` → `RETORNADA` · `CANCELADA` só se ainda enviada, sem documento vinculado e sem remessa autorizada pelo ERP (após cancelar a NF-e da remessa em 24h, o envio pode ser cancelado ou reemitido)
- Faca: `NA_CASA` ou `EM_AMOLACAO` (há item em envio `ENVIADA`)
- Uma faca em no máximo um envio aberto
- Inativar faca em amolação é recusado

### Fiscal neste setup

- Compra continua XML → OC → `receber()`
- Remessa de conserto: operação própria; emissão bloqueada até o perfil; registro da NF emitida fora permanece; XML no acervo; DANFE ecoa esse XML; cancelamento SEFAZ no próprio AMO
- NFS-e de afiação continua conferência humana → TIT PAGAR
- NF-e de retorno permanece na caixa até o vínculo no ciclo; não vira estoque
- Ficha fiscal declara CFOP da remessa e se o perfil já existe

## Proibido

1. SKU por faca, patrimônio da faca, OP ou venda para amolar.  
2. `receber()`, MOV ou saldo no retorno.  
3. Título automático no vínculo da NFS-e.  
4. Menu novo ou fila no Painel.  
5. Inventar CFOP de venda, alíquota, CSOSN/CST a partir do XML do prestador.  
6. Misturar `empresa_id`.  
7. Emitir remessa pelo `NfeXmlBuilder` do FAT.

## Consequências

Operação registra onde a faca está, a remessa, o retorno e a NFS-e. A EMP CRT 3 só emite remessa depois que o contador gravar o perfil `REMESSA_CONSERTO`.

## Rastreio

- `orc_faca_amolacoes` · `orc_faca_amolacao_itens` · `FacaAmolacaoService` · `FacaRemessaEmissaoService` · `FacasAmolacaoController`
- UI: `MapasFacasPage` · `MapasFacasAmolacaoPanel` · `FacaRemessaDanfePage`
- Testes: `FacasAmolacaoTest` · `FacasMapaTest` · `FichaFiscalTest` · `MultiEmpresaAceiteTest`

# ADR — NF-e: um `det` por modelo (mesmo PA-ETQ)

**Status:** Aceito  
**Data:** 2026-12-15  
**Contexto:** faturamento · NF-e de saída · composição de artes  
**Norma:** `ADR_ORC_MODELOS_COMPOSICAO.md` · `ADR_FATURAMENTO_COBRANCA.md` · `ADR_PRODUCAO_APONTAMENTO.md` · `ADR_PA_EMBALAGEM_BOBINA_CAIXA.md` · `ADR_EMISSAO_NFE_SEFAZ_DIRETO.md` · `ADR_PRODUCAO_PED_OP_ESTOQUE.md`

---

## Contexto

O job comercial já carrega N artes (`modelos_composicao`). A OP fecha por modelo (`resultado_modelos`) e a embalagem grava `modelo_ordem` na bobina. O FAT continua com **uma** linha de etiqueta por `pedido_item`. O cliente precisa ver **cada modelo como item da DANFE/XML** (produto acabado), sem explodir SKU nem faturar “por arte”.

## Decisão

```
FAT (1 linha PA + setup) 
  → ItensFiscaisNfe::consolidar (embute matriz/faca/arte)
  → ItensFiscaisNfe::expandirPorModelo (N det se N≥2 artes)
  → modalidade RL/UN + infAdProd por modelo_ordem
  → XML / prévia / DANFE
```

| Escolha | Motivo |
|---------|--------|
| **Só camada fiscal** | TIT, comissão, `SAIDA_VENDA` e 1 FAT∶1 PED intactos. |
| **Mesmo `cProd` / NCM / CFOP** | Mercadoria cadastral = família `PA-ETQ-*` sob encomenda (resolvida no PED pelo substrato — `ADR_PRODUCAO_PED_OP_ESTOQUE.md`); arte = especificação em `xProd`/`infAdProd`. Sem SKU por arte. |
| **Qtde canônica** | `resultado_modelos` da OP do **item** (canônico, mesmo com 1 arte boa) → senão matriz/`modelos_composicao`. Sem `snapshot.readequacao` (grão do PED; sobrescrito). |
| **Σ qtde = linha FAT** | Invariante; checklist impede emitir; se chegar no `planejar`, DFS fica `ERRO` — FAT/TIT/COB não desfazem. |
| **Rateio de `vProd`** | Proporcional à qtde boa; centavos na última linha do job. |
| **ROLO** | `qCom`/`infAdProd` só com bobinas daquele `modelo_ordem`. Sem tag de modelo em job multi-arte → não emitir ROLO (usar ETIQUETA). |

### Invariantes

1. Não criar `PA-ETQ` por arte/cliente.  
2. Não criar `faturamento_itens` por modelo (não “FAT por arte”).  
3. Setup (`Arte —`, matriz, faca) permanece embutido no unitário — não vira `det` de mercadoria.  
4. Σ `vProd` dos `det` do job = valor da linha PA pós-consolidação.  
5. Estoque: `ENTRADA_PA` / `SAIDA_VENDA` agregados no SKU do item.

### UX

- Preview comercial do FAT: 1 linha de etiqueta.  
- Prévia da nota / DANFE / XML: N linhas quando houver N≥2 modelos com qtde > 0.

## Proibido

1. Explodir cadastro ou MOV por arte.  
2. Repartir PED/ORC em N itens só para a nota.  
3. Inventar `cProd` distinto por modelo sem ADR de cadastro.  
4. Alterar R1–R20, preço comercial unitário ou TIT por causa do split.

## Rastreio

- `ItensFiscaisNfe::expandirPorModelo` · `NfeModelosFiscais` · `NfePaQtdeModalidade` · `PaEmbalagem` (filtro por modelo)  
- Testes: `ItensFiscaisNfeTest` · `EmissaoFiscalSaidaTest`

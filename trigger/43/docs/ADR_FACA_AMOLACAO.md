# ADR — Amolação de faca (ciclo do ferramental)

**Status:** Aceito · **Data:** 2026-12-25  
**Norma:** `ADR_ORC_FACAS_COMPOSICAO.md` · `ADR_CAIXA_DFE_NFE_DESTINADAS.md` · `ADR_NFSE_NACIONAL_E_CAIXA.md` · `ADR_COMPRAS_ATE_ESTOQUE.md` · `ADR_PERFIL_FISCAL_OPERACAO.md` · `MODELO_INSTALACAO_MULTI_EMPRESA.md`  
**Superfície:** Mapa de facas. Sem menu novo. Sem slot no Painel.

---

## Contexto

A EMP envia faca física para retífica e afiação. A identidade do ferramental já é `orc_mapa_facas`. SKU `FAC` por faca, patrimônio e motor R1–R20 não descrevem esse ciclo.

O processo fiscal real já chega nas caixas da EMP:

- NF-e de retorno do prestador (CFOP de retorno de conserto, valor simbólico, item de faca)
- NFS-e tomada do serviço (retífica + afiação), ainda sem título até a conferência humana

A caixa de NF-e só entra estoque com OC. Retorno de conserto não é compra.

## Decisão

```
Mapa de facas
  → envio AMO- (1..N facas, prestador, OS, datas)
  → faca fica Em amolação
  → retorno físico: faca volta para Na casa
  → vínculo opcional da NF-e de retorno (caixa DF-e) — sem OC, sem receber(), sem MOV
  → vínculo opcional da NFS-e tomada — conferência e título continuam na Caixa de NFS-e
```

| Escolha | Motivo |
|---------|--------|
| Documento `AMO-` no mapa | Um envio pode levar várias facas, como a NF-e/NFS-e reais |
| Identidade = `mapa_faca_id` | Sem SKU, sem BEM, sem geometria nova |
| Situação derivada do envio aberto | A faca não ganha segundo cadastro |
| NFS-e só vínculo | Pagamento já tem trilho; ERP não lança título no vínculo |
| Retorno DF-e só vínculo | XML soberano; caixa permanece sem estoque |
| Recusar OC/`receber()` em retorno de conserto | Impede entrada de mercadoria que não foi comprada |
| Remessa de saída fora deste corte | Emissão 5915/6915 exige ADR fiscal própria; o ERP não inventa CFOP |
| Permissão do mapa (`orcamento.ler` / `escrever`) | Mesma casa operacional |

### Situações

- Envio: `ENVIADA` → `RETORNADA` · `CANCELADA` só se ainda enviada e sem documento vinculado
- Faca: `NA_CASA` ou `EM_AMOLACAO` (há item em envio `ENVIADA`)
- Uma faca em no máximo um envio aberto
- Inativar faca em amolação é recusado

### Fiscal neste setup

- Compra continua XML → OC → `receber()`
- NFS-e de afiação continua conferência humana → TIT PAGAR
- NF-e de retorno permanece na caixa até o vínculo no ciclo; não vira estoque
- Ficha fiscal declara esta posição. Remessa de conserto ainda não sai do ERP

## Proibido

1. SKU por faca, patrimônio da faca, OP ou venda para amolar.  
2. `receber()`, MOV ou saldo no retorno.  
3. Título automático no vínculo da NFS-e.  
4. Menu novo ou fila no Painel.  
5. Inventar CFOP, alíquota ou matriz UF.  
6. Misturar `empresa_id`.  
7. Emitir NF-e de remessa neste corte.

## Consequências

Operação passa a registrar onde a faca está, quem amola e quais documentos do fisco pertencem ao ciclo. A emissão da remessa fica para fatia fiscal posterior, com CFOP confirmado no XML/contador.

## Rastreio

- `orc_faca_amolacoes` · `orc_faca_amolacao_itens` · `FacaAmolacaoService` · `FacasAmolacaoController`
- UI: `MapasFacasPage` · `MapasFacasAmolacaoPanel`
- Testes: `FacasAmolacaoTest` · `FacasMapaTest` · `FichaFiscalTest` · `MultiEmpresaAceiteTest`

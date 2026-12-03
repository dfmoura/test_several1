# ADR-006 — Estoque a partir de NF-e confirmada

**Status:** Aceito  
**Data:** 2026-11-13  
**Módulo:** Estoque  
**Inspiração:** padrão MOV único (`../43` compras→estoque)

---

## Contexto

Após conferir a NF-e, itens estoqueáveis devem entrar no saldo para posterior revenda.

## Decisão

```
Confirmar entrada (humano)
  → para cada linha estoqueavel:
       MOV- ENTRADA_COMPRA
         qtde (unidade interna)
         custo (unitário apropriado half-up)
  → atualiza estoque_saldos + custo_medio móvel
  → espelho status LANCADO
  → (recomendado) TIT a pagar natureza compra estoque
```

| Regra | Detalhe |
|-------|---------|
| Escritor único | `EstoqueMovimentoService` |
| Idempotência | 1 conjunto de MOV por documento de entrada |
| Custo | a partir de vProd/rateios mínimos da fase 1 |
| Unidade | converte comercial → interna pelo fator do SKU |
| NFS-e | **não** gera ENTRADA_COMPRA de mercadoria |

### Fase 1 (lite)

- Sem OC obrigatória (diferente do 43): a NF-e **é** a âncora da entrada de revenda.
- Conferência humana substitui o trio OC×NF×físico completo.
- Ajuste de inventário = BL futura, nunca `UPDATE saldos`.

### Emenda 2026-12-01 — volumes (rolos) opcionais na conferência

Norma: [`ADR_015_ESTOQUE_VOLUMES_ROLO.md`](ADR_015_ESTOQUE_VOLUMES_ROLO.md) · BL-022.

- Saldo e MOV **permanecem em UN** (unidade interna). Rolo variável **não** vira fator do SKU.
- Na confirmação, linha estoqueável pode declarar **composição de rolos**; Σ etiquetas = `qCom` convertida.
- Sem composição → fluxo flat idêntico ao pré-emenda (não quebra operação atual).
- Volumes **não** escrevem saldo; só o MOV. Writer único intacto.
- Venda por rolo / baixa de volume / eco NF = BL-023+ (fora desta emenda).

### Emenda 2026-12-01 — AJUSTE manual com volumes opcionais

- Entrada manual (`AJUSTE`) pode declarar a mesma composição de rolos da conferência (ADR_015).
- Continua writer único; volumes não escrevem saldo; flat sem composição intacto.

## Proibido

1. Auto-MOV no upload.
2. Editar `estoque_saldos.qtde` fora do serviço.
3. Segundo caminho de saldo “provisório”.
4. Baixar estoque na venda sem passar por faturamento/autorização conforme ADR_008/009.

## Aceite

- [x] Confirmar 2× o mesmo doc não duplica saldo (status LANCADO + unique MOV)
- [x] Linha não estoqueável ausente nos MOV (flag por item)
- [ ] Custo médio recalcula corretamente em segunda entrada (validar com 2ª NF — BL-006+)

### Emenda 2026-11-13 — BL-006

`EntradaConfirmacaoService` + escritor único `EstoqueMovimentoService`. TIT a pagar fica para fatia financeira.

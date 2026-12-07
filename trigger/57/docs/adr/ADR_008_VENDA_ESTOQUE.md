# ADR-008 — Venda a partir do estoque

**Status:** Aceito  
**Data:** 2026-11-13  
**Módulo:** Vendas

---

## Contexto

O LITERP vende o que tem em saldo (revenda). Não há produção.

## Decisão

```
VEN- RASCUNHO
  → itens: SKU estoqueavel + qtde + preço
  → valida qtde ≤ saldo disponível
  → confirmar → VEN CONFIRMADA
  → faturar (ADR_009)
```

| Escolha | Motivo |
|---------|--------|
| Só SKU com saldo (ou permitir negativo? **não** no MVP) | Integridade |
| Preço informado na venda | Lite: sem motor de orçamento |
| Reserva | Fase 1: valida no confirmar e no faturar; reserva soft opcional P2 |
| 1 venda : N itens | Padrão revenda |
| Cancelar rascunho/confirmada sem FAT | Liberado; com FAT → estorno comercial |

### Saldo disponível

`disponivel = saldo - reservas_ativas` (se reservas existirem; senão = saldo).

Saída física/contábil de estoque **não** ocorre na confirmação da venda — ocorre na autorização oficial da NF-e (`SAIDA_VENDA`, ADR_009), alinhado ao padrão profissional “NF oficial baixa estoque”.

## Proibido

1. Vender serviço como se fosse SKU de mercadoria neste trilho.
2. Alterar saldo ao “salvar rascunho”.
3. Venda sem cliente (mínimo rascunho exige cliente; emitir exige apto).

## Aceite

- [x] Qtde > saldo → 422
- [x] Confirmar venda não cria MOV
- [x] Após NF oficial (lab), saldo reduz conforme itens

### Emenda 2026-12-01 — BL-023 picking de rolos

- Item pode informar `volume_ids[]`; `qtde` da linha = Σ etiquetas dos volumes (ou deve fechar com ela).
- Confirmar **reserva** volumes (`RESERVADO`); não baixa saldo.
- Cancelar (pré-FAT) libera volumes.
- Sem volumes = comportamento flat anterior.

### Emenda 2026-12-06 — ADR_017 tipo de entrega

- `tipo_entrega`: `RETIRAR` (default) · `PROPRIA` · `TERCEIROS`.
- Só TERCEIROS soma frete em `venda.total` e ecoa na NF; ver ADR_017.

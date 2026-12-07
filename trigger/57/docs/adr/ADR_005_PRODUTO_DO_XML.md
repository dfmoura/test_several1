# ADR-005 — Cadastro de produto a partir do XML da NF-e

**Status:** Aceito  
**Data:** 2026-11-13  
**Módulo:** Produtos · Fiscal entrada

---

## Contexto

Itens da NF-e (`det`) trazem cProd, xProd, NCM, CFOP, unidade, quantidades e valores. O LITERP precisa materializar produtos no **padrão do sistema** (SKU interno), com de-para para o código do fornecedor.

## Decisão

```
Para cada det da NF-e:
  1. Match de-para (fornecedor + cProd) → SKU existente
  2. Senão match NCM+descrição normalizada (sugestão BAIXA)
  3. Senão criar SKU novo (humano confirma descrição/código interno)
  4. Persistir/atualizar de-para após confirmação da entrada
```

### Campos do SKU (padrão sistema)

| Campo | Origem sugerida | Editável na conferência |
|-------|-----------------|-------------------------|
| codigo | gerado ou informado | sim |
| descricao | xProd (limpável) | sim |
| ncm | NCM | sim (com warning se ≠ XML) |
| unidade_comercial | uCom | sim |
| unidade_interna | default = comercial | sim |
| fator_conversao | 1 | sim |
| origem | orig | sim |
| cest | se vier | sim |
| estoqueavel | default true para CFOP de compra mercadoria | **sim (obrigatório decidir)** |

### O que não vira produto de revenda automaticamente

- Itens com indicação clara de serviço (pertencem a NFS-e).
- Frete/despesas avulsas modeladas como rateio (fase 1: warning; rateio no custo = ADR futura se necessário).
- Materiais de uso e consumo marcados `estoqueavel=false` (entram só no espelho fiscal; MOV opcional futuro MUC).

## Proibido

1. Usar cProd do fornecedor como PK global do sistema.
2. Criar SKU duplicado silenciosamente quando de-para existe.
3. Alterar NCM de SKU já vendido sem trilha de auditoria.

## Emenda 2026-12-05 — Modelo comercial (ADR_016)

SKU pode ter `modelo_id` opcional. Resolução de modelo na preparação/confirmação é **ortogonal** ao de-para cProd: não altera as regras deste ADR. Ver ADR_016 / BL-026.

## Aceite

- [ ] Primeira NF cria SKUs e de-paras
- [ ] Segunda NF do mesmo cProd reutiliza SKU
- [ ] Linha com estoqueavel=false não gera MOV

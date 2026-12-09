# ADR — Desconto do documento ORC → PED → FAT / NF

**Status:** Aceito  
**Data:** 2026-12-09  
**Contexto 43:** comercial · financeiro · fiscal  
**Relacionada:** `ADR_ORC_GORDURA_COMERCIAL.md` · `ADR_FATURAMENTO_COBRANCA.md` · `ADR_COMISSAO_VENDEDOR.md` · `ADR_PRODUCAO_PED_OP_ESTOQUE.md` · `MAPA_FATURAMENTO.md`

---

## Contexto

O ORC já aceita `valor_desconto` (R$ no cabeçalho): aparece na proposta pública e na UI do PED. Até esta ADR o faturamento, os títulos e a NF ignoravam o campo — o cliente aprovava o líquido e era cobrado o bruto.

Isso não é “desconto de etiqueta”. A **Redução** (`valor_reducao`) já desce `valor_etiqueta` (interno). O desconto do documento é outro fechamento, **visível**, fora do motor R1–R20.

---

## Decisão

| Escolha | Motivo |
|---------|--------|
| **Cabeçalho em R$** | Mesma semântica do ORC; sem % nesta fase |
| **Não mexer em `valor_etiqueta` / `PrecoTravadoPedido`** | Fronteira com Gordura/Redução e preço travado |
| **PED efetiva o desconto no `snapshot.input.valor_desconto`** | Snapshot travado continua sendo a fonte; edição comercial com auditoria |
| **FAT persiste `valor_desconto` (coluna)** | Par de `valor_bruto` / `valor_adiantamento` / `valor_a_cobrar` |
| **Fórmula:** `líquido = bruto − desconto` (desconto capped no bruto); `adiantamento = min(sinal, líquido)`; `a_cobrar = líquido − adiantamento` | TIT/COB cobram o comercialmente aprovado |
| **Tolerância:** desconto integral em R$, capped no bruto faturado | 1 FAT vigente : 1 PED; sem rateio parcial nesta fase |
| **Fiscal = desconto incondicionado** | NF-e `vDesc` por item (rateio após `ItensFiscaisNfe`); `vNF = vProd − vDesc`; IBS/CBS na base líquida; NFS-e `desconto_incondicionado` |
| **Comissão:** base etiquetas reduzida na proporção do desconto sobre o bruto | Vendedor não recebe sobre valor perdoado |
| **Edição no PED** só sem FAT vigente (`LIBERADO` / `EM_PRODUCAO` / `PRODUZIDO`), com motivo e permissão comercial/faturamento | Depois do FAT: estorno → editar → refaturar |
| **Frete continua fora** | Não entra no bruto nem no desconto |

```
ORC valor_desconto (cabeçalho)
  → PED snapshot.input.valor_desconto  (± ajuste auditado)
  → FAT valor_desconto + TIT/COB no líquido
  → NF-e/NFS-e vDesc / desconto_incondicionado
```

### Regras

1. `valor_desconto` ≥ 0; ausente → 0 (PEDs legados inalterados no valor cobrado até haver desconto no snapshot).
2. Desconto do documento **não** altera linhas comerciais do FAT (preço/qtde); só o fechamento e o fiscal.
3. Rateio fiscal: proporcional ao `valor` das linhas consolidadas (PA/REV após setup); resto na última linha.
4. Sinal maior que o líquido: apropria só até o líquido (não inventa crédito/estorno de sinal nesta fase).
5. Alçada “desconto fora do parâmetro” permanece futura (`MAPA_FATURAMENTO`).

### UX

- PED: campo editável “Desconto do documento” quando `pode_editar_desconto`; total líquido ao lado.
- Preview/detalhe do FAT: bruto · desconto · sinal · saldo a cobrar.
- Fichas do PED já mostram o desconto — passam a bater com o FAT.

---

## Fora de escopo

- Faturamento parcial / saldo de desconto entre FATs  
- Desconto condicionado (antecipação) em TIT/BX  
- Alçada Direção / parâmetro % máximo  
- Recálculo do % de sinal no aceite do ORC (base líquida) — ADR própria se necessário  
- Crédito/devolução quando sinal quitado > líquido  

---

## Proibido

1. Usar o desconto do documento para descer `valor_etiqueta` da faixa.  
2. Editar desconto com FAT vigente (caminho = estorno).  
3. Segundo escritor de preço no PED/FAT.  
4. Hardcodar `vDesc = 0` quando o FAT tem desconto.  
5. Misturar EMP.

---

## Rastreio

- `DescontoDocumento` · `PedidoService::atualizarDesconto` · `FaturamentoService::montarCalculo`  
- `ItensFiscaisNfe::aplicarDescontoDocumento` · `NfeXmlBuilder` · `FocusPayloadBuilder` · `ComissaoService`  
- UI: `PedidoDetailPage` · `FaturamentoDetailPage` · preview do faturar  
- Testes: `FaturamentoPedidoTest` · `PedidoDescontoTest` · `ItensFiscaisNfeTest`  
- Emendas: `MAPA_FATURAMENTO.md` §7 · `ADR_FATURAMENTO_COBRANCA.md`

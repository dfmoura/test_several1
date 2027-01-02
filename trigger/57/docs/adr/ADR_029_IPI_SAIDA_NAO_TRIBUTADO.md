# ADR-029 — IPI de saída não tributado (CRT 3)

**Status:** Aceito  
**Data:** 2026-12-31  
**Módulo:** Empresa · Fiscal  
**Relacionada:** ADR_009 · ADR_018 · ADR_023 · ADR_028 · referência `trigger/43` (`NfeIpiSaida`)

---

## Contexto

O ADR-028 registrou o enquadramento de IPI no setup e manteve a NF lite com `vIPI 0.00` opaco, sem grupo IPI. No regime normal o MOC espera CST + código de enquadramento mesmo quando a saída não é tributada. O IPI tributado entra no `vNF` e, no LITERP, no FAT, nos títulos, no `pag`, no checkout e na conciliação — hoje todos iguais a `venda.total`.

As instalações atuais são CRT 4 (lab) e CRT 1 (produção). Inventar TIPI, CST 53 ou cEnq 999 no seed quebraria a regra de parecer do contador.

## Decisão

```
CRT 1/2/4: XML sem grupo IPI; vIPI 0.00; totais iguais aos de hoje
CRT 3:     setup exige CST IPI + cEnq do contador
           modo não tributado → grupo IPINT, vIPI 0.00, vNF = comercial
           modo tributado     → ativação e emissão bloqueadas até FAT/títulos/checkout alinharem
Entrada:   XML soberano — o ERP não recalcula IPI de compra
```

| Escolha | Motivo |
|---------|--------|
| Grupo IPI só no CRT 3 | Simples/MEI/sublimite não destacam IPI na NF lite atual |
| Sem default de CST/cEnq | Contador confirma; ERP não chuta 53 nem 999 |
| `vNF` soma `vIPI` | Identidade SEFAZ pronta; com vIPI 0 o total não muda |
| Recusar `vIPI > 0` nesta onda | pag/títulos/checkout ainda iguais a `venda.total` |
| IPI tributado fora | Por fora muda o que o cliente paga; exige ADR própria |

### UX

Na aba Setup fiscal do CRT 3: modo IPI, CST e cEnq. Tributado pode ser rascunho com alíquota, mas não ativa. Simples/MEI não ganham campo novo.

## Proibido

1. Inventar alíquota TIPI ou cEnq no seed.  
2. Destacar IPI no XML CRT 1/4.  
3. Somar IPI no `vNF` sem o mesmo valor no FAT, título e `pag`.  
4. Recalcular IPI do XML de compra.

## Fora de escopo

IPI tributado na NF e no FAT · IPI por dentro no preço · ST/Difal/FCP · crédito de entrada · SPED.

## Aceite

- [x] CRT 4/1 emite XML sem grupo IPI e `vIPI 0.00`
- [x] CRT 3 sem CST IPI + cEnq não ativa nem emite
- [x] CRT 3 não tributado leva IPINT e `vNF` igual ao comercial
- [x] IPI tributado continua bloqueado na ativação
- [x] Dados operacionais (vendas, FAT, estoque) intactos

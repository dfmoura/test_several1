# ADR-014 — Cancelamento e CC-e de NF-e (lite)

**Status:** Aceito · **BL-019**  
**Relacionada:** ADR_013 · ADR_009  
**Inspiração:** `../43` ADR_EMISSAO_NFE_SEFAZ_DIRETO (eventos 110111/110110) — **sem clonar gráfica/Focus**

## Contexto

Após AUTORIZADO (SEFAZ/fake ou lab), o LITERP precisava desfazer a nota no prazo legal e corrigir texto acessório, sem misturar com estorno comercial do FAT e sem segundo escritor de estoque.

## Decisão

```
DFS AUTORIZADO (chave 44)
  → Cancelamento 110111 (justificativa ≥15, prazo 24h SEFAZ/fake)
       → evento gravado · DFS CANCELADO · ESTORNO_SAIDA_VENDA (idempotente)
       → libera estorno comercial do FAT
  → CC-e 110110 (texto ≥15, seq 1–20)
       → protocolo no evento · não mexe estoque nem FAT
  → LAB local: cancelamento lab (sem SOAP) · mesmos efeitos de estoque/DFS
```

| Escolha | Motivo |
|---------|--------|
| Evento SEFAZ próprio (A1) | Mesmo canal da emissão (ADR_013); fake para ensaio |
| Estorno MOV só após cancel autorizado | FAT≠NF; estoque só com nota oficial |
| Unique estoque `(dfs, n_item, tipo)` | SAIDA_VENDA e ESTORNO coexistem |
| Estorno FAT só com DFS≠AUTORIZADO | Inclui `CANCELADO`; nunca com nota vigente |
| DEV- / inutilização fora | ADR futura; não inventar atalho |

## Proibido

1. Estornar FAT com DFS `AUTORIZADO`.  
2. Inventar protocolo SEFAZ no lab como se fosse fisco.  
3. Ajustar saldo fora de `EstoqueMovimentoService`.  
4. Cancelar stub/prévia via evento fiscal (use estorno comercial).  
5. Tocar `../43`.

## Aceite

- [x] `POST /faturamentos/{id}/cancelar-nf` · `POST …/carta-correcao`  
- [x] Tabela `documento_fiscal_saida_eventos`  
- [x] Estorno `SAIDA_VENDA` + UI Emitir NF  
- [x] Estorno comercial liberado após cancel  

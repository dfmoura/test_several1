# ADR-043-PRD-003 — Coleta dirigida (requisição OP → volumes → produção)

**Status:** Aceito (Fases A–D entregues)  
**Data:** 2026-09-23  
**Contexto:** instalação 43 · gap de visibilidade na separação da OP  
**Preserva:** `ADR_PRODUCAO_PED_OP_ESTOQUE.md` · `ADR_ESTOQUE_LOTE_VALIDADE.md` · `ADR_CADASTRO_INSUMO_VOLUME.md` · `ADR_RASTREIO_INSUMOS_PRODUCAO.md` · `ADR_PAINEL_COCKPIT.md`

---

## Contexto

A OP já baixa MP/EMB com `SAIDA_PRODUCAO` via `EstoqueSaldoWriter` (empenho leve → confirmar). SKU com lote consome **FEFO** (validade) → **FIFO** (entrada). Volume, local e validade já existem no almoxarifado (F3/F4). Sem a coleta dirigida, o operador via só SKU + quantidade.

## Decisão

```
1. PLANEJAR     preview FEFO/FIFO + local + L×C + validade     (OP e Estoque)
2. RETIRAR      QR VOL: ou manual — só no Estoque (ficha)      (mesmo writer)
3. BAIXAR       volumes explícitos → SAIDA_PRODUCAO
4. ENTREGAR     quem recebeu na máquina                        (handoff, sem MOV)
5. VER          ficha anexada à OP (ciclos MOV)
6. AVARIA       apontar na ficha → requisitar de novo (complemento)
```

| Escolha | Motivo |
|---------|--------|
| **Mesmo motor, duas portas** | OP (PCP) e Estoque → Retiradas (chão). Sem segundo cérebro. |
| **Baixa no confirmar** | Empenho continua leve. Sem saldo `empenhado`. |
| **QR = leitura** | Como Guardar: scan não grava; humano confirma. |
| **Handoff** | `insumos_entregues_*` — quem/quando. Porta principal: Apontamentos. Estoque ainda pode registrar. Complemento zera. |
| **Uma fila no Painel** | `op_separacao` só se `count > 0` → `/estoque/retiradas`. |
| **Menu + aba** | Item **Retiradas** em Produção (após a OP) e aba no Estoque. Sem hub de rastreio. |
| **Ficha = confrontação** | Sistema (pedido) × físico baixado. QR ou manual. Ciclos = MOV. Sem `REQ-`. |

### Superfícies

| Porta | Quem | Ação |
|-------|------|------|
| OP · Separação | PCP | Pedido, ficha anexo (leitura), avaria. Sem confirmar baixa nem concluir. |
| Estoque · Retiradas | Almoxarifado | Única confirmação física (todas as saídas, QR ou manual, extra, reposição) |
| Produção · Apontamentos | Chão | Receber na máquina, apontar e concluir — `ADR_PRODUCAO_APONTAMENTO.md` |
| Painel | Ação de hoje | Fila se houver pendência |

### Fora de escopo

- Empenho reservado / segundo saldo  
- Documento `REQ-` como ledger  
- WMS / app dedicado / lote de PA  
- Quarentena que bloqueie vencido  
- Custeio FIFO no lote  

## Invariantes

1. Isolamento `empresa_id`.  
2. Saldo e CM só via `EstoqueSaldoWriter`.  
3. Sem cadastro paralelo de insumos da OP — o fato oficial continua o MOV.  
4. Genealogia permanece leitura dos MOV.  
5. Soma de `volumes[]` = quantidade requisitada.

## Aceite

- [x] Fase A — preview + volumes no confirmar · `ProducaoColetaDirigidaTest`  
- [x] Fase B — `/estoque/retiradas` + QR + `POST …/confirmar`  
- [x] Fase C — handoff + fila `op_separacao` no Painel  
- [x] Fase D — ficha de confrontação (sistema × físico) anexada à OP · avaria → novo ciclo  
- [x] `requisitar` sem `volumes` intacto  
- [x] Confirmação física só no Estoque (OP não baixa)  

## Emenda 2026-11-10 — listagem cabível por partida

Além da faixa `L ≈ papel`, a escolha de volumes de bobina M2 pode listar `L > papel` (mesmo SKU) para partida/refile. Cobertura em metro linear na **largura do papel**. Baixa continua bobina inteira. Norma: [`ADR_PRODUCAO_PARTIDA_BOBINA.md`](ADR_PRODUCAO_PARTIDA_BOBINA.md).

## Emenda 2026-12-03 — disponibilidade OP = largura da coleta

`aguardando_material` / `qtde_disponivel` / `qtde_faltante` da linha de **bobina** na OP seguem a **mesma** regra de largura da coleta (`planejarBobinaInteira` / `daLinha.suficiente`), não o saldo SKU agregado. Volume sem `largura_mm` ou com L &lt; papel não conta. UX do kit: «Sem saldo nesta largura» quando o pool elegível está vazio — sem empurrar «+ volume» como se houvesse lista.

## Emenda 2026-12-26 — motivo da troca de volume no pedido

No pedido/saída da OP, retirar um volume diferente da sugestão FEFO segue sem campo de motivo. O MOV registra os volumes escolhidos. Se a API receber `volumes_motivo`, a observação do MOV anexa o texto. Desfazer saída, perda, devolução e consumo diferente do previsto permanecem com motivo obrigatório.

## Emenda 2026-12-03b — mm do papel sem float

`larguraMmEspecificacao` = `largura_cm × colunas × 10` via `PadraoDecimal` / bcmath, escala `SCALE_DIM` (2) — igual ao `largura_mm` do volume. **Não** “corrigir” 249→250 por conveniência: 8,3 cm × 3 = 249,00 mm é spec válida. Dízima explícita (ex. 8,3333×3) half-up → 250,00. Tol. de coleta permanece 0,51 mm.

Alterar esta ADR exige decisão explícita (produção + estoque). Sem segundo writer e sem empenho pesado sem ADR novo.

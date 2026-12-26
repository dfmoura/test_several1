# Mapa — continuidade pós-ORC (instalação 43)

**Status:** Canônico nesta instalação  
**Data:** 2026-09-02  
**Norma de domínio:** `../32` (`INDICE_FLUXO_OPERACIONAL.txt`, `GERACAO_PEDIDO.txt`, `PRODUCAO_OPERACIONAL_GERENCIAL.txt`, `ESTOQUE_FLUXO_SAIDA_RETORNO_PA.txt`, `CONCLUSAO_PRODUCAO.txt`, `CADASTRO_PRODUTOS_VENDA.txt`)  
**ADR motor:** [`ADR_PRODUCAO_PED_OP_ESTOQUE.md`](ADR_PRODUCAO_PED_OP_ESTOQUE.md) (herdado de `../39`)  
**Superfície:** [`ADR_TRANSICAO_FLEXORC_FLEXOERP.md`](ADR_TRANSICAO_FLEXORC_FLEXOERP.md) · `.cursor/rules/flexorc-superficie.mdc`

---

## Decisão

O motor operacional **já existe** (PED → OP/OS → MOV → FAT → ENT). Nesta instalação a continuidade comercial→chão é:

1. Aceite ≠ liberação ≠ pedido.  
2. PED nasce só com ORC `APROVADO` + `financeiro_status=LIBERADO` (`PedidoService::garantirDeOrcamentoLiberado`).  
3. UX do ORC liberado aponta para o PED; o PED mostra andamento com códigos.  
4. OP/OS só a partir do PED — nunca direto do ORC.  
5. Cadastro SKU (`/produtos`) permanece **fora do menu** até gate de implantação.

---

## Espinha (happy path)

```
ORC (enviado → APROVADO)
  ├─ exige sinal → AGUARDA_ADIANTAMENTO → BX/PIX → LIBERADO
  └─ crédito/política OK → LIBERADO
       → PED- (1:1 ORC; snapshot travado; 1 item fase 1 · N itens quando `ADR_ORC_ITENS` fase 3;
               linhagem Novo/Repetição ecoada do ORC — `ADR_ORC_LINHAGEM_COMERCIAL`)
            ├─ PRODUCAO → OP- (kit → Estoque · A buscar → SAIDA_PRODUCAO
            │                 → fechar na OP: etiquetas boas / refugo / ENTRADA_PA ±tol
            │                 → rolos reais; só-etiqueta também escolhe a caixa de envio
            │                 → misto: só rolos na OP; caixas do envio no PED)
            ├─ SERVICO  → OS- (concluir sem ENTRADA_PA)
            └─ REVENDA  → Estoque · A separar (volumes + local + QR; sem OP; sem MOV)
                          · só-REV: caixa na A separar
                          · misto: só pegar; caixas do envio no PED pronto
                          · `ADR_ORC_ITEM_REVENDA.md` · item PRODUZIDO; baixa só na NF-e
       → item/PED PRODUZIDO → (misto: caixas do pedido) → FAT → ENT → BX → ENCERRADO
```

| Prefixo | Papel |
|---------|--------|
| `ORC-` | Proposta comercial + aceite |
| `PED-` | Contrato operacional |
| `OP-` / `OS-` | Chão (produção / serviço) |
| `MOV-` | Única escrita de saldo |
| `FAT-` / `ENT-` / `TIT-` / `BX-` | Saída comercial e financeiro |

### Status (fase 1)

- **ORC financeiro:** `AGUARDA_ADIANTAMENTO` \| `LIBERADO`
- **PED:** `LIBERADO` → `EM_PRODUCAO` → `PRODUZIDO` → `FATURADO` → `EM_ENTREGA` → `ENTREGUE` → `ENCERRADO`
- **OP/OS:** `ABERTA` → `EM_ANDAMENTO` → `CONCLUIDA` (+ `CANCELADA` sem MOV)

---

## Estoque em paralelo

| Caminho | Fluxo |
|---------|--------|
| Compra | OC → receber → `ENTRADA_COMPRA` → TIT pagar |
| Legado / virada | AJU motivo A03 (saldo inicial); sem reconstruir histórico |
| Produção | `SAIDA_PRODUCAO` · `ENTRADA_SOBRA` · `ENTRADA_PA` |
| Venda | `SAIDA_VENDA` só com NF-e autorizada |
| Reposição | mínimo → “A repor” → OC DIRETA |

Saldo **somente** via `EstoqueSaldoWriter` + MOV. Isolamento `empresa_id`.

---

## Superfície × esqueleto (43)

| Visível no menu | Esqueleto (código mantido, menu gated) |
|-----------------|----------------------------------------|
| Pedidos, OP, Estoque, **Retiradas**, Compras, **Produtos (SKU)**, FAT, ENT, carteira | Hub Rastreio, comissões, NEC/COT, fluxo de caixa pleno |

**Produtos/SKU (F5_PRODUTOS):** MP/EMB/REV operacionais no menu Cadastros; **MUC** = uso e consumo (`ADR_FAMILIA_MUC_USO_CONSUMO.md`). Preço comercial da etiqueta sob medida = **catálogo ORC**. PA sob encomenda = família `PA-ETQ-*` + spec no PED (anti-explosão do estudo 32). Insumo bobina Exact: SKU = material+programa; bobina física = volume (`ADR_CADASTRO_INSUMO_VOLUME.md`) — não explodir SKU por L×C.

**NF-e de entrada (F5_NFE_ENT):** XML + conferência na **OC** (`receber`); Estoque lista MOV/espelho e aponta para a OC. Virada/legado = AJU A03. Sem entrada sem OC.

**Caixa DF-e (F5_DFE_CX):** área estacionária em Compras (`/compras/nfe-destinadas`) — sync DF-e + buscar XML + amarrar OC → assist/`receber()`. Norma: `ADR_CAIXA_DFE_NFE_DESTINADAS.md`.

**Fatia `ate_envio_link`:** sem sinal/financeiro na UX; PED não é disparado no aceite — não exibir CTA “Ver pedido” fantasma.

---

## UX de continuidade (obrigatória)

| Tela | Sinal |
|------|--------|
| ORC `AGUARDA_ADIANTAMENTO` | Copy: pedido operacional após confirmação do sinal (sem CTA PED) |
| ORC `LIBERADO` + PED | CTA **Ver pedido `PED-…`** + status do PED |
| PED detalhe | **Andamento operacional** com códigos ORC → PED → OP/OS → materiais/produção → FAT/ENT; REV aponta para **Estoque · A separar**; misto mostra **Caixas do pedido** depois que as linhas estão prontas |
| Expedição / ENT | Fila → **preparar** (`/expedicao/pedido/:id`: o que falta + Expedição e entrega) → romaneio + kit (nota / cobrança / BOB-CX). **Não** é preparação de materiais. Volumes ecoam as caixas já confirmadas. O lote de etiquetas do PED cobre rolo de PA, caixa de revenda e caixa mista. |
| OP detalhe | **Ficha da etiqueta**: o que produzir + kit (falta pegar / já saiu / sem estoque) + jornada Pegar → Entregar → Produzir → Devolver sobra → Fechar; um CTA. Baixa só em Retiradas; fechar só em Produção. Depois de concluída: Embalagem PA (rolos; só-etiqueta também escolhe a caixa). Misto: sem caixa de envio na OP. |
| Estoque · A buscar | Preparação física da OP: títulos do kit + N volumes (local + QR); confirmar = `SAIDA_PRODUCAO` |
| Estoque · A separar | Preparação física da REV: SKU + N volumes (local + QR); confirmar = snapshot no PED · item `PRODUZIDO` (sem MOV). Só-REV também escolhe a caixa aqui; misto só pega — caixas no PED |
| Estoque | Card **Entrada e documentos** → OC (NF-e) · ajustes/virada · produtos |
| Produtos | Papel no fluxo (compra/estoque/OP) + links Estoque/OC |
| Compras (quando `F5_DFE_CX`) | **Caixa DF-e** → amarrar opcional à OC → assist/`receber()` |
| Painel | Filas/KPI de ação apenas (`ADR_PAINEL_COCKPIT`) |

Norma UX do estudo 32: timeline do PED com códigos dos documentos — não dashboard paralelo.

---

## Proibido

1. Gerar OP/OS direto do ORC.  
2. Abrir OP com ORC em `AGUARDA_ADIANTAMENTO`.  
3. Criar PED manual “porque o botão sumiu” — motor idempotente é o dono.  
4. Explodir PA sob medida em milhares de SKU; entrada de NF sem OC.  
5. Segundo escritor de saldo / planilha mestre de PCP.  
6. Empilhar aging, histórico ou módulo esqueleto no Painel.

---

## Referências

- Motor: [`ADR_PRODUCAO_PED_OP_ESTOQUE.md`](ADR_PRODUCAO_PED_OP_ESTOQUE.md)  
- Coleta dirigida: [`ADR_PRODUCAO_COLETA_DIRIGIDA.md`](ADR_PRODUCAO_COLETA_DIRIGIDA.md)  
- Ficha da OP + kit: [`ADR_OP_FICHA_KIT.md`](ADR_OP_FICHA_KIT.md)  
- Partida / refile de bobina na OP: [`ADR_PRODUCAO_PARTIDA_BOBINA.md`](ADR_PRODUCAO_PARTIDA_BOBINA.md)  
- Revenda (A separar): [`ADR_ORC_ITEM_REVENDA.md`](ADR_ORC_ITEM_REVENDA.md)  

- Sinal: [`ADR_ORC_ADIANTAMENTO_PIX.md`](ADR_ORC_ADIANTAMENTO_PIX.md)  
- Guia ORC: [`ADR_ORC_GUIA_PRODUCAO.md`](ADR_ORC_GUIA_PRODUCAO.md)
- Saída da etiqueta (bobina): [`ADR_ORC_SAIDA_ETIQUETA.md`](ADR_ORC_SAIDA_ETIQUETA.md)  
- Embalagem PA (bobina → caixa → NF/ENT): [`ADR_PA_EMBALAGEM_BOBINA_CAIXA.md`](ADR_PA_EMBALAGEM_BOBINA_CAIXA.md)  
- Compras→estoque: [`ADR_COMPRAS_ATE_ESTOQUE.md`](ADR_COMPRAS_ATE_ESTOQUE.md)  
- Caixa DF-e: [`ADR_CAIXA_DFE_NFE_DESTINADAS.md`](ADR_CAIXA_DFE_NFE_DESTINADAS.md)  
- Inventário/legado: [`ADR_ESTOQUE_INVENTARIO_AJUSTE.md`](ADR_ESTOQUE_INVENTARIO_AJUSTE.md)  
- Saída: [`ADR_OPERACOES_SAIDA.md`](ADR_OPERACOES_SAIDA.md) · [`ADR_FATURAMENTO_COBRANCA.md`](ADR_FATURAMENTO_COBRANCA.md) · [`ADR_ENTREGA_EXPEDICAO.md`](ADR_ENTREGA_EXPEDICAO.md)

# ADR-043-PRD-002 — Embalagem do PA (bobina → caixa → NF/ENT)

**Status:** Aceito  
**Data:** 2026-09-18  
**Contexto 43:** produção · faturamento · expedição  
**Norma relacionada:** `ADR_PRODUCAO_PED_OP_ESTOQUE.md` · `ADR_CADASTRO_INSUMO_VOLUME.md` · `ADR_ORC_SAIDA_ETIQUETA.md` · `ADR_FATURAMENTO_COBRANCA.md` · `ADR_EMISSAO_NFE_NFSE.md` · `ADR_ENTREGA_EXPEDICAO.md` · `ADR_ORC_GUIA_PRODUCAO.md`

---

## Contexto

O cliente compra **etiquetas** (ex.: 132.000 UN). A fábrica entrega **N bobinas** (tubete) em **M caixas**, com etiqueta de identificação, prontas para faturar e expedir.

Hoje:

| Camada | Situação |
|--------|----------|
| ORC | Já estima `rolos`, `qtde_caixas`, `rolos_por_caixa`, `etiq_por_rolo`, tubete |
| OP conclusão | `ENTRADA_PA` flat em etiquetas — correto para saldo |
| Volume `estoque_lotes` | Bobina de **insumo** (MP) — não é bobina de PA |
| FAT / NF | `qCom` = etiquetas; sem detalhe físico nem `qVol` |
| ENT | Campo escalar `volumes` sem vínculo com embalagem real |

Misturar bobina de PA com lote de MP, ou faturar “por caixa”, quebraria o eixo comercial e o FEFO de insumos.

---

## Decisão

Três grandezas distintas — **nunca fundir**:

```
Comercial / FAT / item NF … etiquetas (UN)     ← qtde_faturavel
Físico fábrica …………… bobina de PA (tubete)  ← volume manuseável
Logística / ENT / transp NF … caixa            ← volume de transporte
```

### Agregado `pa_embalagens` (paralelo ao saldo)

```
OP CONCLUIDA (ENTRADA_PA intacta)
  → sugerir embalagem do snapshot ORC (etiq/rolo × rolos/caixa)
  → humano confirma (pode ajustar bobinas; Σ = qtde_boa)
  → grava bobinas + caixas + QR (BOB: / CX:)
  → eco em FAT preview · NF (infAd + volumes) · ENT (volumes default)
```

| Escolha | Motivo |
|---------|--------|
| **Tabela própria** (não `estoque_lotes`) | Evita `controla_lote` no PA-ETQ e contamina FEFO/SAIDA_VENDA de MP |
| **Saldo PA continua flat** | Writer único; Σ bobinas = `qtde_boa`; sem segundo escritor |
| **Pós-conclusão** (não no `concluir`) | Não quebra testes/fluxo atual; embalagem é passo explícito |
| **Sugestão do snapshot** | ORC já calculou; real confirmado no chão |
| **FAT sem hard-block** | Só etiqueta: legado e jobs sem caixa seguem; UI recomenda embalar. **Misto:** FAT exige embalagem PA de cada OP e as caixas do PED |
| **NF: qCom = etiquetas** | Preço e fiscal de mercadoria; caixas em transporte + texto |
| **ENT: volumes = caixas** | Romaneio logístico; sem MOV |
| **QR `BOB:` / `CX:`** | Distintos de `VOL:` (MP) e `END:` (vão); mesma mídia Elgin 50×40 |

### Hierarquia

```
pa_embalagens (1 vigente : 1 OP)
  ├─ pa_embalagem_bobinas  (N)  — qtde etiquetas · tubete · BOB:…
  └─ pa_embalagem_caixas   (M)  — agrupa bobinas · CX:… (etiqueta ID)
```

### Sugestão (canônica)

```
etiq_por_rolo ← snapshot.input (fallback 1000)
n_bobinas     ← CEILING(qtde_boa ÷ etiq_por_rolo)
              (últimas bobinas absorvem resto; Σ = qtde_boa)
rolos_por_caixa ← snapshot.faixa (fallback catálogo)
n_caixas      ← CEILING(n_bobinas ÷ rolos_por_caixa)
tubete / caixa_medida / saida_etiqueta ← snapshot
```

### Onde cada quantidade aparece

| Documento | Etiquetas | Bobinas | Caixas |
|-----------|-----------|---------|--------|
| PED / FAT item | sim (`qtde`) | eco | eco |
| NF-e item (`qCom`) | sim | `infAdProd` | — |
| NF-e transporte | — | — | `volumes` / espécie CAIXA |
| ENT | qtde faturável | — | `volumes` |
| Etiqueta física | na face | BOB | CX (ID) |

### Superfície UX

- Bloco **Embalagem PA** na OP concluída (sem menu novo / sem gate de implantação nesta fase).
- Impressão bobinas e caixas (browser print, canal Elgin existente).
- FAT / Expedição só **ecoam** o confirmado.
- Pedido **misto** (etiqueta + revenda): esta embalagem continua dona dos **rolos** da OP. Não se escolhe SKU nem quantidade de caixa de envio aqui. As caixas do **envio** nascem no PED pronto (`ADR_ORC_ITEM_REVENDA`, emenda 2026-12-22).

---

## Fora de escopo

- Ligar `controla_lote` em PA-ETQ / FEFO de acabado  
- WMS de picking de PA / endereçar bobina PA no almoxarifado  
- Peso real por caixa / CUB / CT-e  
- Hard-block de faturar sem embalagem  
- Entrega parcial / N ENT  
- Explodir SKU por bobina ou caixa  

## Proibido

1. Alterar `qtde_faturavel` / preço por causa da embalagem.  
2. Usar `estoque_lotes` / `VOL:` para bobina de PA.  
3. Segundo escritor de saldo ou MOV na embalagem / ENT.  
4. Faturar o item em CX ou BOB no lugar de etiquetas.  
5. Inventar milhares de PA-ETQ.  
6. Misturar EMP (`empresa_id` do contexto).  
7. Apagar embalagem confirmada com NF autorizada (só histórico / nova se OP permitir — fase 1: 1 vigente, reconfirma substitui se NF ainda pendente).

---

## Consequências

**Agora:** na ordem concluída a pessoa informa rolos reais e caixas; a sugestão do orçamento vem preenchida. NF e expedição leem o confirmado. A soma dos rolos continua igual a `qtde_boa`.

## Emenda 2026-10-09 — contagem real

`POST …/embalar` aceita `qtde_bobinas` e `qtde_caixas`.

| Entrada | Efeito |
|---------|--------|
| Corpo vazio | Sugestão do snapshot (etiquetas por rolo; caixas por `rolos_por_caixa`) |
| Contagem igual à sugestão | Mesma distribuição |
| Outra quantidade de rolos | Reparte `qtde_boa`; o último rolo leva o resto |
| Outra quantidade de caixas | Distribui os rolos entre as caixas, no máximo um rolo a mais nas primeiras. Caixas não passam da quantidade de rolos |

Não entra no `concluir`. Não move saldo.

**Peso do volume** na NF-e: `ADR_NFE_TRANSPORTE_SAIDA` (líquido pela área travada, bruto com tubete e caixa). CUB e quarentena de PA por caixa continuam fora.

## Rastreio

- Models: `PaEmbalagem` · `PaEmbalagemBobina` · `PaEmbalagemCaixa`  
- `PaEmbalagemService` · `PaEmbalagemController`  
- Eco: `FocusPayloadBuilder` · `NfeXmlBuilder` · `EntregaService` · `FaturamentoService` · OP show  
- UI: bloco OP · etiquetas BOB/CX  
- Testes: `PaEmbalagemTest` · `EmissaoFiscalSaidaTest` (volumes + infAdProd)

---

## Emenda 2026-09-28 — `infAdProd` com bobinas (comp)

O eixo comercial permanece: **`qCom` = etiquetas**; **`qVol` = caixas**.

O que faltava era o **detalhe físico por item** nas observações (padrão Exact/Thermotag de mercado):

| Campo | Conteúdo |
|-------|----------|
| `infAdProd` (por item FAT) | `N BOB · med … · material · cores · acab · modelo … · M CX · tubete … · saida … · caixa … · comp: axQUN+bxRUN` |
| `infCpl` | Pedido/FAT + eco curto `N BOB · M CX` (sem repetir o detalhe do item) |
| Amarrio | embalagem via `pedido_item_id` da linha; se o PED tem só 1 embalagem, fallback nela. Com split fiscal por modelo (`ADR_NFE_ITENS_POR_MODELO.md`), `qCom`/`infAdProd` filtram bobinas por `modelo_ordem`. |
| Volumes | Σ caixas de **todas** as embalagens confirmadas do PED |
| Spec | `medida` / `papel` / `cores` / `acabamento` / `modelos_composicao` do `PedidoItem.especificacao` |

`resumoTexto()` continua na UI (inclui etiquetas). `textoFiscalItem()` é só para NF.

## Emenda 2026-09-29 — NF-e por rolo **ou** por etiqueta

A venda típica emite a NF **por rolo** (`qCom` = bobinas, `uCom` = `RL`).  
Há casos pequenos (amostra, sem rebobinar) que emitem **por etiqueta** (`UN`).

| Camada | Sempre | Só no documento NF |
|--------|--------|--------------------|
| ORC / PED / FAT / TIT / COM | etiquetas | — |
| `SAIDA_VENDA` | etiquetas do PA + caixa EMB-CX (só etiqueta: desta embalagem; misto: do PED) | — |
| `qCom` / `uCom` | — | **RL** (default c/ embalagem) ou **UN** |
| `infAdProd` | — | no modo RL: total UN + med/material/cores/modelo + comp; no modo UN: BOB + mesma spec + comp |
| Volumes | caixas da OP (só etiqueta) ou do PED (misto) | intacto |

Campo `faturamentos.nfe_qtde_modo` = `ROLO` | `ETIQUETA`.  
Default no faturar: `ROLO` se houver embalagem com bobinas; senão `ETIQUETA`.  
**Escolha canônica:** no preview/faturar do PED (`nfe_qtde_modo` no payload), antes de `emitirSeApto`.  
UI no FAT ainda permite override enquanto a NF não for oficial. `ROLO` exige embalagem confirmada.  
Domínio: `NfePaQtdeModalidade` (sugerir · resolver · aplicarItem · opcoes). Comercial/TIT/`SAIDA_VENDA` intactos.

**Proibido:** mudar `qtde_faturavel`/preço do FAT; inventar rolos sem `pa_embalagens`; `qCom` em CAIXA.

## Emenda 2026-10-16 — caixa de estoque na NF oficial

A escolha da caixa (SKU EMB-CX e quantidade) continua na OP concluída, antes de faturar, no pedido **só etiqueta**. No pedido **misto**, essa escolha nasce no PED pronto. Confirmar a embalagem não move saldo e não altera o preço travado do pedido.

Quando a NF-e fica oficial, o mesmo `SAIDA_VENDA` que baixa as etiquetas do produto acabado baixa também essa caixa, pelo escritor único, valorizada pelo custo médio vigente. O cancelamento oficial devolve as caixas junto com o produto acabado. A chave da nota no movimento de estoque fica única por tipo, para a saída e o estorno conviverem.

Se a OP já baixou unidades como componente CAIXA, essa quantidade não sai de novo na nota — vale para qualquer SKU já requisitado naquela ordem. Embalagem antiga sem SKU de caixa não bloqueia o faturamento: a nota segue e avisa que as caixas não serão baixadas.

## Emenda 2026-11-03 — etiqueta = volume na mão (modelo → rolo → caixa)

Hierarquia real do cliente: **1..N itens × 1..N modelos × 1..N rolos × 1..N caixas**.

A face Elgin descreve o **volume físico**, não o pedido inteiro.

| Regra | Decisão |
|-------|---------|
| Bobina | **1 bobina = 1 modelo** (nunca misturar artes no mesmo tubete) |
| Caixa | Pode ser **pura** ou **mista**; se mista, a face declara o conteúdo |
| Persistência | `pa_embalagem_bobinas.modelo_ordem` + `modelo_nome` no `confirmar` |
| Fonte da qtde por arte | `resultado_modelos` (boa); fallback matriz/`modelos_composicao`; senão sem modelo |
| Plano | Rolos gerados **por modelo** (`etiq_por_rolo`); Σ bobinas = `qtde_boa` |
| Face BOB | Hero = nome do modelo daquele rolo; `BOBINA n/N` · `CX k/M`; qtde; produto; Item se PED multi-item |
| Face CX | Hero = nome se pura, ou `N modelos` + `MISTA`; linha de conteúdo `A: 2 bob · 2.000 \| …` com `+N` explícito |
| Kit PED | Ordem de impressão: **item → modelo → caixa → bobina** |
| Truncamento | Hero ≤ 2 linhas; nunca cortar lista de modelos em silêncio |

**Proibido (inalterado):** explodir SKU por arte/bobina; mudar preço/TIT; alterar formato QR `BOB:`/`CX:`; segundo escritor de saldo.

## Emenda 2026-12-15 — NF-e por modelo

Quando a NF-e expandir um job em N `det` (um por arte), cada linha usa só as bobinas daquele `modelo_ordem`. Job multi-modelo **sem** `modelo_ordem` nas bobinas → modalidade **ETIQUETA** (não ROLO) até reembalar. Totais comerciais e `SAIDA_VENDA` agregados permanecem. Norma: `ADR_NFE_ITENS_POR_MODELO.md`.

## Emenda 2026-12-17 — caixa só na embalagem PA

A caixa de expedição **não** é item do kit da OP (`SAIDA_PRODUCAO`). O ORC continua estimando `qtde_caixas` / medida no snapshot; a escolha canônica do SKU `EMB-CX` e da quantidade real permanece neste ADR (pós-`CONCLUIDA`). Kit/fichas/A buscar tratam `CAIXA` como fora do kit (`ADR_OP_FICHA_KIT`). Dedup na NF oficial (unidades já baixadas como componente CAIXA) permanece para OPs legadas.

## Emenda 2026-12-22 — a OP confirma; FAT e expedição ecoam

O bloco **Embalagem PA** permanece na ordem concluída. No pedido só de etiqueta, a caixa do envio continua aqui. No misto, continuam só os rolos.

Faturamento e expedição **não** escolhem de novo o SKU nem a quantidade das caixas já confirmadas. A expedição ecoa essa quantidade (`volumes_eco`). Sem caixa confirmada, o romaneio ainda aceita a conferência manual (legado, estimativa ou padrão).

## Emenda 2026-12-26 — CX: de envio também na revenda e no misto

`BOB:` permanece o rolo desta embalagem. No pedido só de etiqueta, `CX:` continua nascendo aqui. No misto, a OP imprime os rolos; a caixa de envio (que pode levar etiqueta e revenda) nasce no PED, com identidade em `pedido_caixas_envio`. A face da caixa de envio declara o conteúdo conferido daquela caixa (modelos dos rolos + revenda). Norma: `ADR_ORC_ITEM_REVENDA` emenda 2026-12-26.
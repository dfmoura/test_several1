# ADR-043-CAD-001 — Cadastro de insumo (SKU material) × volume (bobina)

**Status:** Aceito  
**Data:** 2026-09-05  
**Contexto:** instalação 43 · evidência NF-e Avery Exact + amostragem `/Downloads/notas_entrada` (112 XML)  
**Norma herdada:** `../32` — `CADASTRO_PRODUTOS_COMPRA.txt` · `LISTAGEM_PRODUTOS_CADASTRO.txt` (Camada A) · `CONTROLE_ESTOQUE_PROFISSIONAL.txt`  
**Preserva:** `ADR_UNIDADES_PRODUTO.md` · `ADR_ESTOQUE_LOTE_VALIDADE.md` · `ADR_ENTRADA_XML_ASSIST.md` · `ADR_COMPRAS_ATE_ESTOQUE.md` · `ADR_PRODUCAO_PED_OP_ESTOQUE.md` · `ADR_RASTREIO_INSUMOS_PRODUCAO.md`

---

## Contexto

O cadastro de insumos de bobina (papel/filme Exact, Colacril, etc.) mistura três identidades se mal modelado:

1. **O que se compra** (código/descrição do fornecedor → SKU interno)  
2. **O que se manuseia** (cada bobina / `nLote` / volume físico)  
3. **Onde se guarda** (prateleira / coluna / local — domínio interno: `vao`)

Evidência Avery NF 889523 (`AAS029-EX4` FASSON ECOPRINT/S2045N/60G – EXACT 1000):

- 1 `cProd` → várias linhas de item e **dezenas de `rastro`**
- `qLote` em M² (ex.: 210,000 e 214,200) bate com bobinas 210 mm × 1000 m e 210 mm × 1020 m
- **Largura × comprimento não vêm no XML** — só M² por lote; dimensão é conferência humana
- O mesmo `cProd` aparece com **muitos** m² por bobina ao longo das notas (programa Exact)

Portanto a regra antiga do estudo 32 §2.1 / §12.2 (“largura e comprimento fazem parte do SKU”) **não serve para Exact/variável**: explodiria o cadastro e quebraria o de-para `cProd` → SKU.

---

## Decisão (canônica)

```
SKU (material / programa comercial)
  + produto_fornecedor_codigos (cProd + descrição fornecedor — REGRA)
       │
       ▼
OC / NF falam a língua do SKU (qtde comercial M2/KG/…)
       │
       ▼
Conferência cria N VOLUMES (1 rastro ≈ 1 bobina quando nLote é unitário)
  · codigo = nLote (ou etiqueta interna)
  · qtde = qLote (unidade do saldo)
  · largura_mm / comprimento_m reais (conferidos)
       │
       ▼
(depois) QR volume ↔ QR localização (WMS leve do almoxarifado)
```

| Camada | Onde vive | Papel |
|--------|-----------|--------|
| **SKU** | `produtos` | Identidade do **material** + programa de compra (EXACT 1000, face/adesivo/liner/gramatura/marca). Saldo oficial + custo médio. |
| **De-para** | `produto_fornecedor_codigos` | `cProd` + descrição do fornecedor **obrigatórios** — sem isso não há entrada assistida. |
| **Dimensão nominal** | `produtos.atributos` | `largura_mm` / `comprimento_m` / `gramatura_g_m2` / `programa_compra` = **referência** de OC/conversão — **não** chave do SKU. |
| **Volume / bobina** | `estoque_lotes` (+ payload futuro) | Unidade física manuseável; para Avery, 1 `nLote` = 1 volume. Dimensão **real** na entrada. |
| **Localização** | `estoque_enderecos` | Identidade: **`L0001`** sequencial por EMP (`codigo_sequences` prefixo `LOC`). Conjunto inicial L0001–L0072. Sem prateleira, coluna ou vão. QR/texto antigo `L########` / `P########` do mesmo número ainda resolve. Nome livre (Garagem) é opcional no mesmo local. Fora do cadastro de produto. |

### Unidades (inalteradas — ADR-039-UNID-001)

- Dual: `unidade_comercial` (NF) ↔ `unidade_interna` (saldo único).  
- Substrato Exact típico: **M2 = M2** (fator 1) — saldo bate com NF/`qLote`. Padrão do grupo `MP-PAP` / `MP-FLM`.  
- Papel faturado em KG (exceção): comercial KG → interna M2 **só** com gramatura (e fator derivado) — humano sobrescreve o padrão do grupo.  
- Proibido segundo saldo e “unidades alternativas” Sankhya.

### Lote (emenda à ADR-039-EST-003)

- `controla_lote` continua por grupo (Camada A §6.2).  
- Para substratos com `rastro` unitário: **lote = volume**.  
- Mesmo código no mesmo SKU/EMP **acumula** (batch de tinta); em Avery cada código é único → 1 linha por bobina.  
- Custeio permanece no SKU (custo médio).  
- Multi-`rastro` na entrada: **N volumes** na conferência (F2) — assist pré-preenche **todos** os rastros em `lotes[]`; soma = qtde comercial da linha OC.

### Semântica de `exige_dimensao_sku`

**Antes (leitura perigosa):** “SKU dimensional — largura×comprimento obrigatórios na identidade.”  
**Agora (canônico):** “Grupo de bobina **oferece** seção de dimensões **nominais** (conversão/OC).”  

- Importação: dimensão ausente → **warning**, não erro bloqueante (Camada A / Exact).  
- Fator: se comercial ≠ interna e faltar atributo da fórmula → incompleto (já existente) — sem inventar.  
- Dimensão **real** da bobina → volume na entrada, não cadastro.
- **UX (2026-11-10):** no cadastro, Exact/filme/laminação/retalho mostram **programa** por padrão — L×C/gramatura só sob demanda (fator, legado ou “referência de conversão”). TEC/CLD/ADF mantêm **largura** no SKU. Sem mudar schema nem obrigatoriedade.

### O que NÃO muda

- Entrada só via OC → assist → `receber()` / `EstoqueSaldoWriter`.  
- Isolamento `empresa_id`.  
- PA sob encomenda = família + spec (anti-explosão).  
- Sem Focus no fluxo de entrada DF-e.  
- Sem auto-receber.

---

## Refinamento explícito do estudo 32

| Trecho 32 | Novo entendimento |
|-----------|-------------------|
| §2.1 / §12.2 — L×C no SKU | **Revogado para Exact/variável.** Válido só se o fornecedor vender código **fixido** por dimensão estável. |
| Camada A → Camada B | Camada A = SKU operacional. “Camada B” vira **volume**, não milhares de SKU. |
| Estoque em RL qualificado no SKU | Preferir saldo em **M2** (ou M com largura no volume). RL nominal só se o fornecedor faturar assim. |
| Etiqueta + endereço §6 | Mantidos — fases F3–F4; não poluem o cadastro. |

---

## Plano até a conclusão (fases)

Ordem travada. Cada fase fecha aceite antes da próxima. **Não pular.**

### F0 — Norma + cadastro (esta entrega)

- ADR aceita + emendas + regra Cursor.  
- UX/import: dimensões = nominais; sem bloqueio Camada A.  
- Operação: cadastrar insumos MP pelo **material/programa** + de-para `cProd`.

**Aceite F0**

- [x] ADR neste arquivo  
- [x] Emendas UNID / LOTE / ASSIST / backlog  
- [x] Import não bloqueia sem L×C  
- [x] Copy UX sem “máscara de bobina = identidade do SKU”

### F1 — Cadastro operacional + virada de saldo

- Completar SKUs Camada A (lista 32 + Exact Avery) + de-para `cProd`.  
- Inventário/ajuste (AJU) alinhado à ADR de inventário — saldo por SKU; **A03/VIRADA** pode abrir N volumes com L×C via `lote_payload` (mesma semântica do receber).  
- Contagem física do INV (emenda 2026-09-16): sessão QR `END:` + `VOL:` → leituras → rollup Σ volumes → contar1/contar2; local errado → Guardar (sem AJU). Ver `ADR_ESTOQUE_INVENTARIO_AJUSTE.md`.  
- Pontos de pedido dos itens A.

**Aceite F1**

- [x] SKUs Exact (MP-PAP-013…015, MP-FLM-015) + seed  
- [x] De-para Avery canônico (quando CNPJ + SKU existem)  
- [x] Evidência `notas_entrada` (26 SKUs + 77 de-para) via `ProdutoCadastroNfEntradaData` — sem SKU por largura Exact/Fedrigoni/Vertex; tubetes de NF (004–010) retirados  
- [ ] Contagem física / AJU na EMP (operação humana)

### F2 — Entrada multi-volume (rastro → N lotes)

- Assist/receber: **cada** `rastro` → um `estoque_lotes` (qtde = `qLote`).  
- UI de conferência: informar/confirmar `largura_mm` + derivar `comprimento_m`.  
- Soma dos volumes = qtde da linha OC/NF.  
- Humano confirma; sem auto-receber.

**Aceite F2**

- [x] Preview sugere `lotes[]` com todos os rastros  
- [x] UI volumes na OC + `receber()` com N lotes  
- [x] Dimensão real no lote (derivação comprimento)  
- [x] PHPUnit `EstoqueVolumeMultiTest`

### F2.1 — Dimensão Exact a partir de `infAdProd` (NxLxC)

Evidência Avery NF 889513: `infAdProd` traz padrões `4x205x1000` e misturas `1x215x900 | 1x215x1050 | 4x215x1000`.  
`qLote` (m²) = `(largura_mm/1000) × comprimento_m` — amarre **1:1** slot → rastro por área.

- Parser `NfeExactDimensoes`: expandir slots; amarrar por área; sem match → null + warning (humano confere).  
- Assist pré-preenche `largura_mm` **e** `comprimento_m` em `lotes[]`.  
- Heurística legado (`NN MM` / sufixo cProd) permanece como fallback quando não há `NxLxC`.  
- Estoque → aba Lotes: coluna Dimensão; “N volume(s)” no saldo filtra lotes do SKU.  
- Extensão futura (altura/peso/…): JSON `atributos` whitelist no volume — **não** nesta fase (YAGNI).

**Aceite F2.1**

- [x] Parse + amarre por área (`NfeExactDimensoes`)  
- [x] Preview/assist com L×C sugeridos  
- [x] Visão consolidada L×C na aba Lotes  
- [x] PHPUnit unit + feature Exact / mistura

### F3 — Etiqueta / QR do volume

- Etiqueta interna (face colável): **hierarquia texto → QR** — SKU, descrição (comercial se houver), L×C real quando o volume tem medida, `nLote`, NF, data em tipografia legível; QR do volume + HRI do mesmo payload (`VOL:…`, rótulo “Código”) como acessório de confirmação. SKU de revenda ou outro volume sem L×C não imprime `Dim.` nem `NF` vazios.  
- **Sem local na face impressa do volume** — localização é volátil (etiqueta primeiro, Guardar depois; local pode mudar). Endereço vive no sistema (`estoque_lotes` ↔ `estoque_enderecos`); amarre via tela unitária ou `/estoque/guardar`.  
- Rota `/estoque/lotes/:id/etiqueta`.
- **Impressora canônica (reimpressão + unitária):** Elgin L42 Pro Full · mídia **50 × 40 mm**. Layout HTML/`@page` 50×40 mm (uma página = uma etiqueta); impressão browser (sem DomPDF / ZPL no monólito). No driver: escala 100%, sem “ajustar à página”. Métricas de face (mm do QR por família) em `volumeEtiquetaPrint.ts`.
- **Ficha de entrada física (pós-receber):** `/estoque/movimentos/:id/ficha-entrada` — cabeçalho OC/NF + todos os volumes com QR + `xPed`/`nFCI` do espelho. Impressão browser (sem DomPDF no monólito). A ficha permanece em folha A4 de conferência; a etiqueta colável na bobina é a face 50×40 mm (unitária ou reimpressão).

**Aceite F3**

- [x] API etiqueta + QR payload  
- [x] Página de impressão + link na listagem de lotes
- [x] Ficha de entrada (MOV) com QR por volume + link pós-receber / listagem MOV
- [x] Unitária + reimpressão calibradas Elgin L42 Pro Full 50×40 mm
- [x] Face colável sem local (localização só no sistema / Guardar)

### F4 — Localização (WMS leve)

- **Vocabulário de produto (UX):** **Local / Locais**. O código é o número.  
- **Rótulo (`codigo`):** canônico **`L0001`** (L + 4 dígitos, máx. 9999 por EMP), sequencial **por EMP** via `codigo_sequences` prefixo `LOC`. Cadastro e semente geram; operador **não** digita.  
- **Sem prateleira, coluna ou vão** na identidade, no mapa, na etiqueta e na API. Colunas SQL permanecem nulas.  
- **Compatibilidade:** `END:…:L########` e `END:…:P########` do **mesmo número** ainda resolvem (`codigoCompativel`). Código de malha `Pxx-Cxx-Lxx` não resolve — reimprimir essa etiqueta.  
- **Conjunto inicial:** L0001–L0072. `POST /estoque/enderecos` sem posição cria o próximo número.  
- Inativar tira do mapa e do Guardar; não se apaga a linha (o volume continua no `endereco_id`). O número inativo **não** é reaproveitado.  
- QR do local: payload `END:{empresa_id}:{id}:{codigo}` (espelho do `VOL:…`). Resolução por `id` + EMP; segmento `codigo` = checksum (L atual, L######## ou P######## do mesmo número).  
- Vínculo volume ↔ endereço por `endereco_id` (não pelo texto do rótulo).  
- Comando `erp:seed-estoque-enderecos` (cria os 72 que faltarem; alinha `P########` / `L########` e código de malha → `L####` no mesmo id; **não** reativa número inativado; **não** desativa local criado além do conjunto).  
- **Etiquetas dos locais:** `/estoque/enderecos/etiquetas` — face: **`L####` herói** (e o nome, se houver) + QR `END:` acessório.  
  Canônico: **Elgin L42 Pro Full · 50 × 40 mm** (mesmo canal/driver do volume F3; uma face = uma etiqueta).  
- **Reimprimir volumes:** `/estoque/lotes/etiquetas` (filtro “sem local”).  
- **Guardar:** `/estoque/guardar` — duas ordens de leitura no chão (mesma API 1:1):  
  - **Volume → local** (padrão): monta **fila** de 1+ `VOL:…` → confirma `END:…` → **Guardar** (vínculo só no confirmar).  
  - **Local → volume**: confirma `END:…` → monta fila de 1+ `VOL:…` → **Guardar**.  
  Em ambas: leitura **não** amarra; N volumes = N `POST /estoque/guardar` sequenciais; falha parcial mantém pendentes na fila. Resolve via `GET …/volumes/por-qr` e `GET …/enderecos/por-qr`. Leitor USB / paste. Sem app dedicado (BL-097 fora).

**Aceite F4**

- [x] Tabela `estoque_enderecos` + seed 72 locais (6×4×3)  
- [x] Vincular lote → local na etiqueta  
- [x] PHPUnit gabarito + vínculo  
- [x] Impressão QR dos locais + resolve `END:`  
- [x] Tela Guardar (volume ↔ local, duas ordens) + reimpressão de volumes
- [x] UX Local/Locais — código `L0001`, sem prateleira (emenda 2026-10-16; rótulo 4 dígitos 2026-12-08)
- [x] Mapa de ocupação (`GET /estoque/mapa` + `/estoque/mapa`) — célula = local sequencial; drill-down volumes; só leitura
- [x] Cadastro do próximo local (`POST`/`PATCH /estoque/enderecos`); seed preserva o que passou de L0072

### F5 — Reposição → OC → ciclo fechado

- Necessidade a partir do saldo/ponto de pedido (`/compras/reposicao`).  
- OC reflete pedido ao fornecedor; NF amarra OC; F2–F4 fecham o ciclo físico.

**Aceite F5**

- [x] Reposição existente intacta (mínimo → OC)  
- [x] Ciclo documentado nesta ADR (cadastro Exact + multi-volume + etiqueta + local)  
- [ ] Operação: ajustar mínimos + primeira virada na EMP

---

## Atributos JSON permitidos (SKU)

| Chave | Uso |
|-------|-----|
| `largura_mm` | Nominal / fórmula (opcional na Camada A) |
| `comprimento_m` | Nominal do programa (ex. EXACT 1000) |
| `gramatura_g_m2` | Ponte KG↔M2 |
| `programa_compra` | Texto curto: `EXACT 1000`, `EXACT 1500`… |
| `camada_cadastro` | `A` (já usado no seed) |
| `grupo_estoque` | GG da máscara de estoque (já usado) |

Dimensão **real** do volume: campos no lote/payload (F2) — não misturar no SKU como identidade.

---

## Proibido (regressão)

1. Explodir SKU por cada L×C do Exact.  
2. Tratar dimensão nominal do cadastro como estoque físico da bobina.  
3. Entrada sem OC / segundo writer de saldo.  
4. Auto-receber por causa de `rastro`.  
5. Endereço ou QR no cadastro de produto.  
6. Custeio FIFO no lote.  
7. Remover `cProd`/descrição fornecedor do de-para.

---

## Emenda 2026-09-10 — tubetes físicos (SKU dimensional fixo)

Lista operacional RLP: **1 SKU** = Ø × espessura × comprimento × (c/logo|s/logo) — `ProdutoCadastroTubeteData` (52 itens).

- Compra/estoque: `EMB-TUB-nnn` · UN=UN · sem lote.
- **ORC** permanece só diâmetro do núcleo (`"1\""` / `"1 1/2\""` / `"3\""`) — não escolher comprimento/logo no orçamento.
- Não recriar tubetes genéricos (`TUBETE 1"`) nem os da NF (63×25,7×2…).
- Comprimento cadastrado **literal** (valores curtos tipo `1,8` inclusive); ajuste de unidade = só dados.

## Emenda 2026-09-10 — cadastro autoexplicativo (sem mudar o modelo)

Operação de configuração do cadastro (estudo 32 + vivência Exact):

1. **Nome no estoque** (`descricao_comercial`) é o herói na UI/ficha; **descrição fiscal** permanece obrigatória p/ SPED/NF.
2. **`programa_compra`** editável no form (atributo JSON) — Exact 1000 ≠ Exact 1500.
3. Checklist + lead por família/grupo no formulário — orientação, não segundo saldo.
4. Update de `atributos` **preserva** metadados de seed (`camada_cadastro`, flags) via `ProdutoAtributos::mergeOnUpdate`.
5. Estoque: leitura amigável `N volume(s)` no saldo com lote.

Não altera: dual de unidades, entrada OC→assist→receber, anti-explosão L×C, de-para obrigatório.

---

## Emenda 2026-10-06 — uma geometria, um saldo, volume inteiro

Largura, metro linear e m² são a mesma conta do volume. Kg é a mesma quantidade pesada (gramatura no SKU). Não há segundo saldo.

| Grupo | Saldo oficial | O que varia no volume |
|-------|----------------|------------------------|
| MP-PAP, MP-FLM, MP-LAM, MP-RET | M2 | largura, comprimento e o m² daquele rolo |
| MP-TEC, MP-CLD, MP-ADF | M | comprimento real. Largura identifica o SKU. Se a largura mudar a cada rolo, o SKU passa a M2=M2 |

- Qualquer par suficiente fecha o terceiro (`VolumeGeometria`). Os três informados e divergentes → conferência para; não se escolhe número em silêncio.
- RL continua unidade de nota quando o comprimento do rolo é fixo. Não é o saldo padrão de foil nem de fita.
- Retalho com origem conhecida permanece volume do material de origem. MP-RET é sobra sem origem: um SKU por material, lote obrigatório, medida no volume.
- Baixa de chão desses grupos é bobina inteira (código do SKU), não fração do rolo.
- SKUs já gravados em RL não são reescritos. O padrão novo vale para cadastro novo.

---

## Emenda 2026-10-07 — local do item sem volume

Bobina continua com local no volume (Guardar). Tubete, caixa e demais SKUs sem lote têm **um** local para a quantidade inteira, em `estoque_saldos.endereco_id`.

- O lugar é um `estoque_enderecos`: número `L########`, com nome livre opcional (Garagem, em cima das estantes).
- Marcar ou tirar o local não gera MOV, não altera a quantidade e não cria saldo. Sem saldo, recebe antes.
- SKU com volume recusa esse vínculo — o local de cada bobina segue no Guardar.
- Dois lugares para o mesmo tubete exigem volume (lote ligado de propósito), não um segundo saldo.

---

## Emenda 2026-10-16 — local só com número L########

A prateleira deixa de organizar o almoxarifado. O local é um número sequencial por EMP.

- Código canônico à época: **`L` + 8 dígitos** (`L00000001`). O prefixo interno da sequência continua `LOC`.
- `P########` impresso no mesmo número ainda abre o QR. Malha `Pxx-Cxx-Lxx` não abre: reimprimir.
- Migração reescreve `P########` → `L########` no mesmo id, anula prateleira/coluna/vão e solta o unique da posição. Volume e saldo seguem em `endereco_id`.
- Conjunto inicial: 72 números. Local novo é o próximo número. Inativo não é reutilizado.
- Mapa, etiqueta e Guardar mostram o código. Nome livre continua opcional no mesmo registro.
- No mapa, caixa e tubete com saldo e sem número aparecem para marcar o local ali. A célula passa a listar o item. Marcar não gera MOV nem muda a quantidade.

Não altera: entrada, saldo, MOV, Guardar por QR, isolamento `empresa_id`.

## Emenda 2026-12-17 — hierarquia da face (texto > QR)

Na Elgin 50×40 o operador lê a identidade à distância de braço; o leitor só confirma.

- **Princípio:** tipografia (SKU / `L####` / modelo PA) é o herói; QR é acessório de scan.
- **Layout:** QR compacto **no topo** (centrado); texto **em largura total** (borda a borda), com wrap — sem coluna lateral que corte a meta.
- **Métricas canônicas** (`VOLUME_ETIQUETA_FACE` em `volumeEtiquetaPrint.ts`): VOL / END / PA ≈ **12 mm**; quiet zone 2 módulos; raster único via `volumeEtiquetaQrOptions()`.
- CSS espelha via `--etiq-vol-qr` / `--etiq-vao-qr` / `--etiq-pa-qr` (injetados em `enableVolumeEtiquetaPrintMode`).
- **Não altera:** mídia 50×40, payloads `VOL:` / `END:` / `BOB:` / `CX:`, HRI, ficha A4 de entrada, motor de estoque.

## Emenda 2026-12-08 — rótulo L#### (menos zeros)

Legibilidade do código impresso sem mudar a identidade (`endereco_id`).

- Código canônico **`L` + 4 dígitos** (`L0001` … `L9999`). Prefixo interno `LOC` inalterado.
- Migração **nova** reescreve `L########` / `P########` → `L####` **no mesmo id**; FKs de lote/saldo/ajuste/leitura permanecem.
- Leitura dual: checksum do QR aceita `L####`, `L########` e `P########` do mesmo número. Malha `Pxx-Cxx-Lxx` continua rejeitada.
- Texto no formato de código sequencial **não** vira nome livre (Garagem): ou resolve o local ou 422.
- Capacidade explícita: 9.999 números por EMP; alocação além disso falha com validação (não trunca).
- Conjunto inicial e seed: L0001–L0072. Etiquetas novas imprimem `L####`; as coladas com 8 dígitos seguem válidas até reimpressão opcional.

Não altera: entrada, saldo, MOV, Guardar por QR, isolamento `empresa_id`.

---

## Emenda 2026-11-10 — partida na OP (volumes filhos)

Baixa de chão continua **bobina inteira**. Quando a OP consome uma faixa mais estreita que o volume pai (refile), as sobras físicas nascem como **volumes novos do mesmo SKU** no `ENTRADA_SOBRA` (origem conhecida — não MP-RET), com L×C fechados por `VolumeGeometria`, local via Guardar e etiqueta `VOL:` (F3). Norma: [`ADR_PRODUCAO_PARTIDA_BOBINA.md`](ADR_PRODUCAO_PARTIDA_BOBINA.md). Sem segundo writer e sem explodir SKU por medida.

---

## Rastreio no código / docs

- Unidades: `ADR_UNIDADES_PRODUTO.md` · `ProdutoBobinaDimensoes` · `produtoBobinaDimensoesUi.ts`  
- Lote: `ADR_ESTOQUE_LOTE_VALIDADE.md` · `ProdutoLotePolitica` · `estoque_lotes`  
- Entrada: `ADR_ENTRADA_XML_ASSIST.md` · `EstoqueEntradaXmlService` · `NfeExactDimensoes` (F2.1)  
- Partida OP: `ADR_PRODUCAO_PARTIDA_BOBINA.md`  
- Regra Cursor: `.cursor/rules/produto-insumo-volume.mdc`  
- Backlog: BL-094… (fases F1–F5)

Alterar esta ADR exige decisão explícita (Direção + domínio industrial + engenharia).

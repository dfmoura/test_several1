# ADR-015 — Estoque: volumes (rolos) com quantidade variável

**Status:** Aceito  
**Data:** 2026-12-01  
**Módulo:** Estoque · Entrada · (eco futuro Venda/FAT)  
**Inspiração:** `../43` ADR unidades + insumo×volume + PA embalagem — **sem** copiar produção/WMS  
**Evidência:**
- NF-e **6863** RLP (`301A3G333N`) — UN = etiqueta · 10.000 / 5.500 / 5.550 = rolos 1000+500+550  
- NF-e **6881** RLP (mesmo `cProd`) — UN = **rolo** · 53 UN @ R$ 92,34 = **53 rolos × 1000** etiquetas

---

## Contexto

Fornecedor fatura etiquetas em **UN**. Fisicamente chegam **rolos** cuja quantidade de etiquetas **não é padrão fixo** (pode ser 1000, 500, 550…).

O LITERP precisa:

1. Entrar estoque fiel à NF (UN).
2. Permitir cadastrar/manusear **rolos com qtde diversa**.
3. Vender depois em **UN** ou **por rolo**, sem mentir no fator do SKU.
4. Preservar faturamento, NF-e, transporte e identificação.

---

## Decisão (canônica)

Três grandezas **nunca fundidas**:

```
SKU / saldo / preço / item NF ……… etiquetas (UN)     ← unidade interna
Físico manuseável ………………… rolo = estoque_volumes  ← qtde variável por volume
Logística / transp NF …………… qVol / espécie          ← frete (eixo aparte)
```

| Camada | Onde | Papel |
|--------|------|--------|
| **SKU** | `produtos` | 1 material · de-para `cProd` · `unidade_interna = UN` (típico) · fator só se conversão **fixa** |
| **Saldo** | `estoque_saldos` via **MOV único** | Continua flat em UN; Σ volumes disponíveis **eco**, não segundo saldo |
| **Volume (rolo)** | `estoque_volumes` | 1 linha = 1 rolo físico · `qtde` = etiquetas daquele rolo (unidade interna) |
| **Transporte** | DFS / `transp` | Caixas/fardos — **não** é estoque de rolo |

### Entrada (fase 1 — esta ADR / BL-022 + emenda BL-022b)

```
Confirmar NF (humano)
  → escolhe interpretação da qCom da linha (obrigatório se declarar rolos)
  → MOV ENTRADA_COMPRA sempre em etiquetas (unidade interna)
  → composição de rolos → N volumes
  → sem volumes + modo ETIQUETAS: fluxo flat (qCom = etiquetas)
```

#### Interpretação da `qCom` do XML (`qcom_significa`)

O mesmo `cProd` / `uCom=UN` pode significar etiqueta **ou** rolo (evidência 6863 × 6881).  
**Proibido** gravar fator 1000 permanente no SKU.

| Modo | Significado de `qCom` | Validação da composição | Qtde do MOV (interna) |
|------|------------------------|-------------------------|------------------------|
| **ETIQUETAS** (default) | Já é etiquetas | Σ (rolos×etiq) = qCom×fator | = qCom×fator |
| **ROLOS** | É quantidade de rolos | Σ rolos = qCom · conteúdo por rolo informado | = Σ etiquetas dos volumes |

Custo unitário do MOV: `vProd ÷ qtde_interna` (nunca `vProd ÷ 53` quando 53 são rolos).

UX de composição (não explode SKU):

| Entrada UX | Expande para |
|------------|--------------|
| 10 rolos × 1000 | 10 volumes `qtde=1000` |
| 5 × 1000 + 1 × 500 | 6 volumes |
| 53 × 1000 (modo ROLOS, qCom=53) | 53 volumes · MOV 53.000 |

### Venda / FAT / NF (fase 2 — BL-023 / BL-024)

Três grandezas na saída (espelho do `43` PA embalagem):

| Camada | Campo | Papel |
|--------|-------|--------|
| Picking | `venda_item_volumes` | Rolos escolhidos |
| Comercial / NF item | `venda_itens.qtde` | **Etiquetas** = Σ volumes |
| Frete | `vendas.n_caixas` (+ espécie) | `transp/vol` |

- Venda flat (sem volumes) permanece válida.
- Status volume: `DISPONIVEL` → `RESERVADO` (VEN CONFIRMADA) → `BAIXADO` (NF oficial) · cancel/estorno devolve `DISPONIVEL`.
- NF: `qCom` etiquetas · `infAdProd` detalha rolos · `qVol` = caixas.
- Preço da linha = R$/etiqueta.

### O que NÃO muda

- Writer único `EstoqueMovimentoService`.
- Idempotência MOV por documento+item.
- FAT não espera SEFAZ; stub não baixa.
- Pasta `../43` intocada.
- Sem fator RL=1000 no SKU.

---

## Schema (mínimo)

`estoque_volumes`:

| Campo | Nota |
|-------|------|
| `codigo` | `VOL-#####` sequencial |
| `produto_id` | SKU |
| `qtde` | etiquetas (unidade interna) |
| `status` | `DISPONIVEL` · `BAIXADO` (baixa = fase 2) |
| `documento_entrada_id` / `n_item` | rastreio NF |
| `estoque_movimento_id` | amarra ao MOV de entrada |
| `observacao` | ex. “rolo 550” |

Índices: `(produto_id, status)`, `(documento_entrada_id, n_item)`.

---

## Proibido (regressão)

1. Segundo saldo em RL.
2. `fator_conversao` assumindo rolo padrão quando a NF prova variação.
3. Explodir SKU por tamanho de rolo (500 / 1000 / 550).
4. Volume alterar `estoque_saldos` fora do MOV.
5. Auto-criar volumes no upload sem humano.
6. Usar `qVol` de transporte como estoque.

---

## Aceite (BL-022)

- [x] ADR + emenda ADR_006 + modelo de dados + BL
- [x] Confirmar sem composição = comportamento atual
- [x] Confirmar com composição inválida (Σ ≠ qCom) → 422, sem MOV
- [x] Confirmar cenários 10×1000 / 5×1000+500 / 5×1000+550 → volumes + saldo UN
- [x] Estoque lista saldos com “N rolo(s)” quando houver volumes DISPONÍVEIS
- [x] Sem alteração em venda/FAT/SEFAZ nesta fatia

### Emenda 2026-12-01 — BL-022b (modo ROLOS na qCom)

- [x] `qcom_significa=ETIQUETAS|ROLOS` na conferência
- [x] NF 6881: 53 rolos × 1000 → MOV 53.000 + 53 volumes; custo = vProd/53000
- [x] Regressão NF 6863 (modo ETIQUETAS) intacta
- [x] Sem fator 1000 no SKU; sem segundo saldo

### Emenda 2026-12-01 — entrada manual (AJUSTE) com rolos opcionais

Paridade com a conferência de NF, sem inventar writer novo:

- `POST /estoque/ajustes` (sentido `entrada`) aceita os mesmos campos opcionais: `qcom_significa`, `composicao`, `volumes`.
- Sem composição → AJUSTE flat idêntico ao pré-emenda (dados e comportamento preservados).
- Com composição → `resolverParaEntrada` + MOV `AJUSTE` + `criarNaEntrada` (documento_entrada_id nulo).
- Modo ROLOS: custo informado = R$/rolo → convertido para R$/etiqueta no MOV (eco NF 6881).
- Saída manual **não** declara/baixa volumes nesta emenda.

### Emenda 2026-12-29 — unidade do SKU de etiquetas

Fornecedor que fatura em `RL` fazia o SKU herdar `RL`, e a NF-e de saída declarava etiquetas como rolos.

- Entrada (NF ou ajuste) com rolos declarados: SKU em unidade de rolo (`RL`, `ROLO`, `BOBINA`…) passa para `UN`. Fator, saldo e custo não mudam; a unidade do fornecedor fica no XML de compra.
- Produtos sem rolos mantêm a unidade original (ex.: `L`).
- Emissão de NF-e é barrada se um SKU com rolos ainda estiver em unidade de rolo.
- XML e DANFE usam a mesma unidade (`UnidadeEtiqueta::daNfe`). DANFE de nota já emitida mostra a unidade do XML autorizado.
- Correção de cadastro existente: `php artisan produtos:unidade-etiqueta --aplicar` (auditado como `produto.unidade_etiqueta`).

## Fases seguintes

| BL | Escopo |
|----|--------|
| BL-023 | Venda por rolo (picking) · baixa volume na NF oficial |
| BL-024 | Eco FAT/NF `infAdProd` + qVol transporte |
| BL-025 | Etiqueta/QR `VOL:` lite — só se operação pedir |

Alterar esta ADR exige emenda datada (Direção + domínio + engenharia).

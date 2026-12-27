# ADR — Item de revenda no ORC (SKU REV, sem OP)

**Status:** Aceito  
**Data:** 2026-09-23  
**Contexto 43:** comercial · ORC → PED → FAT → ENT  
**Norma:** `ADR_OPERACOES_SAIDA.md` · `ADR_ORC_ITENS.md` · `ADR_PRODUCAO_PED_OP_ESTOQUE.md` · `MAPA_FLUXO_POS_ORC.md` · `MAPA_FATURAMENTO.md`  
**Preserva:** motor R1–R20 · isolamento `empresa_id` · um escritor de saldo · NF dona da `SAIDA_VENDA`

---

## Contexto

O mapa já prevê `REVENDA → separação (sem OP)`. O PED já tem `necessidade=REVENDA`, a OP já recusa o que não é `PRODUCAO`, o FAT já classifica `1.01.02` e a NF já baixa REV.

O ORC, porém, só cotava etiqueta (motor) ou serviço. Sem item de revenda no wizard, o trilho não nascia. Faltar um gesto de **separação** no PED deixava o item eterno em `PENDENTE` — o FAT não abre.

---

## Decisão

Revenda é **posição do ORC**, não quarto `tipo_operacao`. Cabeçalho permanece **Venda de Produto** (`INDUSTRIALIZACAO`). Cada item escolhe:

| Item | Origem | Preço | PED | Chão | Pronto para FAT |
|------|--------|-------|-----|------|-----------------|
| Etiqueta | catálogo ORC + R1–R20 | motor | `PRODUCAO` · `PA-ETQ` | OP | concluir OP |
| Revenda | SKU família `REV` da EMP | comercial explícito (`preco_tabela` sugere) | `REVENDA` · grupo do SKU | **proibido OP/OS** | **Estoque · A separar** (volumes + local + QR) |

```
só REV:   ORC → PED LIBERADO → Estoque · A separar → PRODUZIDO → FAT → ENT
misto:    linhas PRODUCAO → OP → A buscar → Embalagem PA (rolos);
          linhas REVENDA → A separar (só pegar o volume);
          PED pronto → caixas do pedido (uma vez) → FAT → ENT
          PED PRODUZIDO só quando todas as linhas prontas
```

### Emenda — porta canônica do almoxarifado (BL-119)

A preparação física da revenda **não** é um documento `PREP-`/`CART-`/`REQ-` e **não** baixa saldo. Porta canônica:

| Porta | Quem | Ação |
|-------|------|------|
| PED | Comercial | CTA **Separar no estoque** → `/estoque/separacoes/:pedidoItem` |
| Estoque · **A separar** | Almoxarifado | Preview FEFO + marcar N volumes (local + QR); ficha impressa; confirmar |
| Confirmar | — | Grava volumes no `snapshot` do PED · item `PRODUZIDO` · **sem** MOV |
| NF-e | Fiscal | Única `SAIDA_VENDA` do SKU REV |

QR = leitura (scan marca; humano confirma) — mesmo contrato de `ADR_PRODUCAO_COLETA_DIRIGIDA.md`. Sem fundir com **A buscar** (OP) nem com expedição BL-115.

### Regras

1. SKU obrigatório, `familia=REV`, `ATIVO`, mesma EMP, **saldo agregado > 0** na oferta nova. MP/EMB/MUC/PA-ETQ **não** entram como revenda. Item já gravado neste orçamento permanece se o saldo zerar. A quantidade não trava no saldo e não há reserva. A baixa continua só na NF-e.  
2. Fora do motor R1–R20. Sem faca, geometria, artes, saída da bobina, guia de produção.  
3. `valor_etiqueta` da faixa = total comercial (qtde × unitário + comissão). Sem teto de R$ 10 (isso é do serviço).  
4. `qtde_faturavel` = `qtde_pedida`. Sem tolerância de ±20%.  
5. Baixa de estoque **só** na NF-e autorizada (`SAIDA_VENDA`) — já era.  
6. Comissão: base continua **etiqueta**. REV fora do COM- nesta fatia.  
7. Sem status novo de PED. Sem `OP-REV`. Sem segundo PED.  
8. PED nasce com **N linhas** (uma por posição) — etiqueta, revenda ou misto. OP por linha permanece fatia seguinte.

### UX

- No item: **Etiqueta sob medida** | **Produto de revenda**.
- Revenda: busca por código ou descrição (`GET /orcamentos/revenda-skus`, permissão do orçamento). Só REV ativo da empresa **com saldo**. O id já escolhido neste orçamento continua na busca (`incluir_id`). O preço de tabela só sugere o unitário. Sem número de saldo, lote ou lista de 200 no catálogo.  
- Só-REV: zero chrome de fábrica (sem faca/escada de artes). A cotação é comercial: produto, quantidade e unitário na mesma linha.
- PED: CTA **Separar no estoque** / **Ficha de separação** → `/estoque/separacoes/:pedidoItem`; sem OP/OS.  
- Chão: Estoque · **A separar** — cabeçalho da ficha do item (valores) e formulário de faixa do orçamento para acrescentar ou remover volumes já conhecidos (e ler QR). Sem busca no estoque. Sem debitar.
- Só-REV, na mesma confirmação: SKU `EMB-CX` ativo da EMP e quantidade de caixas (≥ 1). Sem os dois, a separação não confirma e o faturamento não abre. Linha já separada ainda pode registrar a caixa até a NF-e oficial. A baixa da caixa é o mesmo `SAIDA_VENDA` da nota, pelo custo médio. Sem OP e sem bobina.
- Misto (etiqueta + revenda no mesmo PED): A separar só pega e confere o volume. A caixa do envio não nasce nesta porta. Norma: emenda 2026-12-22 abaixo.

## Emenda 2026-12-21 — N produtos de revenda no mesmo ORC

N SKUs de revenda = **N posições** do mesmo `ORC-` (`ADR_ORC_ITENS`). Cada linha continua 1 SKU · 1 quantidade · 1 unitário. Sem lista aninhada no snapshot de um item. Sem segundo PED.

| Caso | UX |
|------|-----|
| Só revenda | Sem guias de item. Seção **2. Produto de revenda**: cada SKU é uma linha (produto, qtde, unitário, comissão, total). Unidade, descrição, gordura e redução ficam em **Ajustes desta linha**. |
| Etiqueta sob medida | Guia do item: faca, especificação, quantidades e artes. |
| Misto | Guias só das etiquetas + uma guia **Produtos de revenda** com todas as linhas REV. |
| Adicionar | **Produto de revenda** acrescenta a linha abaixo, na mesma lista. No orçamento novo ainda em branco, o mesmo gesto inicia a cotação de revenda. **Item** / **Etiqueta sob medida** abre outra guia de fábrica. |
| Remover / duplicar | Na linha REV, ícones da casa. Na guia de etiqueta, duplicar/remover da guia ativa. Mínimo 1 item. |

Faixa extra no mesmo SKU não é outro produto. Oferta nova de revenda usa uma quantidade. ORC já gravado com N faixas permanece editável na própria linha.

Resultado e detalhe só-REV: lista de produtos (quantidade, unitário e total) — sem guias Item 1…N e sem colunas de faca/arte.

No misto, Composição e Guia espelham as guias do formulário/detalhe: seletor só das etiquetas + uma guia **Produtos de revenda** (sem listar cada REV como aba de fábrica). A Proposta comercial continua com acordeão por posição. Abertura do misto: primeira etiqueta em foco.

## Proibido

1. Quarto `tipo_operacao=REVENDA` no cabeçalho.  
2. Empurrar REV no motor R1–R20.  
3. Abrir OP/OS para revenda.  
4. Inventar PA-ETQ por ribbon/cliente.  
5. Baixar saldo no PED, no separar ou no commit do FAT.  
6. Dois PEDs (um desenho, um de revenda).  
7. Misturar com fase PA+SVC (dois DFS) — REV é a mesma NF-e.  
8. Documento `PREP-` / `CART-` / `REQ-` para a separação.  
9. Fundir A separar com A buscar ou com a ficha de expedição (BL-115).

## Rastreio

- `OrcamentoService::buscarRevenda` · `GET /orcamentos/revenda-skus` · `OrcamentoRevendaPrecificador` · `PedidoService::separarRevenda`  
- `EstoqueSeparacaoRevendaService` · `GET/POST /estoque/separacoes…` · `GET …/volume` (QR)  
- `POST /pedidos/{pedido}/separar-revenda` (legado / atalho sem volumes na UI)  
- Testes: `OrcamentoRevendaPrecificadorTest` · `RevendaOrcAteFaturamentoTest` · `EstoqueSeparacaoRevendaTest` · `OrcamentoTest` (dois SKUs REV)

## Emenda 2026-10-19 — caixa antes de faturar

A revenda sai em caixa, como a etiqueta. No pedido **só-REV**, a escolha (SKU `EMB-CX` + quantidade) nasce em **A separar**, no snapshot `separacoes_revenda`, e trava o faturamento enquanto faltar. Não reutiliza `pa_embalagens` nem bobina. Confirmar não move saldo. A NF-e oficial baixa a caixa no mesmo `SAIDA_VENDA`. Embalagem de etiqueta sem SKU, já confirmada, segue só com aviso.

## Emenda 2026-12-22 — pedido misto: caixas do pedido pronto

No chão, o pedido misto sai junto: a revenda já está no estoque, a etiqueta sai da OP, e as caixas cobrem o **pedido inteiro**. Somar caixa da OP com caixa da A separar conta volume a mais quando a revenda entra na caixa da etiqueta, e impede o total real quando a revenda pede caixa extra.

| Caso | Dono das caixas do envio | Volumes da NF / baixa `EMB-CX` |
|------|--------------------------|--------------------------------|
| Só etiqueta | Embalagem PA de cada OP | Σ `pa_embalagens.qtde_caixas` |
| Só revenda | A separar, por linha | Σ `separacoes_revenda` |
| Misto | **PED**, depois que todas as linhas estão prontas | Só `snapshot.caixas_expedicao_pedido` |

| Gesto | Misto |
|-------|--------|
| A separar | Volumes + local + QR. Sem SKU de caixa. Item `PRODUZIDO`. Sem MOV. |
| Embalagem PA | Continua na OP: conferir os **rolos** e imprimir `BOB:`. Sem SKU de caixa e sem quantidade de envio. O agrupamento `CX:` só etiqueta os rolos. |
| Caixas do pedido | SKU `EMB-CX` + quantidade real do envio (≥ 1). Superfície no PED. Sem menu novo. Sem MOV. |
| FAT | Trava enquanto faltar essa confirmação. Embalagem PA da etiqueta no misto também trava: o pedido só fecha caixa com os rolos já conferidos. |
| NF / ENT / peso | Volumes = quantidade do PED. Tara das caixas = essa quantidade × SKU do PED. Tubete continua das bobinas. |
| Legado | Misto já faturado no modelo antigo (soma) permanece. Misto ainda sem NF passa a confirmar no PED. |

Quem confirma: `producao.escrever` ou `estoque.escrever`. Editável até a NF-e oficial.

**Proibido nesta emenda:** OP de revenda; fundir A separar com A buscar ou expedição; gravar revenda em `pa_embalagens`; segundo escritor; somar de novo as caixas da OP e da A separar no misto confirmado.

## Emenda 2026-12-26 — etiqueta CX: da caixa de envio

A caixa que sai para o cliente ganha face Elgin 50×40, no mesmo QR `CX:` da embalagem de PA. `VOL:` continua sendo o volume de prateleira da A separar. `BOB:` continua sendo o rolo da OP.

| Caso | Dono da quantidade | Identidade `CX:` |
|------|--------------------|------------------|
| Só etiqueta | Embalagem PA | `pa_embalagem_caixas` (inalterado) |
| Só revenda | A separar, por linha | `pedido_caixas_envio`, sequência do PED |
| Misto | PED pronto | `pedido_caixas_envio`, quantidade de `caixas_expedicao_pedido` |

A face descreve o **volume na mão**, no mesmo princípio da embalagem PA.

| Face | O que declara |
|------|----------------|
| `VOL:` de SKU `REV` | SKU, descrição comercial, lote e quantidade. Sem `Dim.` nem `NF` vazios de bobina. |
| `CX:` só-REV | Hero = descrição comercial. SKU numa linha própria. Quantidade desta caixa na linha Qtde. Sem repetir SKU + descrição + quantidade numa frase só. |
| `CX:` mista | Uma linha por conteúdo: quantidade alinhada à esquerda; identidade à direita. PA = `17×17.000` + modelo. Revenda = quantidade + SKU e descrição em linhas próprias quando a caixa tem até dois conteúdos. Hero da mista PA+revenda = nome da etiqueta (o interior fica na lista). `MISTA` quando há mais de um conteúdo. Sem amontoar o interior numa descrição única. |

Ao informar a quantidade de caixas, a tela pede a sugestão de packing (repartição da revenda; rolos em rodízio no misto) sem gravar identidade. Rolo, unidade, caixa e pacote de revenda saem inteiros: 4 RL em 3 caixas vira 2 + 1 + 1, sem fração. KG, metro e milheiro continuam podendo partir. Só-REV: as caixas da linha não passam da quantidade inteira. Com uma caixa, o volume leva o pedido inteiro e não há campo extra. Com mais de uma, o conteúdo sugerido entra no mesmo gesto da confirmação: A separar (só-REV) ou o painel de caixas do PED (misto). No misto a conferência é por caixa: quantidade de rolos de cada modelo e quantidade de cada revenda. Com mais de uma caixa, as primeiras se informam e a última leva o restante. Sem lista rolo a rolo. A face `CX:` imprime na hora o conteúdo gravado. Sem segundo aceite para liberar impressão. Depois da confirmação, o conteúdo continua editável até a NF. Reimprimir não reescreve o packing gravado. Trocar SKU ou quantidade de caixas gera nova sugestão. Sem OP de revenda. Sem gravar REV em `pa_embalagens`. Sem MOV. Reimprimir o lote do PED (`/pedidos/:id/embalagem/etiquetas`) cobre PA, revenda e misto.

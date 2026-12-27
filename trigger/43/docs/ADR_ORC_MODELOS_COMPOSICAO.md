# ADR-039-ORC-003 — Composição operacional dos modelos (nome + % quantidade + valor da arte)

**Status:** Aceito  
**Data:** 2026-08-12 · emenda 2026-09-10 (valor_arte)  
**Contexto 39:** comercial · ORC → PED/OP  
**Norma:** `../32` — `GERACAO_ORCAMENTO.txt` §3.2 / §7.4 · `GERACAO_PEDIDO.txt` · `PRODUCAO_OPERACIONAL_GERENCIAL.txt`  
**Agregação da proposta (N jobs):** [`ADR_ORC_ITENS.md`](ADR_ORC_ITENS.md) — esta composição permanece **dentro de cada item/job**

---

## Contexto

No Excel/estudo 32, **QDADE MODELOS** é escalar de custo (troca de arte + perda). Não há lista de nomes nem percentual de quantidade.

Na operação real, o mesmo serviço com N artes precisa dizer **qual arte**, **quanto de cada** (ex.: 30% maçã verde + 70% abacate) e, comercialmente, o **valor cotado de desenvolvimento de cada arte**. Produção e pedido futuros devem seguir o rateio de quantidade; o total da proposta deve incluir a soma dos valores de arte.

---

## Decisão

Separar **custo de produção**, **composição operacional** e **add-on comercial de arte** no mesmo ORC:

| Campo | Onde | Papel |
|-------|------|--------|
| `modelos` (int ≥ 1) | input do motor | Setup `(N−1)×troca` e perda × N — **inalterado** |
| `modelos_composicao[]` | `input_snapshot` | `{ ordem, nome, percentual, valor_arte, arte_url?, tintas[] }` · Σ% = 100 · **% não** entra nas fórmulas R1–R20 |
| `valor_arte` (R$ ≥ 0 por linha) | em cada item da composição | Cotação comercial da arte; opcional (default 0) |
| `arte_url` (opcional) | em cada item da composição | Visual da arte: `http(s)` externo **ou** ref interna `orc-arte:{empresaId}/{uuid}.{ext}` (upload EMP). **Fora** do motor / preço |
| `valor_artes` (= Σ `valor_arte`) | `result_snapshot` (enrich) | Add-on pós-motor — mesmo padrão de faca nova |

```
modelos (preço produção)  ←→  len(modelos_composicao)  (validado)
modelos_composicao_quantidades[faixa][modelo]  →  PED/OP (fonte da verdade)
% por arte (eco)          →   legado / proposta; sem matriz: equal-split inteiro
                              se % canônicos iguais; senão floor(Q×pct)+resto
Σ valor_arte              →   valor_total_com_faca = valor_total + faca + artes
                              → valor_total_proposta (frete nunca soma)
```

- Sem tabela SQL nova (JSON no snapshot, auditável com o ORC).
- Um item de serviço / PED (grão comercial intacto — alinhado a `CADASTRO_PRODUTOS_VENDA.txt`). A NF-e pode listar **N `det`** do mesmo `PA-ETQ` (um por modelo) — `ADR_NFE_ITENS_POR_MODELO.md`.
- FAT: uma linha comercial de etiqueta por job; mais uma linha por arte com `valor_arte > 0` (`Arte — {nome}`), fixo do job — como faca/matriz. Sem “FAT por arte”.
- Comissão: base continua só em etiquetas — artes **fora** da base (como faca/matriz/frete).
- Proposta pública ao cliente **exibe** a composição (nome + % + valor da arte quando > 0).

### Regras

1. `count(composicao) === modelos`.
2. Cada `nome` obrigatório quando a composição é enviada explicitamente (máx. 120).
3. Cada `percentual` ∈ (0, 100]; soma = 100 (±0,01).
4. Cada `valor_arte` ≥ 0 (nullable → 0). Ausência em ORCs legados = 0.
5. Cada `arte_url` opcional — http(s) ou `orc-arte:…` (upload). Ausência = sem figura. Não altera preço. Proposta/ficha resolvem ref interna para URL assinada (img sem Bearer).
6. Ausência de `modelos_composicao` na API → equal-split legado (compatibilidade / testes); UI comercial sempre envia e exige nomes.
7. Helper `ModelosComposicao::alocarQuantidades` / `equalSplitQuantidades` / `somaValorArte` prontos para PED/OP/FAT (matriz preferida).
8. Cada `tintas` opcional — nomes curtos da arte (máx. 12 × 40). Ausência = []. Não altera preço nem o escalar `cores`.

### UX

- Campo **Modelos** continua na especificação técnica (custo / setup).
- No formulário comercial, **faixas (escada)** e **composição dos modelos** formam **uma seção** (“Quantidades — escada e artes”), com colunas: # · **Fig.** · Modelo (arte) · Natureza · **Cores da arte** · **Valor da arte** · uma coluna de quantidade por faixa (N faixas).
- **Fig.:** overlay (arrastar/buscar SVG/PNG) por linha — opcional; proposta/ficha do cliente: miniatura clicável → overlay de leitura.
- Soma ao vivo das artes no rodapé; % travado em 100% se N=1.
- Detalhe, ficha interna, aba **Proposta comercial** e **link público** mostram a tabela (valor da arte só se algum > 0; figura só se `arte_url`).
- Resultado do cálculo: linha **Artes** nos totais quando `valor_artes > 0`.

**Não** reativar `url_arte` no cabeçalho do ORC (`ADR_ORC_URL_ARTE` permanece retirado da UX).

---

## Consequências

**Agora:** snapshot enriquecido; motor R1–R20 intacto; artes somam no total comercial pós-motor; testes de regressão ORC intactos quando `valor_arte = 0`.

**Futuro (PED/OP):** copiar `modelos_composicao` (incl. `valor_arte`) no snapshot do pedido; OP aloca quantidade por arte.

## Proibido

1. Alterar o motor para precificar por % ou diluir `valor_arte` em papel/hora-máquina.
2. Guardar composição só em `observacao` livre.
3. SKU-por-arte sem ADR de cadastro (NF-e por modelo ≠ novo SKU — `ADR_NFE_ITENS_POR_MODELO.md`).
4. Incluir artes na base de comissão do vendedor.
5. Confundir EMP / stage com “modelo”.
6. Embutir SVG/data-URL no snapshot público (XSS / tamanho).
7. Exigir arte visual para salvar, enviar ou aprovar.

---

## Emenda 2026-09-21 — arte visual por modelo

- `ArteModeloUrl` · `OrcArteModeloService` · upload `POST /orc-arte-modelos` · serve assinado `GET /orc-arte-modelos/{empresa}/{arquivo}`
- UI: `ModeloArteOverlay` / `ModeloArteTrigger` · `ModelosComposicaoEditor` · `ModelosComposicaoTable`

## Emenda 2026-09-25 — cores nomeadas por modelo (`tintas[]`)

Campo **novo** em cada linha de `modelos_composicao`. **Não** é o escalar `cores` (estações R1–R20).

| Campo | Papel |
|-------|--------|
| `tintas[]` | Lista de nomes curtos da arte (Pantone, “Preto”…) · opcional · máx. 12 × 40 caracteres · dedup no modelo |
| — | Fora do motor / preço / SKU / prontidão de envio |

```
ORC (tags na composição) → input_snapshot.modelos_composicao[].tintas
  → ficha interna · ficha-cliente · proposta · link /p/:token
  → PED.especificacao.modelos_composicao
  → OP / ficha de produção
```

- Sem tabela SQL. Legado sem chave = `[]`.
- UX: coluna **Cores da arte** no editor (Enter / vírgula → tag). Eco em chips sob o nome nas fichas.
- Não sincronizar `count(tintas)` com o select de estações (4V, verniz, branco).
- Proibido: sobrecarregar `cores`; guardar só em `observacao`; explodir `PA-ETQ` por tinta.

## Emenda 2026-10-03 — decisão do cliente por modelo

Cada linha nomeada de `modelos_composicao` pode levar `decisao` (`APROVADO` | `REPROVADO`) e `decidido_em`. Ausência = pendente. Sem tabela nova e sem status novo de orçamento. Fora do motor R1–R20.

| Quem | O quê |
|------|--------|
| Cliente no `/p/:token` | `POST …/modelos/decidir` grava só a decisão. Não consome o link. Pode trocar até decidir a proposta. |
| Modal da arte | Botões só nesse link. Ficha, prévia e detalhe mostram o selo. |
| Comercial na edição | Coluna Cliente somente leitura, e só quando alguma arte já foi aprovada ou reprovada. Nome, figura ou cores da linha apagam a decisão. Preço e quantidade preservam. |
| Lista Orçamentos | Contagem só com proposta enviada, visualizada, aprovada ou reprovada. |

Aceite da proposta (servidor e tela):

1. Com modelo nomeado pendente, nem aprovar nem recusar a proposta.
2. Com algum modelo reprovado, só recusar a proposta. A linha permanece; o comercial ajusta a arte e reenvia.
3. Aprovar a proposta exige todos os modelos aprovados.
4. Composição sem nome (legado) não trava o aceite.

Proibido: o comercial gravar a decisão; exigir figura para decidir; recalcular o preço ao aprovar o modelo.

## Emenda 2026-12-15 — matriz canônica + equal-split inteiro

**Problema:** equalizar 3 artes em 30.000 via % (33,33/33,33/33,34) + `floor` gerava **9.999 + 9.999 + 10.002**. O botão «Igualar artes» já usava inteiros (`10000×3`), mas init/sync e fallback %→qty desfaziam o equalize.

**Decisão:**

| Camada | Regra |
|--------|--------|
| `modelos_composicao_quantidades` | Fonte da verdade por faixa × arte |
| Mudança de N / linha ausente | Equal-split **inteiro** (`Q÷N`, resto no último) — nunca pad+resto nem %→qty |
| «Igualar artes» | Continua equal-split inteiro em todas as faixas |
| `%` em `modelos_composicao` | Eco derivado da matriz (compat / proposta); não realoca quando a matriz existe |
| Sem matriz (legado) | Se % = equal-split canônico → inteiros; senão `floor(Q×pct/100)` + resto (30/70 etc.) |

**Proibido:** tratar % com 2 casas como substituto de quantidade quando o intent é partes iguais; alterar R1–R20 / `qtde_faturavel` por causa do rateio.

Âncora: `30000 ÷ 3 → [10000, 10000, 10000]`.

## Emenda 2026-12-15b — equal-split alinhado a `etiq_por_rolo`

**Decisão:** ao igualar artes (init / «Igualar artes» / fallback % iguais), se `etiq_por_rolo ≥ 1` e há **≥ 1 rolo cheio por arte**, reparte **rolos cheios** e converte de volta a etiquetas; resto parcial (`Q % etiq_por_rolo`) no último.

| Exemplo | Resultado |
|---------|-----------|
| 30.000 ÷ 3 ÷ 1.000 | `[10000, 10000, 10000]` |
| 25.000 ÷ 3 ÷ 1.000 | `[8000, 8000, 9000]` |
| 30.500 ÷ 3 ÷ 1.000 | `[10000, 10000, 10500]` |
| 100 ÷ 3 ÷ 1.000 | fallback `[33, 33, 34]` (rolos insuficientes) |

UX: eco de bobinas por arte + aviso suave se a faixa não fecha em rolos cheios. **Não** altera R1–R20, `qtde_faturavel` nem TIT — só rateio operacional e preview (embalagem continua pós-OP).

## Emenda 2026-12-19 — tamanho da imagem salva no overlay

O overlay da arte (`ModeloArteOverlay`) mostra o tamanho do arquivo **já gravado**: medida e peso. A fonte é o próprio arquivo resolvido por `arte_url`, no escritório e no link do cliente. Sem arte, a linha some.

| Arquivo | Medida |
|---------|--------|
| PNG / JPG / WebP | pixels naturais (`largura × altura px`) |
| SVG com `width`/`height` | valor e unidade do arquivo; sem sufixo = px |
| SVG só com `viewBox` | `largura × altura` do desenho, sem chamar de px |

Peso em B / KB / MB, lido dos bytes servidos. **Não** grava medida nem peso em `modelos_composicao`, **não** entra no motor, no preço nem na prontidão de envio. Trocar ou remover a arte atualiza ou apaga a linha.

## Emenda 2026-12-27 — rodapé da composição alinhado a N faixas

O rodapé do editor segue as colunas reais da tabela, no mesmo contrato da tabela de leitura: **Totais** cobre # até Natureza (e Cliente, se visível); **Cores da arte** fica vazia; **Vlr. Arte** soma na própria coluna; cada faixa tem o total na coluna da faixa. A tabela cresce com N faixas e rola na horizontal dentro do card. Sem mudança de rateio, motor ou snapshot.

## Rastreio

- `App\Support\ModelosComposicao` · `ArteModeloUrl` · `OrcArteModeloService` · `OrcamentoValidationRules` · `OrcamentoAprovacaoService::dtoComercial` · `FaturamentoService::itensArte`
- UI: `orcamentoForm.ts` · `modeloDecisao.ts` · `modeloTintas.ts` · `ModelosComposicaoEditor` · `ModelosComposicaoTable` · `ModeloDecisaoSelo` · `ModeloTintasInput` · `ModeloTintasTags` · `ModeloArteOverlay` · `OrcamentoFormPage` · `OrcamentoPropostaView` · `OrcamentoPublicoPage`
- Testes: `ModelosComposicaoTest` · `modelosComposicaoQuantidades.ts` + `scripts/modelosComposicaoEqualSplit.test.ts` · `ArteModeloUrlTest` · `OrcamentoTest` · `OrcamentoAprovacaoTest`

# ADR-043-PRD-005 — Ficha da OP = etiqueta + kit (carrinho)

**Status:** Aceito  
**Data:** 2026-09-27  
**Contexto:** instalação 43 · reclamações de teste: OP incompreensível  
**Preserva:** `ADR_PRODUCAO_PED_OP_ESTOQUE.md` · `ADR_PRODUCAO_COLETA_DIRIGIDA.md` · `ADR_PRODUCAO_APONTAMENTO.md` · `ADR_PAINEL_COCKPIT.md`

---

## Contexto

O motor PED → OP → `SAIDA_PRODUCAO` → handoff → `ENTRADA_SOBRA` / `ENTRADA_PA` está certo. A superfície misturava PCP, almoxarifado e chão num dossiê (empenho, requisição, complementar, MOV, FEFO). O usuário precisa da **ficha da etiqueta** e de um **kit** para buscar, entregar, produzir, devolver e repor.

## Decisão

```
OP = ficha da etiqueta (herói + jornada + kit)
  kit = materiais[] da OP (sem CART- / REQ-)
    Momento A  ver o que pegar + onde          (empenho leve)
    Momento B  lista de retirada no estoque    (SAIDA_PRODUCAO)
    Entregar   handoff                         (sem MOV)
    Produzir   chão
    Devolver   ENTRADA_SOBRA  (antes de concluir OU na conclusão)
    Repor      nova baixa no mesmo kit
```

| Escolha | Motivo |
|---------|--------|
| **Sem entidade carrinho** | O kit já é a lista viva. Segundo ledger piora o teste. |
| **Três portas** | OP entende; Estoque busca; Produção fecha. Sem mega-tela. |
| **Um CTA** | Só a próxima ação. |
| **Avaria / perda do volume** | Na **OP**, no registro do volume que saiu: **Apontar perda** → marca perda (sem MOV) + escolhe substituto (`SAIDA_PRODUCAO` complementar). |
| **Extra = acrescentar no kit** | Mesmo `materiais[]` + confirmação no estoque. |
| **1 kit por OP** | Pedido com N etiquetas = N fichas. Onda de separação = ADR futuro. |
| **Devolver “Já saiu”** | Antes de concluir: `POST /estoque/retiradas/{op}/devolver` → mesmo `ENTRADA_SOBRA` + `EstoqueSaldoWriter`, reduz `qtde_requisitada`, zera `saida_movimento_id` se voltar tudo. UI na porta estoque **e** na OP se o usuário tem `estoque.escrever` (mesmo motor; sem formulário duplicado para quem só tem produção). Sem estorno inventado, sem segundo writer. Avaria da separação é limitada ao que ainda está fora. |

### Superfície

Duas pessoas, duas telas — o motor é o mesmo.

| Porta | Quem (RBAC) | Mostra | Não mostra |
|-------|-------------|--------|------------|
| OP | PCP (`producao.ler`); confirmar saída exige `estoque.escrever`; fechar exige `producao.escrever` | Cabeçalho da ficha, insumos do kit e, com material já saído, o fecho (etiquetas boas, refugo, tolerância). Depois de concluída: rolos reais e caixas. | Busca na prateleira, grade de consumo no fecho |
| Estoque · **A buscar** | Almoxarifado (`estoque.ler`) | O que **sai da prateleira**. Marca volume e **Confirmar = saiu**. Em **Já saiu**: **Devolver** (bom → `ENTRADA_SOBRA`). Perda/substituto do volume = na OP. | Etiquetas boas, rolos e caixas do PA |
| Produção | — | Sem item de menu próprio. Atalho antigo `/ordens-producao/apontamentos` abre a ordem. | — |

Menu: **A buscar** vive em Estoque (`estoque.ler`). O fecho vive em **Ordens de produção** (`producao.escrever`). O papel PRODUCAO não busca na prateleira.

**Kit (lista):** cada material mostra **quanto a OP precisa** (`qtde_planejada`) e a sugestão FEFO. Bobina: **metro linear da pista do PED** **e** m². Writer e concluir ficam em m². Sem segundo saldo.

Estados do kit: **falta pegar · já saiu · sem estoque**.

### Happy path (obrigatório na UX)

| Passo | Ação |
|-------|------|
| OP | Cabeçalho da ficha do item (formulário + modelos e valores) e, em seguida, os insumos do kit. Acrescenta ou remove volume/unidade **já conhecidos** do estoque, no formulário de faixa do orçamento. Sem busca. Quem tem `estoque.escrever` confirma a saída no mesmo `POST …/confirmar`; quem só lê segue para A buscar. |
| Estoque · A buscar | Por linha: **Saiu** (FEFO/qtde). Rodapé: **Confirmar saída sugerida (N)** → `POST …/confirmar-pendentes`. |
| Overlay (A buscar) | **Outro volume** ou **Devolver** (bom). Não é o caminho feliz. |
| OP · volume já saiu | **Apontar perda** no registro → perda amarrada ao lote (`avaria_lotes`) + baixa do substituto. |

Ficha impressa: link na toolbar. Sem segunda lista embutida na página do chão.

### Como escolher (produto manda)

| Produto | Happy path | Exceção (overlay) |
|---------|------------|-------------------|
| Bobina / papel / filme | FEFO automático | Marca outro volume e confirma |
| Tubete, caixa | Igual ao papel quando o SKU controla volume; senão, qtde | Outro volume do mesmo SKU e confirma |
| Tinta, MUC | qtde planejada · FEFO no writer | Ajusta qtde no overlay |

Não exigir que a soma case o m²/UN planejado. No pedido/saída, a troca de volume em relação ao FEFO segue sem motivo: o MOV registra os volumes escolhidos. Invariante: soma de `volumes[]` = `qtde` da saída. Desfazer, perda, devolução e consumo diferente do previsto continuam com motivo obrigatório.

### Ficha impressa

`/ordens-producao/:id/ficha` é a ordem de flexografia, retrato A4, sem preço. Leitura: ordem (produto, quantidade, máquina, cliente) → impressão (substrato, medida, bobina, faca, saída, tubete, artes) → quanto rodar (etiquetas, metragem, área, acerto, rolos, caixas da faixa travada, cada um com rótulo) → material. A seção Material é uma tabela por grupo. O saldo da bobina (Precisa, Escolhido ou Saiu, Falta, Passa ou Coberto) é uma linha da tabela, com a mesma conta da tela. Situação é a última coluna. Sem item escolhido, a linha ainda sai: nome de origem, quantidade planejada e situação. A escolha do SKU de papel ou acabamento grava `produto_id` no material, sem movimento de estoque. Confirmar saída continua a única baixa. Volume marcado fora do FEFO só entra na ficha depois dessa baixa. O apontado no orçamento entra no grupo, com o Precisa na quantidade. Sem campo editável e sem saldo vivo de prateleira. A tela da ordem repete a impressão numa linha. Sem anilox, clichê, rpm, hora de troca. `faca_posicao` e `coluna_rebobinacao` viajam na especificação do item do PED.

## Proibido

1. Documento `CART-` / `REQ-` ou segundo writer.  
2. Reservar saldo (empenho pesado) sem ADR novo.  
3. Abrir o estoque geral para montar o kit do zero.  
4. Trazer a baixa de prateleira para o fecho da ordem.  
5. Explodir SKU por arte/cliente.

## Emenda 2026-10-12 — grupo da bobina e fecho com papel

Papel e acabamento com grupo de matéria-prima no catálogo nascem na OP sem SKU. A lista oferece só bobinas desse grupo, com saldo, da empresa. Bobina de outro grupo entra com motivo (mínimo 3 caracteres), gravado em `motivo_grupo` e na observação da saída. Sem grupo, o papel fica em item sem cadastro; o texto do orçamento não escolhe SKU. Acabamento sem grupo fica na guia, sem lista de bobina.

Etiqueta cujo snapshot pede papel (m² maior que zero) só conclui com linha PAPEL já saída. Sem essa saída não há entrada de produto acabado. Tinta, tubete e caixa não entram nesse fecho. Snapshot sem papel continua podendo concluir.

Ordem concluída não é recalculada. SKU já gravado e linha já saída não são reescritos.

## Emenda 2026-10-09 — fechar na ordem

A porta **Na máquina** sai do menu. O fecho (etiquetas boas, refugo, tolerância) fica na OP. A grade Material / Saiu / Rasgou / Sobra / Perda / Usou não volta para esse cartão. Sobra e rasgo continuam em Estoque · **A buscar**. Rolos reais e caixas alocadas são o passo seguinte, na mesma ordem, depois de `CONCLUIDA`.

## Emenda 2026-11-03 — fecho por modelo (satélite)

O digitável boas/refugo sai do card da ficha e vai para `/ordens-producao/:id/fechar` — grade por modelo (grão da Ficha da OP). Totais alimentam o mesmo `POST …/concluir`; detalhe em `resultado_modelos`. Norma: `ADR_PRODUCAO_APONTAMENTO.md` (emenda 2026-11-03). Sem PA por arte.

## Emenda 2026-10-20 — fichas de chão (Impressão / Acabamento)

Satélites paisagem da ficha flexo, sem preço e sem mexer no kit. (Substituída pela emenda 2026-10-29.)

| Rota | Quem | Conteúdo |
|------|------|----------|
| `/ordens-producao/:id/ficha-impressao` | PCP / máquina (`producao.ler`) | Identidade do item + parâmetros de impressão |
| `/ordens-producao/:id/ficha-acabamento` | PCP / rebobinação (`producao.ler`) | Mesma identidade + parâmetros de rebobinação |

## Emenda 2026-10-29 — ficha de chão unificada

Um satélite paisagem A4 substitui as duas rotas acima. Toolbar: **Ficha da OP** (rótulo; rota `/ficha-chao` — emenda 2026-10-29c / rótulo 2026-11-01).

| Rota | Quem | Conteúdo |
|------|------|----------|
| `/ordens-producao/:id/ficha-chao` | PCP / chão (`producao.ler`) | Identidade (1×) → Impressão · máquina (bloco completo) → Acabamento · rebobinação (**só exclusivos**: colunas reb., etiq/rolo, rolos, m/rolo) |

Rotas antigas `ficha-impressao` e `ficha-acabamento` redirecionam para `ficha-chao`. Sem repetir Item / metragem / acabamento / tubete / saída na banda de rebobinação (já na impressão na mesma folha). Grão = planilha do PED escopada ao **item da OP** — produção por modelo desde a emenda 2026-10-30. Sem gate de `SAIDA_PRODUCAO`. Sem alterar `/ficha` (flexo + kit).

## Emenda 2026-10-29b — três papéis (histórico)

Separava máquina / pick ticket / materiais. Substituída pela emenda 2026-10-29c (um papel).

## Emenda 2026-10-29c — um papel: máquina + retirada

Toolbar da OP: **Imprimir lista** + **Ficha da OP** apenas.

| Rota | Quem | Conteúdo |
|------|------|----------|
| `/ordens-producao/:id/ficha-chao` | `producao.ler` ou `estoque.ler` | Identidade → Impressão → Acabamento (exclusivos) → **Retirada · prateleira** (ver emenda 2026-10-30) |

`ficha-materiais`, `ficha-impressao`, `ficha-acabamento` e `/estoque/retiradas/:id/ficha` redirecionam para `ficha-chao`. Confirmar saída continua só em Estoque · **A buscar** (ficha é guia; sem segundo writer). Sem prosa FEFO; tabela plana volume a volume.

## Emenda 2026-10-30 — modelos + retirada em m / m² / QR

Grão de **Impressão** e **Acabamento** = `linhasProducaoPlanilhaPorModelo` (1 linha por modelo; setup de faixa repete; rolos rateados) — mesmo da planilha PED, escopado ao item da OP. Identidade: Quant em cada modelo.

**Retirada · prateleira** (ordem de caminhada): Levado · Local · Volume · Material · Dimensão · Levar · M² · Validade (QR removido — emenda 2026-11-01b).

| Coluna | Bobina | Demais (tubete / caixa / MUC) |
|--------|--------|-------------------------------|
| Levar | metro linear do volume | qtde + unidade de estoque |
| M² | área correspondente | — |
| Dimensão | L mm × C m do volume | — |

Writer e `qtde_retirar` permanecem na unidade de estoque (m²). Ficha só apresenta. Sem explodir retirada por arte. Sem segundo writer.

## Emenda 2026-10-30b — Estragou na lista de retirada (supersedida)

Tentativa de avaria em A buscar. Substituída pela emenda 2026-10-30c (perda no volume da OP).

## Emenda 2026-10-30c — Perdeu no volume da OP

Superfície: **Ordens de produção** → kit **O que sai do estoque** → volume **Já saiu** → exceção **Apontar perda…** (abaixo da grade; não na coluna de ação). Status de perda = «Perda» na qtde + **Substituir**.

1. `POST /estoque/retiradas/{op}/avaria` com `volumes[{lote_id,qtde}]` + motivo → grava `avaria_lotes` + `qtde_avaria` (sem MOV; saldo já saiu). Avaria só por `qtde` em SKU com lote também amarra FEFO em `avaria_lotes`.
2. Overlay de escolha → `POST /estoque/retiradas/{op}/confirmar` com `complementar: true` → nova `SAIDA_PRODUCAO` do substituto.
3. Volume em perda some do pool `volumes_a_devolver` (não volta à prateleira). UI de Devolver **nunca** cai em `volumes_baixados` quando o pool está vazio.
4. A buscar mantém só saída FEFO + **Devolver** (bom).
5. **Ficha da OP** Retirada: volumes bons/substitutos = saiu; volume `avariado` = linha **PERDA** (sem checkbox Levado). Sem writer.

## Emenda 2026-11-01 — rótulo **Ficha da OP**

Só copy/UX: botão da toolbar, título do documento impresso e rodapé passam a **Ficha da OP** (família *Ficha do pedido* / *Ficha do cliente*). Rota `/ficha-chao`, redirects legados, motor e conteúdo (impressão · rebobinação · retirada) intactos. Evitar “Impressão OP” — conflita com a seção **Impressão · máquina**.

## Emenda 2026-11-01b — sem coluna QR na Retirada

**Retirada · prateleira** deixa de imprimir QR (`qr_payload`). Colunas: Levado · Local · Volume · Material · Dimensão · Levar · M² · Validade. Identidade do volume continua pelo código **Volume**. QR de etiqueta/estoque (A buscar, etiquetas de volume) permanece. Sem writer.

## Emenda 2026-11-04b — identidade: medida em todos os modelos

Na **Identidade do item** da Ficha da OP, Medida · Largura · Puxada · Material repetem em cada linha de modelo (setup da faca/item — igual à planilha PED). Quant. e Cores continuam por modelo. Sem campo novo.

## Emenda 2026-11-04 — prontidão crítica antes da saída

Linhas de kit **PAPEL** e **ACABAMENTO** (`qtde_planejada > 0`, ainda sem saída) precisam de **SKU escolhido** e **saldo suficiente** antes de qualquer `SAIDA_PRODUCAO` da OP — inclusive parcial de outros itens (caixa, tinta, extra).

| Quem | Onde |
|------|------|
| Motor | `OrdemProducaoService::assertProntidaoCriticaKit` em `requisitarMaterial` e `requisitarPendentes` (422). Complementar (reposição após perda) não reabre o gate. A própria linha crítica pode sair na mesma requisição se já trouxer SKU/volumes. |
| UX | OP (`OpInsumosReservados`) e Estoque · A buscar (`OpKitPainel`): CTA **Confirmar saída** desabilitado + motivo curto. |

Guia apontada (acabamento sem linha de kit) não participa. Fecho da OP (papel já saído) permanece na regra própria. Sem segundo writer.

## Emenda 2026-11-10 — partida / refile (norma)

Bobina com largura **maior** que o papel do PED pode entrar no kit (mesmo SKU, grupos M2): baixa continua **inteira**; sobras (refile + comprimento) nascem como volumes novos no retorno, com local e etiqueta. Medida exata permanece no caminho atual. Norma: [`ADR_PRODUCAO_PARTIDA_BOBINA.md`](ADR_PRODUCAO_PARTIDA_BOBINA.md). Sem segundo writer.

## Emenda 2026-12-17b — desfazer saída + local do kit

| Superfície | Decisão |
|------------|---------|
| **Desfazer saída** | `POST /estoque/retiradas/{op}/desfazer-saida` + motivo · **motor próprio** (não reutiliza Devolver Passa) · compensa efeito líquido por volume (`ENTRADA_SOBRA − SAIDA_PRODUCAO`): devolve pais e remove sobras/acúmulo · zera `qtde_requisitada` + limpa `partida_prevista` · **idempotente** · OP aberta · sem `qtde_avaria` · MOV de auditoria intactos |
| **Local SKU sem lote** | `LocalSaldoCampo` persiste no blur/Enter/botão; hint «ainda não salvo» |
| **Local bobina retorno** | Chave estável `{pai}-{refile\|sobra}` (preview Passa e plano oficial) |
| **Passa · local do pai** | `devolverMaterial` completa locais omitidos com `endereco_id` do volume pai (`completarLocaisComPadraoDoPai`); UX pré-preenche Local (L0012 → sobra) em `OpRetornoBobinas` / `OpEscolhaOverlay` — override explícito permanece |
| **Apontar perda** | Exceção (não compete com Desfazer / Devolver Passa): link «Apontar perda…» abaixo da grade · só volumes ainda em `volumes_a_devolver` · motor `/avaria` + Substituir · bloqueia Desfazer até resolver |
| **Perda · quantidade** | Campo **vazio** ao abrir (não pré-preenche o restante) · preview Passa→Refile→Produção · quadro residual «após perda» quando feriu produção · norma [`ADR_PRODUCAO_PARTIDA_BOBINA.md`](ADR_PRODUCAO_PARTIDA_BOBINA.md) emenda 2026-12-17c |
| **Passa pós-perda** | Com plano pendente, «O que volta» e o KPI Passa usam Σ `area_retorno` — **não** reinventam Passa via Saiu−Precisa (emenda 2026-12-17d) |
| **volumes_baixados** | Líquido por lote (`SAIDA_PRODUCAO − ENTRADA_SOBRA`) · uma linha por volume com qtde &gt; 0 · grade do kit após desfazer + nova saída sem histórico/PRT fantasma |

**Proibido:** apagar `SAIDA_PRODUCAO`; desfazer com perda apontada sem resolver; segundo writer; hide só na UX.

## Emenda 2026-12-17 — caixa fora do kit

Caixa deixa de nascer como linha de `materiais[]` e some da superfície do kit (OP, Imprimir lista, Ficha da OP, A buscar), no mesmo padrão do tubete.

| Camada | Decisão |
|--------|---------|
| Derive | `OpBomDeriver` não cria `CAIXA` nem `nao_casados` de caixa; `qtde_caixas` / medida ficam no snapshot |
| Kit / API | `OrdemProducaoMaterial::foraDoKit` (`TUBETE`, `CAIXA`) — payload, requisitar, confirmar-pendentes, fila |
| Canônico | SKU `EMB-CX` + qtde na embalagem PA após `CONCLUIDA` (`ADR_PA_EMBALAGEM_BOBINA_CAIXA`) |
| Legado | Linha `CAIXA` no banco permanece; só é ocultada e bloqueada na baixa do kit |
| Intactos | Estimativa “Caixas” em quanto rodar; `pa_embalagens`; dedup `SAIDA_VENDA` se já houve baixa antiga |

**Proibido:** hide só na tela; apagar MOV/linhas já baixadas; segundo escritor.

## Emenda 2026-12-21 — metragem e M² por modelo na Ficha da OP

Na tabela **Impressão · máquina** da Ficha da OP (`/ficha-chao`), **Metragem linear** e **M²** passam a ser a fatia da faixa por modelo. Pesos = etiquetas de cada modelo (mesmo rateio dos Rolos). `rateioFechado` fecha no último; o `tfoot` **Totais** soma as fatias e devolve a faixa. Setup (largura do papel, colunas, faca, saída) continua repetindo. Sem recalcular R1/R2. Sem alterar a planilha PED, o kit, a coleta nem a coluna M² da Retirada (área do volume).

## Emenda 2026-12-21b — tubete e saída no Acabamento da Ficha da OP

Na banda **Acabamento · rebobinação**, as colunas **Tubete** e **Saída** entram no fim (depois de m/rolo). Eco do mesmo dado da Impressão (`tubete` + `SaidaEtiquetaBadge` denso). A Impressão mantém as duas colunas. Sem campo novo. Sem alterar planilha PED, kit, artes nem motor. A emenda 2026-10-29 (não repetir tubete/saída na rebobinação) cede neste ponto: o acabamento lê o próprio bloco.

## Emenda 2026-12-21c — Cliente na Ficha da OP sem contato nem endereço

No bloco **Cliente** da Ficha da OP (`/ficha-chao`), permanece **código — nome**. Telefone, WhatsApp, e-mail e endereço saem desta folha de chão. Contato e endereço continuam nas fichas comerciais (PED, planilha, proposta) e em **Imprimir lista**. Sem campo novo. Sem alterar API, helpers de parte comercial, kit, artes nem motor.

## Emenda 2026-12-21d — conferência da Ficha da OP numa faixa

Na Ficha da OP, data/hora e assinatura passam a uma faixa só, duas colunas. Cada lado abre com a data/hora: esquerda **Data/hora inicial** + **Responsável pela impressão**; direita **Data/hora final** + **Responsável pelo acabamento**. Preenchimento à mão. Sem campo no motor. Sem alterar a assinatura da OC nem o CSS global `.ficha-oc-assinaturas`.

## Emenda 2026-12-22 — linha única de conferência na Ficha da OP

A faixa de conferência fica com **uma linha por lado**. Embaixo da linha, à esquerda **Data/hora** e à direita o responsável (**impressão** / **acabamento**). Sem empilhar data e assinatura. Sem campo no motor. Sem alterar a assinatura da OC. A emenda 2026-12-21d cede neste desenho.

## Emenda 2026-12-22b — rodapé da folha operacional da Ficha da OP

Na Ficha da OP, **Cadastrado / Última edição** e **Uso interno · Powered by TRIGGER** formam o pé da folha 1. A folha operacional usa `min-height` da A4 paisagem; o pé desce com `margin-top: auto`. No preview, folha 1 e cada página de artes são cartões A4 separados. Sem `position: fixed`. Sem altura fixa no conteúdo. Artes continuam na página seguinte, sem repetir esse rodapé. Sem alterar outras fichas nem o `RegistroMetaStrip` global.

## Emenda 2026-12-22c — rótulos da conferência na Ficha da OP

Na faixa de conferência da Ficha da OP, o rótulo esquerdo passa a **Data | Hora Início Fim** nos dois lados. À direita, **Responsável pela impressão** permanece; **Responsável pelo acabamento** passa a **Responsável pela rebobinação**. Continua uma linha por lado, preenchimento à mão, sem campo no motor. Sem alterar a assinatura da OC nem o layout da folha. A emenda 2026-12-22 cede neste vocabulário.

## Emenda 2026-12-22d — grades de conferência na Ficha da OP

A faixa de conferência da Ficha da OP passa a duas grades lado a lado, para escrever à mão. Esquerda **Impressão**: Data, H.início, H.fim, Perda m, Acerto m, Ret. m, Assinatura — perda, acerto e retorno em metros lineares. Direita **Rebobinação**: Data, H.início, H.fim, Rolos, Etiq., Assinatura. Uma linha em branco por grade. Sem campo no motor. Sem alterar a assinatura da OC, o rodapé nem as artes. As emendas 2026-12-22 e 2026-12-22c cedem neste desenho.

## Emenda 2026-12-22e — consumo previsto ou real no kit (Já saiu)

Depois de **Confirmar saída** e antes de **Fechar a ordem**, o kit da bobina (papel / acabamento) mostra o consumo previsto. No mesmo bloco, sem cartão novo:

| Superfície | Decisão |
|------------|---------|
| **Padrão** | Previsto. Local + **Confirmar devolução** como hoje |
| **Acerto** | **Manter o previsto** ou **Metros reais** da faixa do papel → recalcula o quadro e «O que volta». Sem MOV |
| **Quem** | `producao.escrever` ou `estoque.escrever`. Devolver continua `estoque.escrever` |
| **A buscar** | Mesmo motor no overlay Devolver |
| **Fecho** | Sem grade de material. Norma: `ADR_PRODUCAO_PARTIDA_BOBINA.md` emenda 2026-12-22e |

**Proibido:** segundo writer; consumo no fecho; MOV ao acertar o metro; layout novo de cartão.

## Emenda 2026-12-22f — impressão da Ficha da OP: pé na folha 1

Na impressão A4 paisagem da Ficha da OP, conteúdo operacional, conferência e pé (**Cadastrado / Última edição** + **Uso interno · Powered by TRIGGER**) fecham a folha 1, com o pé no fundo. A área útil é 198 mm; `min-height` igual a isso empurrava o pé sozinho para a página seguinte. Print: compactar só esta ficha, `min-height` com folga, pé inseparável da conferência. Artes continuam na página seguinte, sem esse rodapé e sem caixa de 198 mm cravada. Preview em cartões A4 permanece. Sem `position: fixed`. Sem alterar outras fichas, motor ou o `RegistroMetaStrip` global. A emenda 2026-12-22b cede neste ponto da impressão.

## Emenda 2026-12-23 — arte e saída lado a lado nas páginas de artes

Nas páginas de artes da Ficha da OP, cada arte ocupa uma linha: **arte à esquerda, figura da saída à direita**, no mesmo quadro, como uma imagem só. Uma arte usa a folha inteira; duas ou mais, 2 linhas por página. Item sem saída mantém a página única ou a grade 2×2. Em todos os casos a altura do quadro vem da folha, nunca da arte: arte vertical não gera página a mais. A folha operacional não muda. Sem campo novo, API, kit nem motor.

## Emenda 2026-12-23b — descrição fiscal na Retirada da Ficha da OP

Na **Retirada · prateleira** da Ficha da OP (`/ficha-chao`), entra a coluna **Descrição fiscal** logo após **Material**.

| Coluna | Fonte |
|--------|--------|
| **Material** | Nome de caminhada do kit (`opKitNome`) — origem do orçamento / papel, como hoje |
| **Descrição fiscal** | `produto.descricao_fiscal` do SKU já escolhido. Sem SKU: **—** |

Colunas: Levado · Local · Volume · Material · Descrição fiscal · Dimensão · Levar · M² · Validade. Texto longo quebra só em Material e Descrição fiscal; Local, Volume, Dimensão e Levar permanecem âncora da caminhada. Sem campo novo, API, kit, motor nem writer. Identidade, Impressão, Acabamento, Imprimir lista, A buscar e a ficha flexo retrato ficam iguais. As listas de colunas das emendas 2026-10-30 e 2026-11-01b cedem neste ponto.

## Emenda 2026-12-24 — conferência por volume e por modelo na Ficha da OP

A faixa de conferência da Ficha da OP deixa a linha anônima e passa ao grão do chão. Continua manuscrita. Sem campo no motor. Sem alterar kit, fecho, artes, assinatura da OC nem o restante da folha.

| Estação | Grão | Impresso | À mão |
|---------|------|----------|--------|
| **Impressão** | 1 linha por volume de bobina (papel, acabamento, extra) | Volume · Material · Dimensão · Saiu m · Cons. prev. · Volta prev. | Cons. real · Perda m · Volta real |
| **Rebobinação** | 1 linha por modelo (mesmo `fecho_modelos`) | Modelo · Etiq. prev. · Etiq/rolo prev. · Rolos prev. | Etiq. real · Rolos real · Etiq/rolo real |

Impressão: Cons. prev. = `C_u_previsto` do plano daquele volume (pista do papel). Volta prev. = corpos do plano (`refile` / `sobra` em L×C). Antes da saída, Cons. prev. e Volta prev. = «—». A ficha não aloca N bobinas no cliente e não lê `C_u_real`. Tinta e MUC ficam na Retirada. Volume em perda = linha **PERDA**. Data, hora e assinatura uma vez por estação. Totais do previsto impressos; totais reais à mão.

Rebobinação: Etiq. prev. = planejado do modelo. Rolos prev. = contagem física (`estimarRolos`); resto imprime `N×etiq + 1×resto`. Os `BOB:` nascem depois, na embalagem PA.

As duas grades ocupam a largura da folha, Impressão e, abaixo, Rebobinação. Célula de escrita permanece, inclusive na linha de totais. Se N estourar, a conferência continua; o pé não se separa sozinho; artes seguem na página seguinte. As emendas 2026-12-22d, 2026-12-22f (folha 1 única) e o desenho lado a lado de uma linha cedem neste grão.

Alterar esta ADR exige decisão explícita (produção + estoque + UX).

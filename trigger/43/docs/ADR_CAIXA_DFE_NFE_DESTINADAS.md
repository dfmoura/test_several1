# ADR — Caixa DF-e (NF-e destinadas ao CNPJ da EMP)

**Status:** Aceito  
**Data:** 2026-09-04  
**Norma:** `ADR_ENTRADA_XML_ASSIST.md` · `ADR_ENTRADA_XML_ESPELHO.md` · `ADR_COMPRAS_ATE_ESTOQUE.md` · `ADR_CERTIFICADO_A1_EMPRESA.md` · `ADR_EMISSAO_NFE_NFSE.md` · `MAPA_FLUXO_POS_ORC.md` · `ADR_IMPLANTACAO_ACEITE.md` · `MODELO_INSTALACAO_MULTI_EMPRESA.md`  
**Preserva:** OC → assist XML → `receber()` · Focus só na **saída** · isolamento `empresa_id` · cofre A1 sem exfiltração

---

## Contexto

A entrada operacional já opera com **upload manual** do XML na OC (assist + humano + `receber()` + espelho). Falta o elo **fisco → ERP**: notas emitidas **contra** o CNPJ da EMP.

O hub Focus **não** é dono do domínio de entrada (ADRs de compras). O cofre A1 por EMP já existe na nuvem (identidade / self-service). Este ADR abre a **caixa estacionária de NF-e destinadas** via **NFeDistribuicaoDFe** (Ambiente Nacional), autenticada com o A1 do cofre — **sem Focus**.

---

## Decisão

```
Compras → Caixa DF-e (estacionária, gate F5_DFE_CX)
  → UI lê só o banco local (leve)
  → “Atualizar” / job enfileira sync DF-e (A1 cofre, nuvem)
  → lotes + NSU + backoff; 1ª hidratação = ano corrente (progressiva)
  → humano escolhe documento
  → amarra (opcional) a OC ABERTA/PARCIAL
  → assist XML existente → receber() → MOV + TIT + nfe_entrada
```

| Escolha | Motivo |
|---------|--------|
| **Área estacionária** (não “puxar só na OC”) | Arquivo operacional do que o fisco disponibilizou; amarração sob escolha |
| **DF-e AN com A1 do cofre** | Canal correto para documentos **destinados**; sem hub Focus |
| **Sync assíncrono / NSU** | UI e request do usuário nunca esperam SEFAZ; delta barato após 1ª carga |
| **1ª carga = ano atual, em fatias** | Escopo de UX + meta de hidratação; sem dump monstro |
| **Amarrar só o que quiser** | Resto fica na caixa (consulta/arquivo); sem entrada sem OC |
| **Reusar assist + `receber()`** | Zero segundo escritor de saldo; humano no loop intacto |
| **Gate `F5_DFE_CX` (onda 5)** | Novo item; **não** redefine `F5_NFE_ENT` (XML na OC continua) |
| **Só homolog/prod + A1 apto** | Local mantém upload manual; bate com A1 só na nuvem |
| **Emissão Focus intocada** | Saída ≠ entrada; cofre ≠ emissor de NF de venda |

### Canal técnico

- Serviço: **NFeDistribuicaoDFe** (Ambiente Nacional).  
- Autorizador estadual (ex. SEFAZ-MG) **não** é o endpoint de download de destinadas.  
- Manifestação do destinatário (ciência / confirmação) entra na fatia posterior da mesma capacidade — não na 1ª UI.

### Performance (obrigatório)

1. Proibido consultar DF-e no login, no boot, no Painel ou no GET da lista.  
2. Lista = metadados locais; XML sob demanda / ao amarrar.  
3. Uma EMP por job; lotes pequenos; backoff em rate limit / indisponibilidade.  
4. Cursor NSU por EMP; após a 1ª hidratação, só delta.  
5. Anos anteriores: sob demanda, mesma fila — não na abertura padrão.

### Superfície

- Menu: **Compras** → **Caixa de NF-e** (notas carregadas do fisco) e **NF-e vinculadas** (espelho já amarrado à OC); rotas estáveis `/compras/nfe-destinadas` e `/compras/nfe-recebidas` (IDs técnicos; rótulo UX ≠ path).  
- Par mental: ambas tratam NF emitidas **contra** o CNPJ da EMP — caixa = carregadas (aguardam ou em vínculo); vinculadas = pós-conferência na OC. Evitar “destinadas/recebidas” na UI (jargão SEFAZ / colide com receber mercadoria).  
- Não painel/cockpit; não hub fiscal genérico de administração.  
- Pré-requisitos de implantação aceitos na EMP: `F0_A1` · `F5_COMPRAS` · `F5_NFE_ENT`.  
- Upload manual na OC permanece plano B eterno; **Depositar XML** na caixa (mesma inbox do A1) cobre go-live sem sync.
- **Download do XML** na lista (`GET …/dfe-documentos/{id}/xml`) quando já estiver no cofre — arquivo oficial; sem nova ida ao AN; escopo `empresa_id` + `compras.ler`.

### Modelo (diretriz)

Persistência por `empresa_id`: NSU/cursor, chave, resumo (emitente, valores, datas), status de vínculo OC, XML privado quando baixado. Chave 44 única por EMP no domínio de entrada (alinhado ao espelho). Sem misturar com `documento_fiscal_saidas` / Focus.

---

## Implantação (ordem travada)

| Fatia | Entrega | Código BL |
|-------|---------|-----------|
| A — Norma | Este ADR + backlog + mapa/continuidade | BL-089 **Feito** |
| B — Caixa local | Modelo + API leitura + UI estacionária + `F5_DFE_CX` | BL-090 **Feito** |
| C — Sync leve | Adaptador DF-e + job/fila + 1ª hidratação ano atual | BL-091 **Feito** |
| D — Amarrar OC | “Usar nesta OC” → assist existente | BL-092 **Feito** |
| E — Manifestação + delta | Ciência/busca XML + sync periódico | BL-093 **Feito** |

Aceite dual via API de implantação (`F5_DFE_CX`) **somente** após a fatia D estável no piloto nuvem.

Piloto: **uma EMP**, homolog primeiro; validar amarrar + `receber()` + espelho iguais ao fluxo manual; só então job periódico e produção.

O job periódico só dispara com o container `scheduler` (`schedule:work`). O container `queue` executa o lote já enfileirado. Sem o `scheduler`, a 06:15 não corre. Em `local` o comando `dfe:sync-delta` continua recusado; a caixa local atualiza por `dfe:importar-xml-pasta`.

---

## Emenda — go-live em rampa (produção)

**Data:** 2026-09-04  
**Roteiro operacional:** `PILOTO_DFE_NFE_DESTINADAS.md` · virada de stage: `DEPLOY_LOCAL_AWS.md` / `make promote-prod`

### Ambiente Nacional = stage do app

| `ERP_STAGE` | AN (`tpAmb` / URL DF-e) | Expectativa na caixa |
|-------------|-------------------------|----------------------|
| `homolog` | Homologação | Integração OK; **lista vazia com cStat 137 é sucesso** — NF-e comerciais reais quase nunca aparecem |
| `production` | Produção | Notas destinadas ao CNPJ da EMP (quando o fisco tiver NSU) |
| `local` | Sync desligado | Só upload XML na OC |

Proibido apontar URL/tpAmb de **produção** com app em **homolog** (ou o inverso) “só para ver nota”. Confunde certificado, auditoria e aceite.

### Rampa

```
Deploy (fix SOAP) → gate F5_DFE_CX em 1 EMP → promote-prod se ainda homolog
  → um “Atualizar do fisco” → amarrar + receber() 1 NF (ou plano B upload)
  → só então liberar mais EMPs do mesmo licenciado
```

### Cooldown pós-cStat 656

Consumo indevido do AN: **não martelar** “Atualizar”. O ERP aplica cooldown configurável (`erp.dfe.cooldown_consumo_indevido_min`, padrão 60) e expõe `pode_sincronizar=false` + mensagem legível até liberar.

### Critérios do piloto (pass / fail)

**Pass:** (a) documentos na caixa **ou** 137 honesto; NSU/status coerentes; UI não fica presa em RUNNING; **e** (b) uma NF amarrada + `receber()` com estoque/espelho iguais ao fluxo manual — **ou** gap XML explícito (“Buscar XML” falhou) + upload na OC documentado.  
**Fail / stop:** 656 recorrente por clique excessivo; job preso sem IDLE; binding/queue quebrados; regressão do envelope SOAP.

### Plano B eterno

Upload de XML na OC permanece. Não vender “baixa todas as NF com XML completo sempre” até o piloto com XML estável.

---

## Emenda — cofre A1

O A1 da EMP passa a ter **dois usos** explícitos (sem abrir emissão própria):

1. **Identidade** — self-service / envio de proposta (`ADR_ATIVACAO_EMPRESA`).  
2. **Assinatura DF-e de entrada** — caixa de destinadas (este ADR).

Emissão oficial de NF-e/NFS-e de **saída** permanece no hub Focus (`ADR_EMISSAO_NFE_NFSE.md`). Proibições do cofre (sem GET do PFX, sem plaintext, `hasEmpresaAccess`) permanecem.

---

## Fora de escopo

- Download / entrada via Focus  
- Entrada sem OC · auto-receber no pull  
- Escrituração / SPED / livro oficial  
- Cancelamento Focus / CCe / emissão própria SOAP  
- Hub rastreio, comissões, fluxo de caixa no menu  
- Sync no Painel ou no boot da instalação

---

## Proibido

1. Auto-receber ou lançar saldo no sync DF-e.  
2. Segundo writer de saldo paralelo a `receber()`.  
3. Usar Focus como dono do download de entrada.  
4. Tratar o cofre A1 como autorização de emissão de saída.  
5. Bloquear a UI / API operacional à espera do fisco.  
6. Promover menu sem gate `F5_DFE_CX` e sem A1 apto em nuvem.  
7. Entrada sem OC “porque o XML já está na caixa”.  
8. Misturar EMP (`empresa_id` do contexto) ou confiar só no header.  
9. Misturar stage do app com URL/`tpAmb` DF-e de outro ambiente.  
10. Ignorar cooldown pós-656 (martelar sync no AN).

---

## Emenda — Forn./Transp. na lista (cadastro via XML)

**Data:** 2026-09-15

| Escolha | Motivo |
|---------|--------|
| Colunas **Forn.** e **Transp.** com ícone (ok / pendente / N/A) | Densidade da tabela; tooltip leva o detalhe |
| Metadados `transp_cnpj` / `transp_nome` / `transp_extraido` no `dfe_documentos` | Lista local sem reler XML a cada GET; alinhado a `emit_*` |
| Hidratação lazy no GET se XML já no cofre e `transp_extraido=false` | **Substituída** pela emenda de 30/09 — backfill fora do GET |
| Cadastro do transportador = mesmo padrão do fornecedor (preview/commit no XML do cofre → `ParceiroXmlImportService`) | Sem segundo escritor de PAR; papel `papel_transportadora` |
| Transportador ausente / sem XML / PF → ícone neutro, sem ação | Evita falso positivo e cadastro inválido |

Alterar este ADR exige alinhamento explícito às ADRs de compras/estoque/A1 e ao estudo 32.

---

## Emenda — montar OC a partir da NF (Caixa)

**Data:** 2026-12-17 · **Emenda:** mesma data (formalizar + vincular)

Processo de compras ainda frouxo: a NF (caixa) chega antes da OC bem montada. Decisão: **Montar OC** a partir do XML — preview + humano → `origem=XML` → **ABERTA** + **amarrar** o mesmo documento. Sem auto-receber.

| Escolha | Motivo |
|---------|--------|
| `POST …/montar-oc/preview` + `POST …/montar-oc` | Mesmo cofre; sem segundo writer |
| Fornecedor + de-para `cProd` → SKU | Reusa cadastros já existentes; gap explícito |
| N dets → 1 linha (cProd) | Alinhado Exact/volume e ao assist de entrada |
| Exact `NxLxC` → `composicao` na OC | Bobinas L×C na linha; qtde = área (M²) via `VolumeGeometria` — evita 180 M ≠ 1000 M |
| Bloqueio Exact + SKU em M | Substrato Exact exige M2/M2 (`ADR_CADASTRO_INSUMO_VOLUME`); preview `unidade_incompativel` |
| qtde/preço = Σ qCom / unitário ponderado | OC próxima da nota no comercial (sem Exact); com Exact, qtde vem da composição |
| Create → `enviar()` → `amarrar()` no commit (1 transação) | NF já existe: “rascunho + enviar ao fornecedor” impede vínculo; ABERTA é o status amarrável; sem OC órfã se o vínculo falhar |
| E-mail fail-soft no enviar | Formaliza mesmo sem SMTP/e-mail do PAR |
| Não chama `receber()` | Estoque/TIT só na conferência humana |
| Frete CIF/FOB com fallback seguro | OC só aceita 0/1; FOB sem transp → CIF + aviso |
| UI Montar só em NOVA/DISPONIVEL | AMARRADA/RECEBIDA: abrir a OC vinculada — sem remontar |
| Cancelar/excluir OC → desamarrar DF-e | Vínculo morto não prende a NF; caixa volta DISPONIVEL para remontar |
| `POST …/desamarrar` | Humano desfaz amarra antes do receber (sem estoque) |

```
Caixa XML → Montar OC (preview) → ABERTA + NF amarrada → assist → receber()
         ↘ cancelar OC / desamarrar ↗ (volta DISPONIVEL; remontar com composição Exact se preciso)
```

**Proibido:** auto-receber; criar OC sem fornecedor/SKU; entrada sem OC; deixar OC só em RASCUNHO sem caminho de vínculo; cancelar OC e manter NF `AMARRADA` órfã.

---

## Emenda — depósito manual de XML na Caixa

**Data:** 2026-12-17

Go-live com processo de compras ainda instável: o XML chega por e-mail/arquivo **antes** do hábito de sync A1. Decisão: **Depositar XML** na mesma caixa (inbox), reusando o motor de `DfeImportXmlLocalService` — sem segundo writer, sem auto-receber.

| Escolha | Motivo |
|---------|--------|
| `POST /dfe-documentos/depositar-xml` (1..N arquivos) | Mesmo cofre/`dfe_documentos` do sync SEFAZ |
| Destinatário = CNPJ da EMP | Isolamento; rejeita XML de outra empresa |
| Situação `DISPONIVEL` + `tem_xml` | Pronto para amarrar → assist → `receber()` |
| Origem `deposito-manual` no `resumo` | Distinto de `import-xml-local` (artisan) e do sync AN |
| Não marca `primeira_hidratacao_completa` | Depósito ≠ hidratação DF-e |
| Upload na OC permanece | Plano B eterno (F5_NFE_ENT) — fluxo direto na ordem |

```
Depositar XML (manual) ─┐
Atualizar do fisco (A1) ─┼─→ Caixa → amarrar OC → assist → receber()
Upload na OC (direto)   ─┘
```

**Proibido nesta fatia:** auto-receber no depósito; entrada sem OC; inventar segundo escritor de saldo.

---

## Emenda — lista da caixa não lê XML

**Data:** 2026-09-30

A hidratação lazy no GET (emenda de 15/09) fazia a abertura da Caixa gravar e abrir XML. Um arquivo lento ou uma falha derrubava a lista inteira, e a UI tratava o erro como caixa vazia.

| Escolha | Motivo |
|---------|--------|
| GET da lista e do detalhe = só colunas já gravadas | Performance obrigatória: a tela não espera cofre nem fisco |
| Sync, busca de XML e import local continuam gravando `transp_*` na hora | Nota nova não depende de backfill |
| Pendência antiga: job `dfe:hidratar-transporte` (lote, fora do request; agenda 06:20) | Um XML ilegível não aborta o lote nem a lista |
| Clique em cadastrar transportador ainda lê **um** XML (preview/commit) | Ação humana, um documento |
| Filtro de ano inclui `data_emissao` nula | Nota sem emissão não desaparece da caixa |
| Falha do GET aparece na tela | Caixa vazia fica reservada a lista realmente vazia |

A linha “Hidratação lazy no GET” da emenda de 15/09 fica substituída por esta.

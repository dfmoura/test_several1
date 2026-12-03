# Backlog — LITERP

Fila desta especificação. **Não** é lido pelo app em runtime (ainda não há app).

## Como usar

| Modo | Frase | Efeito |
|------|--------|--------|
| Registrar | `Só coloca no backlog, não altere código.` | Atualiza BL neste arquivo |
| Especificar | `Só docs / ADR` | Evolui MD sem implementar |
| Executar | `Execute somente a BL-XXX. Não expandir escopo.` | Implementa só aquele item |

Prioridade: **P0** bloqueante → **P1** importante → **P2** desejável → **P3** ideia  
Status: `Backlog` · `Pronto para executar` · `Em andamento` · `Feito`

## Próximo ID

`BL-026`

---

## Itens

### BL-022 · [estoque] Volumes (rolos) na entrada — qtde variável
- **Status:** Feito
- **Prioridade:** P0
- **Depende de:** BL-006 · ADR_015 · emenda ADR_006
- **Aceite:** MOV/saldo UN intactos; composição opcional Σ=qCom; cenários 10×1000 / 5×1000+500 / 5×1000+550; UI Entradas+Estoque; sem venda/FAT nesta fatia
- **Entrega:** `estoque_volumes` · `EstoqueVolumeService` · confirmar com `composicao` · GET `/estoque/volumes` · UI Receber NF + Estoque · PHPUnit `EstoqueVolumeServiceTest`
- **Não faz:** segundo saldo RL · fator 1000 no SKU · clone WMS do `../43` · baixa volume na saída

### BL-022b · [estoque] Conferência qCom = etiquetas | rolos (NF 6881)
- **Status:** Feito
- **Prioridade:** P0
- **Depende de:** BL-022 · ADR_015 emenda
- **Aceite:** modo ROLOS → MOV = Σ etiquetas · Σ rolos = qCom; NF 6881 53×1000; regressão 6863; UI modo A/B
- **Entrega:** `qcom_significa` · `resolverParaEntrada` · UI select Etiquetas/Rolos · fixture `lab-nfe-rolos-bopp-6881.xml` · PHPUnit
- **Não faz:** fator fixo 1000 no SKU · venda/FAT

### BL-023 · [venda] Vender por rolo (picking de volumes)
- **Status:** Feito
- **Prioridade:** P0
- **Depende de:** BL-022 · ADR_008 · ADR_015
- **Aceite:** linha VEN em UN = Σ volumes; RESERVADO no confirmar; UI rolos+etiquetas+caixas; flat intacto
- **Entrega:** `venda_item_volumes` · embalagem na venda · `VendaService` picking · UI Vendas · PHPUnit `VendaVolumesTest`

### BL-024 · [fat] Eco rolos em NF / transporte
- **Status:** Feito
- **Prioridade:** P0
- **Depende de:** BL-023 · ADR_009 · ADR_015
- **Aceite:** qCom etiquetas; infAdProd rolos; qVol=caixas; BAIXADO na NF oficial; estorno libera
- **Entrega:** `NfeXmlBuilderLite` infAdProd+transp/vol · baixa/libera volumes no `NfeSaidaService`

### BL-025 · [estoque] Etiqueta/QR VOL: lite
- **Status:** Backlog
- **Prioridade:** P3
- **Depende de:** BL-022

### BL-001 · [docs] Estrutura canônica MD do LITERP
- **Status:** Feito
- **Prioridade:** P0
- **Aceite:** README + docs 00–10 + ADRs + domínio + mapas + ux + ops presentes; pasta 43 intocada

### BL-002 · [arch] Bootstrap repositório Docker (Compose, Makefile, .env.example)
- **Status:** Feito
- **Prioridade:** P0
- **Depende de:** BL-001 · ADR_011
- **Aceite:** `make up` sobe nginx/api/web/mysql/redis/worker; health ok; sem código de domínio ainda
- **Entrega:** Laravel 13 API + React/Vite SPA + Redis fila/cache + OpenSSL legacy A1; portas locais 8057/8050/33057/63057 (sem colidir com `../43`); `/api/v1/health` ok

### BL-003 · [empresa] Cadastro singleton + consulta CNPJ API free
- **Status:** Feito
- **Prioridade:** P0
- **Depende de:** BL-002 · ADR_001
- **Aceite:** 1 empresa; segundo CNPJ recusado; ficha fiscal mínima; checklist aptidão
- **Entrega:** Sanctum SPA + seed admin + BrasilAPI + telas Login/Painel/Empresa; roteiro `docs/ops/ROTEIRO_TESTE_LOCAL.md`

### BL-004 · [a1] Cofre certificado A1
- **Status:** Feito
- **Prioridade:** P0
- **Depende de:** BL-003 · ADR_002
- **Aceite:** upload/validação/metadados; sem GET binário; OpenSSL legacy; CNPJ×cert em prod
- **Entrega:** cofre cifrado + materializar/liberar + UI `/certificado-a1` + fixture lab `docs/fixtures/lab-a1-cnpj-bb.pfx` (senha `LabA1@57`)

### BL-005 · [entrada] Upload XML NF-e + preview + espelho
- **Status:** Feito
- **Prioridade:** P0
- **Depende de:** BL-003 · ADR_003 · ADR_004 · ADR_005
- **Aceite:** parse itens/emitente; sem auto-estoque
- **Entrega:** `documentos_entrada` + parser NF-e + upload/list/detail + UI `/entradas` + fixture `lab-nfe-entrada.xml`; chave única; sem MOV

### BL-006 · [entrada] Confirmar entrada → fornecedor + produto + MOV
- **Status:** Feito
- **Prioridade:** P0
- **Depende de:** BL-005 · ADR_006
- **Aceite:** humano confirma; só estoqueáveis movimentam; de-para cProd
- **Entrega:** PAR/SKU/de-para + EstoqueMovimentoService + POST confirmar + telas Entradas/Estoque; 2ª confirmação bloqueada

### BL-006b · [entrada] Sem interesse + preparação pré-estoque + de-para explícito
- **Status:** Feito
- **Prioridade:** P0
- **Depende de:** BL-006 · padrão `43` (sem-interesse / from-nfe lite)
- **Aceite:** ignorar/reabrir sem apagar; cadastrar fornecedor e SKU/de-para sem MOV; confirmar com `produto_id` opcional
- **Entrega:** `EntradaPreparacaoService` · rotas ignorar/reabrir/garantir-fornecedor/preparar-itens · UI conferência em Receber NF

### BL-007 · [entrada] Upload/parse NFS-e (fornecedor, sem estoque mercadoria)
- **Status:** Backlog
- **Prioridade:** P1
- **Depende de:** BL-005 · ADR_010

### BL-008 · [dfe] Caixa DF-e + sync A1 (homolog/prod)
- **Status:** Feito (onda B/C local-safe)
- **Prioridade:** P1
- **Depende de:** BL-004 · ADR_003
- **Aceite:** lista local; sync async; amarra ao fluxo de conferência
- **Entrega:** `dfe_sync_estados` · `DfeCaixaService` · job/queue · `POST /entradas/caixa/sync` · UI Atualizar · `dfe:importar-xml-pasta` · adapter local (sem SEFAZ)
- **Pendente:** adapter NFeDistribuicaoDFe real (homolog) — BL-008b / junto BL-020 infra AN

### BL-008b · [dfe] Adapter AN NFeDistribuicaoDFe (homolog)
- **Status:** Feito (lite)
- **Prioridade:** P0
- **Depende de:** BL-008 · A1 apto · ADR_003
- **Entrega:** `SefazNfeDistribuicaoClient` + `SefazDfeDistribuicaoAdapter` · `DFE_DRIVER=sefaz|fake` · consChNFe para completar resNFe · download XML entrada · UI “Atualizar do fisco”

### BL-009 · [cadastro] Cliente fiscal apto a NF-e
- **Status:** Feito
- **Prioridade:** P0
- **Depende de:** BL-003 · ADR_007
- **Aceite:** checklist item a item; CNPJ free preenche e humano corrige; CPF/CNPJ válidos
- **Entrega:** `ind_ie_dest` em PAR · `ClienteAptidao` · `/api/v1/clientes*` · UI `/clientes`
- **CEP (extensão):** `GET /consulta/cep/{cep}` · ViaCEP+BrasilAPI+OpenCEP · auto-fill em Cliente/Fornecedor/Empresa

### BL-010 · [venda] Venda a partir do estoque
- **Status:** Feito
- **Prioridade:** P0
- **Depende de:** BL-006 · BL-009 · ADR_008
- **Aceite:** bloqueia qtde > saldo; confirmação clara sem MOV
- **Entrega:** `vendas`/`venda_itens` · `VendaService` (saldo no save/confirm) · `/api/v1/vendas*` · UI `/vendas`

### BL-011 · [fat] Faturamento + TIT
- **Status:** Feito
- **Prioridade:** P0
- **Depende de:** BL-010 · ADR_009
- **Aceite:** FAT cria TIT mesmo sem emissão; cliente apto; estorno se DFS≠AUTORIZADO; sem MOV
- **Entrega:** `faturamentos`/`titulos`/`documentos_fiscais_saida` · preview/faturar/estornar · UI Vendas+Títulos

### BL-012 · [fiscal] Emissão NF-e saída (stub local + lab)
- **Status:** Feito
- **Prioridade:** P0
- **Depende de:** BL-004 · BL-011 · ADR_009
- **Aceite:** stub sem MOV; AUTORIZADO (lab) baixa 1× idempotente; FAT≠espera SEFAZ
- **Entrega:** `NfeSaidaService` modos `stub`/`lab_oficial` · `saidaVenda` · POST `/faturamentos/{id}/emitir-nf` · UI Títulos
- **Fora:** SEFAZ homolog real → BL-020

### BL-013 · [fin] Baixa de títulos
- **Status:** Feito
- **Prioridade:** P1
- **Depende de:** BL-011
- **Aceite:** ABERTO→BAIXADO idempotente; não mexe estoque/NF
- **Entrega:** `TituloBaixaService` · POST `/titulos/{id}/baixar` · botão na UI Títulos

### BL-014 · [sec] RBAC + SoD + audit trail
- **Status:** Feito
- **Prioridade:** P1
- **Depende de:** BL-002 · ADR_012
- **Aceite:** matriz seed; SoD → 403; eventos críticos em auditoria
- **Entrega:** roles/permissions · middleware `perm` · `auditoria_eventos` · UI nav por permissão + `/auditoria`
- **Lab:** `leitura@literp.local` / `Leitura@Literp57` · `sod@literp.local` / `Sod@Literp57`

### BL-015 · [ux] Painel primeiros passos + empty states
- **Status:** Feito
- **Prioridade:** P1
- **Depende de:** BL-003…BL-012 (incremental)
- **Entrega:** jornada no Painel (CTA do próximo passo) · empty states Entradas/Estoque/Clientes/Vendas

### BL-015b · [ux] Ciclo lite visível (upload-first)
- **Status:** Feito
- **Prioridade:** P0
- **Depende de:** BL-015 · BL-006
- **Aceite:** Entradas abre com upload #1; lista pendente óbvia; caixa fisco recolhida + texto local honesto; Painel explica o ciclo + faixa Entrada→Estoque→Venda→Títulos; fixture `lab-nfe-ciclo.xml`
- **Não faz:** SEFAZ/AN, NFS-e, clone do `../43`

### BL-016 · [ops] Backup/restore documentado + ensaio homolog
- **Status:** Backlog
- **Prioridade:** P2
- **Depende de:** BL-002

### BL-017 · [estoque] Ajuste inventário controlado
- **Status:** Backlog
- **Prioridade:** P2

### BL-018 · [fat] Estorno comercial com NF pendente
- **Status:** Backlog
- **Prioridade:** P1
- **Depende de:** BL-011

### BL-019 · [fiscal] Cancelamento / CC-e (pós-autorização)
- **Status:** Feito
- **Prioridade:** P1
- **Depende de:** BL-020 · ADR_014
- **Aceite:** 110111 (≤24h, just. ≥15) → DFS CANCELADO + ESTORNO_SAIDA_VENDA; 110110 sem mexer estoque/FAT; lab cancela local; estorno FAT liberado após cancel
- **Entrega:** `NfeEventoService` · `documento_fiscal_saida_eventos` · `POST …/cancelar-nf` · `POST …/carta-correcao` · UI Emitir NF · ADR_014

### BL-020 · [fiscal] Emissão NF-e SEFAZ homolog (A1 real)
- **Status:** Feito (canal + UX; ensaio com `NFE_DRIVER=fake`)
- **Prioridade:** P0
- **Depende de:** BL-004 · BL-012 · ADR_009
- **Aceite:** stage homolog + A1 → XML/assina/SEFAZ; AUTORIZADO baixa estoque 1×; stub/lab locais preservados; UI “Emitir NF-e”
- **Entrega:** `Fiscal/Sefaz/*` lite · `NfeXmlBuilderLite` · numeração · `GET /fiscal/status` · `nfe:serie` · Titulos UX · XML (`nfeProc`) + DANFE HTML imprimível
- **Homolog real:** `ERP_STAGE=homolog` · `NFE_DRIVER=sefaz` · A1 apto · ver `docs/ops/PILOTO_NFE_SEFAZ_HOMOLOG.md`

### BL-021 · [fiscal] DANFE + download XML saída
- **Status:** Feito
- **Prioridade:** P0
- **Depende de:** BL-020
- **Aceite:** após AUTORIZADO (lab ou SEFAZ) → Ver DANFE + Baixar XML; lab gera nfeProc
- **Entrega:** `GET /faturamentos/{id}/danfe` · `GET /faturamentos/{id}/xml` · página `/titulos/:fatId/danfe`

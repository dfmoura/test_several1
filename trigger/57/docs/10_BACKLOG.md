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

`BL-049`

---

## Itens

### BL-048 · [sistema] Backlog de demandas (consulta + comandos)
- **Status:** Feito
- **Prioridade:** P1
- **Depende de:** ADR_031 · ADR_001 · ADR_012
- **Aceite:** menu Sistema → Backlog só leitura; abas Registros e Tempo por período; gráfico diário/mensal/quadrimestral/ano com filtro; registro e conclusão só por `backlog:registrar` / `backlog:concluir` (observação obrigatória); tempo sem 23:10–05:30; API GET; ADMIN consulta; migration no boot local e nuvem
- **Entrega:** ADR_031 · tabela `backlog_itens` · `observacao_conclusao` · GET `/backlog` e `/backlog/serie` · comandos Artisan · `BacklogPage` · PHPUnit
- **Não faz:** escrita na UI · Kanban · misturar com `docs/10_BACKLOG.md` · Painel


### BL-046 · [ops/mail] Fundação e-mail instalação (Gmail · local/nuvem)
- **Status:** Feito
- **Prioridade:** P1
- **Depende de:** ADR_022 · ADR_011
- **Aceite:** motor `MAIL_*` no Compose + exemplos local/AWS; lab permanece `log`; `/health.mail` informativo sem afetar liveness; sem segredo no JSON; entrypoint espelha env; aws-ready-check soft; zero disparo de negócio
- **Entrega:** ADR_022 · `MailInstalacaoDiagnostico` · Health · docker-compose/entrypoint · `.env*.example` · PHPUnit
- **Não faz:** DANFE/XML e-mail · checkout e-mail · SMTP na UI · Resend/SES · alterar fluxo fiscal/financeiro

### BL-047 · [mail] Primeiro disparo de negócio (a especificar)
- **Status:** Backlog
- **Prioridade:** P2
- **Depende de:** BL-046 · ADR_022
- **Aceite:** escolher 1 caso (DANFE/XML **ou** checkout); `*EmailService` fail-soft; Reply-To=`empresas.email`; flag `*_EMAIL_AUTO`; destino só cadastro; lab/CI sem regressão
- **Entrega:** ADR emenda ou nota de caso · Mailable · service · teste Mail::fake · UX motivo tipado
- **Não faz:** SMTP por EMP · segundo caso no mesmo BL

### BL-045 · [fin/sec] Licença mensal da instalação (dono + Inter + gate)
- **Status:** Feito
- **Prioridade:** P1
- **Depende de:** ADR_021 · ADR_018 · ADR_012 · ADR_019
- **Aceite:** papel PLATAFORMA; catálogo 200/500 ajustável; verbas; fatura discriminada; Inter dono cifrado; gate pós-MFA (aviso/bloqueio); lab enforce off; checkout/MFA intactos
- **Entrega:** migrations `licenca_*` · services · middleware 402 · webhook fan-out · UI `/plataforma/licenca` + quitação · Feature test
- **Não faz:** ASAAS · multi-conta SaaS · Pix Automático Inter · misturar com VEN

### BL-043 · [sec/ux] Setup Integrações (SuperFrete + API Cobrança)
- **Status:** Feito
- **Prioridade:** P1
- **Depende de:** ADR_017 emenda BL-043 · ADR_018 emenda BL-043 · BL-035 · BL-029
- **Aceite:** área Integrações sob Empresa; cofre cifrado write-only; fallback `.env` intacto; SuperFrete default sandbox; Inter fake/sandbox sem regressão; flag `implantado` + pill na Venda; GET só metadados; auditoria sem secret
- **Entrega:** migration aditiva · `IntegracaoCredencialService` · API · UI `/integracoes` · indicador Vendas · PHPUnit
- **Não faz:** multi-loja OAuth · CNAB · webhook SuperFrete · forçar production

### BL-042 · [fin] Liquidação TIT no pré-recebimento
- **Status:** Feito
- **Prioridade:** P0
- **Depende de:** BL-013 · ADR_018 · ADR_009
- **Aceite:** FAT com VEN `PAGA` → TIT `BAIXADO`/`PRE_RECEBIMENTO`; `DISPENSADA` → `ABERTO` + baixa manual; estorno cancela TIT liquidado; backfill aditivo dos ABERTO fantasma; Painel só alerta recebível real; UI Títulos mostra status + baixar
- **Entrega:** migration `baixa_origem` + backfill · `FaturamentoService` · `TituloBaixaService` · Painel/Titulos UX · PHPUnit
- **Não faz:** estorno bancário Inter · módulo COB/BX separado · parcelas mistas pré-pagas

### BL-041 · [fat] Etiqueta SuperFrete assíncrona (anti-travamento)
- **Status:** Feito
- **Prioridade:** P0
- **Depende de:** BL-031 · ADR_017 emenda BL-041
- **Aceite:** 1ª geração → 202 + job Redis; poll libera PDF; reimpressão síncrona se pronta; sem `released` sem PDF; dados de etiqueta existentes intactos; `REDIS_QUEUE_RETRY_AFTER` > timeout worker
- **Entrega:** migration aditiva · `EmitirEtiquetaFreteJob` · `FreteEtiquetaService::solicitar/executarJob` · UI Titulos poll · testes unitários
- **Não faz:** webhook rastreio · cancelamento auto no cancel NF · WMS/ENT-

### BL-044 · [sec] MFA obrigatório no login (enrollment gated)
- **Status:** Feito
- **Prioridade:** P1
- **Depende de:** BL-039 · ADR_019 emenda fase 2
- **Aceite:** flag `AUTH_MFA_REQUIRED` (lab false; production default true); sem MFA + flag → enrollment no login sem Sanctum pleno; com MFA → challenge; disable bloqueado com flag; dados MFA existentes intactos
- **Entrega:** `literp.auth.mfa_required` · pending enroll · `/auth/mfa/enroll/*` · UI Login enrollment + recovery · Segurança endurecida · Feature test · env examples
- **Não faz:** OAuth Google · SMS · wipe de users · redesign Sanctum

### BL-039 · [sec] MFA TOTP (Google Authenticator) opt-in
- **Status:** Feito
- **Prioridade:** P1
- **Depende de:** BL-003 · ADR_019
- **Aceite:** login legado intacto sem MFA; com MFA exige challenge; setup QR+recovery; secret cifrado; throttle; audit sem secret
- **Entrega:** migration aditiva · TotpService/MfaService · Auth endpoints · UI Login 2 passos + `/seguranca` · teste unitário TOTP
- **Não faz:** OAuth Google · MFA obrigatório global · SMS → **BL-044**

### BL-038 · [ux] Venda direta (DISPENSADA) vs checkout Pix
- **Status:** Feito
- **Prioridade:** P0
- **Depende de:** BL-037 · ADR_018 emenda BL-038
- **Aceite:** save sem auto frete/Pix; CTA link frete; CTA Pix **ou** “Seguir sem cobrança”; Confirmar com PAGA|DISPENSADA; PENDENTE não dispensa; FAT/NF intactos
- **Entrega:** `dispensarCobranca` · `POST …/checkout/dispensar` · `pode_dispensar_cobranca` · UX Vendas · testes
- **Não faz:** cancelar boleto Inter remoto · modo enum novo no schema

### BL-037 · [ux] Pagamento antes de Confirmar venda
- **Status:** Feito
- **Prioridade:** P0
- **Depende de:** BL-036 · ADR_018 emenda BL-037
- **Aceite:** gate Confirmar com PAGA|DISPENSADA; Terceiros frete antes; poll PAGA; FAT intacto
- **Entrega:** gate em `VendaService::confirmar` · `pode_confirmar` · poll ERP
- **Não faz:** mudar NF/etiqueta

### BL-036 · [ux] Frete → Pix na sequência (público + ERP)
- **Status:** Feito
- **Prioridade:** P0
- **Depende de:** BL-035 · ADR_018 emenda 2026-12-07
- **Aceite:** após escolher frete (link ou ERP) já gera/mostra cobrança; RASCUNHO pode emitir; Retirar/Própria idem sem frete; FAT ainda exige PAGA; regressão fake/DISPENSADA
- **Entrega:** `emitirCobrancaELink` em RASCUNHO · `POST /public/checkout/{token}/cobranca` · UI pública + Vendas
- **Não faz:** emitir no open do link sem ação · mudar NF/etiqueta

### BL-035 · [fin] Inter Bolepix HTTP + webhook (espelho 43)
- **Status:** Feito
- **Prioridade:** P0
- **Depende de:** BL-033 · ADR_018 emenda
- **Aceite:** fake intacto; Http mTLS/OAuth; webhook marca PAGA; sync público/ERP; min R$ 2,50; URLs sandbox 43; PHPUnit webhook
- **Entrega:** `HttpInterCobrancaClient` · `WebhookInterController` · sync público · `GET /checkout/status`
- **Não faz:** cofre cifrado de cert no DB · UI de cadastro de integração · CNAB

### BL-034 · [ux] Checkout público `/p/:token` + links na Venda
- **Status:** Feito
- **Prioridade:** P0
- **Depende de:** BL-033 · ADR_018
- **Aceite:** página sem login; TERCEIROS escolhe frete; todas as entregas veem Bolepix; após PAGA libera Confirmar faturamento; RETIRAR/PROPRIA sem bloco de cotação
- **Entrega:** `CheckoutPublicPage` · botões link frete/cobrança em Vendas · base URL tunnel
- **Não faz:** app mobile · branding multi-loja

### BL-033 · [fin] Port Inter Bolepix + gate faturar
- **Status:** Feito
- **Prioridade:** P0
- **Depende de:** BL-032 · ADR_018 · ADR_009 emenda
- **Aceite:** fake emite + simula pagamento; faturar exige PAGA|DISPENSADA; vendas antigas DISPENSADA intactas; TIT no FAT como hoje
- **Entrega:** `InterCobrancaClient` fake|http · `CheckoutLinkService` · gate em `FaturamentoService` · PHPUnit
- **Não faz:** CNAB · conciliação extrato · mTLS prod sem credencial

### BL-032 · [venda] Tokens checkout + frete via link (ADR-018)
- **Status:** Feito
- **Prioridade:** P0
- **Depende de:** ADR_018 · ADR_017 emenda
- **Aceite:** migration aditiva; rascunho TERCEIROS sem frete ok; confirmar exige frete; link público grava snapshot; ERP radio permanece
- **Entrega:** migration · `CheckoutLinkService` · rotas públicas + autenticadas · testes
- **Não faz:** alterar XML/etiqueta

### BL-031 · [fat] Etiqueta SuperFrete pós-NF autorizada
- **Status:** Feito
- **Prioridade:** P1
- **Depende de:** BL-030 · ADR_017
- **Aceite:** só DFS AUTORIZADO + TERCEIROS; cart→checkout→print; chave 44 em `options.invoice`; falha de etiqueta não reabre NF; Fake cobre lab
- **Entrega:** `FreteEtiquetaService` · `POST /faturamentos/{id}/frete/etiqueta` · UI Titulos · Fake/Http clients
- **Não faz:** webhook rastreio · cancelamento automático de etiqueta no cancel NF
- **Emenda 2026-12-08:** cotação default inclui Jadlog/Loggi/J&T; etiqueta não-Correios com declaração de conteúdo (ADR-017)

### BL-030 · [fat] Eco frete na NF-e / DANFE
- **Status:** Feito
- **Prioridade:** P0
- **Depende de:** BL-029 · ADR_017 · ADR_009
- **Aceite:** TERCEIROS → `modFrete=0`, `vFrete`, `vNF=vProd+vFrete`, `transporta`; Retirar/Própria intactos (`9`/`0`); DANFE preenchido
- **Entrega:** `NfeXmlBuilderLite` · `NfeSaidaService::montarDanfeDto` · `NfeFreteTransporteTest`
- **Não faz:** rateio por item · mudar `NfePesoExpedicao`

### BL-029 · [venda] Cotação SuperFrete + snapshot + total
- **Status:** Feito
- **Prioridade:** P0
- **Depende de:** BL-028 · ADR_017
- **Aceite:** cotar por rolos 15³/1kg; escolher serviço grava snapshot; `total=itens+frete` só em TERCEIROS; TIT herda; Fake driver; token só .env
- **Entrega:** Port SuperFrete · `POST /frete/cotar` · campos frete em `vendas` · UI cotação · `VendaFreteTest`
- **Não faz:** OAuth multi-loja

### BL-028 · [venda] Tipo de entrega (Retirar / Própria / Terceiros)
- **Status:** Feito
- **Prioridade:** P0
- **Depende de:** ADR_017 · ADR_008
- **Aceite:** `tipo_entrega` default `RETIRAR`; UI select; vendas/NF existentes sem regressão
- **Entrega:** migration aditiva · `VendaService`/`VendaController` · UI Vendas
- **Não faz:** —

### BL-027 · [ux] Modelo comercial em Estoque / Vendas / DANFE
- **Status:** Feito
- **Prioridade:** P1
- **Depende de:** BL-026 · ADR_016
- **Aceite:** saldos/volumes/movimentos e vendas expõem modelo; Estoque (ajuste + abas Por SKU/Por modelo + rolos); Vendas (SKU + picking compacto + rascunho); NF `infAdProd` + DANFE extra; sem alterar xProd/MOV/saldo
- **Entrega:** `EstoqueController`/`VendaController` JSON · `ModeloRotulo` · UI Estoque/Vendas/DANFE · CSS `list-rolos-pick` · PHPUnit `ModeloRotuloTest`
- **Não faz:** saldo por modelo · mudar xProd · obrigar modelo

### BL-026 · [entrada] Modelo comercial do item — select-or-create
- **Status:** Feito
- **Prioridade:** P1
- **Depende de:** BL-006b · ADR_016 · ADR_005
- **Aceite:** catálogo `modelos`; `produtos.modelo_id` nullable; prep/confirm com `modelo_id`/`modelo_novo`; UI Receber NF escolher existente ou cadastrar; dados atuais intactos; sem MOV no prep
- **Entrega:** migration · `Modelo`/`ModeloService` · integração prep/confirm · GET/POST `/modelos` · UI coluna Modelo · PHPUnit `ModeloEntradaTest`
- **Não faz:** obrigar modelo · CRUD dedicado · volumes · alterar de-para/MOV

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
- **Status:** Feito (backup + restore fail-closed + dry-run; ensaio destrutivo = clone/homolog)
- **Prioridade:** P2
- **Depende de:** BL-002
- **Entrega:** `scripts/backup-literp.sh` · `scripts/restore-literp.sh` · `make backup|restore-dry|restore` · `docs/ops/GO_NO_GO_LIGHTSAIL.md`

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

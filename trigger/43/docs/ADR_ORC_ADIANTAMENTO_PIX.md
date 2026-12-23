# ADR — Adiantamento PIX no aceite do orçamento (COB / BankProvider)

**Status:** Aceito (emenda 2026-12-15 — condição do documento manda)  
**Data:** 2026-08-11  
**Norma:** `../32/APROVACAO_ORCAMENTO_CLIENTE.txt` §5.1 · `../32/INTEGRACAO_BANCARIA_MULTI_PROVIDER.txt` · UC-COM-009 / UC-FIN-001..003  
**Ref. banco:** [Inter Cobrança BolePix](https://developers.inter.co/references/cobranca-bolepix)

## Contexto

O link de aprovação (ADR_ORC_LINK_APROVACAO) registra o aceite comercial. O sinal no aceite é **crédito + negociação**: não inventar entrada quando o comercial fechou só prazo (ex.: `14 DDL` · PIX). Cliente recorrente limpo segue para PED e cobra no FAT. Cliente com TIT vencido ou EMP que obriga sinal mantém o gate duro.

## Decisão

| Escolha | Motivo |
|---------|--------|
| **Aceite ≠ liberação financeira** | Estudo: APROVOU → COBROU → RECEBEU → PRODUZIU. Pagamento **não** substitui o clique APROVAR. |
| ORC `status=APROVADO` no clique | Aceite comercial é fato irrevogável; rótulo operacional “aguardando adiantamento” via `financeiro_status`. |
| `financeiro_status` = `AGUARDA_ADIANTAMENTO` \| `LIBERADO` | Sem inventar status comercial intermediário; PED consome `LIBERADO`. |
| **Documento manda o comercial do sinal** | Gate no aceite: `exigeAdiantamentoDoOrcamento` (PAR + condição do ORC). Condição **sem** `sinal`/`entrada`/`adiant.` (ex.: `14 DDL`, `28 DDL`, `14/28/42`, À vista) → **não** inventa % do EMP. |
| **Perfil PAR = risco / sugestão** | `NOVO` sugere condição com sinal no formulário (`50% sinal + 50% 28 DDL`); se o comercial grava só DDL, o aceite honra o snapshot. |
| **Pendência de receber** | TIT RECEBER vencido → exige sinal mesmo com condição só DDL (risco de crédito). |
| Percentual do sinal | Se a condição declara `X% sinal`/`entrada`/`adiant.`, **X** manda. Senão (só quando o gate ainda exige — pendência ou EMP): `orc.adiantamento_percentual` (default **50**). |
| Override `orc.adiantamento_obrigatorio=SIM` | Força sinal em todo aceite da EMP (onboarding seed default **NAO**). |
| `limite_credito` SoD, não gate único | Continua cadastro FINANCEIRO; não decide sozinho com/sem sinal. |
| TIT `RECEBER` + COB + BankProvider | Spine M06; CAP (TIT PAGAR) intacto. Sinal no aceite = **PIX**. |
| `MockBankProvider` default | CI/local sem mTLS; `BANK_PROVIDER=inter` para sandbox. |
| Webhook `/api/v1/webhooks/bancarios/{provider}` + `webhook_inbox` | BX idempotente; libera ORC quando TIT de adiantamento quita. |
| GET público pós-aceite = DTO `modo=pagamento` | Cliente reabre o link e ainda vê PIX até a baixa. |
| UI: **Aguardando pagamento** → **Aprovado** após BX | `status` no banco permanece `APROVADO` (aceite); `status_exibicao` / `financeiro_status` guiam a UX. |
| Botão demo **Já paguei (simular)** | Só COB `mock`; dispara o **mesmo** webhook → BX real (não inventa status). |

### Perfis (`AdiantamentoService::classificarParceiro` + `exigeAdiantamentoDoOrcamento`)

| Perfil / override | Critério | Aceite |
|-------------------|----------|--------|
| `NOVO` | Sem PED não-cancelado | Sinal **só** se a condição do ORC declara `% sinal`/`entrada`/`adiant.`; senão `LIBERADO` (cobrança no FAT). **Prospect no envio:** condição precisa declarar sinal **ou** ser à vista / antecipado — prazo (DDL) bloqueia o link. |
| `RECORRENTE_PENDENTE` | TIT RECEBER vencido em aberto | Exige sinal (PIX); % = condição ou param EMP |
| `RECORRENTE_LIMPO` | Já teve PED e sem TIT vencido | `LIBERADO` + PED; cobrança no FAT conforme condição |
| Override EMP | `orc.adiantamento_obrigatorio` | Sempre exige; % = condição ou param EMP |

DTO no PAR: `politica_comercial` `{ perfil, exige_sinal, motivo, titulos_vencidos }` — risco/sugestão; o gate do aceite usa também o snapshot da condição.

## Fluxo

```
ENVIADO/VISUALIZADO
  └─ APROVAR → APROVADO
       ├─ sem sinal no documento (e sem pendência/EMP) → financeiro_status=LIBERADO → PED
       ├─ recorrente limpo (e EMP não obriga) → LIBERADO → PED
       └─ exige sinal → TIT RECEBER + COB PIX → AGUARDA_ADIANTAMENTO
            └─ BX (webhook ou manual) → LIBERADO → PED
```

## Fora de escopo

- Conversão ORC→PED detalhada / OP chão / CQ (spine PED/OP = BL-044 / ADR_PRODUCAO_PED_OP_ESTOQUE)
- Motor CRT de crédito (fila AGUARDA_CREDITO)
- Auto-elevação de `limite_credito`
- Sinal em boleto no aceite (continua PIX)
- CNAB, job de extrato, WhatsApp Business API
- Adapter Sicoob de produção (contrato preparado; plugar depois)

## Consequências

- Contas a receber na UI Financeiro (`/financeiro/contas-a-receber`).
- Credenciais Inter em `empresa_bank_credentials` (Crypt); nunca no Git.
- EMP já seedada com `adiantamento_obrigatorio=SIM` precisa ajustar o param para usar a política automática.
- Regressão: `OrcamentoAprovacaoTest` + `AdiantamentoOrcamentoTest` + `MultiEmpresaAceiteTest`.

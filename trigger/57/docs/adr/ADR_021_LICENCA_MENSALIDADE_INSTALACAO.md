# ADR-021 — Licença / mensalidade da instalação (TRIGGER ← LITERP)

**Status:** Aceito  
**Data:** 2026-12-07  
**Relacionados:** ADR-018 (checkout cliente) · ADR-012 (RBAC) · ADR-019 (MFA) · referência `43/docs/ADR_INTER_BILLING_MENSALIDADE.md` · `43/docs/ADR_CONSOLE_PLATAFORMA.md`  
**Backlog:** BL-045

---

## Contexto

Em produção a instalação LITERP (1 CNPJ) paga uso à TRIGGER: mensalidade + eventual implantação + verbas. O Inter de **vendas** (ADR-018) recebe do cliente final — **não** é o mesmo recebedor da mensalidade. Precisamos de console só do dono, discriminação na fatura e gate pós-login sem estragar checkout/MFA/dados.

## Decisão

1. **Trilho isolado** `licenca_*` — nunca misturar com VEN/checkout/TIT.
2. **Papel `PLATAFORMA`** + perms `plataforma.*`. `ADMIN` **não** herda (mesmo padrão 43).
3. **Catálogo** em banco: mensalidade default R$ 200; implantação default R$ 500 (só 1ª cobrança); verbas como itens extras.
4. **Inter dono** em `licenca_integracao_inter` (clientId/secret/cert cifrados) — separado de `/integracoes` da empresa.
5. **PIX por ciclo** (Bolepix): QR + copia-e-cola; webhook com fan-out após vendas. Secret aceito: `INTER_WEBHOOK_SECRET` **ou** secret cifrado do cofre dono. Pré-voo: `POST /plataforma/licenca/inter/testar` (OAuth+mTLS sem emitir).
6. **Gate pós-MFA** (`AUTH_LICENCA_ENFORCE`): ok → entra; aviso (≤ N dias) → banner; vencida → tela quitação; APIs ERP 402. Operador `PLATAFORMA` bypassa bloqueio.
7. **Âncora:** primeiro login com enforce/produção grava `primeiro_login_em` e abre 1ª fatura (mensalidade + implantação se ainda não cobrada).
8. Lab: `AUTH_LICENCA_ENFORCE=false` (default fora de production) — dados e login intactos.

## Proibido

1. Credenciais Inter TRIGGER no front ou no cofre de vendas.
2. Bloquear lab/seed com enforce default on.
3. Dar `plataforma.*` ao `ADMIN` via `is_admin`.
4. Migration destrutiva / wipe de users ou vendas.

## Aceite

- [x] Migrations aditivas · catálogo · fatura+itens · verbas · Inter dono
- [x] Gate + UI quitação + console dono
- [x] Webhook fan-out · fake lab · testes Feature
- [x] Upload `.crt`/`.key` + PEM · webhook secret no cofre · Testar OAuth · dual-secret no webhook

---

## Emenda 2026-12-08 — Fail-closed contra mistura Inter vendas × plataforma

Incidente: cofre de Integrações (vendas) foi preenchido com o Client ID do Inter dono (`fonte_sync=licenca_inter`), gerando Bolepix de checkout no recebedor TRIGGER.

**Decisão (código):**

1. `HttpInterCobrancaClient` recusa emitir/consultar se `client_id` vendas = `LicencaInterIntegracaoService::plainClientId()`.
2. `IntegracaoCredencialService::salvarCobranca` recusa persistir o mesmo Client ID da mensalidade.
3. Metadado `separado_da_plataforma` na UI Integrações (alerta se misturado).
4. Remediação operacional: cancelar Bolepix órfãos no Inter **dono**; restaurar cofre vendas do backup da empresa; **nunca** re-sincronizar licença → vendas.
5. **Conta PJ:** Client IDs diferentes ainda podem ser o mesmo recebedor. Pós-emissão, se a cobrança existir no Inter dono → cancelar e recusar (`assertNaoNaContaDaPlataforma`).
6. Vendas usam só o Inter de **Integrações** (Conta da empresa, Gestão de Cobranças ON). Apps `INTER_*` do `.env` da Conta plataforma não servem para checkout do cliente.

---

## Emenda 2026-12-08 — Renovação automática (30 dias + aviso 7)

1. `garantirCobrancaInicial` emite na **janela** `ciclo_fim - LICENCA_ALERTA_DIAS` (default 7) ou após o fim do ciclo — não no meio do ciclo pós-pagamento.
2. Scheduler diário `licenca:garantir-cobranca` (06:30) — não depende só do login.
3. Gate fail-closed: se `ciclo_fim` já passou e **não** há fatura ABERTA → `bloqueado`.

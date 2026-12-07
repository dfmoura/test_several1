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
5. **PIX por ciclo** (Bolepix): QR + copia-e-cola; webhook com fan-out após vendas.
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

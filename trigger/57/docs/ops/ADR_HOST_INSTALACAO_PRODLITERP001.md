# ADR — Host da instalação LITERP (`prodliterp001`)

**Status:** Aceito · **Data:** 2026-12-07  
**Norma:** `LIGHTSAIL_E_DEPLOY.md` · `GO_NO_GO_LIGHTSAIL.md` · espelho `trigger/43` (`ADR_HOST_INSTALACAO_FLEXOERP001`)  
**Escopo:** DNS/TLS e URLs públicas desta instalação (57).  
**Fora:** Lab notebook; multi-tenant por subdomínio dinâmico.

## Contexto

O lab usa `https://sandliterp.triggerti.com` via Cloudflare Tunnel no **notebook** (`triggerti-painel` → `:8057`) para checkout/webhook. Homologação online fica na **Lightsail**. Misturar tunnel do notebook com o domínio do cliente gera 502 e perda de confiança.

## Decisão

| Escolha | Motivo |
|---------|--------|
| **Host oficial = `prodliterp001.triggerti.com`** | Nome estável para login, `/p/{token}`, webhooks e TLS |
| **Tunnel Cloudflare dedicado na Lightsail** (`prodliterp001`, UUID `4404f3c4-…`) → `http://127.0.0.1:80` | HTTPS gerenciado pela CF; não abre 443 no host; isolado do tunnel de lab |
| **`sandliterp.triggerti.com` = lab** | Continua no notebook; **não** é origem de homolog/prod |
| **Preservar `APP_KEY` + restore do lab** | A1/MFA/cifrados dependem da chave |
| **Primeira virada = `ERP_STAGE=homolog`** | Mesmo padrão do `flexoerp001` ao ar; fail-closed de production depois do aceite |

```
[ notebook ]  make up (:8057) + tunnel sandliterp (lab)
     │
     ▼
[ Lightsail 18.229.150.237 ]  make up-aws + .env.aws
     │  cloudflared (tunnel prodliterp001) → 127.0.0.1:80
     │  APP_URL = FRONTEND_URL = CHECKOUT_PUBLIC_BASE_URL
     │           = https://prodliterp001.triggerti.com
     ▼
[ cliente ]  login + /p/{token} + webhooks no host oficial
```

## Configuração canônica (AWS)

No `.env.aws` (nunca no git):

```bash
APP_URL=https://prodliterp001.triggerti.com
FRONTEND_URL=https://prodliterp001.triggerti.com
CHECKOUT_PUBLIC_BASE_URL=https://prodliterp001.triggerti.com
SANCTUM_STATEFUL_DOMAINS=prodliterp001.triggerti.com
ERP_STAGE=homolog   # production só após aceite + drivers reais
LITERP_BOOT_SEED=false
APP_DEBUG=false
# APP_KEY=…  ← a mesma do lab se o banco/A1 já existem
```

## Não perder dados

1. Snapshot Lightsail + `make backup` antes de DNS/virada.  
2. **Não** gerar nova `APP_KEY` se MySQL já tem A1/MFA.  
3. **Não** `LITERP_BOOT_SEED=true` em homolog/prod.  
4. Restore: `RESTORE_CONFIRM=YES ./scripts/restore-literp.sh <stamp>`.  
5. **Não** editar `/etc/cloudflared` do notebook para `prodliterp001`.

## Checklist cutover (feito na 1ª instalação)

- [x] DNS `prodliterp001.triggerti.com` → tunnel `4404f3c4-…`  
- [x] `cloudflared` na Lightsail → `127.0.0.1:80`  
- [x] `.env.aws` com URLs oficiais + `APP_KEY` preservada  
- [x] `aws-ready-check` + compose AWS up  
- [x] Restore backup lab  
- [x] `GET https://prodliterp001.triggerti.com/health` → stage homolog  
- [x] Login admin + `/api/v1/auth/me` + `/api/v1/painel/resumo` via HTTPS  
- [x] `AUTH_*` / licença injetados no Compose (sem gate de mensalidade no homolog)  
- [x] Lab `sandliterp` / `flexoerp001` intactos  

## Uso imediato

- URL: https://prodliterp001.triggerti.com  
- Login: `admin@literp.local` / `Admin@Literp57`  
- Se o browser disser “sessão ativa”: use **Encerrar sessão anterior e entrar**.  
- DNS: já no Cloudflare (`1.1.1.1` / `8.8.8.8`); se o PC não resolver, troque DNS ou aguarde o cache local.  


## Virada production (2026-12-07)

**Feito (núcleo em production; frete/cobrança ainda não):**

| Item | Valor |
|------|-------|
| `ERP_STAGE` | `production` (health + SEFAZ tpAmb=1) |
| `AUTH_MFA_REQUIRED` | `true` — 1º login pede Google Authenticator |
| `AUTH_LICENCA_ENFORCE` | `false` — mensalidade não bloqueia ainda |
| `SUPERFRETE_DRIVER` | `sandbox` |
| `INTER_COBRANCA_DRIVER` | `sandbox` |
| Dados | preservados (backup pré-virada + volumes MySQL intactos) |

**Inter dono (mensalidade TRIGGER) — cofre Plataforma (2026-12-07):**

- `licenca_integracao_inter`: clientId/secret TRIGGER + cert/chave PEM cifrados (`tem_cert: true`, ambiente `PROD`)
- Arquivo-fonte: `Inter_API-Chave_e_Certificado` (CN TRIGGER)
- UI: `/plataforma/licenca` continua podendo atualizar (write-only)
- `AUTH_LICENCA_ENFORCE=true` — usuário vê aviso de cobrança pendente; após vencimento fica bloqueado (quitação)
- `LICENCA_COBRANCA_DRIVER=production` + `HttpLicencaInterCobrancaClient` (cofre `licenca_integracao_inter`, isolado de vendas)
- Fatura aberta de referência: `LIC-00001` (vencimento ajustável na Plataforma / banco)

**Ainda não (próxima janela consciente):**

1. `SUPERFRETE_DRIVER=production` + token produção  
2. `INTER_COBRANCA_DRIVER=production` + webhook Inter apontando para o host (vendas)  
3. `AUTH_LICENCA_ENFORCE=true` + `LICENCA_COBRANCA_DRIVER=production` (mensalidade)  

Lab `sandliterp` permanece homolog no notebook.

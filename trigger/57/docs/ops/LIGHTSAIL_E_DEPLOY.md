# Lightsail + caminho local → homolog → produção (LITERP)

Espelho operacional do padrão `trigger/43`, adaptado ao **single-tenant** (1 CNPJ / instalação).

**Instância alvo:** Ubuntu · 2 GB RAM · 2 vCPUs · 60 GB SSD · 3 TB transfer  

**Host oficial:** `https://prodliterp001.triggerti.com` — tunnel Cloudflare na Lightsail (`docs/ops/ADR_HOST_INSTALACAO_PRODLITERP001.md`).  
**Lab:** `https://sandliterp.triggerti.com` (notebook) — não usar em `.env.aws`.

## Layout

```
[ Internet ] → 443 (Caddy/Nginx TLS no host) → web:80 (nginx SPA + /api)
                                              → api (interna, PHP_CLI_SERVER_WORKERS≥4)
                                              → worker / scheduler
                                              → mysql + redis (sem publish)
```

## Comandos

```bash
# Host (uma vez)
sudo bash scripts/lightsail-setup-swap.sh

# Env AWS (NÃO commitar .env.aws)
cp .env.aws.homolog.example .env.aws   # ou production.example
# Cole APP_KEY existente se já há A1/MFA — NUNCA gere outra chave sobre dados cifrados
make aws-check
make up-aws
curl -sS http://127.0.0.1/health
```

## Guardas (fail-closed)

| Regra | Onde |
|-------|------|
| Sem seed no boot em homolog/prod | `entrypoint.sh` + `docker-compose.aws.yml` |
| `APP_DEBUG=true` recusado em production | `entrypoint.sh` + `aws-ready-check` |
| Drivers `fake` recusados em production | `entrypoint.sh` + `aws-ready-check` |
| `INTER_WEBHOOK_SECRET` obrigatório | `aws-ready-check` + webhook service |
| E-mail instalação (ADR-022) | `MAIL_*` no Compose; Gmail App Password no `.env.aws`; `/api/v1/health` → `mail` (não derruba liveness); aws-ready soft |
| Só `web` publicado | `docker-compose.aws.yml` |
| Redis `noeviction` | compose base + overlay aws |
| APP_KEY ausente → boot recusado fora de local | `entrypoint.sh` |

## Memória (host 2 GB)

Σ aproximado: mysql 384 + redis 128 + api 256 + worker 256 + scheduler 128 + web 64 ≈ **1,2 GB** + swap 2 GB.

## Preservar dados

1. Snapshot Lightsail antes de virada  
2. `make backup` (ou `COMPOSE=…aws… ./scripts/backup-literp.sh`) — MySQL + `storage_private`  
3. **PRESERVE `APP_KEY`** (A1 e MFA dependem dela) — fora do tarball, em cofre  
4. Não rode `make seed-lab` em produção  
5. Restore: ensaio sem risco `make restore-dry` / `./scripts/restore-literp.sh --dry-run <stamp>`  
6. Restore destrutivo só com `RESTORE_CONFIRM=YES` (faz pré-backup automático) — preferir clone/homolog  
7. Veredito go/no-go: [`GO_NO_GO_LIGHTSAIL.md`](GO_NO_GO_LIGHTSAIL.md)

## Runtime PHP (AWS)

Overlay monta `docker/php/php.prod.ini` (OPcache `validate_timestamps=0`, sem JIT).
Local continua com `php.ini` (revalidate imediato para DX).

**CVE PHP2Shell / kernel:** pin `php:8.4.27` + `make cve-check` · runbook [`CVE_LIGHTSAIL_PHP_KERNEL.md`](CVE_LIGHTSAIL_PHP_KERNEL.md).

## API P2 (antes do go-live)

| Item | Comportamento |
|------|----------------|
| `X-Request-Id` | Middleware em toda `/api/*`; ecoa no response e em 401/403 |
| 403 JSON | `{ message, code: FORBIDDEN, correlation_id }` |
| Listagens | `vendas` / `entradas` / `faturamentos` / `titulos` → `meta{page,per_page,total,last_page}` |
| Painel | `GET /api/v1/painel/resumo` — 1 round-trip (sem fan-out) |

## Checklist go-live

- [ ] `make aws-check` OK  
- [ ] Swap ativo  
- [ ] Firewall só 80/443  
- [ ] Health `stage` correto  
- [ ] Login + MFA (`AUTH_MFA_REQUIRED=true` em production; 1º login força Authenticator)  
- [ ] A1 apto (CNPJ idêntico)  
- [ ] DF-e / upload / venda / FAT / NF-e homolog  
- [ ] Webhook Inter com secret  
- [ ] Backup + restore ensaiado  
- [ ] Feature `ApiGuardsP2Test` verde  
- [ ] Painel carrega via `/painel/resumo` (sem 8+ GETs)  

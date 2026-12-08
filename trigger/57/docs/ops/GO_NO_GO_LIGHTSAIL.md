# Go / No-Go — subir LITERP no Lightsail

Decisão canônica para a thread de deploy. **Não sobe** enquanto houver FAIL.

## Já pronto neste repositório (código/ops)

| Área | Evidência |
|------|-----------|
| Compose AWS fail-closed | `docker-compose.aws.yml` · `entrypoint.sh` · `aws-ready-check.sh` |
| Redis fila segura | `noeviction` |
| Backup + restore | `make backup` · `make restore-dry` · `RESTORE_CONFIRM=YES make restore` |
| Correlation / 403 / paginação / painel | P2 + `ApiGuardsP2Test` |
| OPcache prod | `docker/php/php.prod.ini` no overlay AWS |
| Preservar dados | migrations aditivas · sem seed no boot AWS · **PRESERVE `APP_KEY`** |
| Pré-voo local | `make preflight` (health · dist painel/resumo · restore-dry · P2/diagnóstico tests) |
| Diagnóstico fechado | [`DIAGNOSTICO_STATUS.md`](DIAGNOSTICO_STATUS.md) — P0–P3 marcados Feito |
| CVE PHP / kernel | [`CVE_LIGHTSAIL_PHP_KERNEL.md`](CVE_LIGHTSAIL_PHP_KERNEL.md) · `make cve-check` |

## Checklist obrigatório (ambiente alvo)

### Bloqueantes (FAIL = No-Go)

- [ ] `make preflight` verde no lab/origem
- [ ] `make cve-check` OK (PHP container ≥ 8.4.27)
- [ ] `.env.aws` criado a partir do example **homolog** (ou production) — **não** commitado
- [ ] `make aws-check` → RESULTADO pronto
- [ ] `APP_KEY` = chave atual do lab/homolog (cópia explícita; nunca `key:generate` sobre banco com A1/MFA)
- [ ] Snapshot Lightsail + `make backup` no ambiente de origem
- [ ] `make restore-dry` OK no artefato que vai acompanhar a virada
- [ ] Swap no host (`scripts/lightsail-setup-swap.sh`)
- [ ] Host: kernel patched **ou** mitigação interim CVE-2026-98432 + reboot planejado
- [ ] Firewall só 80/443 (MySQL/Redis/API **não** publicados)
- [ ] Health `stage` = `homolog` (ou `production` se for o caso)
- [ ] Login admin + MFA (`AUTH_MFA_REQUIRED=true` em production; enrollment no 1º login se ainda não ativo)
- [ ] Licença: `AUTH_LICENCA_ENFORCE=true` + `LICENCA_COBRANCA_DRIVER=production` · Inter **dono** em `/plataforma/licenca` (clientId/secret + `.crt`/`.key` + webhook secret) · **Testar OAuth** verde · NÃO usar `INTER_*` de vendas para mensalidade
- [ ] Webhook Inter: `INTER_WEBHOOK_SECRET` (vendas) e/ou secret do cofre dono · URL `/api/v1/webhooks/bancarios/inter` cadastrada no Banking (fan-out vendas→licença)
- [ ] A1 apto (CNPJ idêntico à empresa)
- [ ] Ensaio: upload/DF-e · venda · FAT · NF-e homolog · webhook Inter (secret) · quitação licença (Pix dono)

### Importantes (WARN — pode homologar com plano)

- [ ] Restore destrutivo ensaiado em **clone/homolog** (não no lab com dados vivos, salvo acordo)
- [ ] DNS / TLS (Caddy/Nginx no host) apontando para `web:80`
- [ ] `SANCTUM_STATEFUL_DOMAINS` / `APP_URL` / `FRONTEND_URL` / checkout públicos coerentes
- [ ] Monitoramento mínimo (logs `json-file` já limitados no overlay)

## Comandos da thread Lightsail (ordem)

```bash
# 1) No lab/origem — artefato + pré-voo
make backup
make web-build   # se preflight acusar dist desatualizado
make preflight

# 2) No host Lightsail (após copiar código + .env.aws com APP_KEY preservada)
sudo bash scripts/lightsail-setup-swap.sh
make aws-check
make up-aws
curl -fsS http://127.0.0.1/health

# 3) Se importar dump do lab
RESTORE_CONFIRM=YES COMPOSE="docker compose -f docker-compose.yml -f docker-compose.aws.yml --env-file .env.aws" \
  ./scripts/restore-literp.sh <stamp>
```

## Veredito

| Situação | Ação |
|----------|------|
| Qualquer FAIL bloqueante | **No-Go** — corrigir aqui / em homolog |
| Só WARN com plano escrito | Go homolog |
| Homolog estável + aceite F0–F5 | Go production (outro `.env.aws`) |

Documento irmão: [`LIGHTSAIL_E_DEPLOY.md`](LIGHTSAIL_E_DEPLOY.md) · [`ACEITE_IMPLANTACAO.md`](ACEITE_IMPLANTACAO.md)

# CVE Lightsail — PHP2Shell + kernel Linux (LITERP)

Runbook canônico para os avisos AWS:

- [PHP CVE-2026-109618 / 109619](https://docs.aws.amazon.com/lightsail/latest/userguide/amazon-lightsail-update-php-security-vulnerabilities.html)
- [Kernel CVE-2026-98432](https://docs.aws.amazon.com/lightsail/latest/userguide/address-cve-2026-98432.html)

**Modelo LITERP:** PHP só no Docker (`api` / `worker` / `scheduler`). Host Ubuntu = kernel + Docker + Caddy/nginx TLS.  
**Não** instalar PHP no host. **Não** seguir roteiro Bitnami/WordPress.

## Veredito por camada

| Camada | CVE | Estado no repo | Ação |
|--------|-----|----------------|------|
| Container PHP | 109618 / 109619 | Pin `php:8.4.27-cli-bookworm` (≥ fix 8.4) | `make cve-check` · rebuild `--pull` no host |
| `php.ini` | 115560 (ainda aberta) | `session.upload_progress.enabled=0` | Manter |
| Host Ubuntu | 98432 | Ops de host | Snapshot → kernel update + reboot (ou iptables interim) |

## 0 · Preservar dados (sempre)

1. Snapshot Lightsail  
2. `make backup` (MySQL + `storage_private`)  
3. **PRESERVE `APP_KEY`** (A1/MFA)  
4. Não `key:generate` / não seed em homolog/prod  

## 1 · PHP no container (app)

```bash
# Lab ou Lightsail (compose no ar)
make cve-check

# Rebuild puxando base atualizada (volumes intactos)
COMPOSE="docker compose -f docker-compose.yml -f docker-compose.aws.yml --env-file .env.aws" \
  docker compose … build --pull api worker scheduler
# depois: up -d (sem down -v)
docker compose … exec -T api php -v   # deve ser ≥ 8.4.27
```

Critério de aceite: `PHP 8.4.27` ou superior na linha 8.4; `session.upload_progress.enabled` = Off.

## 2 · Kernel no host (CVE-2026-98432)

### Fix completo (preferido)

```bash
# Snapshot primeiro
sudo apt update
sudo apt upgrade    # linux-image / linux-generic
sudo reboot
uname -r            # kernel novo
curl -fsS http://127.0.0.1/health
```

### Mitigação interim (até reboot patched)

```bash
# Não persiste após reboot — reaplicar se precisar
sudo CONFIRM=YES bash scripts/lightsail-kernel-cve-mitigation.sh
```

Regra: DROP TCP IPv4 com IP options (`iptables` u32) — padrão AWS Lightsail.

### Superfície

Firewall Lightsail: só **80/443**; SSH só IP confiável. MySQL/Redis/API **não** publicados.

## 3 · O que NÃO fazer

- Instalar `php-fpm` / Apache LAMP no host “por causa do aviso”  
- Rodar `apt upgrade` PHP do sistema (não é o runtime do LITERP)  
- Regenerar `APP_KEY` ou `docker compose down -v`  
- Confundir `php -v` no host com o PHP do container  

## Validação rápida

```bash
make cve-check
make preflight
make health
```

Documentos irmãos: [`GO_NO_GO_LIGHTSAIL.md`](GO_NO_GO_LIGHTSAIL.md) · [`LIGHTSAIL_E_DEPLOY.md`](LIGHTSAIL_E_DEPLOY.md)

# Docker e deploy — LITERP

**Status:** Aceito  
**Fase:** implementado (BL-002) — `make up` / `make health`

---

## 1. Decisão

Todo o produto sobe **somente** via Docker Compose. Desenvolvimento, homolog e produção usam o **mesmo artefato** de serviços; mudam env, volumes e TLS.

## 2. Serviços canônicos

| Serviço | Função | Porta publicada |
|---------|--------|-----------------|
| `nginx` | TLS / estáticos SPA / proxy API | 80/443 (ou host map) |
| `web` | Build SPA (ou assets no nginx) | interna |
| `api` | Laravel PHP-FPM / Octane (decisão na implementação) | interna |
| `worker` | Filas (DF-e, e-mail, emissão assíncrona) | — |
| `scheduler` | Cron Laravel | — |
| `mysql` | Dados | **não** publicar em prod |
| `redis` | Cache + fila | **não** publicar em prod |

Opcional fase 2: `backup` sidecar.

## 3. Layout de repositório (alvo quando codar)

```
literp/
  apps/
    api/
    web/
  docker/
    nginx/
    php/          # openssl.cnf legacy ICP-Brasil
    mysql/
  docs/           # esta especificação (já existe)
  docker-compose.yml
  docker-compose.local.yml
  .env.example
  Makefile
  README.md
```

## 4. Stages

| Arquivo / env | Uso |
|---------------|-----|
| `ERP_STAGE=local` | Dev; stub fiscal; seed |
| `ERP_STAGE=homolog` | Aceite; SEFAZ homolog |
| `ERP_STAGE=production` | Negócio real |

Flags derivadas: `A1_EXIGE_CNPJ_IDENTICO=true` em prod; `FISCAL_EMISSOR=stub|sefaz`.

**E-mail (ADR-022):** `MAIL_*` injetado em `api`/`worker`/`scheduler`. Lab = `MAIL_MAILER=log`. Nuvem Gmail = `smtp` + `smtp.gmail.com:587` + App Password no `.env.aws`. Reply-To comercial = `empresas.email` (não SMTP na UI).

## 5. Volumes

| Volume | Conteúdo |
|--------|----------|
| `mysql_data` | Banco |
| `storage_private` | XML, anexos (sem PFX plaintext) |
| `redis_data` | Persistência opcional da fila |

Cofre A1: preferência **coluna cifrada no MySQL** (padrão 43), não arquivo no volume compartilhado.

## 6. Makefile (contratos alvo)

| Alvo | Efeito |
|------|--------|
| `make up` | Sobe stack |
| `make down` | Para |
| `make migrate` | Migrações |
| `make seed-lab` | Dados lab |
| `make logs` | Tail |
| `make health` | Healthchecks |

## 7. Hardening Compose

- `restart: unless-stopped`
- Healthcheck em api/mysql/redis/nginx
- `read_only` + `tmpfs` onde viável na API
- `no-new-privileges:true`
- Redes: `frontend` (nginx↔api) e `backend` (api↔db/redis)
- Limites de memória/CPU em produção

## 8. OpenSSL 3 + A1

Imagem PHP deve carregar `OPENSSL_CONF` com provider **legacy** — sem isso, A1 reais falham com “senha incorreta”. Norma: [`adr/ADR_002_CERTIFICADO_A1.md`](adr/ADR_002_CERTIFICADO_A1.md).

## 9. Backup / restore (norma)

- Dump MySQL diário + retenção.
- Teste de restore em homolog periódico.
- Backup **não** inclui PFX em claro (só ciphertext do cofre no dump — proteger o dump).

## 10. Estado atual

Stack dockerizada operacional (domínio completo: empresa, A1, DF-e, estoque, vendas, FAT/NF-e, checkout).

```bash
cp -n .env.example .env
make up
make health
```

- Web: http://localhost:8057  
- API direta: http://localhost:8050/api/v1/health  

**Lightsail (homolog/prod):** [`ops/LIGHTSAIL_E_DEPLOY.md`](ops/LIGHTSAIL_E_DEPLOY.md) — `make aws-check` / `make up-aws`, seed/debug fail-closed, Redis `noeviction`, workers PHP ≥ 4.

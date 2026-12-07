# LITERP — contratos operacionais (docs/05_DOCKER_E_DEPLOY.md + docs/ops/LIGHTSAIL_E_DEPLOY.md)
COMPOSE ?= docker compose
ENV_FILE ?= .env
COMPOSE_LOCAL := docker compose -f docker-compose.yml -f docker-compose.local.yml
COMPOSE_AWS   := docker compose -f docker-compose.yml -f docker-compose.aws.yml --env-file .env.aws

.PHONY: help env up down up-aws down-aws aws-check cve-check backup restore-dry restore preflight build logs health ps migrate seed-lab shell-api restart pronto teste web-build dfe-check sync-app-key tunnel-sandliterp pronto-checkout

help:
	@echo "LITERP targets:"
	@echo "  make teste     - 100% pronto p/ testar DF-e (key+UI+up+migrate+health+dfe)"
	@echo "  make pronto    - build web + sobe stack + migrate + seed + health"
	@echo "  make env       - cria .env a partir de .env.example"
	@echo "  make up        - sobe stack local (overlay portas)"
	@echo "  make up-aws    - Lightsail: compose base + aws.yml (.env.aws)"
	@echo "  make aws-check - valida .env.aws antes do up-aws"
	@echo "  make cve-check - PHP ≥ 8.4.27 + upload_progress=0 (CVE Lightsail)"
	@echo "  make preflight - pré-voo local (health, dist, restore-dry, P2 tests)"
	@echo "  make backup    - dump MySQL + storage_private → .backups/"
	@echo "  make restore-dry - valida último (ou STAMP=) backup sem aplicar"
	@echo "  make restore   - DESTRUTIVO: RESTORE_CONFIRM=YES STAMP=… restore"
	@echo "  make down      - para stack local"
	@echo "  make down-aws  - para stack AWS"
	@echo "  make health    - checa /health via web"
	@echo "  make logs      - tail dos serviços"
	@echo "  make migrate   - php artisan migrate"
	@echo "  make shell-api - shell no container api"
	@echo "  make dfe-check - prontidão DF-e (empresa/A1/stage/NSU/bloqueio)"
	@echo "  make dfe-chaves - baixa chaves do piloto (consChNFe → caixa)"
	@echo "  make sync-app-key - alinha APP_KEY do .env raiz com apps/api/.env"
	@echo "  make tunnel-sandliterp - Cloudflare: sandliterp.triggerti.com → :8057 (+DNS)"
	@echo "  make pronto-checkout - smoke local+tunnel antes de testar frete/Bolepix"

env:
	@test -f $(ENV_FILE) || cp -n .env.example $(ENV_FILE)
	@echo "OK $(ENV_FILE)"

web-build:
	cd apps/web && npm run build

up: env
	@test -f apps/web/dist/index.html || (cd apps/web && npm install && npm run build)
	$(COMPOSE_LOCAL) --env-file $(ENV_FILE) up -d --build
	@echo "Web: http://localhost:$${WEB_PORT:-8057}  API: http://localhost:$${API_PORT:-8050}"

down:
	$(COMPOSE_LOCAL) --env-file $(ENV_FILE) down

up-aws:
	@test -f .env.aws || (echo "Crie .env.aws (cp .env.aws.homolog.example .env.aws) e rode make aws-check"; exit 1)
	@chmod +x scripts/aws-ready-check.sh
	./scripts/aws-ready-check.sh .env.aws
	@test -f apps/web/dist/index.html || (cd apps/web && npm install && npm run build)
	$(COMPOSE_AWS) up -d --build
	@echo ""
	@echo "→ Stack AWS no ar. Health: curl -sS http://127.0.0.1:$${WEB_PORT:-80}/health"
	@echo "→ PRESERVE APP_KEY se já houver A1/MFA no banco."

down-aws:
	@test -f .env.aws || (echo "Falta .env.aws"; exit 1)
	$(COMPOSE_AWS) down

aws-check:
	@chmod +x scripts/aws-ready-check.sh
	./scripts/aws-ready-check.sh $${ERP_ENV_FILE:-.env.aws}

cve-check:
	@chmod +x scripts/cve-ready-check.sh
	./scripts/cve-ready-check.sh

backup:
	@chmod +x scripts/backup-literp.sh
	./scripts/backup-literp.sh

restore-dry:
	@chmod +x scripts/restore-literp.sh
	./scripts/restore-literp.sh --dry-run $(STAMP)

# Destrutivo: exige RESTORE_CONFIRM=YES (e opcional STAMP=…).
restore:
	@chmod +x scripts/restore-literp.sh scripts/backup-literp.sh
	@test "$${RESTORE_CONFIRM}" = "YES" || (echo "Use: RESTORE_CONFIRM=YES make restore STAMP=…"; exit 1)
	RESTORE_CONFIRM=YES ./scripts/restore-literp.sh $(STAMP)

preflight:
	@chmod +x scripts/preflight-literp.sh scripts/restore-literp.sh
	./scripts/preflight-literp.sh

build:
	$(COMPOSE_LOCAL) --env-file $(ENV_FILE) build

restart:
	$(COMPOSE_LOCAL) --env-file $(ENV_FILE) restart

logs:
	$(COMPOSE_LOCAL) --env-file $(ENV_FILE) logs -f --tail=200

ps:
	$(COMPOSE_LOCAL) --env-file $(ENV_FILE) ps

health:
	@out=$$(curl -fsS "http://127.0.0.1:$${WEB_PORT:-8057}/health"); \
		echo "$$out"; \
		echo "$$out" | grep -q '"status":"ok"' && echo "health OK" || (echo "health FAIL"; exit 1)

migrate:
	$(COMPOSE_LOCAL) --env-file $(ENV_FILE) exec api php artisan migrate --force

seed-lab:
	$(COMPOSE_LOCAL) --env-file $(ENV_FILE) exec api php artisan db:seed --force

shell-api:
	$(COMPOSE_LOCAL) --env-file $(ENV_FILE) exec api sh

# Tunnel lab (espelho flexorc/viazap): sandliterp.triggerti.com → localhost:8057
tunnel-sandliterp:
	@chmod +x scripts/apply-cloudflare-sandliterp-tunnel.sh
	sudo bash scripts/apply-cloudflare-sandliterp-tunnel.sh --dns
	@echo "Lembre: CHECKOUT_PUBLIC_BASE_URL=https://sandliterp.triggerti.com no .env"

# Smoke rápido antes de testar checkout (local + tunnel + UI)
pronto-checkout:
	@echo "=== LITERP checkout — smoke ==="
	@curl -fsS http://127.0.0.1:8057/health | grep -q '"status":"ok"' && echo "local OK" || (echo "local FAIL — make up"; exit 1)
	@curl -fsS https://sandliterp.triggerti.com/health | grep -q '"status":"ok"' && echo "tunnel OK" || (echo "tunnel FAIL — sudo systemctl restart cloudflared"; exit 1)
	@curl -fsS -o /dev/null -w "spa /p = %{http_code}\n" https://sandliterp.triggerti.com/p/abcdefghijklmnopqrstuvwxyz0123456789ab
	@echo ""
	@echo "ERP:     http://localhost:8057"
	@echo "Tunnel:  https://sandliterp.triggerti.com"
	@echo "Login:   admin@literp.local / Admin@Literp57"
	@echo "Roteiro: docs/ops/ROTEIRO_TESTE_CHECKOUT.md"
	@echo "Ctrl+Shift+R na Vendas e teste."

# Alinha APP_KEY do compose (.env raiz) com o cofre Laravel (apps/api/.env) — sem regenerar.
sync-app-key:
	@key=$$(grep -E '^APP_KEY=base64:' apps/api/.env 2>/dev/null | head -1 | cut -d= -f2-); \
	if [ -z "$$key" ]; then echo "apps/api/.env sem APP_KEY válida"; exit 1; fi; \
	if grep -qE '^APP_KEY=' $(ENV_FILE); then \
	  sed -i "s|^APP_KEY=.*|APP_KEY=$$key|" $(ENV_FILE); \
	else \
	  printf 'APP_KEY=%s\n' "$$key" >> $(ENV_FILE); \
	fi; \
	echo "OK APP_KEY alinhada em $(ENV_FILE) (mesmo valor do cofre A1)."

# Diagnóstico DF-e sem alterar dados — exige stack up.
dfe-check:
	$(COMPOSE_LOCAL) --env-file $(ENV_FILE) exec -T api php artisan dfe:status

# Baixa as chaves do piloto via consChNFe → caixa.
# Exige Empresa + A1 + ERP_STAGE=production para NF comercial.
dfe-chaves:
	$(COMPOSE_LOCAL) --env-file $(ENV_FILE) exec -T api php artisan dfe:buscar-chaves --file=storage/app/dfe-inbox/chaves-piloto-entrada.txt

# Um comando: deixa 100% pronto para ir testar (DF-e / Entradas).
teste: env
	@chmod +x scripts/pronto-teste.sh
	./scripts/pronto-teste.sh

# Build UI, sobe tudo, aplica migrations (CNAEs) e seed — um comando para ir testar.
pronto: env web-build
	$(COMPOSE_LOCAL) --env-file $(ENV_FILE) up -d --build
	@echo "Aguardando API…"
	@i=0; \
	until $(COMPOSE_LOCAL) --env-file $(ENV_FILE) exec -T api php -r 'exit(0);' >/dev/null 2>&1; do \
		i=$$((i+1)); \
		if [ $$i -gt 60 ]; then echo "API não subiu a tempo"; exit 1; fi; \
		sleep 2; \
	done
	$(COMPOSE_LOCAL) --env-file $(ENV_FILE) exec -T api php artisan migrate --force
	$(COMPOSE_LOCAL) --env-file $(ENV_FILE) exec -T api php artisan db:seed --force
	@$(MAKE) health
	@echo ""
	@echo "============================================"
	@echo "  PRONTO PARA TESTAR"
	@echo "  URL:   http://localhost:$${WEB_PORT:-8057}"
	@echo "  Login: admin@literp.local / Admin@Literp57"
	@echo "  Hard refresh: Ctrl+Shift+R"
	@echo "  Teste CNPJ: Empresa / Clientes / Fornecedores"
	@echo "    → Buscar API free → abas Atividades + Sócios"
	@echo "============================================"

# LITERP — contratos operacionais (docs/05_DOCKER_E_DEPLOY.md)
COMPOSE ?= docker compose
ENV_FILE ?= .env

.PHONY: help env up down build logs health ps migrate seed-lab shell-api restart pronto teste web-build dfe-check sync-app-key

help:
	@echo "LITERP targets:"
	@echo "  make teste     - 100% pronto p/ testar DF-e (key+UI+up+migrate+health+dfe)"
	@echo "  make pronto    - build web + sobe stack + migrate + seed + health"
	@echo "  make env       - cria .env a partir de .env.example"
	@echo "  make up        - sobe stack (build se preciso)"
	@echo "  make down      - para stack"
	@echo "  make health    - checa /health via web"
	@echo "  make logs      - tail dos serviços"
	@echo "  make migrate   - php artisan migrate"
	@echo "  make shell-api - shell no container api"
	@echo "  make dfe-check - prontidão DF-e (empresa/A1/stage/NSU/bloqueio)"
	@echo "  make dfe-chaves - baixa chaves do piloto (consChNFe → caixa)"
	@echo "  make sync-app-key - alinha APP_KEY do .env raiz com apps/api/.env"

env:
	@test -f $(ENV_FILE) || cp -n .env.example $(ENV_FILE)
	@echo "OK $(ENV_FILE)"

web-build:
	cd apps/web && npm run build

up: env
	@test -f apps/web/dist/index.html || (cd apps/web && npm install && npm run build)
	$(COMPOSE) up -d --build
	@echo "Web: http://localhost:$${WEB_PORT:-8057}  API: http://localhost:$${API_PORT:-8050}"

down:
	$(COMPOSE) down

build:
	$(COMPOSE) build

restart:
	$(COMPOSE) restart

logs:
	$(COMPOSE) logs -f --tail=200

ps:
	$(COMPOSE) ps

health:
	@out=$$(curl -fsS "http://127.0.0.1:$${WEB_PORT:-8057}/health"); \
		echo "$$out"; \
		echo "$$out" | grep -q '"status":"ok"' && echo "health OK" || (echo "health FAIL"; exit 1)

migrate:
	$(COMPOSE) exec api php artisan migrate --force

seed-lab:
	$(COMPOSE) exec api php artisan db:seed --force

shell-api:
	$(COMPOSE) exec api sh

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
	$(COMPOSE) exec -T api php artisan dfe:status

# Baixa as chaves do piloto via consChNFe → caixa.
# Exige Empresa + A1 + ERP_STAGE=production para NF comercial.
dfe-chaves:
	$(COMPOSE) exec -T api php artisan dfe:buscar-chaves --file=storage/app/dfe-inbox/chaves-piloto-entrada.txt

# Um comando: deixa 100% pronto para ir testar (DF-e / Entradas).
teste: env
	@chmod +x scripts/pronto-teste.sh
	./scripts/pronto-teste.sh

# Build UI, sobe tudo, aplica migrations (CNAEs) e seed — um comando para ir testar.
pronto: env web-build
	$(COMPOSE) up -d --build
	@echo "Aguardando API…"
	@i=0; \
	until $(COMPOSE) exec -T api php -r 'exit(0);' >/dev/null 2>&1; do \
		i=$$((i+1)); \
		if [ $$i -gt 60 ]; then echo "API não subiu a tempo"; exit 1; fi; \
		sleep 2; \
	done
	$(COMPOSE) exec -T api php artisan migrate --force
	$(COMPOSE) exec -T api php artisan db:seed --force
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

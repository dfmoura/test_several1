.PHONY: up down up-aws down-aws aws-check php-cve-check promote-prod build logs migrate seed seed-produtos-cadastro seed-estoque-virada seed-estoque-enderecos limpar-estoque limpar-cadeia-pos-orc preparar-ensaio-estoque limpar-operacional limpar-sistema promover-conta limpar-livro-conta alinhar-primeiro-cadastro vincular-empresa shell health doctor web-build stage-web-context pronto-etiquetas-volume pronto-pa-embalagem pronto-faturamento-rolo pronto-estoque-saldo-volumes pronto-estoque-ajuste-virada-volumes pronto-estoque-ajuste-volumes pronto-estoque-ajuste-qr pronto-guardar pronto-retiradas pronto-op-gate-saida-critica pronto-op-passa-bobinas pronto-op-partida-bobinas pronto-ficha-chao pronto-op-ficha-modelos pronto-ficha-planilha pronto-nfe-pa pronto-nfe-mista pronto-nfe-destinadas pronto-produto-modelo pronto-orc-faca-tamanho pronto-orc-insumo-picker pronto-mapa-facas-catalogo pronto-faca-amolacao orc-rbac condicao-pagamento-pronto backlog-pronto formulas-orc-pronto plataforma-pronto queue-logs scheduler-logs guia-pdf guia-pdf-parceiros guia-pdf-produtos ensaio-asaas ensaio-asaas-ativar ensaio-asaas-desativar ensaio-asaas-tunnel cenario-mensalidade-pos-cortesia ci-flexorc export-envio-proposta

# Caminho canônico: docs/DEPLOY_LOCAL_AWS.md
# Local SEM docker-compose.local.yml = containers up sem :8043 → ERR_CONNECTION_REFUSED
COMPOSE_LOCAL := docker compose -f docker-compose.yml -f docker-compose.local.yml
COMPOSE_AWS   := docker compose -f docker-compose.yml -f docker-compose.aws.yml --env-file .env.aws

# Worker do atendimento WhatsApp só sobe quando o atendimento está ligado.
WHATSAPP_PROFILE = $$(grep -qE '^WHATSAPP_ATENDIMENTO_MODO=(teste|ativo)' $(1) apps/api/.env 2>/dev/null && echo --profile whatsapp)

up:
	cp -n .env.example .env 2>/dev/null || true
	$(MAKE) stage-web-context
	$(COMPOSE_LOCAL) --env-file .env $(call WHATSAPP_PROFILE,.env) up -d --build
	@echo ""
	@echo "→ http://localhost:8043  (SPA + API)  [ERP_STAGE=local]"
	@echo "→ http://localhost:8043/api/v1/health"
	@echo "Login: /login  ·  conta master: plataforma:criar-conta  ·  alinhar: make alinhar-primeiro-cadastro EMAIL=…"

down:
	$(COMPOSE_LOCAL) --env-file .env --profile whatsapp down

# Diagnóstico rápido: Docker + portas publicadas + health (evita chase de ERR_CONNECTION_REFUSED)
doctor:
	@echo "== Docker =="
	@docker info >/dev/null 2>&1 && echo "ok: daemon" || (echo "FAIL: Docker parado — sudo systemctl start docker"; exit 1)
	@echo "== Containers =="
	@$(COMPOSE_LOCAL) --env-file .env ps
	@echo "== Portas no host (precisa 8043) =="
	@docker port erp43_web 80 >/dev/null 2>&1 && docker port erp43_web 80 || (echo "FAIL: web sem publish — rode: make up"; exit 1)
	@echo "== Health =="
	@curl -sfS -m 5 http://localhost:8043/api/v1/health; echo
	@curl -sfS -o /dev/null -w "SPA HTTP %{http_code}\n" -m 5 http://localhost:8043/

up-aws:
	@test -f .env.aws || (echo "Crie .env.aws (cp .env.aws.homolog.example .env.aws) e rode make aws-check"; exit 1)
	./scripts/aws-ready-check.sh .env.aws
	$(COMPOSE_AWS) $(call WHATSAPP_PROFILE,.env.aws) up -d --build
	@echo ""
	@echo "→ Stack AWS no ar. Health: curl -sS http://127.0.0.1:$${WEB_PORT:-80}/api/v1/health"

down-aws:
	@test -f .env.aws || (echo "Falta .env.aws"; exit 1)
	$(COMPOSE_AWS) --profile whatsapp down

aws-check:
	./scripts/aws-ready-check.sh $${ERP_ENV_FILE:-.env.aws}

# CVE PHP: confirma ≥ 8.4.27 em app/queue/scheduler (stack no ar).
php-cve-check:
	@if [ -f .env.aws ]; then \
	  COMPOSE="$(COMPOSE_AWS)" ./scripts/php-runtime-cve-check.sh; \
	else \
	  COMPOSE="$(COMPOSE_LOCAL) --env-file .env" ./scripts/php-runtime-cve-check.sh; \
	fi

# Extrai MAIL_*/VIAZAP_* do apps/api/.env local → arquivo para mesclar no .env.aws (Lightsail).
export-envio-proposta:
	./scripts/export-envio-proposta-env.sh $${OUT:-/tmp/flexoerp-envio-proposta.env}

promote-prod:
	./scripts/promote-homolog-to-production.sh

build:
	$(COMPOSE_LOCAL) --env-file .env build

logs:
	$(COMPOSE_LOCAL) --env-file .env logs -f app web mysql queue scheduler

queue-logs:
	$(COMPOSE_LOCAL) --env-file .env logs -f queue

scheduler-logs:
	$(COMPOSE_LOCAL) --env-file .env logs -f scheduler

migrate:
	$(COMPOSE_LOCAL) --env-file .env exec app php artisan migrate --force

# Piloto NF-e SEFAZ: status/seed numeração + A1. Uso:
#   make nfe-serie
#   make nfe-serie ARGS='seed EMP-00001 --ultimo=1234'
nfe-serie:
	$(COMPOSE_LOCAL) --env-file .env exec app php artisan nfe:serie $(or $(ARGS),status)

seed:
	$(COMPOSE_LOCAL) --env-file .env exec app php artisan db:seed --force

# Catálogo Camada A (flags lote/validade). Idempotente; não zera custo_medio existente.
# Uso: make seed-produtos-cadastro
seed-produtos-cadastro:
	$(COMPOSE_LOCAL) --env-file .env exec app php artisan erp:seed-produtos-cadastro $(ARGS)

# Virada de estoque (AJU A03 · consolidado 32 + tintas operacionais). Idempotente.
# SKU com saldo e controla_lote sem linhas em estoque_lotes: backfill (não altera qtde/CM).
# Uso: make seed-estoque-virada
#      make seed-estoque-virada ARGS='--dry-run'
#      make seed-estoque-virada ARGS='--endereco=L0001'   (obrigatório se há mais de um local ativo)
#      make seed-estoque-virada ARGS='--incluir-demos --solicitante=diogomou@gmail.com'
seed-estoque-virada:
	$(COMPOSE_LOCAL) --env-file .env exec app php artisan erp:seed-estoque-virada $(ARGS)

# Gabarito 6×4×4 vãos (ADR_CADASTRO_INSUMO_VOLUME F4). Idempotente.
# Uso: make seed-estoque-enderecos
seed-estoque-enderecos:
	$(COMPOSE_LOCAL) --env-file .env exec app php artisan erp:seed-estoque-enderecos $(ARGS)

# Limpa operacional (PAR/PRD/ORC/PED/OP/FAT/OC/estoque/TIT) preservando ADMIN + seu PAR.
# Plataforma (EMP, RBAC, catálogos, naturezas, DEP, BEM, CFIN, hubs) e audit_log permanecem.
# Zera só o ledger de estoque da EMP (saldos/lotes/MOV/AJU/INV/NF-e entrada).
# Preserva produtos, PAR, endereços, DF-e na caixa; reabre OC recebida. Lab only.
# Compras+cadastro (ensaio do zero): ARGS='--com-produtos' (implica apagar OCs).
# Uso: make limpar-estoque
#      make limpar-estoque ARGS='--dry-run'
#      make limpar-estoque ARGS='--empresa=EMP-00001'
#      make limpar-estoque ARGS='--com-produtos'
#      make limpar-estoque ARGS='--com-oc'
limpar-estoque:
	$(COMPOSE_LOCAL) --env-file .env exec app php artisan erp:limpar-estoque --force $(ARGS)

# Lab/homolog: zera PED/OP/FAT/ENT/TIT RECEBER e deixa ORCs em preparação (por EMP).
# Não apaga PAR/produtos/OC; não roda em production. Ledger: make limpar-estoque depois se preciso.
# Uso: make limpar-cadeia-pos-orc
#      make limpar-cadeia-pos-orc ARGS='--dry-run'
#      make limpar-cadeia-pos-orc ARGS='--empresa=EMP-00001'
limpar-cadeia-pos-orc:
	$(COMPOSE_LOCAL) --env-file .env exec app php artisan erp:limpar-cadeia-pos-orc --force $(ARGS)

# Monta cenário local: estoque_ativo + OC + DF-e amostra amarrada (saldo continua 0 até você receber).
# Uso: make preparar-ensaio-estoque
#      make preparar-ensaio-estoque ARGS='--sem-amarrar'
preparar-ensaio-estoque:
	$(COMPOSE_LOCAL) --env-file .env exec app php artisan erp:preparar-ensaio-estoque $(ARGS)

# Atenção: irreversível nos documentos. Preferir make limpar-sistema (repor cadastro + virada).
# Uso: make limpar-operacional
#      make limpar-operacional ARGS='--dry-run'
limpar-operacional:
	$(COMPOSE_LOCAL) --env-file .env exec app php artisan erp:limpar-operacional --force $(ARGS)

# Higiene canônica do lab/homolog (estudo 32: virada por cadastro + saldo, sem histórico de teste).
# 1) documentos/lixo  2) seed idempotente (users, PAR, 89 famílias, BEM)  3) locais L0001+  4) AJU A03 de abertura em L0001.
# Não herda ARGS de limpar-operacional (dry-run não deve repor estoque).
limpar-sistema:
	$(COMPOSE_LOCAL) --env-file .env exec app php artisan erp:limpar-operacional --force
	$(COMPOSE_LOCAL) --env-file .env exec app php artisan db:seed --force
	$(COMPOSE_LOCAL) --env-file .env exec app php artisan erp:seed-estoque-enderecos
	$(COMPOSE_LOCAL) --env-file .env exec app php artisan erp:seed-estoque-virada --endereco=L0001

# Conta FLEXORC canônica: preserva o e-mail + operador TRIGGER; remove demais contas/EMPs.
# O livro da conta (PAR/ORC/catálogo) permanece. Não restaura demo RLP.
# Uso: make promover-conta EMAIL=varandasdorio1@gmail.com
#      make promover-conta EMAIL=… ARGS='--dry-run'
promover-conta:
	@test -n "$(EMAIL)" || (echo "Informe EMAIL=…"; exit 1)
	$(COMPOSE_LOCAL) --env-file .env exec app php artisan plataforma:promover-conta $(EMAIL) --force $(ARGS)

# Zera o livro de UMA conta FLEXORC (EMPs + ORC/TIT/PAR/catálogo). Preserva login + mensalidade.
# Uso: make limpar-livro-conta EMAIL=varandasdorio1@gmail.com
#      make limpar-livro-conta EMAIL=… ARGS='--dry-run'
limpar-livro-conta:
	@test -n "$(EMAIL)" || (echo "Informe EMAIL=…"; exit 1)
	$(COMPOSE_LOCAL) --env-file .env exec app php artisan plataforma:limpar-livro-conta $(EMAIL) --force $(ARGS)

# Primeiro cadastro FLEXORC: conta vira USR-00001; remove legado demo RLP.
# Uso: make alinhar-primeiro-cadastro EMAIL=varandasdorio1@gmail.com
#      make alinhar-primeiro-cadastro EMAIL=… ARGS='--dry-run'
alinhar-primeiro-cadastro:
	@test -n "$(EMAIL)" || (echo "Informe EMAIL=…"; exit 1)
	$(COMPOSE_LOCAL) --env-file .env exec app php artisan plataforma:alinhar-primeiro-cadastro $(EMAIL) --force $(ARGS)

# Anexa EMP existente ao usuário (sem reabrir CNPJ). UDI oficial na nuvem:
#   make vincular-empresa EMAIL=diogo.moura@triggerti.com ARGS='--cnpj=58820046000137 --ativar-venda'
#   make vincular-empresa EMAIL=… ARGS='--cnpj=… --dry-run'
vincular-empresa:
	@test -n "$(EMAIL)" || (echo "Informe EMAIL=…"; exit 1)
	$(COMPOSE_LOCAL) --env-file .env exec app php artisan plataforma:vincular-empresa $(EMAIL) --force $(ARGS)

orc-rbac:
	$(COMPOSE_LOCAL) --env-file .env exec app php artisan orcamento:ensure-rbac
	@echo "Saia e entre de novo no browser (Ctrl+Shift+R)."

# Fórmulas ORC parametrizadas: seed de parâmetros do motor em todas as EMPs + testes + SPA.
formulas-orc-pronto:
	@chmod +x scripts/formulas-orc-pronto.sh
	./scripts/formulas-orc-pronto.sh

# Condições de pagamento: RBAC + seed canônico + rebuild SPA (menu Cadastros).
condicao-pagamento-pronto:
	$(COMPOSE_LOCAL) --env-file .env exec app php artisan migrate --force
	$(COMPOSE_LOCAL) --env-file .env exec app php artisan condicao-pagamento:ensure-rbac
	$(COMPOSE_LOCAL) --env-file .env exec app php artisan condicao-pagamento:ensure-sugestoes
	$(MAKE) web-build
	@echo ""
	@echo "→ http://localhost:8043/condicoes-pagamento"
	@echo "→ Cadastros → Condições de pagamento  ·  hard refresh Ctrl+Shift+R"

# Backlog: RBAC consulta nos papéis + cache + rebuild SPA.
backlog-pronto:
	$(COMPOSE_LOCAL) --env-file .env exec app php artisan migrate --force
	$(COMPOSE_LOCAL) --env-file .env exec app php artisan cache:clear
	$(COMPOSE_LOCAL) --env-file .env exec app php artisan permission:cache-reset
	$(COMPOSE_LOCAL) --env-file .env exec app php artisan backlog:ensure-rbac
	$(COMPOSE_LOCAL) --env-file .env exec app php vendor/bin/phpunit --filter BacklogTest
	$(MAKE) web-build
	@echo ""
	@echo "→ http://localhost:8043/backlog"
	@echo "→ Administração → Backlog  ·  hard refresh Ctrl+Shift+R  ·  logout/login se a sessão for antiga"

# Console TRIGGER (lab): RBAC + operador + phpunit ConsolePlataformaTest.
# Override: PLATAFORMA_OPS_EMAIL=… PLATAFORMA_OPS_PASSWORD=… make plataforma-pronto
plataforma-pronto:
	@chmod +x scripts/plataforma-pronto.sh
	./scripts/plataforma-pronto.sh

shell:
	$(COMPOSE_LOCAL) --env-file .env exec app sh

health:
	curl -sS http://localhost:8043/api/v1/health; echo

# Regressão FLEXORC: multi-EMP + fatia comercial (norma §7.B + ORC/sinal/onboarding).
ci-flexorc:
	@chmod +x scripts/ci-flexorc.sh
	./scripts/ci-flexorc.sh

# Ensaio ASAAS ≈ produção (tunnel flexorc + webhook). Norma: docs/ADR_ENSAIO_ASAAS_FLEXORC.md
ensaio-asaas:
	@chmod +x scripts/ensaio-asaas-ready.sh
	./scripts/ensaio-asaas-ready.sh

ensaio-asaas-ativar:
	@chmod +x scripts/ensaio-asaas-ready.sh
	./scripts/ensaio-asaas-ready.sh --ativar
	@echo "→ make down && make up   depois: make ensaio-asaas"

ensaio-asaas-desativar:
	@chmod +x scripts/ensaio-asaas-ready.sh
	./scripts/ensaio-asaas-ready.sh --desativar
	@echo "→ make down && make up"

# Requer sudo: aponta flexorc.triggerti.com → :8043 e reinicia cloudflared
ensaio-asaas-tunnel:
	@chmod +x scripts/fix-cloudflared-flexorc-8043.sh
	@echo "Execute: sudo bash scripts/fix-cloudflared-flexorc-8043.sh"
	@echo "Depois:  make ensaio-asaas"

# Cadastro atual ≈ produção: cortesia acabou, 1ª mensalidade vence hoje. Não apaga EMP/PAR/ORC.
# Uso: make cenario-mensalidade-pos-cortesia
#      make cenario-mensalidade-pos-cortesia EMAIL=seu@email.com
#      make cenario-mensalidade-pos-cortesia EMAIL=… ARGS='--dry-run'
cenario-mensalidade-pos-cortesia:
	$(COMPOSE_LOCAL) --env-file .env exec app php artisan plataforma:abrir-cobranca-pos-cortesia $(EMAIL) --force $(ARGS)
	@echo "→ Login: http://localhost:8043/login  ·  cai em /conta/mensalidade"
	@echo "→ Pagar agora (cartão ASAAS sandbox). Webhook: make ensaio-asaas"

web-build:
	cd apps/web && npm ci && npm run build
	$(MAKE) stage-web-context
	# Prefer recreate com volume local (dist); senão build da imagem 43-web.
	$(COMPOSE_LOCAL) --env-file .env up -d --force-recreate --no-build web || \
	  ($(COMPOSE_LOCAL) --env-file .env build web && \
	   $(COMPOSE_LOCAL) --env-file .env up -d --force-recreate --no-build web)

# Host com Docker: ficha-cliente ORC/PED com Emitente + Cliente completo
pronto-ficha-cliente-identidade:
	bash scripts/pronto-ficha-cliente-identidade.sh

# Contexto mínimo da imagem web (dist + branding + nginx) — evita scan de apps/api/storage.
stage-web-context:
	@test -f apps/web/dist/index.html || (cd apps/web && npm ci && npm run build)
	rm -rf .web-docker-context
	mkdir -p .web-docker-context
	cp -a apps/web/dist .web-docker-context/dist
	cp docker/nginx/default.conf .web-docker-context/default.conf
	cp -a branding .web-docker-context/branding
	cp docker/nginx/Dockerfile.dist .web-docker-context/Dockerfile

# Host com Docker: sobe stack + SPA Guardar (volume ↔ local)
pronto-guardar:
	bash scripts/pronto-guardar.sh

# Host com Docker: SPA Retiradas (coleta dirigida A–C) + migration handoff
pronto-retiradas:
	bash scripts/pronto-retiradas.sh

# Host com Docker: OP com papel/acabamento sem SKU — gate Confirmar saída
pronto-op-gate-saida-critica:
	bash scripts/pronto-op-gate-saida-critica.sh

# Host com Docker: OP FLM/LAM com bobinas na largura — Usar sugestão / + volume
pronto-op-coleta-largura:
	bash scripts/pronto-op-coleta-largura.sh

# Host com Docker: OP papel 249 mm × bobina 250 mm (partida)
pronto-op-coleta-249:
	bash scripts/pronto-op-coleta-249.sh

# Host com Docker: OP com Passa/partida + grade bobinas a devolver no kit
pronto-op-passa-bobinas:
	bash scripts/pronto-op-passa-bobinas.sh

# Host com Docker: OP partida multi-volume (2×180 → 155 / 1707 m · 3 VOL)
pronto-op-partida-bobinas:
	bash scripts/pronto-op-partida-bobinas.sh

# Host com Docker: ficha OP Impressão e acabamento (satélite unificado)
pronto-ficha-chao:
	bash scripts/pronto-ficha-chao.sh

# Host com Docker: Ficha da OP (medida em todos os modelos) + fecho planejado imutável
pronto-op-ficha-modelos:
	bash scripts/pronto-op-ficha-modelos.sh

# Host com Docker: Pedidos · Ficha planilha (qtde/comissão por modelo)
pronto-ficha-planilha:
	bash scripts/pronto-ficha-planilha.sh

# Host com Docker: SPA DANFE + PED PRODUZIDO com matriz (NF-e = PA)
pronto-nfe-pa:
	bash scripts/pronto-nfe-pa.sh

# Host com Docker: PED misto e PED só-PA prontos para faturar (natureza, CFOP, XML)
pronto-nfe-mista:
	bash scripts/pronto-nfe-mista.sh

# Host com Docker: SPA ORC com chip Tamanho/Diâmetro na faca
pronto-orc-faca-tamanho:
	bash scripts/pronto-orc-faca-tamanho.sh

# Host com Docker: overlay papel/acabamento no ORC (cadastro ativo; saldo informativo)
pronto-orc-insumo-picker:
	bash scripts/pronto-orc-insumo-picker.sh

# Aplica mapa_facas.json com segurança (seed aditivo + metadados; sem force na EMP).
pronto-mapa-facas-catalogo:
	bash scripts/pronto-mapa-facas-catalogo.sh

# Host com Docker: ciclo de amolação aberto; NFS-e 10536 e NF-e 43401 nas caixas
pronto-faca-amolacao:
	bash scripts/pronto-faca-amolacao.sh

# Host com Docker: inventário físico QR (volume+local) — migrate + SPA
pronto-estoque-inventario-qr:
	bash scripts/pronto-estoque-inventario-qr.sh

# Host com Docker: sobe stack + SPA etiquetas Elgin 50×40 — pronto para testar
pronto-etiquetas-volume:
	bash scripts/pronto-etiquetas-volume.sh

# Host com Docker: embalagem PA bobina→caixa + etiquetas BOB/CX
pronto-pa-embalagem:
	bash scripts/pronto-pa-embalagem.sh

# Host com Docker: PED embalado → faturar NF-e ROLO (padrão) / ETIQUETA
pronto-faturamento-rolo:
	bash scripts/pronto-faturamento-rolo.sh

# Host com Docker: sobe stack + SPA com coluna Volumes no Saldo — pronto para testar
pronto-estoque-saldo-volumes:
	bash scripts/pronto-estoque-saldo-volumes.sh

# Host com Docker: sobe stack + SPA Ajustes A03 (volumes de abertura / implantação)
pronto-estoque-ajuste-virada-volumes:
	bash scripts/pronto-estoque-ajuste-virada-volumes.sh

# Host com Docker: Ajustes com volumes entrada/baixa (padrão receber) — migrate SPA + PHPUnit
pronto-estoque-ajuste-volumes:
	bash scripts/pronto-estoque-ajuste-volumes.sh

# Host com Docker: Ajustes contagem avulsa por QR (volume+local) — migrate + SPA
pronto-estoque-ajuste-qr:
	bash scripts/pronto-estoque-ajuste-qr.sh

# Host com Docker: sobe stack + SPA Caixa de NF-e / NF-e vinculadas — pronto para testar
pronto-nfe-destinadas:
	bash scripts/pronto-nfe-destinadas.sh

# Host com Docker: sobe stack + SPA “Novo a partir deste” (produto modelo)
pronto-produto-modelo:
	bash scripts/pronto-produto-modelo.sh

guia-pdf: guia-pdf-parceiros guia-pdf-produtos

guia-pdf-parceiros:
	python3 scripts/gerar_guia_importacao_parceiros.py

guia-pdf-produtos:
	python3 scripts/gerar_guia_importacao_produtos.py

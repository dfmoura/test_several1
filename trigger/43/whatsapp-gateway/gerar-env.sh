#!/usr/bin/env bash
# Cria o .env do gateway com segredos novos.
set -euo pipefail
cd "$(dirname "$0")"
[[ -f .env ]] && { echo ".env já existe; nada foi alterado." >&2; exit 1; }

r() { openssl rand -hex 24; }
umask 077
sed -e "s/^GATEWAY_TOKEN=.*/GATEWAY_TOKEN=$(r)/" \
    -e "s/^EVOLUTION_KEY=.*/EVOLUTION_KEY=$(r)/" \
    -e "s/^EVOLUTION_WEBHOOK_KEY=.*/EVOLUTION_WEBHOOK_KEY=$(r)/" \
    -e "s/^POSTGRES_PASSWORD=.*/POSTGRES_PASSWORD=$(r)/" \
    -e "s/^ERP_WEBHOOK_SECRET=.*/ERP_WEBHOOK_SECRET=$(r)/" \
    .env.example > .env
echo ".env criado. Preencha ERP_WEBHOOK_URL e, na AWS, DOMAIN e ACME_EMAIL."

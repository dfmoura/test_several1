#!/usr/bin/env bash
# Sobe o gateway na VM da AWS com HTTPS.
set -euo pipefail
cd "$(dirname "$0")"
[[ -f .env ]] || { echo "Rode ./gerar-env.sh antes." >&2; exit 1; }
set -a; . ./.env; set +a

falha() { echo "ERRO: $*" >&2; exit 1; }
[[ -n "${DOMAIN:-}" && -n "${ACME_EMAIL:-}" ]] || falha "defina DOMAIN e ACME_EMAIL no .env"
[[ "${GATEWAY_BIND:-127.0.0.1}" == "127.0.0.1" ]] || falha "na AWS, GATEWAY_BIND deve ser 127.0.0.1"
for k in GATEWAY_TOKEN EVOLUTION_KEY EVOLUTION_WEBHOOK_KEY POSTGRES_PASSWORD; do
  v="${!k:-}"; [[ ${#v} -ge 32 ]] || falha "$k ausente ou curto"
done
if [[ -n "${ERP_WEBHOOK_URL:-}" ]]; then
  [[ "$ERP_WEBHOOK_URL" == https://* ]] || falha "ERP_WEBHOOK_URL deve ser https://"
  [[ ${#ERP_WEBHOOK_SECRET} -ge 32 ]] || falha "ERP_WEBHOOK_SECRET ausente ou curto"
fi
mem_mb=$(awk '/MemTotal/ {print int($2/1024)}' /proc/meminfo)
(( mem_mb >= 1800 )) || falha "memória insuficiente (${mem_mb} MB); use uma VM de 2 GB ou mais"

docker compose -f docker-compose.yml -f docker-compose.aws.yml up -d --build
docker compose -f docker-compose.yml -f docker-compose.aws.yml ps
echo "Gateway em https://${DOMAIN}/health"

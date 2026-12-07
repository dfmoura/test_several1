#!/usr/bin/env bash
# Ops — anexa EMP UDI oficial (58820046000137) a um usuário FLEXOERP.
# Uso na Lightsail (com .env.aws) ou lab (compose local):
#
#   ./scripts/vincular-empresa-udi.sh --dry-run EMAIL=diogo.moura@triggerti.com
#   ./scripts/vincular-empresa-udi.sh EMAIL=diogo.moura@triggerti.com
#
# Não apaga EMP; só pivot empresa_user (+ venda_ativa com --ativar-venda, default on).
set -euo pipefail
ROOT="$(cd "$(dirname "$0")/.." && pwd)"
cd "$ROOT"

EMAIL=""
DRY=0
ATIVAR_VENDA=1
CNPJ="58820046000137"

for arg in "$@"; do
  case "$arg" in
    --dry-run) DRY=1 ;;
    --sem-ativar-venda) ATIVAR_VENDA=0 ;;
    EMAIL=*) EMAIL="${arg#EMAIL=}" ;;
    CNPJ=*) CNPJ="${arg#CNPJ=}" ;;
    *)
      echo "Uso: $0 [--dry-run] [--sem-ativar-venda] EMAIL=user@dominio [CNPJ=…]" >&2
      exit 1
      ;;
  esac
done

if [[ -z "$EMAIL" ]]; then
  echo "Informe EMAIL=…" >&2
  exit 1
fi

ARGS=(plataforma:vincular-empresa "$EMAIL" "--cnpj=$CNPJ" --force)
if [[ "$ATIVAR_VENDA" -eq 1 ]]; then
  ARGS+=(--ativar-venda)
fi
if [[ "$DRY" -eq 1 ]]; then
  ARGS+=(--dry-run)
fi

if [[ -f .env.aws ]]; then
  echo "→ compose AWS (.env.aws)"
  docker compose -f docker-compose.yml -f docker-compose.aws.yml --env-file .env.aws exec -T app php artisan "${ARGS[@]}"
else
  echo "→ compose local (.env)"
  docker compose -f docker-compose.yml -f docker-compose.local.yml --env-file .env exec -T app php artisan "${ARGS[@]}"
fi

#!/usr/bin/env bash
# Backup operacional LITERP (MySQL + volume storage_private) — sem destruir dados.
# Uso local/AWS:
#   ./scripts/backup-literp.sh
#   BACKUP_DIR=/var/backups/literp ./scripts/backup-literp.sh
#   COMPOSE="docker compose -f docker-compose.yml -f docker-compose.aws.yml --env-file .env.aws" ./scripts/backup-literp.sh
#
set -euo pipefail

ROOT="$(cd "$(dirname "$0")/.." && pwd)"
cd "$ROOT"

BACKUP_DIR="${BACKUP_DIR:-$ROOT/.backups}"
STAMP="$(date -u +%Y%m%dT%H%M%SZ)"
OUT="$BACKUP_DIR/$STAMP"
COMPOSE="${COMPOSE:-docker compose -f docker-compose.yml -f docker-compose.local.yml --env-file .env}"
KEEP="${BACKUP_KEEP:-14}"

mkdir -p "$OUT"

echo "=== literp backup → $OUT ==="

# MySQL dump (container literp57_mysql ou serviço mysql)
if $COMPOSE ps --status running 2>/dev/null | grep -E 'mysql|literp57_mysql' >/dev/null; then
  DB_NAME="$($COMPOSE exec -T mysql printenv MYSQL_DATABASE 2>/dev/null | tr -d '\r' || echo literp)"
  DB_USER="$($COMPOSE exec -T mysql printenv MYSQL_USER 2>/dev/null | tr -d '\r' || echo literp)"
  DB_PASS="$($COMPOSE exec -T mysql printenv MYSQL_PASSWORD 2>/dev/null | tr -d '\r' || true)"
  echo "Dump MySQL ($DB_NAME)…"
  $COMPOSE exec -T mysql mysqldump \
    -u"$DB_USER" ${DB_PASS:+-p"$DB_PASS"} \
    --single-transaction --routines --triggers --no-tablespaces \
    "$DB_NAME" | gzip -c > "$OUT/mysql.sql.gz"
else
  echo "AVISO: MySQL não está no ar — pulando dump." >&2
fi

# Volume storage_private (XML fiscal) — copia via container api se existir
if $COMPOSE ps --status running 2>/dev/null | grep -E 'api|literp57_api' >/dev/null; then
  echo "Arquivando storage/app/private…"
  $COMPOSE exec -T api tar -C /var/www/html/storage/app -czf - private 2>/dev/null \
    > "$OUT/storage_private.tar.gz" || echo "AVISO: storage private vazio/indisponível." >&2
fi

# Metadados (sem secrets)
{
  echo "stamp=$STAMP"
  echo "host=$(hostname 2>/dev/null || true)"
  echo "compose=$COMPOSE"
  if [[ -f .env ]]; then
    grep -E '^(ERP_STAGE|APP_URL|DB_DATABASE)=' .env 2>/dev/null || true
  fi
  if [[ -f .env.aws ]]; then
    grep -E '^(ERP_STAGE|APP_URL|DB_DATABASE)=' .env.aws 2>/dev/null || true
  fi
  echo "NOTE=Preserve APP_KEY fora deste tarball (A1/MFA)."
} > "$OUT/meta.txt"

echo "OK $OUT"
ls -lh "$OUT"

# Retenção
if [[ "$KEEP" =~ ^[0-9]+$ ]] && [[ "$KEEP" -gt 0 ]]; then
  mapfile -t OLD < <(find "$BACKUP_DIR" -mindepth 1 -maxdepth 1 -type d -printf '%f\n' 2>/dev/null | sort -r | tail -n +"$((KEEP + 1))" || true)
  for d in "${OLD[@]:-}"; do
    [[ -n "$d" ]] || continue
    echo "Prune $BACKUP_DIR/$d"
    rm -rf "$BACKUP_DIR/$d"
  done
fi

echo "Lembrete: guarde APP_KEY e .env.aws em cofre separado do backup de dados."

#!/usr/bin/env bash
# Restore operacional LITERP a partir de .backups/<stamp>/
# Fail-closed: NÃO aplica sem RESTORE_CONFIRM=YES.
# NÃO altera APP_KEY / .env (A1 e MFA dependem da chave atual).
#
# Uso (ensaio seguro — só valida artefatos):
#   ./scripts/restore-literp.sh --dry-run 20261207T192831Z
#   DRY_RUN=1 ./scripts/restore-literp.sh
#
# Uso (destrutivo — substitui MySQL + storage/private):
#   RESTORE_CONFIRM=YES ./scripts/restore-literp.sh 20261207T192831Z
#   RESTORE_CONFIRM=YES SKIP_PRE_BACKUP=1 ./scripts/restore-literp.sh <stamp>
#
# AWS:
#   COMPOSE="docker compose -f docker-compose.yml -f docker-compose.aws.yml --env-file .env.aws" \
#     RESTORE_CONFIRM=YES ./scripts/restore-literp.sh <stamp>
#
set -euo pipefail

ROOT="$(cd "$(dirname "$0")/.." && pwd)"
cd "$ROOT"

BACKUP_DIR="${BACKUP_DIR:-$ROOT/.backups}"
COMPOSE="${COMPOSE:-docker compose -f docker-compose.yml -f docker-compose.local.yml --env-file .env}"
DRY_RUN="${DRY_RUN:-0}"
SKIP_PRE_BACKUP="${SKIP_PRE_BACKUP:-0}"
RESTORE_CONFIRM="${RESTORE_CONFIRM:-}"

STAMP=""
while [[ $# -gt 0 ]]; do
  case "$1" in
    --dry-run) DRY_RUN=1; shift ;;
    --help|-h)
      sed -n '2,20p' "$0"
      exit 0
      ;;
    -*)
      echo "Opção desconhecida: $1" >&2
      exit 2
      ;;
    *)
      STAMP="$1"
      shift
      ;;
  esac
done

if [[ -z "$STAMP" ]]; then
  STAMP="$(find "$BACKUP_DIR" -mindepth 1 -maxdepth 1 -type d -printf '%f\n' 2>/dev/null | sort -r | head -1 || true)"
fi

if [[ -z "$STAMP" ]]; then
  echo "ERRO: nenhum backup em $BACKUP_DIR" >&2
  exit 1
fi

SRC="$BACKUP_DIR/$STAMP"
SQL="$SRC/mysql.sql.gz"
STORE="$SRC/storage_private.tar.gz"

echo "=== literp restore ← $SRC ==="
echo "compose=$COMPOSE"
echo "dry_run=$DRY_RUN"

[[ -d "$SRC" ]] || { echo "ERRO: pasta inexistente: $SRC" >&2; exit 1; }
[[ -f "$SQL" ]] || { echo "ERRO: falta mysql.sql.gz" >&2; exit 1; }

# Valida artefatos (sempre)
if ! gzip -t "$SQL" 2>/dev/null; then
  echo "ERRO: mysql.sql.gz corrompido (gzip -t falhou)" >&2
  exit 1
fi
HEAD="$(gzip -dc "$SQL" | head -c 200 || true)"
if ! printf '%s' "$HEAD" | grep -qiE 'MySQL dump|MariaDB dump|--'; then
  echo "ERRO: mysql.sql.gz não parece um dump SQL" >&2
  exit 1
fi
ok() { printf '  OK  %s\n' "$*"; }
ok "mysql.sql.gz íntegro ($(du -h "$SQL" | awk '{print $1}'))"

if [[ -f "$STORE" ]]; then
  if ! tar -tzf "$STORE" >/dev/null 2>&1; then
    echo "ERRO: storage_private.tar.gz inválido" >&2
    exit 1
  fi
  ok "storage_private.tar.gz listável ($(du -h "$STORE" | awk '{print $1}'))"
else
  echo "  WARN storage_private.tar.gz ausente — restore só do MySQL"
fi

if [[ -f "$SRC/meta.txt" ]]; then
  ok "meta.txt presente"
  sed 's/^/       /' "$SRC/meta.txt" | head -20
fi

echo
echo "Lembrete: APP_KEY NÃO é restaurada daqui — use a mesma chave do ambiente de origem."

if [[ "$DRY_RUN" == "1" ]]; then
  echo
  echo "RESULTADO: dry-run OK — artefatos válidos. Nada foi aplicado."
  echo "Para aplicar: RESTORE_CONFIRM=YES $0 $STAMP"
  exit 0
fi

if [[ "$RESTORE_CONFIRM" != "YES" ]]; then
  echo
  echo "RECUSADO: restore destrutivo exige RESTORE_CONFIRM=YES" >&2
  echo "Ensaio sem risco: $0 --dry-run $STAMP" >&2
  exit 1
fi

if ! $COMPOSE ps --status running 2>/dev/null | grep -qE 'mysql|literp57_mysql'; then
  echo "ERRO: MySQL não está no ar" >&2
  exit 1
fi

if [[ "$SKIP_PRE_BACKUP" != "1" ]]; then
  echo "Pré-backup de segurança antes do restore…"
  BACKUP_DIR="$BACKUP_DIR" COMPOSE="$COMPOSE" "$ROOT/scripts/backup-literp.sh"
else
  echo "AVISO: SKIP_PRE_BACKUP=1 — sem snapshot imediato pré-restore."
fi

DB_NAME="$($COMPOSE exec -T mysql printenv MYSQL_DATABASE 2>/dev/null | tr -d '\r' || echo literp)"
DB_USER="$($COMPOSE exec -T mysql printenv MYSQL_USER 2>/dev/null | tr -d '\r' || echo literp)"
DB_PASS="$($COMPOSE exec -T mysql printenv MYSQL_PASSWORD 2>/dev/null | tr -d '\r' || true)"

echo "Restaurando MySQL ($DB_NAME)…"
# shellcheck disable=SC2086
gzip -dc "$SQL" | $COMPOSE exec -T mysql mysql \
  -u"$DB_USER" ${DB_PASS:+-p"$DB_PASS"} \
  "$DB_NAME"

if [[ -f "$STORE" ]]; then
  if $COMPOSE ps --status running 2>/dev/null | grep -qE 'api|literp57_api'; then
    echo "Restaurando storage/app/private…"
    $COMPOSE exec -T api sh -c 'rm -rf /var/www/html/storage/app/private/* 2>/dev/null; mkdir -p /var/www/html/storage/app/private'
    $COMPOSE exec -T -i api tar -C /var/www/html/storage/app -xzf - < "$STORE"
  else
    echo "AVISO: API fora do ar — storage não restaurado." >&2
  fi
fi

echo "Limpando caches Laravel (se API no ar)…"
if $COMPOSE ps --status running 2>/dev/null | grep -qE 'api|literp57_api'; then
  $COMPOSE exec -T api php artisan optimize:clear 2>/dev/null || true
fi

echo
echo "OK restore de $STAMP concluído."
echo "Verifique: curl -fsS http://127.0.0.1:\${WEB_PORT:-8057}/health && login + A1 aptidão."
echo "Se A1/MFA falharem: APP_KEY do ambiente ≠ chave do backup de origem."

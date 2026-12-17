#!/bin/sh
set -e
cd /var/www/html

if [ ! -f artisan ]; then
  echo "literp-entrypoint: apps/api ainda sem Laravel (artisan ausente)." >&2
  exec "$@"
fi

# Estágio canônico: local | homolog | production
ERP_STAGE="${ERP_STAGE:-local}"
case "$ERP_STAGE" in
  local|homolog|production) ;;
  *)
    echo "literp-entrypoint: ERP_STAGE inválido: '$ERP_STAGE' (use local|homolog|production)" >&2
    exit 1
    ;;
esac

# Homolog/prod: nunca seed no boot (preserva senhas e dados).
if [ "$ERP_STAGE" = "production" ] || [ "$ERP_STAGE" = "homolog" ]; then
  if [ "${LITERP_BOOT_SEED:-false}" = "true" ]; then
    echo "literp-entrypoint: AVISO LITERP_BOOT_SEED ignorado em ERP_STAGE=$ERP_STAGE (seed manual se banco vazio)." >&2
  fi
  LITERP_BOOT_SEED=false
fi

# Production: debug e drivers fake são erro de configuração.
if [ "$ERP_STAGE" = "production" ]; then
  if [ "${APP_DEBUG:-false}" = "true" ]; then
    echo "literp-entrypoint: ERRO APP_DEBUG=true com ERP_STAGE=production — recusando boot." >&2
    exit 1
  fi
  if [ "${INTER_COBRANCA_DRIVER:-}" = "fake" ]; then
    echo "literp-entrypoint: ERRO INTER_COBRANCA_DRIVER=fake em production — recusando boot." >&2
    exit 1
  fi
  if [ "${NFE_DRIVER:-}" = "fake" ]; then
    echo "literp-entrypoint: ERRO NFE_DRIVER=fake em production — recusando boot." >&2
    exit 1
  fi
  if [ "${DFE_DRIVER:-}" = "fake" ]; then
    echo "literp-entrypoint: ERRO DFE_DRIVER=fake em production — recusando boot." >&2
    exit 1
  fi
fi

# vendor: em local pode instalar; em homolog/prod exige imagem/volume já com vendor.
if [ ! -f vendor/autoload.php ]; then
  if [ "$ERP_STAGE" = "local" ]; then
    composer install --no-interaction --prefer-dist
  else
    echo "literp-entrypoint: ERRO vendor ausente em ERP_STAGE=$ERP_STAGE — rode composer no build/lab antes." >&2
    exit 1
  fi
fi

if [ ! -f .env ]; then
  cp .env.example .env 2>/dev/null || true
fi

# APP_KEY: NUNCA regenerar em homolog/production (quebra A1/MFA).
if ! grep -qE '^APP_KEY=base64:[A-Za-z0-9+/=]{20,}$' .env 2>/dev/null \
  && ! printf '%s' "${APP_KEY:-}" | grep -qE '^base64:[A-Za-z0-9+/=]{20,}$'; then
  if [ "$ERP_STAGE" = "local" ]; then
    sed -i 's/^APP_KEY=.*/APP_KEY=/' .env 2>/dev/null || true
    php artisan key:generate --force --no-interaction || true
  else
    echo "literp-entrypoint: ERRO APP_KEY ausente em ERP_STAGE=$ERP_STAGE — defina no .env.aws e preserve." >&2
    exit 1
  fi
fi

ENV_KEY="$(grep -E '^APP_KEY=' .env 2>/dev/null | head -1 | cut -d= -f2-)"
if printf '%s' "$ENV_KEY" | grep -qE '^base64:[A-Za-z0-9+/=]{20,}$'; then
  case "${APP_KEY:-}" in
    ''|'null'|null) export APP_KEY="$ENV_KEY" ;;
  esac
  if ! printf '%s' "${APP_KEY:-}" | grep -qE '^base64:[A-Za-z0-9+/=]{20,}$'; then
    export APP_KEY="$ENV_KEY"
  fi
fi

_set_env() {
  # Escreve KEY=value no .env sem sed-in-place (evita quebra com espaço/&/" ).
  _k="$1"
  _v="$2"
  [ -z "$_v" ] && return 0
  if [ -f .env ]; then
    grep -vE "^${_k}=" .env > .env.literp-tmp 2>/dev/null || true
    mv .env.literp-tmp .env
  else
    touch .env
  fi
  case "$_v" in
    *[!A-Za-z0-9_./:@+-]*|*" "*)
      _vq=$(printf '%s' "$_v" | sed -e 's/\\/\\\\/g' -e 's/"/\\"/g')
      printf '%s="%s"\n' "$_k" "$_vq" >> .env
      ;;
    *)
      printf '%s=%s\n' "$_k" "$_v" >> .env
      ;;
  esac
}

_set_env DB_CONNECTION "${DB_CONNECTION:-mysql}"
_set_env DB_HOST "${DB_HOST:-mysql}"
_set_env DB_PORT "${DB_PORT:-3306}"
_set_env DB_DATABASE "${DB_DATABASE:-literp}"
_set_env DB_USERNAME "${DB_USERNAME:-literp}"
_set_env DB_PASSWORD "${DB_PASSWORD:-literp_secret}"
_set_env REDIS_HOST "${REDIS_HOST:-redis}"
_set_env REDIS_PORT "${REDIS_PORT:-6379}"
_set_env CACHE_STORE "${CACHE_STORE:-redis}"
_set_env QUEUE_CONNECTION "${QUEUE_CONNECTION:-redis}"
_set_env SESSION_DRIVER "${SESSION_DRIVER:-redis}"
_set_env ERP_STAGE "$ERP_STAGE"
_set_env APP_URL "${APP_URL:-http://localhost:8057}"
_set_env SANCTUM_STATEFUL_DOMAINS "${SANCTUM_STATEFUL_DOMAINS:-localhost:8057,127.0.0.1:8057}"
if [ -n "${SESSION_DOMAIN:-}" ]; then
  _set_env SESSION_DOMAIN "$SESSION_DOMAIN"
else
  _set_env SESSION_DOMAIN ""
fi
_set_env ADMIN_EMAIL "${ADMIN_EMAIL:-admin@literp.local}"
_set_env ADMIN_PASSWORD "${ADMIN_PASSWORD:-Admin@Literp57}"
# E-mail instalação (ADR-022) — espelha env do Compose no .env do container.
_set_env MAIL_MAILER "${MAIL_MAILER:-log}"
_set_env MAIL_HOST "${MAIL_HOST:-127.0.0.1}"
_set_env MAIL_PORT "${MAIL_PORT:-2525}"
_set_env MAIL_FROM_ADDRESS "${MAIL_FROM_ADDRESS:-hello@example.com}"
_set_env MAIL_FROM_NAME "${MAIL_FROM_NAME:-LITERP}"
if [ -n "${MAIL_SCHEME:-}" ] && [ "${MAIL_SCHEME}" != "null" ]; then
  _set_env MAIL_SCHEME "$MAIL_SCHEME"
else
  _set_env MAIL_SCHEME ""
fi
if [ -n "${MAIL_USERNAME:-}" ] && [ "${MAIL_USERNAME}" != "null" ]; then
  _set_env MAIL_USERNAME "$MAIL_USERNAME"
else
  _set_env MAIL_USERNAME ""
fi
if [ -n "${MAIL_PASSWORD:-}" ] && [ "${MAIL_PASSWORD}" != "null" ]; then
  _set_env MAIL_PASSWORD "$MAIL_PASSWORD"
else
  _set_env MAIL_PASSWORD ""
fi
if [ -n "${SESSION_SECURE_COOKIE:-}" ]; then
  _set_env SESSION_SECURE_COOKIE "$SESSION_SECURE_COOKIE"
fi

# Espera MySQL (só no processo api com migrate)
if [ "${LITERP_BOOT_MIGRATE:-}" = "true" ]; then
  echo "literp-entrypoint: aguardando MySQL (ERP_STAGE=$ERP_STAGE)..."
  i=0
  until php -r 'try { new PDO("mysql:host=".getenv("DB_HOST").";port=3306;dbname=".getenv("DB_DATABASE"), getenv("DB_USERNAME"), getenv("DB_PASSWORD")); exit(0);} catch (Throwable $e) { exit(1); }' 2>/dev/null; do
    i=$((i + 1))
    if [ "$i" -ge 60 ]; then
      echo "literp-entrypoint: MySQL indisponível após espera." >&2
      break
    fi
    sleep 1
  done
  echo "literp-entrypoint: php artisan migrate --force"
  if ! php artisan migrate --force --no-interaction; then
    echo "literp-entrypoint: MIGRATE FALHOU — colunas novas podem faltar." >&2
    if [ "${LITERP_BOOT_MIGRATE_SOFT:-}" != "true" ]; then
      exit 1
    fi
  fi
  if [ "${LITERP_BOOT_SEED:-}" = "true" ]; then
    echo "literp-entrypoint: db:seed (só local / explícito)"
    php artisan db:seed --force --no-interaction || true
  fi
fi

exec "$@"

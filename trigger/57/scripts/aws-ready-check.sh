#!/usr/bin/env bash
# Valida .env.aws antes de subir no Lightsail (padrão trigger/43, LITERP).
# Uso:
#   ./scripts/aws-ready-check.sh
#   ./scripts/aws-ready-check.sh .env.aws
#   ERP_ENV_FILE=.env.aws.homolog.example ./scripts/aws-ready-check.sh
#
set -euo pipefail

ROOT="$(cd "$(dirname "$0")/.." && pwd)"
cd "$ROOT"

ENV_FILE="${1:-${ERP_ENV_FILE:-.env.aws}}"
FAIL=0

ok() { printf '  OK  %s\n' "$*"; }
bad() { printf '  FAIL %s\n' "$*"; FAIL=1; }
warn() { printf '  WARN %s\n' "$*"; }

echo "=== literp aws-ready-check ==="
echo "Arquivo: $ENV_FILE"
echo

if [[ ! -f "$ENV_FILE" ]]; then
  bad "arquivo não encontrado (cp .env.aws.homolog.example .env.aws)"
  exit 1
fi

get() {
  local key="$1"
  grep -E "^${key}=" "$ENV_FILE" 2>/dev/null | head -1 | cut -d= -f2- | tr -d '\r' || true
}

STAGE="$(get ERP_STAGE)"
APP_ENV="$(get APP_ENV)"
DEBUG="$(get APP_DEBUG)"
SEED="$(get LITERP_BOOT_SEED)"
KEY="$(get APP_KEY)"
URL="$(get APP_URL)"
FRONT="$(get FRONTEND_URL)"
CHECKOUT="$(get CHECKOUT_PUBLIC_BASE_URL)"
DBPASS="$(get DB_PASSWORD)"
ROOTPASS="$(get DB_ROOT_PASSWORD)"
ADMINPASS="$(get ADMIN_PASSWORD)"
INTER_DRV="$(get INTER_COBRANCA_DRIVER)"
INTER_SEC="$(get INTER_WEBHOOK_SECRET)"
NFE_DRV="$(get NFE_DRIVER)"
DFE_DRV="$(get DFE_DRIVER)"
SF_DRV="$(get SUPERFRETE_DRIVER)"
SECURE="$(get SESSION_SECURE_COOKIE)"
STATEFUL="$(get SANCTUM_STATEFUL_DOMAINS)"
A1_CNPJ="$(get A1_EXIGE_CNPJ_IDENTICO)"

case "$STAGE" in
  homolog|production) ok "ERP_STAGE=$STAGE" ;;
  local) bad "ERP_STAGE=local — na AWS use homolog ou production" ;;
  *) bad "ERP_STAGE inválido: '$STAGE' (homolog|production)" ;;
esac

if [[ "$DEBUG" == "true" ]]; then
  if [[ "$STAGE" == "production" ]]; then
    bad "APP_DEBUG=true em production — recusado"
  else
    warn "APP_DEBUG=true em homolog — preferível false"
  fi
else
  ok "APP_DEBUG=$DEBUG"
fi

if [[ "$SEED" == "true" ]]; then
  bad "LITERP_BOOT_SEED=true — na AWS deve ser false (seed manual se banco vazio)"
else
  ok "LITERP_BOOT_SEED=${SEED:-false}"
fi

if printf '%s' "$KEY" | grep -qE '^base64:[A-Za-z0-9+/=]{20,}$'; then
  ok "APP_KEY definida (PRESERVE se já há A1/MFA cifrados)"
else
  bad "APP_KEY ausente/inválida — gere uma vez e preserve"
fi

if [[ "$URL" == *"seudominio"* ]] || [[ -z "$URL" ]] || [[ "$URL" == *"localhost"* ]]; then
  bad "APP_URL ainda placeholder/local: $URL"
elif [[ "$URL" == *"sandliterp"* ]]; then
  if [[ "$STAGE" == "production" ]]; then
    bad "APP_URL=$URL — sandliterp é tunnel de lab; use https://prodliterp001.triggerti.com"
  else
    warn "APP_URL no tunnel sandliterp (lab). Homolog online: https://prodliterp001.triggerti.com"
  fi
elif [[ "$URL" == *"prodliterp001.triggerti.com"* ]]; then
  ok "APP_URL=$URL (host oficial)"
else
  ok "APP_URL=$URL"
fi

if [[ -n "$FRONT" && "$FRONT" == *"sandliterp"* && "$STAGE" == "production" ]]; then
  bad "FRONTEND_URL no sandliterp em production"
elif [[ -n "$FRONT" && "$FRONT" == *"localhost"* && "$STAGE" == "production" ]]; then
  bad "FRONTEND_URL local em production: $FRONT"
elif [[ -n "$FRONT" ]]; then
  ok "FRONTEND_URL=$FRONT"
fi

if [[ -n "$CHECKOUT" && ( "$CHECKOUT" == *"localhost"* || "$CHECKOUT" == *"sandliterp"* ) && "$STAGE" == "production" ]]; then
  bad "CHECKOUT_PUBLIC_BASE_URL lab em production: $CHECKOUT"
elif [[ -n "$CHECKOUT" ]]; then
  ok "CHECKOUT_PUBLIC_BASE_URL=$CHECKOUT"
fi

for pair in "DB_PASSWORD:$DBPASS" "DB_ROOT_PASSWORD:$ROOTPASS" "ADMIN_PASSWORD:$ADMINPASS"; do
  name="${pair%%:*}"
  val="${pair#*:}"
  if [[ -z "$val" ]] || [[ "$val" == TROCAR* ]] || [[ "$val" == *"literp_secret"* ]] || [[ "$val" == *"root_secret"* ]] || [[ "$val" == *"Admin@Literp57"* ]]; then
    bad "$name ainda fraca/placeholder"
  else
    ok "$name definida (não placeholder)"
  fi
done

if [[ "$STAGE" == "production" && "$APP_ENV" != "production" ]]; then
  warn "ERP_STAGE=production mas APP_ENV=$APP_ENV (recomendado APP_ENV=production)"
fi

# Drivers: production não aceita fake.
if [[ "$STAGE" == "production" ]]; then
  if [[ "$INTER_DRV" == "fake" || -z "$INTER_DRV" ]]; then
    bad "INTER_COBRANCA_DRIVER=$INTER_DRV — em production use sandbox|production"
  else
    ok "INTER_COBRANCA_DRIVER=$INTER_DRV"
  fi
  if [[ "$NFE_DRV" == "fake" ]]; then
    bad "NFE_DRIVER=fake em production"
  else
    ok "NFE_DRIVER=${NFE_DRV:-sefaz}"
  fi
  if [[ "$DFE_DRV" == "fake" ]]; then
    bad "DFE_DRIVER=fake em production"
  else
    ok "DFE_DRIVER=${DFE_DRV:-sefaz}"
  fi
  if [[ "$SF_DRV" == "fake" ]]; then
    warn "SUPERFRETE_DRIVER=fake em production — frete real indisponível"
  fi
  if [[ -z "$INTER_SEC" ]]; then
    bad "INTER_WEBHOOK_SECRET vazio — obrigatório em production"
  else
    ok "INTER_WEBHOOK_SECRET definido"
  fi
  if [[ "$SECURE" != "true" ]]; then
    bad "SESSION_SECURE_COOKIE deve ser true em production (HTTPS)"
  else
    ok "SESSION_SECURE_COOKIE=true"
  fi
else
  if [[ "$INTER_DRV" == "fake" ]]; then
    warn "INTER_COBRANCA_DRIVER=fake em homolog — ok só para ensaio"
  fi
  if [[ -z "$INTER_SEC" && "$INTER_DRV" != "fake" ]]; then
    bad "INTER_WEBHOOK_SECRET vazio com driver Inter real"
  elif [[ -n "$INTER_SEC" ]]; then
    ok "INTER_WEBHOOK_SECRET definido"
  fi
fi

if [[ -z "$STATEFUL" || "$STATEFUL" == *"localhost"* ]]; then
  if [[ "$STAGE" == "production" ]]; then
    bad "SANCTUM_STATEFUL_DOMAINS ainda local/vazio: $STATEFUL"
  else
    warn "SANCTUM_STATEFUL_DOMAINS=$STATEFUL"
  fi
else
  ok "SANCTUM_STATEFUL_DOMAINS=$STATEFUL"
fi

# P1-04: A1 CNPJ idêntico fail-closed em homolog/production
if [[ "$STAGE" == "homolog" || "$STAGE" == "production" ]]; then
  if [[ "$A1_CNPJ" != "true" && "$A1_CNPJ" != "1" ]]; then
    bad "A1_EXIGE_CNPJ_IDENTICO deve ser true em $STAGE (agora='$A1_CNPJ')"
  else
    ok "A1_EXIGE_CNPJ_IDENTICO=true"
  fi
fi

# ADR-022 — e-mail instalação: soft (ainda não bloqueia go-live; disparos = BL futura)
MAIL_MAILER="$(get MAIL_MAILER)"
MAIL_USER="$(get MAIL_USERNAME)"
MAIL_PASS="$(get MAIL_PASSWORD)"
MAIL_FROM="$(get MAIL_FROM_ADDRESS)"
if [[ "${MAIL_MAILER:-log}" == "smtp" ]]; then
  if [[ -z "$MAIL_USER" || -z "$MAIL_PASS" || -z "$MAIL_FROM" ]]; then
    warn "MAIL_MAILER=smtp sem USER/PASS/FROM completos — /health.mail.smtp_pronto=false"
  else
    ok "MAIL_MAILER=smtp com credenciais presentes (App Password; não echo)"
  fi
elif [[ "$STAGE" == "production" ]]; then
  warn "MAIL_MAILER=${MAIL_MAILER:-log} em production — ok até 1º disparo; configure Gmail (ADR-022)"
else
  ok "MAIL_MAILER=${MAIL_MAILER:-log} (lab/homolog sem envio real)"
fi

echo
if [[ "$FAIL" -ne 0 ]]; then
  echo "RESULTADO: NÃO pronto — corrija os FAIL acima."
  exit 1
fi

echo "RESULTADO: pronto para make up-aws (com --env-file $ENV_FILE)."
echo "Lembretes host: swap (scripts/lightsail-setup-swap.sh), só 80/443, snapshot antes da virada."
echo "PRESERVE APP_KEY se já houver certificado A1 / MFA no banco."

#!/usr/bin/env bash
# Pré-voo local antes da thread Lightsail — não sobe AWS; não altera dados.
# Uso: ./scripts/preflight-literp.sh   |   make preflight
#
set -euo pipefail

ROOT="$(cd "$(dirname "$0")/.." && pwd)"
cd "$ROOT"

COMPOSE="${COMPOSE:-docker compose -f docker-compose.yml -f docker-compose.local.yml --env-file .env}"
WEB_PORT="${WEB_PORT:-8057}"
FAIL=0

ok() { printf '  OK  %s\n' "$*"; }
bad() { printf '  FAIL %s\n' "$*"; FAIL=1; }
warn() { printf '  WARN %s\n' "$*"; }

echo "=== literp preflight (local, sem Lightsail) ==="
echo

# 1) Stack
if ! $COMPOSE ps --status running 2>/dev/null | grep -qE 'api|literp57_api'; then
  bad "API não está no ar (make up)"
else
  ok "API no ar"
fi

# 2) Health
if curl -fsS "http://127.0.0.1:${WEB_PORT}/health" >/tmp/literp-preflight-health.json 2>/dev/null; then
  stage="$(python3 -c 'import json;print(json.load(open("/tmp/literp-preflight-health.json")).get("stage",""))' 2>/dev/null || true)"
  status="$(python3 -c 'import json;print(json.load(open("/tmp/literp-preflight-health.json")).get("status",""))' 2>/dev/null || true)"
  if [[ "$status" == "ok" ]]; then
    ok "health status=ok stage=${stage:-?}"
  else
    bad "health status=$status"
  fi
  if [[ "$stage" == "local" ]]; then
    warn "ERP_STAGE=local — Lightsail exige homolog|production no .env.aws"
  fi
else
  bad "health inacessível em :${WEB_PORT}"
fi

# 3) Correlation-id
hdr="$(curl -sS -D - -o /dev/null -H 'Accept: application/json' -H 'X-Request-Id: preflight-cid' \
  "http://127.0.0.1:${WEB_PORT}/api/v1/health" 2>/dev/null | tr -d '\r' || true)"
if printf '%s' "$hdr" | grep -qi '^X-Request-Id: preflight-cid$'; then
  ok "X-Request-Id ecoado"
else
  bad "X-Request-Id não ecoado"
fi

# 3b) CVE PHP (8.4.27+) — não altera dados
chmod +x scripts/cve-ready-check.sh 2>/dev/null || true
if COMPOSE="$COMPOSE" ./scripts/cve-ready-check.sh >/tmp/literp-cve-check.txt 2>&1; then
  ok "cve-ready-check PHP conforme"
else
  bad "cve-ready-check falhou (ver /tmp/literp-cve-check.txt)"
fi

# 4) Migrations pendentes
if $COMPOSE ps --status running 2>/dev/null | grep -qE 'api|literp57_api'; then
  pending="$($COMPOSE exec -T api php artisan migrate:status 2>/dev/null | grep -c Pending || true)"
  if [[ "${pending:-0}" -gt 0 ]]; then
    bad "migrations Pending=$pending (rode make migrate — aditivo)"
  else
    ok "migrations em dia"
  fi
fi

# 5) SPA com painel/resumo (dist costuma estar no .gitignore → --no-ignore)
if [[ -f apps/web/dist/index.html ]]; then
  if rg --no-ignore -q 'painel/resumo' apps/web/dist 2>/dev/null \
    || grep -Rqs 'painel/resumo' apps/web/dist/assets 2>/dev/null; then
    ok "dist contém /painel/resumo"
  else
    bad "dist desatualizado — rode: make web-build (Painel ainda em fan-out)"
  fi
else
  bad "apps/web/dist ausente — make web-build"
fi

# 6) Backup + restore dry-run
if [[ -d .backups ]] && find .backups -mindepth 1 -maxdepth 1 -type d | grep -q .; then
  ok "há backup em .backups/"
  chmod +x scripts/restore-literp.sh
  if ./scripts/restore-literp.sh --dry-run >/tmp/literp-restore-dry.txt 2>&1; then
    ok "restore-dry OK"
  else
    bad "restore-dry falhou (ver /tmp/literp-restore-dry.txt)"
  fi
else
  warn "nenhum backup — rode make backup antes da virada"
fi

# 7) Feature guards P2 + diagnóstico
if $COMPOSE ps --status running 2>/dev/null | grep -qE 'api|literp57_api'; then
  if $COMPOSE exec -T api php artisan test --filter='ApiGuardsP2Test|DeployGuardsDiagnosticoTest' >/tmp/literp-p2-tests.txt 2>&1; then
    ok "Feature guards (P2 + diagnóstico) passaram"
  else
    bad "Feature guards falharam (ver /tmp/literp-p2-tests.txt)"
  fi
fi

# 8) Artefatos AWS (sem exigir .env.aws preenchido)
for f in docker-compose.aws.yml scripts/aws-ready-check.sh docker/php/php.prod.ini \
  .env.aws.homolog.example .env.aws.production.example docs/ops/GO_NO_GO_LIGHTSAIL.md; do
  if [[ -f "$f" ]]; then
    ok "artefato $f"
  else
    bad "faltando $f"
  fi
done

if [[ -f .env.aws ]]; then
  warn ".env.aws presente — rode make aws-check antes do up-aws (não nesta preflight)"
else
  ok ".env.aws ainda não criado (esperado até a thread Lightsail)"
fi

echo
if [[ "$FAIL" -ne 0 ]]; then
  echo "RESULTADO: NÃO pronto para a thread Lightsail — corrija os FAIL."
  exit 1
fi

echo "RESULTADO: código/ops local OK para handoff Lightsail."
echo "Próximo (outra thread): copiar APP_KEY → .env.aws · make aws-check · swap · make up-aws"
echo "Ver: docs/ops/GO_NO_GO_LIGHTSAIL.md"

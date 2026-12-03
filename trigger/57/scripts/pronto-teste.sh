#!/usr/bin/env bash
# Deixa LITERP 100% pronto para testar DF-e / Entradas (sem estragar dados).
# Uso: ./scripts/pronto-teste.sh   ou   make teste
set -euo pipefail
cd "$(dirname "$0")/.."

COMPOSE="${COMPOSE:-docker compose}"
ENV_FILE="${ENV_FILE:-.env}"

echo "==> 1/7 sync APP_KEY (cofre A1)"
make sync-app-key

echo "==> 2/7 build UI"
make web-build

echo "==> 3/7 stack up"
# shellcheck disable=SC1091
set -a; source "$ENV_FILE"; set +a
$COMPOSE up -d --build

echo "==> 4/7 aguardar API"
i=0
until $COMPOSE exec -T api php -r 'exit(0);' >/dev/null 2>&1; do
  i=$((i + 1))
  if [ "$i" -gt 60 ]; then
    echo "API não subiu a tempo" >&2
    exit 1
  fi
  sleep 2
done

echo "==> 5/7 migrate + seed admin + limpar config/cache + restart worker"
$COMPOSE exec -T api php artisan migrate --force --no-interaction
$COMPOSE exec -T api php artisan db:seed --force --no-interaction
$COMPOSE exec -T api php artisan config:clear --no-interaction || true
$COMPOSE exec -T api php artisan cache:clear --no-interaction || true
$COMPOSE restart worker scheduler api >/dev/null

echo "==> 6/7 health"
# espera proxy web
i=0
until curl -fsS "http://127.0.0.1:${WEB_PORT:-8057}/health" >/dev/null 2>&1; do
  i=$((i + 1))
  if [ "$i" -gt 40 ]; then
    echo "health FAIL — web não respondeu" >&2
    exit 1
  fi
  sleep 2
done
make health

echo "==> 7/8 dfe:status"
$COMPOSE exec -T api php artisan dfe:status || true

echo "==> 8/8 nfe:serie status"
$COMPOSE exec -T api php artisan nfe:serie status || true

cat <<EOF

============================================
  PRONTO PARA TESTAR
  URL:   http://localhost:${WEB_PORT:-8057}
  Login: admin@literp.local / Admin@Literp57
  Hard refresh: Ctrl+Shift+R

  --- Entrada (opcional) ---
  Teste A — NF 6863: docs/fixtures/lab-nfe-rolos-bopp-6863.xml
  Teste B — NF 6881: docs/fixtures/lab-nfe-rolos-bopp-6881.xml

  --- Saída NF-e (homolog SEFAZ) ---
  1. Vendas → cliente apto + SKU com NCM/estoque → Confirmar
  2. Faturar (gera FAT + títulos + DFS)
  3. Títulos / NF-e → Emitir NF-e (SEFAZ homolog)
  4. AUTORIZADO → Ver DANFE + Baixar XML + Consultar SEFAZ
  Valide cStat=100 no Consultar SEFAZ (portal web homolog pode mentir).

  Diagnóstico: make dfe-check · make health · nfe:serie status
============================================
EOF

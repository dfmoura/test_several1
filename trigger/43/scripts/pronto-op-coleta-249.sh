#!/usr/bin/env bash
# Stack + SPA + OP papel 249 mm × bobina 250 mm (partida — lista não vazia).
# Uso: bash scripts/pronto-op-coleta-249.sh
set -euo pipefail
ROOT="$(cd "$(dirname "$0")/.." && pwd)"
cd "$ROOT"

COMPOSE=(docker compose -f docker-compose.yml -f docker-compose.local.yml --env-file .env)

echo "== Docker =="
docker info >/dev/null
echo "ok"

echo "== Stack =="
"${COMPOSE[@]}" up -d
"${COMPOSE[@]}" exec -T app php artisan migrate --force --no-interaction
"${COMPOSE[@]}" exec -T app php artisan optimize:clear

echo "== SPA =="
if [[ ! -f apps/web/dist/index.html ]] || ! grep -Rql 'Sem saldo nesta largura' apps/web/dist/assets/*.js 2>/dev/null; then
  (cd apps/web && npm run build)
fi
make stage-web-context
"${COMPOSE[@]}" up -d --force-recreate --no-build web

echo "== Endereços =="
"${COMPOSE[@]}" exec -T app php artisan erp:seed-estoque-enderecos --no-interaction 2>/dev/null || true

echo "== Regressão mm =="
"${COMPOSE[@]}" exec -T app php vendor/bin/phpunit --filter 'OrdemProducaoLarguraMmTest' >/tmp/mm249-phpunit.txt
tail -6 /tmp/mm249-phpunit.txt

echo "== Ensaio OP 249 =="
ENSAIO_OUT="$("${COMPOSE[@]}" exec -T app php artisan tinker --execute="require base_path('database/ensaios/preparar_op_coleta_249.php');")"
echo "$ENSAIO_OUT"
OP_ID="$(printf '%s\n' "$ENSAIO_OUT" | sed -n 's/^OP .* id=\([0-9][0-9]*\).*/\1/p' | head -1)"
PAPEL_MM="$(printf '%s\n' "$ENSAIO_OUT" | sed -n 's/.*Papel mm=\([^ ]*\).*/\1/p' | head -1)"

echo "== Health =="
for i in 1 2 3 4 5 6 7 8; do
  if curl -sfS -m 15 http://localhost:8043/api/v1/health >/dev/null; then
    break
  fi
  sleep 1
done
curl -sfS -m 15 http://localhost:8043/api/v1/health
echo
curl -sfS -o /dev/null -w "SPA HTTP %{http_code}\n" -m 10 http://localhost:8043/

if [[ "${PAPEL_MM}" != "249.00" && "${PAPEL_MM}" != "249" ]]; then
  echo "AVISO: esperava papel mm=249.00, veio '${PAPEL_MM}'." >&2
fi

cat <<EOF

Pronto — papel 249 mm × bobina 250 mm (partida)
  App:       http://localhost:8043
  Login:     http://localhost:8043/login
  OP:        http://localhost:8043/ordens-producao/${OP_ID:-}

Login: admin@retaetiquetas.com.br  /  Admin@123
       (EMP-00001 RETA)

Roteiro
  1. Hard refresh (Ctrl+Shift+R)
  2. Abrir a OP → «O que sai do estoque»
  3. Deve mostrar ~249 mm e «Usar sugestão» / «+ volume» (NÃO «Sem saldo nesta largura»)
  4. Bobina 250 mm = Partida (largura maior)
  5. Confirmar saída

EOF

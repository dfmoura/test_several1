#!/usr/bin/env bash
# Stack local + SPA + OP com bobinas na largura do papel (Usar sugestão / + volume).
# Uso: bash scripts/pronto-op-coleta-largura.sh
#     ou: make pronto-op-coleta-largura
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

echo "== SPA (coleta largura) =="
(cd apps/web && npm run build)
make stage-web-context
"${COMPOSE[@]}" up -d --force-recreate --no-build web

echo "== Endereços de estoque =="
"${COMPOSE[@]}" exec -T app php artisan erp:seed-estoque-enderecos --no-interaction 2>/dev/null || true

echo "== Regressão rápida =="
"${COMPOSE[@]}" exec -T app php vendor/bin/phpunit --filter 'test_aguardando_material_quando_saldo_sku_sem_largura_compativel|test_sem_aguardando_quando_volume_na_largura_cobre' >/tmp/coleta-largura-phpunit.txt
tail -8 /tmp/coleta-largura-phpunit.txt

echo "== Ensaio OP coleta largura =="
ENSAIO_OUT="$("${COMPOSE[@]}" exec -T app php artisan tinker --execute="require base_path('database/ensaios/preparar_op_coleta_largura.php');")"
echo "$ENSAIO_OUT"
OP_ID="$(printf '%s\n' "$ENSAIO_OUT" | sed -n 's/^OP .* id=\([0-9][0-9]*\).*/\1/p' | head -1)"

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

# Confirma que o bundle novo está no dist (mensagem de L×C).
if ! grep -Rql 'Sem saldo nesta largura' apps/web/dist/assets/*.js 2>/dev/null; then
  echo "AVISO: string UX não encontrada no dist — confira o build." >&2
fi

cat <<EOF

Pronto — coleta na largura do papel (200 mm)
  App:       http://localhost:8043
  Login:     http://localhost:8043/login
  OP:        http://localhost:8043/ordens-producao/${OP_ID:-}
  A buscar:  http://localhost:8043/estoque/retiradas/${OP_ID:-}

Login: admin@retaetiquetas.com.br  /  Admin@123
       (EMP-00001 RETA)

Roteiro
  1. Hard refresh (Ctrl+Shift+R)
  2. Abrir a OP → «O que sai do estoque»
  3. Papel MP-FLM-001 · Acabamento MP-LAM-003 — «Usar sugestão» ou «+ volume»
  4. Lista com bobina 200 mm × 1000 m
  5. Confirmar saída (admin ou lab.estoque)

EOF

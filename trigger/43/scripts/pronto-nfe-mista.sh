#!/usr/bin/env bash
# Deixa PED misto e PED só-PA prontos para faturar e conferir NF-e (natureza, CFOP, XML).
# Uso: bash scripts/pronto-nfe-mista.sh  |  make pronto-nfe-mista
set -euo pipefail
ROOT="$(cd "$(dirname "$0")/.." && pwd)"
cd "$ROOT"

COMPOSE=(docker compose -f docker-compose.yml -f docker-compose.local.yml --env-file .env)

echo "== Docker =="
docker info >/dev/null
echo "ok"

echo "== Stack =="
make up

echo "== Cache =="
"${COMPOSE[@]}" exec -T app php artisan optimize:clear >/dev/null

echo "== Ensaio NF-e mista =="
"${COMPOSE[@]}" exec -T app \
  php artisan tinker --execute="require base_path('database/ensaios/preparar_ped_nfe_mista_pronta.php');"

echo "== Health =="
curl -sfS -m 10 http://localhost:8043/api/v1/health
echo
curl -sfS -o /dev/null -w "SPA HTTP %{http_code}\n" -m 10 http://localhost:8043/

cat <<'EOF'

Pronto para testar — NF-e mista e acervo XML

  App:     http://localhost:8043
  Login:   http://localhost:8043/login
           admin@retaetiquetas.com.br  /  Admin@123
  EMP:     EMP-00001 · CRT 3 (Lucro Real)
  Driver:  NFE_DRIVER=fake (autorização de ensaio, com XML)

Roteiro
  1. Hard refresh (Ctrl+Shift+R)
  2. Pedidos → PED-2026-NFPA02 → Faturar
     Prévia: natureza VENDA DE PRODUCAO DO ESTABELECIMENTO · CFOP 5101
     Depois: baixar XML · conferir nfeProc, natOp e CFOP 5101
  3. Pedidos → PED-2026-MISTO01 → Faturar
     Prévia: natureza VENDA DE PRODUCAO E DE MERCADORIA DE TERCEIROS
     Itens: CFOP 5101 (etiqueta) e 5102 (ribbon)
     XML: um natOp misto e os dois CFOP
  4. No FAT autorizado: download do XML continua disponível
     Cancelar NF-e (justificativa ≥ 15 caracteres) se quiser o evento no acervo

Não concluir OP-2026-00001. Sem alterar CRT da EMP neste ensaio.

EOF

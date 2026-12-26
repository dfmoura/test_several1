#!/usr/bin/env bash
# Deixa o ciclo de amolação pronto: facas da NF 43401 em envio aberto; documentos nas caixas.
# Uso: bash scripts/pronto-faca-amolacao.sh  |  make pronto-faca-amolacao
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

echo "== Ensaio amolação =="
"${COMPOSE[@]}" exec -T app \
  php artisan tinker --execute="require base_path('database/ensaios/preparar_faca_amolacao_pronta.php');"

echo "== Health =="
curl -sfS -m 10 http://localhost:8043/api/v1/health
echo
curl -sfS -o /dev/null -w "SPA HTTP %{http_code}\n" -m 10 http://localhost:8043/

if ! grep -Rql 'Enviar para amolar' apps/web/dist/assets/*.js 2>/dev/null; then
  echo "SPA sem o ciclo de amolação — rode make web-build" >&2
  exit 1
fi
if ! grep -Rql 'Baixar XML da remessa' apps/web/dist/assets/*.js 2>/dev/null; then
  echo "SPA sem o ciclo fiscal da remessa — rode make web-build" >&2
  exit 1
fi
if ! grep -Rql 'Imprimir DANFE' apps/web/dist/assets/*.js 2>/dev/null; then
  echo "SPA sem o DANFE da remessa — rode make web-build" >&2
  exit 1
fi
if ! grep -Rql 'Prévia DANFE' apps/web/dist/assets/*.js 2>/dev/null; then
  echo "SPA sem a prévia do DANFE da remessa — rode make web-build" >&2
  exit 1
fi

cat <<'EOF'

Pronto para testar — amolação de faca

  App:     http://localhost:8043
  Login:   http://localhost:8043/login
           admin@retaetiquetas.com.br  /  Admin@123
  EMP:     EMP-00001
  Mapa:    http://localhost:8043/mapa-facas?amolacao=1
  Facas:   10,5X5,1 ESPECIAL e 30,7X10,5 ESPECIAL  (Em amolação)
  Livre:   10,5X5,1 DESENHADA  (Na casa — para um envio novo)
  NFS-e:   10536 PERFIL  R$ 400  NA_CAIXA  (emissão 28/08/2026)
           http://localhost:8043/compras/nfse-tomadas?q=10536&de=2026-08-01&ate=2026-08-31
  NF-e:    43401 PERFIL  R$ 100  DISPONIVEL  CFOP 6916
           http://localhost:8043/compras/nfe-destinadas?q=43401

Roteiro
  1. Hard refresh (Ctrl+Shift+R)
  2. Mapa de facas → filtro Em amolação → abrir 10,5X5,1 ESPECIAL
  3. Remessa: CRT 3 só emite depois do perfil REMESSA_CONSERTO em Empresas → Perfil fiscal. Sem perfil, registre a NF emitida fora. Não inventar CST. Antes de emitir, abra a Prévia DANFE. Com NF autorizada, imprima o DANFE, baixe o XML e cancele em 24h no próprio envio. Depois do retorno, DANFE e XML continuam no histórico do mapa.
  4. Buscar documentos nas caixas
  5. Vincular NFS-e 10536 e NF-e 43401
  6. Registrar retorno — as duas facas voltam para Na casa
  7. Conferir: Caixa de NFS-e (período agosto/2026) ainda pede conferência humana; Caixa de NF-e recusa OC no 43401
  8. Opcional: abrir 10,5X5,1 DESENHADA e Enviar para amolar

EOF

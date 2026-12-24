#!/usr/bin/env bash
# Sobe stack local + SPA com Ficha da OP (/ficha-chao) + páginas de arte dos modelos.
# Uso (no host, com Docker): bash scripts/pronto-ficha-chao.sh
#     ou: make pronto-ficha-chao
set -euo pipefail
ROOT="$(cd "$(dirname "$0")/.." && pwd)"
cd "$ROOT"

COMPOSE=(docker compose -f docker-compose.yml -f docker-compose.local.yml --env-file .env)

echo "== Docker =="
if ! docker info >/dev/null 2>&1; then
  echo "FAIL: Docker API indisponível (sem /var/run/docker.sock)."
  echo "No host: sudo systemctl restart docker"
  echo "Depois: make pronto-ficha-chao"
  exit 1
fi
echo "ok"

echo "== Stack up =="
make up

echo "== Rebuild SPA (Ficha da OP + artes) =="
make web-build
"${COMPOSE[@]}" up -d --force-recreate --no-build web

echo "== Ensaio OP com 3 artes (SVG) =="
ENSAIO_OUT="$("${COMPOSE[@]}" exec -T app php artisan tinker --execute="require base_path('database/ensaios/preparar_op_ficha_artes.php');")"
echo "$ENSAIO_OUT"
OP_ID="$(printf '%s\n' "$ENSAIO_OUT" | sed -n 's/^ARTES OP .* id=\([0-9][0-9]*\).*/\1/p' | head -1)"
if [[ -z "${OP_ID}" ]]; then
  OP_ID="$(printf '%s\n' "$ENSAIO_OUT" | sed -n 's/^OP .* id=\([0-9][0-9]*\).*/\1/p' | head -1)"
fi

echo "== Health =="
for i in 1 2 3 4 5 6 7 8 9 10 12 15; do
  if curl -sfS -m 15 http://localhost:8043/api/v1/health >/dev/null; then
    break
  fi
  sleep 1
done
curl -sfS -m 15 http://localhost:8043/api/v1/health
echo
curl -sfS -o /dev/null -w "SPA HTTP %{http_code}\n" -m 10 http://localhost:8043/

if ! grep -Rql 'op-chao-artes-pagina' apps/web/dist/assets/*.js 2>/dev/null; then
  echo "AVISO: marcador de artes não encontrado no dist — confira o build." >&2
else
  echo "Bundle: artes da ficha presentes"
fi
if ! grep -Rql 'op-chao-artes-saida' apps/web/dist/assets/*.js 2>/dev/null; then
  echo "AVISO: marcador de saída nas artes não encontrado no dist — confira o build." >&2
else
  echo "Bundle: saída nas legendas das artes presente"
fi
if ! grep -Rql 'op-chao-foot-totais' apps/web/dist/assets/*.js 2>/dev/null; then
  echo "AVISO: marcador de totais da impressão não encontrado no dist — confira o build." >&2
else
  echo "Bundle: totais de metragem/M² presentes"
fi
if ! grep -Rql 'op-chao-acab-saida' apps/web/dist/assets/*.js 2>/dev/null; then
  echo "AVISO: marcador de tubete/saída no acabamento não encontrado no dist — confira o build." >&2
else
  echo "Bundle: tubete e saída no acabamento presentes"
fi
if grep -q 'ficha-party-meta' apps/web/src/components/OrdemProducaoFichaChaoSheet.tsx; then
  echo "AVISO: contato/endereço ainda na Ficha da OP — confira o sheet." >&2
else
  echo "Fonte: Cliente da Ficha da OP só com código e nome"
fi
if ! grep -Rql 'op-chao-table--conferencia' apps/web/dist/assets/*.js 2>/dev/null; then
  echo "AVISO: marcador das grades de conferência não encontrado no dist — confira o build." >&2
else
  echo "Bundle: grades de conferência presentes"
fi
if ! grep -Rql 'Perda m' apps/web/dist/assets/*.js 2>/dev/null; then
  echo "AVISO: coluna Perda m da conferência de impressão não encontrada no dist — confira o build." >&2
else
  echo "Bundle: conferência de impressão (Perda m / Acerto m / Ret. m) presente"
fi
if ! grep -Rql 'Etiq.' apps/web/dist/assets/*.js 2>/dev/null; then
  echo "AVISO: coluna Etiq. da conferência de rebobinação não encontrada no dist — confira o build." >&2
else
  echo "Bundle: conferência de rebobinação (Rolos / Etiq.) presente"
fi
if grep -Rql 'Data | Hora Início Fim' apps/web/dist/assets/*.js 2>/dev/null; then
  echo "AVISO: faixa antiga Data | Hora Início Fim ainda no dist — confira o build." >&2
else
  echo "Bundle: faixa antiga de assinatura ausente"
fi
if ! grep -Rql 'op-chao-folha-pe' apps/web/dist/assets/*.js 2>/dev/null; then
  echo "AVISO: marcador do rodapé da folha 1 não encontrado no dist — confira o build." >&2
else
  echo "Bundle: rodapé da folha 1 (autoria + uso interno) presente"
fi
if ! grep -Rql 'op-chao-fiscal' apps/web/dist/assets/*.js 2>/dev/null; then
  echo "AVISO: coluna Descrição fiscal da retirada não encontrada no dist — confira o build." >&2
else
  echo "Bundle: descrição fiscal na retirada da Ficha da OP presente"
fi

make doctor

cat <<EOF

Pronto 100% — Ficha da OP + artes dos modelos
  App:     http://localhost:8043
  Login:   http://localhost:8043/login
           admin@retaetiquetas.com.br / Admin@123
  OP:      http://localhost:8043/ordens-producao/${OP_ID:-}
  Ficha:   http://localhost:8043/ordens-producao/${OP_ID:-}/ficha-chao

Roteiro (Ctrl+Shift+R)
  1. Abrir a Ficha (link acima)
  2. Folha 1: Cliente (código — nome, sem telefone/WhatsApp/e-mail/endereço) → Identidade → Impressão → Acabamento → Retirada → conferência → rodapé
  2b. Conferência: duas grades lado a lado, uma linha em branco para escrever à mão
      Esquerda Impressão: Data · H.início · H.fim · Perda m · Acerto m · Ret. m · Assinatura
      Direita Rebobinação: Data · H.início · H.fim · Rolos · Etiq. · Assinatura
  2c. Rodapé da folha 1: Cadastrado / Última edição + Uso interno · Powered by TRIGGER no pé da página; artes só na folha seguinte
  3. Impressão: Metragem linear e M² por modelo (ensaio: 250/25 · 150/15 · 100/10) + Totais 500 / 50
  4. Acabamento: no fim, Tubete 3" e Saída Esquerda em cada modelo
  5. Folha 2: grade 2×2 com 3 artes (Maçã · Abacate · Limão) — 4º quadrante vazio
  6. Em cada imagem: nome do modelo + saída da bobina (ensaio = Esquerda)
  7. Imprimir (A4 paisagem): rodapé no pé da folha 1; page-break; artes na página seguinte
  8. Opcional: OP com 1 arte só → página única centrada (sem esticar), também com a saída
  9. Opcional: Imprimir lista e Ficha do pedido ainda mostram contato e endereço

EOF

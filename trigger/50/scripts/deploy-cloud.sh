#!/usr/bin/env bash
# Publica trigger/50 na VM Lightsail de produção (rsync + rebuild).
# Preserva .env e data/ na VM. Não altera DNS.
#
# Uso:
#   ./scripts/deploy-cloud.sh
#   PEM=/caminho/chave.pem HOST=18.228.153.43 ./scripts/deploy-cloud.sh
set -euo pipefail

ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
PEM="${PEM:-/home/dfmoura/Documents/sistemas/osb/LightsailDefaultKey-sa-east.pem}"
HOST="${HOST:-18.228.153.43}"
USER="${USER_SSH:-ubuntu}"
REMOTE_DIR="${REMOTE_DIR:-/home/ubuntu/osb-observatorio}"
DOMAIN="${DOMAIN:-licitacoes.osbrasiluberlandia.org}"

if [[ ! -f "$PEM" ]]; then
  echo "Falha: chave SSH não encontrada: $PEM" >&2
  exit 1
fi
chmod 400 "$PEM" 2>/dev/null || true

SSH=(ssh -i "$PEM" -o BatchMode=yes -o ConnectTimeout=25 -o IdentitiesOnly=yes -o StrictHostKeyChecking=accept-new)
RSH="ssh -i $PEM -o BatchMode=yes -o ConnectTimeout=25 -o IdentitiesOnly=yes -o StrictHostKeyChecking=accept-new"

echo "== 1) SSH =="
"${SSH[@]}" "${USER}@${HOST}" 'echo OK; hostname; test -d ~/osb-observatorio && echo REMOTE_OK'

echo "== 2) Backup estático na VM =="
"${SSH[@]}" "${USER}@${HOST}" "set -euo pipefail
cd ~/osb-observatorio
mkdir -p ~/backups
STAMP=\$(date -u +%Y%m%dT%H%M%SZ)
tar -czf ~/backups/pre-deploy-campo-data-\$STAMP.tgz \
  app/static/index.html app/static/style.css app/static/app.js \
  app/consultas/periodo.py app/consultas/deps.py \
  app/consultas/router.py app/consultas/service.py app/consultas/distribuicao.py \
  2>/dev/null || tar -czf ~/backups/pre-deploy-campo-data-\$STAMP.tgz app/static
ls -lh ~/backups/pre-deploy-campo-data-\$STAMP.tgz
"

echo "== 3) Rsync código (preserva .env e data/) =="
rsync -az --info=stats2 \
  --exclude '.env' \
  --exclude 'data/' \
  --exclude '.venv/' \
  --exclude '__pycache__/' \
  --exclude '*.pyc' \
  --exclude '.git/' \
  --exclude '.claude/' \
  --exclude '.cursor/' \
  --exclude '.pytest_cache/' \
  --exclude 'agent-tools/' \
  --exclude 'data/observatorio.runtime.db' \
  --exclude 'data/observatorio.local.db' \
  -e "$RSH" \
  "$ROOT/" "${USER}@${HOST}:${REMOTE_DIR}/"

echo "== 4) Rebuild produção =="
"${SSH[@]}" "${USER}@${HOST}" "set -euo pipefail
cd ~/osb-observatorio
export DOMAIN=${DOMAIN}
docker compose -f docker-compose.yml -f docker-compose.prod.yml --profile https up -d --build
sleep 5
echo '--- health interno ---'
curl -sf http://127.0.0.1:8096/api/health; echo
echo '--- health público ---'
curl -sf https://${DOMAIN}/api/health; echo
echo '--- scheduler (health.threads) ---'
H=\$(curl -sf http://127.0.0.1:8096/api/health)
echo \"\$H\"
echo \"\$H\" | grep -q 'coleta-sched' && echo SCHED_OK || echo SCHED_MISSING
echo \"\$H\" | grep -qE 'thread_viva.: ?true' && echo THREAD_OK || echo THREAD_MISSING
echo '--- env jobs ---'
docker compose -f docker-compose.yml -f docker-compose.prod.yml --profile https exec -T app printenv | grep -E '^(COLETA_SCHEDULER|QSA_CNPJ_JOB_LIMIT|MERCADO_IA_JOB_LIMIT)=' | sort
echo '--- assets ---'
curl -s https://${DOMAIN}/ | grep -oE 'osb50-[0-9]+|ind-campo-data|compras-campo-data|Filtrar por|ind-filtro-porte|ind-pane-evolucao|ind-evo-gran-toggle' | sort -u
echo '--- db ---'
ls -lh data/observatorio.db
"

echo
echo "Deploy concluído."
echo "  URL:     https://${DOMAIN}/"
echo "  Health:  https://${DOMAIN}/api/health"
echo "  Cache:   Ctrl+F5 (osb50-140)"
echo "  Roteiro: TESTAR-AGORA.md"

#!/usr/bin/env bash
# Sobe o stack com e-mail ao tomador pronto para teste (sem apagar volumes/dados).
set -euo pipefail
cd "$(dirname "$0")/.."

PROFILE="${1:-prod}"
API_PORT="${NFSE_HOST_PORT_API:-18100}"
WEB_PORT="${NFSE_HOST_PORT_WEB:-18102}"
API_KEY="$(grep -E '^NFSE_API_KEY=' .env | head -1 | cut -d= -f2- | tr -d '"' || true)"
API_KEY="${API_KEY:-dev-api-key-change-in-production}"

unset DOCKER_HOST || true

echo "==> Pré-checagem Docker"
if ! docker info >/dev/null 2>&1; then
  cat <<'EOF'
Docker não está rodando neste host.

Inicie o daemon (em um terminal normal da máquina) e rode este script de novo:

  sudo service docker start
  # ou abra o Docker Desktop

  cd nfse-nacional
  ./scripts/ready-envio-tomador.sh prod
EOF
  exit 1
fi

echo "==> Conferindo .env (MAIL_*)"
need() { grep -Eq "^$1=.+" .env || { echo "Falta $1 no .env"; exit 1; }; }
need MAIL_MAILER
need MAIL_HOST
need MAIL_USERNAME
need MAIL_PASSWORD
need MAIL_FROM_ADDRESS
grep -q '^MAIL_MAILER=smtp' .env || echo "AVISO: MAIL_MAILER não é smtp"
grep -q '^NFSE_EMAIL_TOMADOR_ENABLED=true' .env || echo "AVISO: NFSE_EMAIL_TOMADOR_ENABLED não é true"

echo "==> Infra (postgres/redis/minio) — sem recreate forçado (dados preservados)"
docker compose --profile "$PROFILE" up -d postgres redis minio
docker compose --profile "$PROFILE" up migrate

echo "==> Rebuild + recreate ($PROFILE) — API / web / danfse (MAIL_* + código novo)"
# --force-recreate só nos app services; volumes Postgres/MinIO intactos (sem down -v)
docker compose --profile "$PROFILE" up -d --build --force-recreate \
  nfse-api nfse-web nfse-danfse

echo "==> Aguardando API..."
for i in $(seq 1 90); do
  if curl -sf -H "X-API-Key: $API_KEY" "http://127.0.0.1:${API_PORT}/health/live" >/dev/null; then
    break
  fi
  sleep 2
  if [[ $i -eq 90 ]]; then
    echo "API não respondeu a tempo"
    docker compose --profile "$PROFILE" logs --tail=100 nfse-api
    exit 1
  fi
done

echo "==> Health (envio_tomador)"
if ! curl -sf -H "X-API-Key: $API_KEY" "http://127.0.0.1:${API_PORT}/health/ready" \
  | tee /tmp/nfse-ready.json \
  | python3 -c 'import json,sys; d=json.load(sys.stdin); e=d.get("envio_tomador") or {}; print(json.dumps(e, indent=2, ensure_ascii=False)); raise SystemExit(0 if (e.get("mail_smtp_pronto") and e.get("habilitado")) else 2)'; then
  echo "SMTP/envio não pronto — MAIL_* no container:"
  docker compose --profile "$PROFILE" exec -T nfse-api sh -c 'echo MAIL_MAILER=$MAIL_MAILER FROM=$MAIL_FROM_ADDRESS USER=$MAIL_USERNAME'
  exit 1
fi

echo "==> NFS-e recentes"
curl -sf -H "X-API-Key: $API_KEY" "http://127.0.0.1:${API_PORT}/v1/nfse?limit=5" \
  | tee /tmp/nfse-list.json \
  | python3 -c 'import json,sys; d=json.load(sys.stdin); items=d.get("items") or []; print("total listado:", len(items));
[print(" ", i.get("chaveAcesso"), i.get("situacao"), "R$", i.get("valorServico")) for i in items]'

CHAVE="$(python3 -c 'import json; items=json.load(open("/tmp/nfse-list.json")).get("items") or []; print(items[0]["chaveAcesso"] if items else "")')"

if [[ -n "$CHAVE" ]]; then
  echo
  echo "==> Prévia envio-email ($CHAVE)"
  curl -sf -H "X-API-Key: $API_KEY" "http://127.0.0.1:${API_PORT}/v1/nfse/${CHAVE}/envio-email" | python3 -m json.tool || true
  echo
  echo "Teste no console:"
  echo "  http://127.0.0.1:${WEB_PORT}/nfse/${CHAVE}"
else
  echo "Nenhuma NFS-e no banco — emita uma com e-mail no tomador/cadastro."
  echo "Console: http://127.0.0.1:${WEB_PORT}/"
fi

echo
echo "Fluxo: Detalhe da NFS-e → Enviar ao tomador → Confirmar envio."
echo "Destino = e-mail do XML ou cadastro do tomador. Remetente = MAIL_FROM_ADDRESS."

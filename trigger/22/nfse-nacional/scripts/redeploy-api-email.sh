#!/usr/bin/env bash
# Rebuild só da API (mensagem/identidade e-mail) — volumes intactos.
set -euo pipefail
cd "$(dirname "$0")/.."

unset DOCKER_HOST || true
API_PORT="${NFSE_HOST_PORT_API:-18100}"
WEB_PORT="${NFSE_HOST_PORT_WEB:-18102}"
API_KEY="$(grep -E '^NFSE_API_KEY=' .env | head -1 | cut -d= -f2- | tr -d '"' || true)"
API_KEY="${API_KEY:-dev-api-key-change-in-production}"
PROFILE="${1:-prod}"

if ! docker info >/dev/null 2>&1; then
  echo "Docker não está acessível neste terminal. Rode: sudo service docker start"
  exit 1
fi

echo "==> Rebuild nfse-api + nfse-web ($PROFILE)"
docker compose --profile "$PROFILE" up -d --build --force-recreate nfse-api nfse-web

echo "==> Aguardando healthy..."
for i in $(seq 1 60); do
  if curl -sf -H "X-API-Key: $API_KEY" "http://127.0.0.1:${API_PORT}/health/live" >/dev/null; then
    break
  fi
  sleep 2
  [[ $i -eq 60 ]] && { docker compose --profile "$PROFILE" logs --tail=40 nfse-api; exit 1; }
done

echo "==> envio_tomador"
curl -sf -H "X-API-Key: $API_KEY" "http://127.0.0.1:${API_PORT}/health/ready" \
  | python3 -c 'import json,sys; e=json.load(sys.stdin).get("envio_tomador") or {}; print(json.dumps(e, indent=2, ensure_ascii=False)); raise SystemExit(0 if e.get("mail_smtp_pronto") and e.get("habilitado") else 2)'

echo
echo "From name no container:"
docker compose --profile "$PROFILE" exec -T nfse-api sh -c 'echo "$MAIL_FROM_NAME"'

CHAVE="$(curl -sf -H "X-API-Key: $API_KEY" "http://127.0.0.1:${API_PORT}/v1/nfse?limit=1" \
  | python3 -c 'import json,sys; items=json.load(sys.stdin).get("items") or []; print(items[0]["chaveAcesso"] if items else "")')"

if [[ -n "$CHAVE" ]]; then
  echo
  echo "Teste: http://127.0.0.1:${WEB_PORT}/nfse/${CHAVE}"
  echo "Detalhe → Enviar ao tomador → Confirmar (nova mensagem TRIGGER)."
else
  echo "Console: http://127.0.0.1:${WEB_PORT}/"
fi

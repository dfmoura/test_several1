#!/usr/bin/env bash
# Gera o QR Code de conexão do WhatsApp em qrcode.png.
set -euo pipefail
cd "$(dirname "$0")"
docker compose exec -T gateway python - <<'PY' > qrcode.png
import base64, json, os, sys, urllib.request
req = urllib.request.Request("http://127.0.0.1:8080/v1/conexao", method="POST",
                             headers={"Authorization": "Bearer " + os.environ["GATEWAY_TOKEN"]})
res = json.load(urllib.request.urlopen(req, timeout=60))
qr = res.get("qrcode")
if not qr:
    print("Estado: " + str(res.get("state")), file=sys.stderr)
    sys.exit(0 if res.get("state") == "open" else 1)
sys.stdout.buffer.write(base64.b64decode(qr.split(",")[-1]))
PY
if [[ -s qrcode.png ]]; then
  echo "QR Code salvo em $(pwd)/qrcode.png. Leia em WhatsApp > Aparelhos conectados."
else
  rm -f qrcode.png
fi

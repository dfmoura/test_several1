#!/usr/bin/env bash
# Acrescenta sandliterp.triggerti.com → localhost:8057 no tunnel triggerti-painel.
# Espelho de trigger/44 (viazap) e trigger/43 (flexorc). Não altera painel/flexorc/viazap.
# Uso:
#   sudo bash scripts/apply-cloudflare-sandliterp-tunnel.sh
#   sudo bash scripts/apply-cloudflare-sandliterp-tunnel.sh --dns   # também cria/atualiza CNAME
#
set -euo pipefail

CFG=/etc/cloudflared/config.yml
SERVICE=cloudflared
HOSTNAME=sandliterp.triggerti.com
ORIGIN=http://localhost:8057
TUNNEL_NAME=triggerti-painel
TUNNEL_UUID=8fd48cee-4cf5-49e0-a9ca-574ccea6ec67
DO_DNS=0

for arg in "$@"; do
  case "$arg" in
    --dns) DO_DNS=1 ;;
    -h|--help)
      echo "Uso: sudo bash $0 [--dns]"
      exit 0
      ;;
  esac
done

if [[ ${EUID:-$(id -u)} -ne 0 ]]; then
  exec sudo -E bash "$0" "$@"
fi

if [[ ! -f "$CFG" ]]; then
  echo "ERRO: não achei $CFG" >&2
  exit 1
fi

if ! grep -q "tunnel: ${TUNNEL_NAME}" "$CFG"; then
  echo "ERRO: $CFG não é o tunnel ${TUNNEL_NAME} — abortando sem mudanças." >&2
  exit 1
fi

BAK="${CFG}.bak.$(date +%Y%m%d-%H%M%S)"
cp -a "$CFG" "$BAK"
echo "Backup: $BAK"

# HTTP/2 evita 502 intermitente por timeout QUIC (visto em lab BR).
if ! grep -qE '^protocol:' "$CFG"; then
  python3 - "$CFG" <<'PY'
from pathlib import Path
import sys
path = Path(sys.argv[1])
text = path.read_text()
import re
m = re.search(r'(?m)^credentials-file:.*\n', text)
if not m:
    sys.exit('credentials-file não encontrado')
insert = m.group(0) + "\n# Evita 502 intermitente (timeout QUIC).\nprotocol: http2\n"
path.write_text(text.replace(m.group(0), insert, 1))
print('protocol: http2 adicionado')
PY
else
  echo "protocol já definido — mantido"
fi

if grep -q "hostname: ${HOSTNAME}" "$CFG"; then
  # Garante origem 8057 (LITERP web)
  python3 - "$CFG" "$HOSTNAME" "$ORIGIN" <<'PY'
import sys
from pathlib import Path
path = Path(sys.argv[1])
hostname = sys.argv[2]
origin = sys.argv[3]
lines = path.read_text().splitlines(keepends=True)
out = []
i = 0
changed = False
while i < len(lines):
    out.append(lines[i])
    if f"hostname: {hostname}" in lines[i] and i + 1 < len(lines):
        nxt = lines[i + 1]
        if "service:" in nxt and origin not in nxt:
            indent = nxt[: len(nxt) - len(nxt.lstrip())]
            lines[i + 1] = f"{indent}service: {origin}\n"
            changed = True
        i += 1
        out.append(lines[i])
    i += 1
path.write_text("".join(out))
print("atualizado_origin" if changed else "ja_ok")
PY
else
  python3 - "$CFG" "$HOSTNAME" "$ORIGIN" <<'PY'
import sys
from pathlib import Path

path = Path(sys.argv[1])
hostname = sys.argv[2]
origin = sys.argv[3]
text = path.read_text()
needle = "  - service: http_status:404\n"
block = (
    f"  - hostname: {hostname}\n"
    f"    service: {origin}\n"
)
if needle not in text:
    sys.exit(f"ERRO: catch-all http_status:404 não encontrado em {path}")
path.write_text(text.replace(needle, block + needle, 1))
print(f"Inserido: {hostname} → {origin}")
PY
fi

echo
echo "=== $CFG ==="
cat "$CFG"
echo

echo "=== validate ==="
cloudflared --config "$CFG" tunnel ingress validate

if [[ "$DO_DNS" -eq 1 ]]; then
  echo "=== DNS route ==="
  cloudflared tunnel route dns --overwrite-dns "$TUNNEL_NAME" "$HOSTNAME" || {
    echo "AVISO: route dns falhou — crie CNAME manual:" >&2
    echo "  Name: sandliterp" >&2
    echo "  Target: ${TUNNEL_UUID}.cfargotunnel.com (Proxied)" >&2
  }
fi

echo "=== health local (:8057) ==="
if ! curl -fsS -m 5 http://127.0.0.1:8057/health >/dev/null; then
  echo
  echo "AVISO: LITERP não respondeu em 127.0.0.1:8057 — tunnel ok, HTTPS falha até make up." >&2
else
  echo "local OK"
fi

echo "=== restart ${SERVICE} ==="
systemctl restart "$SERVICE"
sleep 2
systemctl is-active "$SERVICE"

echo
echo "=== regras de ingress ==="
cloudflared --config "$CFG" tunnel ingress rule "https://${HOSTNAME}" || true
cloudflared --config "$CFG" tunnel ingress rule https://flexorc.triggerti.com || true
cloudflared --config "$CFG" tunnel ingress rule https://viazap.triggerti.com || true
cloudflared --config "$CFG" tunnel ingress rule https://painel.triggerti.com || true

echo
echo "=== DNS (se --dns não rodou) ==="
echo "Type: CNAME"
echo "Name: sandliterp"
echo "Target: ${TUNNEL_UUID}.cfargotunnel.com"
echo "Proxy: Proxied"
echo
echo "  cloudflared tunnel route dns --overwrite-dns ${TUNNEL_NAME} ${HOSTNAME}"
echo
echo "Smoke: curl -fsS https://${HOSTNAME}/health"
echo "OK — painel/flexorc/viazap preservados; sandliterp → ${ORIGIN}"

#!/usr/bin/env bash
# Pronto para testar emissão pós-parecer Maná (FAT / NF-e CRT 3).
set -euo pipefail
ROOT="$(cd "$(dirname "$0")/.." && pwd)"
cd "$ROOT"

echo "=== FLEXOERP · pronto NF-e parecer Maná ==="
echo
echo "URL:     http://127.0.0.1:8043"
echo "Login:   admin@retaetiquetas.com.br  /  Admin@123"
echo "EMP:     EMP-00001 (RLP) · CRT 3 Lucro Real · perfil VENDA_PA/REV ativo"
echo
echo "Pedido pronto para faturar: PED-2026-NFPA01 (PRODUZIDO)"
echo
echo "O que conferir na NF-e / DANFE:"
echo "  1) ICMS CST 00 18% (não CST 40 silencioso)"
echo "  2) IPI presente (CST 53 / cEnq 999 — NT provisório até TIPI Maná)"
echo "  3) PIS/COFINS CST 01 com BC e alíquota (1,65% / 7,6%)"
echo "  4) cobr+pag: sinal+saldo = vNF; indPag pelo vencimento"
echo "  5) Se rolos heterogêneos: modo ETIQUETA (UN), não RL"
echo "  6) Retirada: mod_frete 9 ou 4 (veículo do destinatário)"
echo
echo "Ambiente local: NFE_DRIVER=fake · FISCAL_EMISSOR=stub (sem SEFAZ real)"
echo "Perfil / piloto: docs/PILOTO_PERFIL_REGIME_NORMAL_RLP.md"
echo
echo "Passos na UI:"
echo "  Pedidos → PED-2026-NFPA01 → Faturar → Emitir NF-e → abrir DANFE/XML"
echo "  Empresas → EMP-00001 → Perfil fiscal (diagnóstico apto)"
echo

WEB_CODE=$(curl -s -o /dev/null -w '%{http_code}' http://127.0.0.1:8043/ || true)
API_CODE=$(curl -s -o /dev/null -w '%{http_code}' http://127.0.0.1:8040/up || true)
echo "Health: web=${WEB_CODE} api=${API_CODE}"
if [[ "$WEB_CODE" != "200" || "$API_CODE" != "200" ]]; then
  echo "AVISO: suba o stack (make up) antes de testar."
  exit 1
fi
echo "OK — pode testar."

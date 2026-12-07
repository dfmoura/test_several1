# Checkout público — tunnel Cloudflare (`sandliterp`)

**ADR:** ADR_018  
**Host lab:** `https://sandliterp.triggerti.com`  
**Espelho:** `flexorc.triggerti.com` (trigger/43) · `viazap.triggerti.com` (trigger/44)

## Você precisa criar?

**Sim — no tunnel do notebook** (mesmo `triggerti-painel` do flexorc/viazap). O LITERP já tem `/p/{token}`; falta DNS + ingress + `.env`.

| Peça | Status |
|------|--------|
| Código checkout | feito no 57 |
| CNAME `sandliterp.triggerti.com` → tunnel | feito (`cloudflared tunnel route dns`) |
| Ingress `sandliterp` → `localhost:8057` | feito (`cloudflared` reiniciado) |
| `.env` `CHECKOUT_PUBLIC_BASE_URL` | feito |
| Nginx `X-Forwarded-Proto` + TrustProxies | feito (pronto para o tunnel) |

## Comando único (igual viazap)

```bash
cd /home/dfmoura/Documents/test_several1/trigger/57
sudo bash scripts/apply-cloudflare-sandliterp-tunnel.sh
# ou:
make tunnel-sandliterp
```

O script:

1. Backup de `/etc/cloudflared/config.yml`  
2. Insere (ou corrige) `sandliterp.triggerti.com` → `http://localhost:8057` **antes** do catch-all 404  
3. Valida ingress · reinicia `cloudflared`  
4. **Não** altera `painel` / `flexorc` / `viazap`

## `.env` (já alinhado no lab)

```env
CHECKOUT_PUBLIC_BASE_URL=https://sandliterp.triggerti.com
CHECKOUT_REQUIRE_PAGAMENTO=true
INTER_COBRANCA_DRIVER=fake
SANCTUM_STATEFUL_DOMAINS=localhost:8057,127.0.0.1:8057,sandliterp.triggerti.com
```

Reinicie a API após mudar env:

```bash
docker compose up -d api worker scheduler
```

## Smoke

```bash
curl -fsS http://127.0.0.1:8057/health
curl -fsS https://sandliterp.triggerti.com/health
curl -fsS -o /dev/null -w '%{http_code}\n' https://sandliterp.triggerti.com/p/teste
```

Browser: `https://sandliterp.triggerti.com/` · link público `https://sandliterp.triggerti.com/p/{token}`

### 502 Bad Gateway (intermitente)

Causa clássica: queda QUIC do `cloudflared` (`timeout: no recent network activity`), **não** o LITERP.  
Mitigação no `config.yml`: `protocol: http2` (o script `apply-cloudflare-sandliterp-tunnel.sh` aplica).  
Se voltar: `sudo systemctl restart cloudflared` e confira `curl -fsS https://sandliterp.triggerti.com/health`.

## Fluxo Vendas

1. TERCEIROS → Cotar frete → **Link cliente (escolher frete)**  
2. Confirmar venda → **API Cobrança (Boleto com Pix)**  
3. Lab: **Simular pagamento** na página pública  
4. **Confirmar faturamento** · Emitir NF · etiqueta

## Referência do host (config atual do notebook)

Tunnel: `triggerti-painel` · UUID `8fd48cee-4cf5-49e0-a9ca-574ccea6ec67`

| Hostname | Origem típica |
|----------|----------------|
| `painel.triggerti.com` | `:8090` |
| `flexorc.triggerti.com` | `:8043` (legado às vezes `:8039`) |
| `viazap.triggerti.com` | `:8144` |
| `sandliterp.triggerti.com` | **`:8057`** (LITERP) |

## Segredos

Tokens Cloudflare/Inter/SuperFrete só no `.env`. R2 não é necessário para este tunnel.

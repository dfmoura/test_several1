# Inter Bolepix — lab → sandbox

**ADR-018 / BL-035** · espelho FLEXOERP (`trigger/43`)

## Lab sem Inter

```env
INTER_COBRANCA_DRIVER=fake
```

Na página `/p/{token}`: **Simular pagamento (lab)**.

## Produção Inter (credenciais do Internet Banking)

Cert/key em `apps/api/storage/app/inter-mtls/` (gitignored).  
`.env`: `INTER_COBRANCA_DRIVER=production` + `INTER_CLIENT_ID/SECRET` + paths.  
**Emite cobrança real** ao clicar em API Cobrança.

Webhook no portal Inter:

`https://sandliterp.triggerti.com/api/v1/webhooks/bancarios/inter`

## Sandbox Inter (portal de testes — outro host)

1. Internet Banking Inter → Nova integração → permissões **boleto-cobranca.read/write**  
2. Baixe certificado + chave + `client_id` / `client_secret`  
3. No `.env` do LITERP:

```env
INTER_COBRANCA_DRIVER=sandbox
INTER_CLIENT_ID=...
INTER_CLIENT_SECRET=...
INTER_CERT_PATH=/caminho/absoluto/certificado.crt
INTER_KEY_PATH=/caminho/absoluto/chave.key
INTER_CONTA_CORRENTE=          # se a integração tiver mais de uma conta
INTER_WEBHOOK_SECRET=          # opcional
```

4. Webhook no portal Inter:

`https://sandliterp.triggerti.com/api/v1/webhooks/bancarios/inter`

5. Reinicie API: `docker compose up -d api worker`  
6. Confira: `GET /api/v1/checkout/status` (logado) → `configurado: true`

## Confirmação de pagamento

| Canal | Quando |
|-------|--------|
| Webhook | Automático (melhor) |
| **Já paguei — atualizar** | Página pública (pull) |
| **Sincronizar pagamento** | ERP Vendas |
| Poll 8s | Página pública se driver ≠ fake |

## Não misturar

- Mensalidade FLEXOERP (43) ≠ cobrança de **venda** LITERP (57) — mesmo banco, trilhos separados.  
- Valor da venda ≥ **R$ 2,50** (mínimo Inter).  
- Cert/key **nunca** no git.

# ADR-018 — Checkout público (tunnel) + pré-recebimento Inter (Bolepix)

**Status:** Aceito  
**Data:** 2026-12-06  
**Módulo:** Vendas · Financeiro · Integração  
**Depende de:** ADR_009 · ADR_017 · ADR_011  
**Backlog:** BL-032 → BL-034

---

## Contexto

Operação precisa encaminhar ao cliente um link público (subdomínio / Cloudflare tunnel) para:

1. **Só TERCEIROS:** escolher frete (opções já cotadas via SuperFrete no ERP).  
2. **Todas as entregas:** pagar via API Cobrança Inter (Boleto com Pix).  

Só após pagamento o operador libera **Confirmar faturamento**.

ADR-017 já cobre cotação/snapshot/NF/etiqueta — **não reabrir**.  
ADR-009: FAT não espera SEFAZ; aqui o gate novo é **pagamento → FAT**, não SEFAZ.

## Decisão

### Trilhos (não misturar)

| Trilho | Objeto | Fecha |
|--------|--------|-------|
| Frete | snapshot na VEN (ADR-017) | escolha (ERP ou link público) |
| Pré-recebimento | cobrança Inter amarrada à VEN | `cobranca_status=PAGA` |
| Comercial | FAT → TIT | Confirmar faturamento |
| Fiscal | DFS | autorização |
| Etiqueta | SuperFrete pós-NF | AUTORIZADO + TERCEIROS |

### Fluxo

```
RASCUNHO
  ├─ RETIRAR / PROPRIA → (sem frete)
  └─ TERCEIROS → Cotar frete → link público (opcional) ou escolha no ERP
Confirmar venda
  → emite cobrança Inter (Bolepix) + link público de pagamento
  → webhook / sync / simular(fake) → PAGA
Confirmar faturamento (exige PAGA ou DISPENSADA)
  → FAT + TIT (+ espelho) · DFS
  → Emitir NF · etiqueta (ADR-017)
```

### Checkout público

- Base URL configurável: `CHECKOUT_PUBLIC_BASE_URL` (ex.: `https://sandliterp.triggerti.com`).  
- Token opaco por capacidade (`frete` | `cobranca`) na própria VEN (lite, sem módulo ENT-).  
- Segredos SuperFrete/Inter **só no backend** (.env / mTLS).  
- Página SPA `/p/:token` **sem login**.

### Port Inter (igual SuperFrete)

```
INTER_COBRANCA_DRIVER=fake|sandbox|production
```

Fake cobre lab/testes (emitir + simular pagamento). HTTP real só com client_id/secret/cert no .env.

### Preservação de dados

- Migration **aditiva**.  
- Vendas existentes: `cobranca_status=DISPENSADA` → faturar continua liberado.  
- RETIRAR/PROPRIA/NF sem frete: intactos.  
- Frete no ERP (radio) permanece como fallback do link.

### Proibido

1. Token Inter/SuperFrete no frontend ou no link.  
2. Acoplar etiqueta ou SEFAZ ao pagamento.  
3. Quebrar FAT paralelo à SEFAZ.  
4. Exigir pagamento retroativo em vendas já `DISPENSADA`.  
5. Criar WMS/ENT- só para o link.

## Schema (aditivo em `vendas`)

| Campo | Nota |
|-------|------|
| `cobranca_status` | `DISPENSADA` · `NENHUMA` · `PENDENTE` · `PAGA` · `EXPIRADA` |
| `cobranca_*` | ids Inter, pix copia-cola, linha digitável, valor, datas |
| `checkout_frete_token` / `_opcoes_json` / `_expira_em` | link escolha frete |
| `checkout_cobranca_token` / `_expira_em` | link pagamento |

## Aceite

- [ ] RETIRAR/PROPRIA: sem cotação; link cobrança após confirmar; FAT só com PAGA (novas)  
- [ ] TERCEIROS: cotar → link frete → escolha → total/NF; depois cobrança → FAT  
- [ ] Fake driver: emitir + simular pagamento sem rede  
- [ ] Vendas antigas DISPENSADA faturam como antes  
- [ ] Etiqueta/NF ADR-017 sem regressão  

## Emendas

### Emenda 2026-12-06 — Inter HTTP + webhook (BL-035)

- `HttpInterCobrancaClient` alinhado ao FLEXOERP/43: OAuth + mTLS, scopes `boleto-cobranca.*`, idempotency, `x-conta-corrente`, detalhe pós-emissão, mínimo R$ 2,50.
- Webhook público `POST /api/v1/webhooks/bancarios/inter` (secret opcional `INTER_WEBHOOK_SECRET`).
- Pull de segurança: sincronizar no ERP e na página pública (`/sincronizar-pagamento`).
- Lab continua `INTER_COBRANCA_DRIVER=fake` (simular). Sandbox/prod só com cert/key no `.env`.
- URLs sandbox: `cdpj-sandbox.partners.bancointer.com.br` (padrão 43).

### Emenda 2026-12-07 — Cobrança na sequência do frete (BL-036)

- Emitir Bolepix assim que o total está fechado: `RASCUNHO` ou `CONFIRMADA` (não espera Confirmar venda).
- TERCEIROS: só após frete escolhido (ERP ou `/p/{token}`).
- Página pública: após frete → botão gerar Pix na mesma jornada.
- ERP: com frete (ou Retirar/Própria) → botão/link cobrança já no rascunho.
- FAT continua exigindo `PAGA`; Confirmar venda / NF / etiqueta intactos.

### Emenda 2026-12-07 — Pagamento antes de Confirmar venda (BL-037)

Jornada canônica no ERP:

1. Cliente → SKU → modo → preço → rolos → entrega.
2. **Retirar / Própria:** salvar rascunho → emitir `API Cobrança (Boleto com Pix)` → tela atualiza ao reconhecer `PAGA` → **Confirmar venda**.
3. **Terceiros:** cotar → salvar → escolher frete na tela **ou** link público → no link, após frete já aparece Pix; no ERP, mesmo link de cobrança → `PAGA` → Confirmar venda.
4. Gate: com `CHECKOUT_REQUIRE_PAGAMENTO=true`, **Confirmar venda** e **Confirmar faturamento** exigem `cobranca_status ∈ {PAGA, DISPENSADA}`.
5. Legado `DISPENSADA` permanece liberado. NF / etiqueta intactos.

### Emenda 2026-12-07 — Venda direta vs checkout (BL-038)

Módulos opt-in (sem autos no save):

1. **Montar** rascunho (cliente, SKU, rolos, entrega) — só grava.
2. **Frete** (só TERCEIROS): tela ou link cliente — CTA explícito.
3. **Cobrança** — escolha explícita:
   - *API Cobrança (Bolepix)* → `PENDENTE` → `PAGA` → Confirmar; ou
   - *Seguir sem cobrança (NF)* → `DISPENSADA` → Confirmar → FAT → NF.
4. `NENHUMA` não confirma (exige decidir). `PENDENTE` não dispensa (protege boleto Inter).
5. Dados aditivos; NF/etiqueta intactos.

### Emenda 2026-12-07 — Liquidação TIT no FAT (BL-042)

Fecha o eixo dinheiro com o pré-recebimento (sem inventar COB/BX separados nesta fatia):

| `cobranca_status` na VEN | TIT no commit do FAT | `baixa_origem` |
|--------------------------|----------------------|----------------|
| `PAGA` | `BAIXADO` (`baixado_em` = pagamento) | `PRE_RECEBIMENTO` |
| `DISPENSADA` | `ABERTO` | — (baixa manual) |

- Estorno comercial do FAT cancela TIT `ABERTO` **e** `BAIXADO` (espelho comercial; não estorna Inter).
- Backfill aditivo: TIT `ABERTO` de FAT vigente cuja VEN já era `PAGA` → liquidados.
- Painel: KPI de recebíveis abertos só conta `ABERTO` real.
- Proibido: acoplar liquidação a SEFAZ/etiqueta; apagar TIT; exigir pagamento retroativo em `DISPENSADA`.

### Emenda 2026-12-07 — Setup Integrações / cofre Inter (BL-043)

Fecha o “Não faz” da BL-035 (UI de cadastro) **sem** reabrir o trilho comercial:

- Área **Integrações** (perm `empresa.gerir`): client_id / client_secret / conta / cert+key PEM no cofre cifrado.
- Fallback `.env` + paths mTLS atuais — dados e deploys intactos.
- Flag `implantado` (default false) → pill na Venda “Não implantado” até ops habilitar.
- Lab continua `fake`; sandbox/prod só com credenciais aptas (cofre ou env).
- GET nunca devolve secret/PEM. Auditoria sem segredo.

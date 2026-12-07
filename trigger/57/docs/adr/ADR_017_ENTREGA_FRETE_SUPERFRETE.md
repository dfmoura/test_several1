# ADR-017 — Entrega na venda + frete terceiros (SuperFrete)

**Status:** Aceito  
**Data:** 2026-12-06  
**Módulo:** Vendas · Fiscal · Integração  
**Depende de:** ADR_008 · ADR_009 · ADR_015 · ADR_011  
**Backlog:** BL-028 → BL-031

---

## Contexto

Operação vende rolos e às vezes envia por transportadora (via SuperFrete).  
Hoje a NF sempre sai com `modFrete=9` / `vFrete=0` e só ecoa caixas em `transp/vol` (BL-024).

MAPA_FATURAMENTO: entrega é eixo aparte — **não** bloquear FAT.  
ADR_015: logística/transporte ≠ estoque de rolo.

## Decisão

### Tipo de entrega na VEN (campo único)

| Valor | Impacto comercial | Impacto NF | SuperFrete |
|-------|-------------------|------------|------------|
| `RETIRAR` (default) | nenhum | `modFrete=9`, `vFrete=0` | não |
| `PROPRIA` | nenhum | idem (MVP) | não |
| `TERCEIROS` | `venda.total` = itens + frete | `modFrete=0`, `vFrete`, `transporta` | cotar + etiqueta |

Default `RETIRAR` preserva vendas e NF existentes byte-a-byte no comportamento fiscal.

### Onde mora o frete

Snapshot na **própria venda** (não cria módulo ENT-/expedição):

- valor, serviço, transportadora, prazo, JSON da cotação, dimensões/peso da caixa cotada
- ids de etiqueta/rastreio (pós-NF)

### Cubagem (cotação)

Estimativa operacional já usada: **rolo 15×15×15 cm · 1 kg**.  
Config em `literp.frete.rolo` — não explode SKU.  
Cotação SuperFrete via `products` (N rolos); caixa devolvida em `packages` vira `volumes` na etiqueta.

Peso da NF (`NfePesoExpedicao`) **não muda nesta ADR** — evita regressão fiscal. Unificar depois só com emenda + testes.

### SuperFrete (port/adapter)

```
SUPERFRETE_DRIVER=fake|sandbox|production
token só em .env (nunca no front / repo / chat)
```

Fluxo:

1. Cotar na Venda (`POST /frete/cotar`) — humano escolhe  
2. Gravar snapshot na VEN (rascunho)  
3. FAT / TIT usam `venda.total` (já inclui frete)  
4. Emitir NF — eco fiscal  
5. **Depois** de AUTORIZADO: criar/pagar/imprimir etiqueta (`options.invoice` = chave 44)

Etiqueta **não** entra no caminho de `emitir-nf` (falha de carteira não derruba NF).

MVP de serviços: Correios `1,2,17` (NF-e na etiqueta). Jadlog/Loggi = fase futura (declaração de conteúdo).

### Proibido

1. Alterar Retirar/Própria para “parecer completo”.  
2. Segundo estoque / WMS / ENT- no MVP.  
3. Token no frontend, no banco ou em docs versionados.  
4. Acoplar checkout SuperFrete à autorização SEFAZ.  
5. Mudar peso NF nesta fatia sem emenda.

## Schema (aditivo)

`vendas`:

| Campo | Nota |
|-------|------|
| `tipo_entrega` | `RETIRAR` · `PROPRIA` · `TERCEIROS` · default `RETIRAR` |
| `frete_valor` | decimal · 0 se não TERCEIROS |
| `frete_servico_id` / `_nome` / `_transportadora` / `_prazo_dias` | snapshot |
| `frete_cotacao_json` | auditoria + caixa |
| `frete_altura/largura/comprimento/peso_kg` | caixa da cotação |
| `frete_etiqueta_id` / `_status` / `_tracking` | pós-NF |

## Aceite

- [x] Vendas antigas → `RETIRAR`; NF idêntica ao comportamento pré-ADR  
- [x] TERCEIROS: total e TIT incluem frete; XML `vFrete` + `modFrete=0` + `transporta`  
- [x] Fake driver cobre testes sem rede  
- [x] Etiqueta só com DFS AUTORIZADO   

## Emendas

### Emenda 2026-12-06 — escolha de frete via link público (ADR-018)

- Cotação continua no ERP (`POST /frete/cotar`).
- Após cotar, pode gerar link tokenizado no tunnel para o cliente escolher a opção.
- Snapshot na VEN e eco NF/etiqueta **não mudam**.
- Rascunho TERCEIROS pode existir sem frete; frete torna-se obrigatório no **confirmar venda**.
- Detalhe do checkout/cobrança: ADR_018.

### Emenda 2026-12-07 — etiqueta assíncrona (BL-041)

Problema: `POST …/frete/etiqueta` fazia cart→checkout→print **síncrono** (até ~4×90s), bloqueava o worker PHP e o Nginx cortava em 120s — UX de “travou” / 504.

Decisão (aditiva, sem módulo ENT-/WMS):

1. **Reimpressão** (status pago + PDF): continua síncrona e rápida (URL local em `frete_etiqueta_print_url` ou `tag/print`).
2. **1ª geração** (ou pending sem PDF): enfileira `EmitirEtiquetaFreteJob` (Redis worker já existente) e devolve **202**; UI faz poll em `GET /faturamentos/{id}`.
3. Colunas aditivas em `vendas`: `frete_etiqueta_job` (`QUEUED`·`RUNNING`·`ERRO`), `frete_etiqueta_erro`, `frete_etiqueta_job_em`, `frete_etiqueta_print_url`.
4. **Não** marcar `released` sem PDF — evita botão “Reimprimir” prematuro.
5. Lock por venda + `REDIS_QUEUE_RETRY_AFTER=300` (> timeout do worker) — evita cobrança dupla por reentrega.
6. Dados `frete_etiqueta_id` / `_status` / `_tracking` existentes **preservados**.
7. Worker **espera o PDF** (`SUPERFRETE_PDF_WAIT_SEC`≈130, poll 8s) — sandbox costuma liberar em ~2 min; UI mostra ampulheta enquanto `job=RUNNING`.
8. **Seguro mínimo** (`SUPERFRETE_INSURANCE_MIN`=27): cotação e etiqueta usam o mesmo piso — evita rejeição “valor segurado abaixo do limite” e desalinhamento de preço.

Proibido nesta emenda: webhook SuperFrete · cancelamento automático no cancel NF · WMS.

### Emenda 2026-12-07 — frete manual (BL-040)

Sob `TERCEIROS`, segunda origem de entrada comercial — **não** é novo tipo de entrega:

| `frete_origem` | Entrada | Total / NF | Etiqueta SuperFrete | Link cotação cliente |
|----------------|---------|------------|---------------------|----------------------|
| `SUPERFRETE` (default legado) | cotação / link | sim | sim (após NF) | sim |
| `MANUAL` | valor + transportador (fornecedor ou CNPJ/razão) | sim | **não** | **não** |

- Schema aditivo: `frete_origem`, `frete_transportador_parceiro_id`, `frete_transportador_cnpj`.
- Vendas existentes backfill `SUPERFRETE` — byte-a-byte no caminho atual.
- Eco fiscal (`modFrete` / `vFrete` / `<transporta>` / DANFE) reutiliza o mesmo bloco; CNPJ preferencialmente do snapshot (manual), mapa de nomes só como fallback SuperFrete.
- Proibido: fake `servico_id`, frete em `PROPRIA`, WMS/ENT-.

### Emenda 2026-12-07 — Setup Integrações / cofre (BL-043)

Operação precisa cadastrar token sandbox **e** produção na UI (hub Empresa → Integrações), sem quebrar o `.env` do deploy.

| Escolha | Motivo |
|---------|--------|
| Cofre cifrado (padrão A1) | Segredo nunca em plaintext no DB/API |
| Fallback `.env` | Lightsail/lab atuais intactos |
| Default driver `sandbox` | Produção não liga sozinha |
| Flag `implantado` | UX honesta na Venda (“Não implantado”) até ops marcar |

Resolução runtime: cofre (se houver segredo do driver ativo) → `.env`.  
GET só metadados (`has_*`, hint sufixo, driver, implantado). Proibido devolver token.

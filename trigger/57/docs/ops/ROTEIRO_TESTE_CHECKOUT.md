# Roteiro — Vendas (frete · cobrança · NF) lab

**Pré-checagem:** tunnel ok · Inter `fake` · SuperFrete **sandbox** (token no `.env`) · BL-038  
**Login:** http://localhost:8057 · Ctrl+Shift+R · `admin@literp.local` / `Admin@Literp57`

## 1) Venda direta (sem Pix) → NF

1. Cliente → SKU → rolos → **Retirar** (ou Própria) → **Salvar**  
2. **Seguir sem cobrança (NF)** → Confirmar venda libera  
3. Confirmar faturamento → Emitir NF  

## 2) Checkout Pix

1. Salvar rascunho → **API Cobrança (Boleto com Pix)** → abrir link → Simular pagamento  
2. Tela atualiza (`PAGA`) → Confirmar venda → faturar  

## 3) Terceiros

1. Cotar (opcional na criação) → Salvar  
2. **Gerar link cliente (frete)** *ou* escolher frete na cotação ao salvar  
3. Depois: Pix **ou** Seguir sem cobrança → Confirmar → FAT → NF → etiqueta  

## Regras

- Save **não** gera frete/Pix sozinho  
- `PENDENTE` não dispensa  
- TERCEIROS exige frete antes de Confirmar

## SuperFrete lab

- Lab atual: `SUPERFRETE_DRIVER=sandbox` + `SUPERFRETE_TOKEN` — **Gerar/Reimprimir** usa `cart → checkout → tag/print` e abre o PDF da SuperFrete.
- Se `calculator`/`cart` der timeout (sandbox instável): aguarde 1–2 min e tente de novo; `tag/print` (Reimprimir) costuma responder mesmo assim.
- Fallback só lab: `SUPERFRETE_DRIVER=fake` + restart api/worker.
- Invoice etiqueta: `number` = nº NF · `key` = chave 44.

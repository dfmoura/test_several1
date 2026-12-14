# ADR — Condições comerciais do PAR (defaults → snapshot documental)

**Status:** Aceito (emenda 2026-08-12 — snapshot no ORC)  
**Data:** 2026-08-12  
**Norma:** `../32/CADASTRO_PARCEIROS.txt` §1/§4 · `../32/FATURAMENTO_GERACAO_COBRANCA.txt` §4 · `../32/INCLUSAO_LIBERACAO_LIMITE_CREDITO_CLIENTE.txt` · `../32/GERACAO_PEDIDO.txt`  
**Relacionada:** `ADR_ORC_ADIANTAMENTO_PIX.md` · `MODELO_INSTALACAO_MULTI_EMPRESA.md`

## Contexto

Parceiros → Financeiro → **Condições comerciais** guarda defaults. Documentos operacionais precisam **travar** a condição efetiva sem motor de parcelas nem CRT.

## Decisão

| Escolha | Motivo |
|---------|--------|
| **PAR = defaults** | Preferência do cadastro; sugere documentos novos. |
| **Documento = snapshot** | OC e ORC travam a condição efetiva; títulos não “relêem” o PAR. |
| **ORC: só `input_snapshot`** | Sem coluna nova em `orcamentos`; mesmo padrão de faca/prazo no JSON. Motor R1–R20 intacto. |
| **Forma canônica curta** | UI: **PIX · Boleto** (segmented, emitem COB). Transferência/Cartão = legado (aviso + troca; FAT ainda normaliza/sem COB). String no banco. |
| **Condição = texto + sugestões** | Sem catálogo `COND-` até existir gerador de TIT. Sugestões **configuráveis por EMP** (`condicao_pagamento_sugestoes`) — autocomplete apenas; documento guarda texto livre. |
| **Limite SoD, não gate único de sinal** | Só `credito.escrever` edita; referência futura de CRT. Sinal no aceite = histórico (novo/pendência) — ver `ADR_ORC_ADIANTAMENTO_PIX.md`. |
| **OC = prefill editável** | Ao escolher fornecedor, copia condição do PAR. |
| **ORC = prefill + snapshot** | Ao escolher parceiro, preenche; cliente novo sem defaults → sugere `50% sinal + 50% 28 DDL` · PIX; salvar grava no `input_snapshot`; proposta pública e ficha exibem. |

```
PAR (defaults)
  → OC / ORC  [snapshot no documento · gate: texto parseável]
    → PED (herda snapshot) → FAT → TIT  [parcelas pela condição do documento]
```

## Emenda — forma na UI só PIX/Boleto (2026-12-09)

Produto: oferecer só formas que emitem COB. Motor FAT (`formaEmiteCobranca` / `normalizarForma`) preserva Transferência/Cartão em documentos legados (TIT sem COB). UI não remove o valor antigo à força — mostra aviso e deixa trocar para PIX/Boleto.

## Emenda — aptidão do texto no envio (2026-12-09)

O gerador de TIT já existe (`CondicaoPagamentoParser` no FAT). Mantém-se **texto + sugestões** (sem `COND-`). Emenda:

| Escolha | Motivo |
|---------|--------|
| **Gate no ORC** | `OrcamentoProntidaoProposta` rejeita condição vazia **ou** não reconhecida / % ≠ 100 / prazo omitido antes do 1º envio. |
| **Aviso no FAT** | PED legado com texto frágil: preview lista o problema; não bloqueia faturar. |
| **Gramática canônica** | À vista · PIX antecipado · N DDL · N dias · 14/28/42 · `30/60/90 dias` · `A% … + B% …` (soma 100; prazo com DDL ou dias). |
| **Prévia de parcelas** | Mesmo parser no form ORC (`/consulta/condicao-pagamento-preview`) e na proposta (`condicao_parcelas`). |
| **% do sinal** | Texto da condição manda no aceite quando declara sinal — ver `ADR_ORC_ADIANTAMENTO_PIX`. |
| **PED intacto** | Sem coluna, sem edição, sem tipagem — continua snapshot do ORC. |

## Fora de escopo

- Catálogo `COND-` + engine tipada de parcelas  
- Motor CRT (exposição / atraso / liberação)  
- Tabela de preço / desconto / comissão no PAR  
- Colunas SQL novas em `orcamentos` / `pedidos`  
- Edição de condição no PED

## Consequências

- Lib `apps/web/src/lib/condicoesComerciais.ts` — seed/fallback estático; runtime via `GET /consulta/condicoes-pagamento-sugestoes`.  
- Cadastro admin: **Administração → Condições de pagamento** (por EMP).  
- Validação API: `condicao_pagamento` / `forma_pagamento` opcionais no payload do ORC.  
- Proposta pública: seção **Condições** inclui pagamento quando informado.  
- Multi-EMP: PAR e ORC já escopados por `empresa_id`.  
- Create de cliente/prospect sem condição/forma → default `50% sinal + 50% 28 DDL` · `PIX`.  
- Payload PAR inclui `politica_comercial` (perfil sinal × boleto).  
- Regressão: `OrcamentoTest` (snapshot comercial + preço BRAHVA).

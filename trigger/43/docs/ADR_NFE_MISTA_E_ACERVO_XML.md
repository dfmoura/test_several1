# ADR — NF-e mista (PA + revenda) e acervo XML de saída

**Status:** Aceito  
**Data:** 2026-12-25  
**Contexto:** adaptabilidade fiscal · venda mista · guarda do XML  
**Norma:** `ADR_PERFIL_FISCAL_OPERACAO.md` · `ADR_ORC_ITEM_REVENDA.md` · `ADR_EMISSAO_NFE_SEFAZ_DIRETO.md` · `ADR_ENTRADA_XML_ESPELHO.md` · `ADR_NFE_ITENS_POR_MODELO.md`  
**Preserva:** 1 FAT · 1 NF-e de mercadoria · CFOP por item · XML de compra soberano · CRT 2 continua CSOSN (ADR perfil, item 3 dos proibidos) · sem ST/DIFAL/matriz UF nesta fatia

---

## Contexto

O pedido misto já coloca etiqueta (`PA-ETQ`) e revenda (`REV`) na **mesma** NF-e. A SEFAZ admite vários CFOP no mesmo documento (`5101`/`6101` e `5102`/`6102` no `det`). O cabeçalho `natOp` saía do **primeiro** item: se a primeira linha fosse revenda, o texto descrevia só mercadoria de terceiros.

MEI (CRT 4) vende com CFOP `5102`/`6102` mesmo em produção própria (NT 2024.001 / Ajuste SINIEF 3/22). O default de PA era `5101`.

A NF-e de entrada já guarda o XML em disco privado (`nfe-entradas/{empresa_id}/{chave}.xml`). A de saída autorizada ficava só em `documento_fiscal_saidas.response_json.xml_nfe`. Eventos (cancelamento, CC-e) ficavam nas colunas do evento. A guarda legal pede o arquivo oficial (nfeProc + eventos) pelo prazo decadencial.

## Decisão

```
Itens NF-e do FAT
  → CFOP por item (família + UF + CRT)
  → natOp do cabeçalho = conjunto das famílias da nota
       só PA  → natureza da operação PA (perfil ou default)
       só REV → natureza da operação REV
       PA+REV → VENDA DE PRODUCAO E DE MERCADORIA DE TERCEIROS

CRT 4 → CFOP de venda 5102 (interna) / 6102 (interestadual)

Autorização SEFAZ
  → response_json.xml_nfe (já era; download e DANFE)
  → acervo disco nfe-saidas/{empresa_id}/{chave}.xml
Evento autorizado
  → xml_envio / xml_retorno (já eram)
  → acervo nfe-saidas/{empresa_id}/{chave}/eventos/{tp}-{seq}.xml
```

| Escolha | Motivo |
|---------|--------|
| **Uma NF-e, CFOP no item** | Convênio s/nº 1970 e MOC; pedido misto já é um envio |
| **natOp do conjunto** | Texto do cabeçalho descreve a operação; CFOP do item continua mandando |
| **MEI = 5102/6102** | Rejeição 337 se CRT 4 usar 5101 |
| **Write-through no disco** | Mesmo padrão da entrada; JSON permanece para não quebrar download |
| **Falha de disco não desfaz NF** | Autorização SEFAZ é o fato fiscal; o JSON segura o arquivo |
| **Sem tela nova** | Download no FAT continua o gesto |

### Fora desta fatia (ADR própria + parecer)

- CRT 2 com CST (hoje a ADR de perfil **proíbe** tratar CRT 2 como regime normal)
- DIFAL / `ICMSUFDest` / FCP / ST
- IBS/CBS do Simples (NT 2026.005) e alteração de alíquota
- CFOP 6107/6108 por não contribuinte
- Mover o XML de entrada para outra pasta
- SPED / livro oficial
- Menu de acervo fiscal

## Superfície

Prévia e DANFE já mostram CFOP por item e a natureza. Sem mudança de layout. Download do XML no FAT inalterado.

## Proibido

1. Duas NF-e só porque o pedido é misto.  
2. Recalcular imposto do XML de compra.  
3. Tratar CRT 2 como CST nesta fatia.  
4. Inventar alíquota.  
5. Apagar `response_json.xml_nfe` depois de gravar o disco.  
6. Reescrever XML já autorizado quando o perfil mudar.  
7. Misturar `empresa_id`.

## Aceite

- [x] `natOp` misto quando a NF-e tem PA e REV  
- [x] CRT 4 emite CFOP 5102/6102  
- [x] CRT 1 continua 5101 na venda de PA  
- [x] Autorização fake grava `nfe-saidas/{empresa_id}/{chave}.xml`  
- [x] Download do FAT continua devolvendo o nfeProc  
- [x] Evento autorizado grava XML no acervo  
- [x] Testes de emissão e resolver CRT 2 intactos  

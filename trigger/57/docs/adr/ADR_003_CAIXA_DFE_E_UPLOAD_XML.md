# ADR-003 — Caixa DF-e + upload XML (entrada)

**Status:** Aceito  
**Data:** 2026-11-13  
**Inspiração:** `../43/docs/ADR_CAIXA_DFE_NFE_DESTINADAS.md` · `ADR_ENTRADA_XML_ASSIST.md` (padrões; sem copiar código)

---

## Contexto

Precisamos carregar NF-e e NFS-e emitidas **contra** o CNPJ da empresa, via A1 (DF-e) ou upload manual — plano B eterno.

## Decisão

Dois canais, **um** pipeline de conferência:

```
Canal A: NFeDistribuicaoDFe (AN) com A1 do cofre → caixa local
Canal B: upload XML (NFe ou NFSe)
        │
        ▼
  Documento na caixa / espelho
        │
        ▼
  Preview → confirmação humana → efeitos de domínio
```

| Escolha | Motivo |
|---------|--------|
| Caixa estacionária | Arquivo do que o fisco disponibilizou |
| Sync assíncrono + NSU | UI nunca espera SEFAZ |
| Upload sempre disponível | Lab, contingência, NFSe fora do DF-e NFe |
| Humano no loop | Zero auto-estoque |
| Chave 44 única | Idempotência de entrada NF-e |

### NF-e vs NFS-e

| Tipo | Canal preferencial | Efeito pós-confirmação |
|------|--------------------|------------------------|
| NF-e mod. 55 | DF-e e/ou upload | Fornecedor + produtos + estoque (estoqueáveis) |
| NFS-e | Upload (e evoluções AN/nacional depois) | Fornecedor/prestador; **sem** estoque de mercadoria |

### Performance

1. Proibido sync no login/boot.
2. Lista = metadados locais.
3. Lotes pequenos + backoff.
4. 1ª hidratação = ano corrente (progressiva).

## Proibido

1. Auto-receber no upload.
2. Misturar documentos de saída (`DFS`) com entrada.
3. Usar hub Focus como dono da entrada.
4. Consultar DF-e a cada render de tela.

## Aceite

- [x] Upload gera preview sem MOV (BL-005)
- [x] Sync só enfileira job (BL-008)
- [x] Documento duplicado (mesma chave) rejeitado (BL-005)

### Emenda 2026-11-13 — BL-005

Canal B (upload) + espelho `documentos_entrada` + preview. Confirmação/fornecedor/produto/MOV = BL-006. DF-e = BL-008.

### Emenda 2026-11-13 — BL-008 (onda B/C)

Caixa estacionária na UI Entradas · `dfe_sync_estados` · enqueue `SyncDfeCaixaJob` · local **não** chama AN (`LocalDfeDistribuicaoAdapter` lê `dfe-inbox` com dest = CNPJ empresa) · lab `dfe:importar-xml-pasta` → origem `DFE` no mesmo espelho/confirmação. Adapter SEFAZ real = BL-008b.

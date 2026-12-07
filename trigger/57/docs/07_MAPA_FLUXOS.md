# Mapa de fluxos — LITERP

**Status:** Canônico  
**Detalhe faturamento:** [`mapas/MAPA_FATURAMENTO.md`](mapas/MAPA_FATURAMENTO.md)  
**Detalhe entrada:** [`mapas/MAPA_ENTRADA_XML.md`](mapas/MAPA_ENTRADA_XML.md)

---

## 1. Implantação (primeira vez)

```
Subir Docker
  → criar usuário admin
  → cadastrar empresa (CNPJ → API free → completar fiscais)
  → upload A1 (cofre)
  → parâmetros: série NF-e, CRT, natureza padrão revenda
  → pronto para operar
```

Gate: sem empresa completa, bloqueia DF-e sync e emissão. Sem A1 apto em homolog/prod: bloqueia sync DF-e e emissão; upload XML manual permanece.

## 2. Entrada de compra (feliz)

```
NF-e/NFS-e contra o CNPJ
  ├─ caminho A: Caixa DF-e (A1 → AN) → escolher documento
  └─ caminho B: upload XML manual
        │
        ▼
  Parse + preview (espelho)
        │
        ├─ NFS-e: cadastrar/atualizar FORNECEDOR (prestador)
        │         (sem produto de mercadoria / sem estoque de revenda)
        │
        └─ NF-e:  cadastrar/atualizar FORNECEDOR (emitente)
                  cadastrar/atualizar PRODUTOS (itens)
                  marcar quais linhas são estoqueáveis
                        │
                        ▼
                  humano confirma conferência
                        │
                        ▼
                  MOV ENTRADA_COMPRA (+ custo médio)
                  TIT a pagar (opcional fase 1 — recomendado)
                  espelho LANCADO
```

**Regra de ouro:** XML **assiste**; humano **confirma**. Proibido auto-receber no upload.

## 3. Cadastro de cliente

```
CNPJ/CPF → (API free se CNPJ) → ficha fiscal
  → IE / isento / não contribuinte
  → endereço + IBGE
  → apto a NF-e = checklist verde
```

## 4. Venda e faturamento

```
Saldo disponível
  → VEN- (itens do estoque, qtde ≤ saldo reservável)
  → confirmar venda
  → preview FAT + plano DFS NF-e
  → confirmar faturamento
        ├─ FAT + TIT/COB (não espera SEFAZ)
        └─ DFS → emitir (homolog/prod) ou prévia/stub (local)
              │
              ▼
        DFS AUTORIZADO (oficial)
              → MOV SAIDA_VENDA
```

Eixos **não** são a mesma coisa:

| Eixo | Fecha quando |
|------|--------------|
| Comercial/financeiro | TIT quitado (BX) |
| Fiscal | DFS AUTORIZADO oficial |
| Estoque saída | MOV SAIDA_VENDA na autorização oficial |

## 5. O que não misturar

| Confusão comum | Correção |
|----------------|----------|
| Upload = estoque | Não — falta conferência |
| FAT = NF | Não — FAT é comercial; DFS é fiscal |
| NFS-e de entrada = estoque de mercadoria | Não — serviço não vira SKU de revenda |
| Prévia/stub = baixa estoque | Não — só autorização oficial |
| Segundo CNPJ na instalação | Não — nova instalação |

## 6. Estados resumidos

| Objeto | Estados principais |
|--------|-------------------|
| A1 | AUSENTE · VIGENTE · A_VENCER · VENCIDO |
| DFE/XML | NA_CAIXA · EM_CONFERENCIA · LANCADO · IGNORADO |
| VEN | RASCUNHO · CONFIRMADA · FATURADA · CANCELADA |
| FAT | CONFIRMADO · ESTORNADO |
| DFS | PLANEJADO · PROCESSANDO · AUTORIZADO · REJEITADO · ERRO |
| TIT | ABERTO · BAIXADO (PRE_RECEBIMENTO\|MANUAL) · CANCELADO |

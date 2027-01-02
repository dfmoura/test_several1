# Modelo de dados — LITERP

**Status:** Canônico (especificação)  
**Nota:** single-tenant — **sem** `empresa_id` em tabelas de negócio.

---

## 1. Diagrama lógico (alto nível)

```
empresas (1 linha)
  ├── certificado_a1 (0..1 ativo)
  ├── parceiros (FORNECEDOR | CLIENTE | AMBOS)
  ├── modelos (catálogo comercial · ADR_016)
  ├── produtos
  │     ├── modelo_id? → modelos
  │     └── produto_fornecedor_codigos (cProd ↔ SKU)
  ├── dfe_documentos / nfe_entradas (espelho XML)
  ├── estoque_saldos ← estoque_movimentos (MOV)
  ├── vendas (VEN) → venda_itens
  ├── faturamentos (FAT) → titulos (TIT) → cobrancas (COB) → baixas (BX)
  └── documento_fiscal_saidas (DFS)
```

## 2. Entidades principais

### Empresa (singleton)

| Campo (conceito) | Obrigatório | Origem típica |
|------------------|-------------|---------------|
| cnpj | sim | usuário + API |
| razao_social, nome_fantasia | sim | API CNPJ |
| ie, im | conforme regime | usuário / API |
| CRT (regime) | sim | usuário |
| endereço completo + IBGE | sim | API + ajuste |
| CNAE principal + descrição | recomendado | API |
| CNAEs secundários (JSON) | recomendado | API |
| QSA | não persiste | só consulta API |
| email/telefone fiscal | sim | usuário |
| série NF-e default | sim | usuário |
| ambiente fiscal | sim | stage / param |

Constraint: **no máximo 1 linha** ativa. Tentativa de segundo CNPJ → erro de domínio.

### Usuário (USR) — MFA

Colunas aditivas nullable (ADR-019): `mfa_secret_cipher`, `mfa_enabled_at`, `mfa_recovery_hashes`. Sem MFA ativo = login legado (lab). Com `AUTH_MFA_REQUIRED` (BL-044): enrollment obrigatório no login — mesmas colunas, sem migration nova.

### Certificado A1

Metadados + ciphertext PFX + ciphertext senha; status derivado da validade.

### Parceiro (PAR)

| Papel | Campos fiscais-chave |
|-------|----------------------|
| Fornecedor | CNPJ/CPF, IE, endereço, indIEDest quando aplicável |
| Cliente | idem + aptidão NF-e (IE ou isento, UF, município IBGE) |

Mesmo CNPJ pode ser `AMBOS` (fornecedor e cliente).

### Modelo comercial (ADR_016)

Catálogo compartilhado entre SKUs. Na Receber NF: escolher existente ou cadastrar novo (`nome_normalizado` unique).

| Campo | Nota |
|-------|------|
| codigo | `MOD-#####` |
| nome | rótulo humano |
| nome_normalizado | unique (match reutilizável) |
| ativo | bool |

### Produto (SKU)

| Campo | Nota |
|-------|------|
| codigo interno | gerado / informado |
| descricao | padrão do sistema (editável) |
| modelo_id | opcional → `modelos` (nullable; dados legados = null) |
| ncm | do XML, conferível |
| unidade comercial / interna | fator de conversão |
| origem mercadoria | fiscal |
| cest | se aplicável |
| estoqueavel | bool — só estes geram MOV de entrada de revenda |
| controla_lote | opcional fase 1.1 |
| custo_medio | atualizado só via MOV |

### De-para fornecedor

`(fornecedor_id, cProd) → produto_id` — âncora para próximas NFs.

### DF-e / entrada

| Conceito | Uso |
|----------|-----|
| cursor NSU | sync AN |
| chave 44 | única no domínio de entrada |
| xml_privado | storage |
| status | NA_CAIXA · EM_CONFERENCIA · LANCADO · IGNORADO |
| tipo | NFE · NFSE |

### Estoque

- `estoque_saldos`: qtde na unidade interna + custo médio.
- `estoque_movimentos`: ENTRADA_COMPRA · SAIDA_VENDA · AJUSTE · ESTORNO_SAIDA_VENDA.
- `estoque_volumes` (ADR_015): 1 rolo físico · `qtde` em unidade interna · `DISPONIVEL`/`BAIXADO` · amarra NF/MOV de entrada. **Não** escreve saldo.

### Venda / Faturamento

- `vendas`: rascunho → confirmada → faturada.
- `faturamentos`: CONFIRMADO / ESTORNADO.
- `documento_fiscal_saidas`: PLANEJADO → … → AUTORIZADO (ou REJEITADO/ERRO).
- `titulos` (`ABERTO`\|`BAIXADO`\|`CANCELADO`; `baixa_origem` `PRE_RECEBIMENTO`\|`MANUAL`) — COB/BX dedicados ficam para fatia futura; pré-recebimento Inter vive na VEN.

### Backlog (ADR-031)

- `backlog_itens`: `BLG-` · demanda · `iniciado_em` · `concluido_em` · `observacao_conclusao` · situação derivada. Sem `empresa_id`. Tempo desconta 23:10–05:30. Tela só leitura; escrita por comando.

## 3. Índices mínimos

- `parceiros(cnpj_cpf)` unique quando preenchido
- `produtos(codigo)` unique
- `modelos(nome_normalizado)` unique
- `produto_fornecedor_codigos(fornecedor_id, c_prod)` unique
- `dfe_documentos(chave)` unique
- `estoque_movimentos(produto_id, created_at)`
- `vendas(status, created_at)`
- `titulos(tipo, status, vencimento)`
- `backlog_itens(codigo)` unique · `iniciado_em` · `concluido_em`

## 4. Decimal e unidades

- Quantidades e valores: política half-up documentada (`PADRAO_DECIMAL`).
- Saldo sempre em **unidade interna**.
- NF / venda: unidade comercial + fator.

## 5. Soft delete

Cadastros (PAR, SKU): soft delete se houver histórico fiscal/MOV. Empresa e A1: regras próprias (A1 delete = revogação do cofre, auditada).

# ADR-016 — Modelo comercial do produto na entrada (Receber NF)

**Status:** Aceito  
**Data:** 2026-12-05  
**Módulo:** Produtos · Entrada  
**Depende de:** ADR_005 · ADR_006 · BL-006b  
**Backlog:** BL-026

---

## Contexto

Na conferência de NF-e o operador precisa classificar o item por **modelo comercial** (ex.: família/variante de bobina/etiqueta), além do SKU interno.

Requisitos:

1. Na preparação / confirmação, cadastrar ou vincular modelo **por item**.
2. Na próxima NF, **escolher modelo já existente** na base ou cadastrar novo.
3. Não corromper SKU, de-para, MOV nem volumes (ADR_015).
4. Dados atuais permanecem válidos (`modelo_id` nullable).

---

## Decisão

### Entidade `modelos` (catálogo)

| Campo | Nota |
|-------|------|
| codigo | `MOD-#####` gerado |
| nome | rótulo humano |
| nome_normalizado | unique — match case/espaço-insensitive |
| ativo | bool |
| soft delete | padrão PAR/SKU |

### Vínculo no SKU (default) × vínculo por item (entrada)

`produtos.modelo_id` **nullable** → FK `modelos` — **default do catálogo** (sugestão em próximas NFs / eco BL-027).  
Vários SKUs podem compartilhar o mesmo modelo.  
Produtos existentes ficam com `NULL` (sem migração de dados).

Na Receber NF a verdade operacional do modelo é **por `n_item`** (prep/confirm), alinhado ao caso real em que o mesmo `cProd` gera várias linhas com modelos comerciais distintos (ex. fixture 6863 · Amora / Abacaxi / Limão) sem explodir o SKU (ADR_015).

Ao confirmar com rolos, o modelo da linha grava em `estoque_volumes.modelo_id` (nullable; volumes legados = null / backfill da confirmação). Estoque “Por modelo” e lista de rolos leem o modelo do volume, com fallback no default do SKU.

### Resolução na entrada (prep + confirm)

Espelha o padrão SKU (`produto_id` / automático), **por item**:

```
Por item (opcional):
  1. modelo_id explícito → vincular existente
  2. senão modelo_novo (texto) → match nome_normalizado → reutilizar
     senão criar modelo + vincular
  3. senão → não altera modelo do SKU; item fica sem modelo (não ecoa default do SKU)
```

Regras de vínculo no SKU (default):

- SKU **sem** modelo → 1º modelo explícito da NF preenche lacuna.
- SKU **com** modelo e humano enviou outro explícito **na 1ª linha que toca esse SKU nesta NF** → atualiza default.
- Mesma NF · mesmo SKU · **modelos distintos em linhas seguintes** → grava só no item; **não** sobrescreve o default do SKU.
- Sem payload de modelo na linha → **não** sobrescreve SKU e **não** preenche o item com o default do SKU (evita “vazar” modelo entre linhas).

Prep grava resultado em `preview.preparacao.itens[]` (`modelo_id`, `modelo_codigo`, `modelo_criado`) **sem MOV**.  
Confirm reutiliza prep se o humano não reenviar modelo.  
Conferência: se a linha já tem prep com chave `modelo_id` (mesmo `null`), essa valor vence o `de_para.modelo_id` do SKU.

### UX (Receber NF)

Coluna **Modelo** na conferência:

- `— Sem modelo —`
- lista de modelos ativos
- `+ Cadastrar novo…` → campo texto

### Eco em Estoque / Vendas / NF (BL-027)

Apresentação apenas — sem novo saldo nem alteração de `xProd`:

| Superfície | Forma |
|------------|--------|
| Estoque saldos | muted sob SKU · abas `Por SKU` / `Por modelo` (agrupamento UI) |
| Estoque ajuste / rolos / movimentos | rótulo ou sublinha com modelo |
| Vendas SKU / rascunho | concatenado no texto |
| Vendas picking | lista compacta; modelo no cabeçalho do item |
| XML / DANFE | `infAdProd` = `MODELO {nome}. {composição}` · `xProd` intacto |

### Fora de escopo

- Modelo ≠ volumes/rolos (ADR_015).
- Modelo ≠ `modelo` fiscal NF-e 55.
- Não obrigatório em docs já `LANCADO`.
- Sem página dedicada de CRUD nesta fatia (list/create via API + entrada).
- Sem saldo/MOV por modelo.

---

## Proibido

1. Guardar modelo só no JSON `preview` sem entidade (impede “escolher na base”).
2. Usar `cProd` / `descricao` como única chave de modelo.
3. Tornar `modelo_id` obrigatório.
4. Alterar MOV / de-para / saldo por causa de modelo.
5. Duplicar modelo com o mesmo `nome_normalizado`.

---

## Aceite

- [x] Migration aditiva: tabela `modelos` + `produtos.modelo_id` nullable
- [x] Prep e confirm aceitam `modelo_id` / `modelo_novo` sem MOV no prep
- [x] Segunda NF reutiliza modelo existente por id ou nome normalizado
- [x] SKUs e entradas anteriores intactos (`modelo_id` null)
- [x] UI Receber NF: select-or-create por item

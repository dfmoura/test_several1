# Roteiro de teste local — LITERP (ciclo lite)

## Comece aqui

| | |
|--|--|
| **URL** | http://localhost:8057 |
| **Login** | `admin@literp.local` / `Admin@Literp57` |
| **MFA (opcional)** | Menu **Segurança** → ativar Authenticator (ADR-019); sem MFA o login fica igual |
| **XML demo** | `docs/fixtures/lab-nfe-ciclo.xml` |
| **XML rolos mistos (6863)** | `docs/fixtures/lab-nfe-rolos-bopp-6863.xml` |
| **XML rolos ×1000 (6881)** | `docs/fixtures/lab-nfe-rolos-bopp-6881.xml` |
| **Hard refresh** | **Ctrl+Shift+R** (obrigatório — UI nova clara) |

```bash
make teste
```

Alinha `APP_KEY`, rebuild UI, sobe stack, migrate, health e `dfe:status`. Depois: **Ctrl+Shift+R**.

(Alternativa com seed completo: `make pronto`.)

## DF-e — notas destinadas ao CNPJ

1. **Empresa** → CNPJ das NF-e → Salvar  
2. **Certificado A1** → `.pfx` do mesmo CNPJ → “A1 ok”  
3. **Receber NF** → conferir “Próximo passo” / apto  
4. **Um** clique em **Atualizar do fisco** (não martelar)  
5. Homolog **não** traz NF comercial real → **upload XML** (plano B) ou virada consciente `ERP_STAGE=production`  

Diagnóstico: `make dfe-check`.

### Baixar NF-e por chave (piloto)

Chaves em `docs/ops/chaves-piloto-entrada.txt` (espelho em `apps/api/storage/app/dfe-inbox/`).

```bash
# 1) Empresa + A1 apto
# 2) Notas comerciais → ERP_STAGE=production no .env, depois:
docker compose up -d api worker
make dfe-chaves
```

Plano B (sem fisco): peça o XML ao fornecedor (`01423183000110`) e use **Receber NF → Carregar XML**.

## Teste CNPJ (CNAEs + QSA) — novo

1. Login → **Empresa** (ou **Clientes** / **Fornecedores**)
2. Informe um CNPJ válido → **Buscar API free**
3. Confira abas:
   - **Identificação** — razão, endereço, CRT sugerido
   - **Atividades** — CNAE principal + secundários (gravam ao salvar)
   - **Sócios** — QSA somente consulta (não grava)
4. **Salvar** → recarregar a ficha e confirmar CNAEs persistidos
5. Aba Sócios some após F5 sem nova consulta (esperado — QSA não é persistido)

CNPJ de lab comum: usar um CNPJ público conhecido (Receita ativa) na consulta.

## Menu Operar (o que mudou)

1. **Painel** — 4 cards: Receber → Estoque → Vender → Emitir  
2. **Receber NF** — upload XML → conferir (de-para) → estoque  
3. **Estoque** — saldos + rolos (volumes)  
4. **Vendas** — vender do estoque → faturar  
5. **Emitir NF** — emitir NF-e + títulos  

### Conferência (antes do estoque)

Na NF aberta (status na caixa):

1. **Sem interesse** — tira da fila (`IGNORADO`); dá para **Reabrir** depois  
2. **Cadastrar fornecedor (sem estoque)** — upsert do emitente  
3. Por linha: marcar **estoqueável** e escolher **SKU existente** (de-para) ou deixar automático  
4. **Preparar produtos / de-para** — grava cadastros **sem** MOV  
5. Opcional: **Declarar** rolos (composição; Σ = qtde da linha)  
6. **Confirmar entrada** — único passo que lança estoque (+ volumes se declarados)  

Tema claro, rótulos humanos (padrão UX do `43`, sem módulos de gráfica).

### Teste rolos variáveis (NF 6863 BOPP) — aceite BL-022

1. `make teste` → Ctrl+Shift+R → login admin  
2. **Empresa** → CNPJ `67944764000106` (destinatário da nota) → Salvar  
3. **Receber NF** → Carregar `docs/fixtures/lab-nfe-rolos-bopp-6863.xml`  
4. Abrir a nota → em cada linha estoqueável marcar **Declarar**:
   - item 1 (10.000): 10 rolos × 1000  
   - item 2 (5.500): 5 × 1000 + 1 × 500  
   - item 3 (5.550): 5 × 1000 + 1 × 550  
5. Conferir “Soma … fecha a NF” em verde → **Confirmar entrada**  
6. **Estoque**: saldo **21.050 UN** · **22 rolo(s)** · lista com qtdes 1000/500/550  

Sem marcar Declarar: entrada flat (só saldo UN) — também válido.

### Teste qCom = rolos (NF 6881 · 53 × 1000) — aceite BL-022b

1. **Receber NF** → `docs/fixtures/lab-nfe-rolos-bopp-6881.xml`  
2. Marcar **Declarar** → modo **Rolos (ex.: 53 UN = 53 rolos)**  
3. Composição sugerida: 53 × 1000 → “fecha a NF”  
4. Confirmar → Estoque: **53.000** etiquetas · **53 rolos** · custo ≈ 0,092336  

Se deixar modo Etiquetas com 53×1000, a soma 53.000 ≠ 53 e a confirmação é recusada (correto).

## Homolog SEFAZ

Ver `PILOTO_NFE_SEFAZ_HOMOLOG.md`. Em local o botão é lab (não SEFAZ).

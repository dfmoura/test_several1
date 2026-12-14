# Pronto para testar — Propostas abertas · preço de mercado (IA)

## Abrir agora

**http://localhost:8097/**

| Papel | Usuário | Senha |
|-------|---------|-------|
| Admin | `admin` | `admin123` |

**Ctrl+F5** (obrigatório · cache `osb50-129`).  
Se pedir sessão ativa → **Encerrar sessão anterior e entrar**.

Health: http://localhost:8097/api/health → `{"status":"ok",...}`

Estado preparado (smoke OK agora):
- Container **50-app-1** healthy em **8097**
- Assets `osb50-129` · coluna **IA** · painel no detalhe
- Provedor `openAi_teste` ativo
- Rotas `…/mercado-ia` no ar · prompt **v3**
- Tabela `proposta_analise_preco` criada
- `MERCADO_IA_JOB_LIMIT=0` → lote automático **desligado** (só botão)
- Uberlândia: ~252 itens Materiais abertos no recorte atual
- Jobs QSA/CNPJ intactos

---

## Passo 1 — Visão filial

1. Entre com `admin` / `admin123`
2. No seletor de visão, escolha uma **filial com UASGs e propostas abertas**  
   Exemplo validado: **OSB UBERLÂNDIA/MG** (há itens Materiais abertos agora)
3. Menu **Análise → Propostas abertas**
4. Horizonte: **Todos abertos** · Tipo: **Material** (opcional)

### Conferir na listagem
- Coluna **IA** (marca cinza = sem análise ainda)
- Filtro **IA mercado**
- Clique em um item **Material** com prazo aberto

> Se a lista vier vazia: a filial filtrada não tem UASG com prazo vigente. Troque para Uberlândia (ou outra com vínculo Filial↔UASG).

---

## Passo 2 — Buscar preços de mercado

1. No modal do item, painel **Preço de mercado (IA)**
2. Leia o aviso (resultado auxiliar — não prova oficial)
3. (Opcional) abra **Prompt previsto**
4. Clique **Buscar preços de mercado**
5. Aguarde a resposta (pode levar ~10–45 s)

### Esperado
- Status **Concluída** (ou **Erro** se o token/saldo falhar — o item PNCP permanece intacto)
- Faixa mín / típico / máx, comparativo, achados
- Histórico do item
- Coluna **IA** na tabela atualiza ao fechar/reabrir a lista

### Se der erro de token
1. **Operação → Provedores de IA**
2. Teste o provedor `openAi_teste` ou cadastre outro token ativo
3. Repita o botão no item

---

## Passo 3 — (opcional) lote automático

Só depois de validar o botão manual:

```bash
# no .env
MERCADO_IA_JOB_LIMIT=10
```

Reinicie o app. A fase 4 roda após a coleta noturna (Materiais sem análise `ok`).

Lote manual admin (API):

```bash
curl -s -X POST 'http://localhost:8097/api/propostas-abertas/job/mercado-ia?limit=3' \
  -H 'Cookie: …' # sessão admin
```

---

## Não regressão

- Coleta PNCP, mediana local, acompanhamento: intactos
- Enriquecimento CNPJ / QSA: intactos (`QSA_CNPJ_JOB_LIMIT=0`)
- Sem análise IA antiga na base local até a 1ª busca

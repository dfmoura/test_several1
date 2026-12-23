# Pronto para testar — local + nuvem AWS

Checklist único após filtro **Filtrar por**, **Evolução por porte** (granularidade), scheduler e cadeia noturna com tetos conservadores.

| | Local | Nuvem AWS |
|---|---|---|
| URL | http://localhost:8097/ | https://licitacoes.osbrasiluberlandia.org/ |
| Login | `admin` / `admin123` | admin de **produção** |
| Cache | **Ctrl+F5** · `osb50-142` | **Ctrl+F5** · `osb50-142` |
| Health | `/api/health` → `status: ok` + `coleta_scheduler.thread_viva: true` | idem |

**Status (pré-teste):** local e nuvem · assets `osb50-142` · Evolução · Atualizar da API (Compras.gov) · CNPJs vencedores (porte canônico + coluna) · QSA=20 · IA fase 4 (LIMIT liga · noite até MAX_SEC).

---

## 0) Subir / republicar (só se algo estiver fora)

```bash
cd /home/dfmoura/Documents/test_several1/trigger/50

# Local
./scripts/docker-up.sh
curl -sf http://127.0.0.1:8097/api/health | python3 -m json.tool

# Nuvem
./scripts/deploy-cloud.sh
curl -sf https://licitacoes.osbrasiluberlandia.org/api/health | python3 -m json.tool
```

Esperado no health:
- `checks.database.ok: true`
- `checks.coleta_scheduler.ok: true`
- `checks.coleta_scheduler.thread_viva: true`
- `threads` contém `coleta-sched`

---

## 1) Filtrar por (período × data PNCP)

Em **Compras.gov**, **Início**, **Consolidado** e **CNPJs vencedores**:

1. Ver **Filtrar por** ao lado do select (não em cima).
2. Default = **Encerramento**.
3. Preset **Quadrimestre** ou **Intervalo** → trocar Encerramento / Abertura / Publicação e conferir que a lista muda.
4. **Ano atual / Ano anterior** → continuam no **exercício** da compra (independente do Filtrar por).

---

## 2) Evolução por porte (Início)

1. Início → aba **Evolução** (visão rede ou filial).
2. Conferir legenda ME / EPP / Demais / Não informado com cores distintas (verde · âmbar · azul · cinza).
3. Toggle **Mês | Quadrimestre | Ano** à direita do hint.
4. Período **Ano atual** → default **Mês**; trocar para Quadrimestre/Ano e ver colunas reagruparem.
5. Período **Tudo** → default **Quadrimestre** (menos colunas, menos espaço vazio).
6. Com poucas colunas, barras mais largas/altas; totais no rodapé batem com a métrica (qtd / valor).
7. Filtro de porte (se ativo) reduz séries sem quebrar o gráfico.

---

## 3) Compras.gov — atualizar registro (filial)

1. Visão **filial** → **Compras.gov** → abrir um registro.
2. No modal: botão **Atualizar da API** (à esquerda de Assumir).
3. Clique → flash de progresso → modal/lista refletem situação, valores, itens e **Coletado em**.
4. Clique imediato de novo → cooldown (~45s) ou 2º clique força; **Shift+clique** também força.
5. Não dispara coleta em massa nem QSA/IA.

---

## 4) CNPJs vencedores (filial)

1. Visão **filial** → **CNPJs vencedores**.
2. Filtro **Porte**: só ME · EPP · Demais · Não informado (sem duplicatas).
3. Coluna **Porte** na grade (após CNPJ/CPF).
4. Sem filtro **Status cache** na barra.
5. Filtrar ME deve incluir quem veio como «MICRO EMPRESA» na API.

---

## 5) Jobs / cadeia noturna

| Fase | Job | Automático | Como validar agora |
|------|-----|------------|--------------------|
| 1 | Coleta 07 | Sim · 01:00 BRT | UI **Coleta** → agendamento ativo, próximo alvo; health `coleta-sched` |
| 2 | Enriquecimento CNPJ | Sim · pós-coleta | UI **Enriquecimento** → resumo / pendentes |
| 3 | QSA → CNPJ | Sim · lote **20** | UI Enriquecimento (fila QSA) ou após próxima coleta |
| 4 | Mercado / análise preços IA | Sim · drena até **900s** · prazo mais curto primeiro | Propostas abertas · lote admin + análise manual |

**Agora (sem esperar a madrugada):**
1. **Coleta** → agendamento: ativo, 01:00, `disparador.thread_viva`, cadeia noturna fase2/3/4.
2. **Enriquecimento** → resumo carrega; QSA/pendentes manual se quiser smoke.
3. **Propostas abertas** → faixa do lote IA (admin, fila global) · item Material → análise de preço IA (provedor ativo).

**Tick manual (admin, opcional):** `POST /api/coleta/agendamento/tick?forcar=true` — só se souber o impacto (HTTP longo).

---

## 6) Smoke rápido por tela

### Local (`admin` / `admin123`)
1. Login → Início (KPIs + período + Filtrar por + **Evolução**)
2. Visão filial → Compras.gov (lista + Filtrar por)
3. Propostas abertas
4. Coleta (agendamento / últimas execuções)
5. Enriquecimento

### Nuvem (credencial de produção)
1. Mesmo roteiro
2. Preferir filial com UASGs (ex.: OSB Uberlândia)
3. Não usar senha de lab

---

## 7) Sinais de sucesso

- Health 200 nos dois ambientes com scheduler vivo
- Ctrl+F5 mostra `osb50-142` no local e na nuvem (DevTools → Network / source)
- Sem tela em branco / sem 500 nas APIs de período e evolução
- Filtrar por default Encerramento
- Evolução: defaults mês (ano) / quadrimestre (tudo) + toggle funcional
- Compras.gov detalhe: **Atualizar da API** só em visão filial
- CNPJs vencedores: porte canônico + coluna; sem Status cache no filtro
- Coleta agendada para amanhã 01:00 BRT
- QSA limit 20 e mercado IA LIMIT>0 + MAX_SEC 900 no `.env` (local e nuvem)

## 8) Se algo falhar

| Sintoma | Ação |
|---------|------|
| UI antiga | Ctrl+F5 até aparecer `osb50-142` |
| `thread_viva: false` | Aguardar ~30s (auto-cura no health) ou `docker compose restart app` |
| Health 502 | Logs: `docker compose logs --tail=80 app` |
| IA erro Fernet | Reexecutar análise; provedor deve testar OK em Operação/config IA |
| Lista vazia no Intervalo | Conferir se a data escolhida existe nas contratações |
| Evolução “estranha” | Conferir período + granularidade; limpar sessionStorage da aba se sticky |
| Atualizar da API 429 | Normal (cooldown); 2º clique força |
| Atualizar da API 409 | Coleta em andamento — aguardar |
| Atualizar da API 400 (não retornou) | Publicação fora da janela indexada na API; use Coleta UASG se precisar |

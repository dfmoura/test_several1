# ADR-031 — Backlog de demandas da instalação

**Status:** Aceito  
**Data:** 2027-01-01  
**Módulo:** Sistema  
**Relacionada:** ADR-001 · ADR-012 · padrão de série temporal do Faturamento

---

## Contexto

A operação precisa registrar demandas e a conclusão de cada uma, com início, fim e tempo de realização, e consultar isso numa tela. O arquivo `docs/10_BACKLOG.md` continua sendo a fila de especificação do produto e **não** é esta tela.

O projeto de referência (`trigger/43`) tem backlog operacional com escrita na UI. Nesta instalação a tela é **somente leitura**; inclusão e conclusão saem por comando Artisan, no mesmo caminho em local e na nuvem.

## Decisão

| Escolha | Motivo |
|---------|--------|
| Tabela `backlog_itens` sem `empresa_id` | ADR-001: uma empresa por instalação |
| Código `BLG-NNNNN` via `codigo_sequencias` | Mesmo gerador já usado em VEN/FAT |
| `iniciado_em` e `concluido_em` explícitos | Início e fim reais; fuso de exibição America/Sao_Paulo |
| Tempo de realização | Segundos entre início e fim, sem o intervalo de sono 23:10–05:30 |
| `observacao_conclusao` | Obrigatória ao concluir; até 500 caracteres; a tela só lê |
| Situação derivada | Aberto se fim vazio; concluído se fim preenchido |
| API só GET | `/backlog` e `/backlog/serie`; POST/PUT/DELETE não existem |
| Escrita só Artisan | `backlog:registrar` · `backlog:concluir` · `backlog:listar` · `backlog:importar-historico` · `backlog:corrigir-historico` |
| Tela no menu Sistema | Abas Registros e Tempo por período; gráfico reusa o desenho do Faturamento |
| Série = soma do tempo das concluídas, agrupada pelo fim | Demanda aberta ainda não tem tempo fechado |
| Permissão `backlog.ler` | ADMIN herda pelo catálogo, mesmo sem seed na nuvem |
| Auditoria `backlog.registrar` e `backlog.concluir` | Origem `artisan`; sem segredo |

Janelas e tetos do gráfico iguais aos da série de Faturamento (diário, mensal, quadrimestral, ano).

### Local e nuvem

1. Migration aditiva no boot da API (`migrate --force`), local e AWS.
2. A linha `backlog.ler` entra na migration, para o catálogo no banco não depender de seed (nuvem tem `LITERP_BOOT_SEED=false`).
3. UI entra no `apps/web/dist` (`npm run build` / `make web-build`).
4. Comandos: `docker compose exec -T api php artisan backlog:…` no compose local ou AWS.
5. Histórico já realizado entra por `backlog:importar-historico`, com início, fim e observação. Lançamento já gravado se corrige por `backlog:corrigir-historico`, sem apagar o código.

Limpezas de ciclo e operacional **não** apagam `backlog_itens`.

## Proibido

1. Confundir com `docs/10_BACKLOG.md`.
2. Empilhar no Painel.
3. Expor escrita HTTP nesta entrega.
4. Multi-empresa escondido com `empresa_id`.
5. Inventar Kanban, prioridade ou responsável sem ADR nova.

## Rastreio

- Model/service: `BacklogItem`, `BacklogService`, `BacklogSerieService`
- API: `BacklogController`
- Web: `BacklogPage`
- Comandos: `BacklogRegistrarCommand`, `BacklogConcluirCommand`, `BacklogListarCommand`, `BacklogImportarHistoricoCommand`, `BacklogCorrigirHistoricoCommand`
- Testes: `BacklogHttpTest`, `BacklogCommandTest`

"""Seed idempotente — lançamentos das melhorias até 14/12/2026 (exclui sono 23:10–05:30)."""

from __future__ import annotations

from sqlalchemy.orm import Session

from app.backlog.service import criar
from app.database import BacklogItem

# Períodos alinhados a transcripts, mtimes e janelas reais de atuação (BRT).
# Sono aproximado 21/10 23:10 → 22/10 05:30 — nenhum lançamento cobre esse intervalo.
_SEED_ITENS: list[dict[str, str]] = [
    {
        "codigo": "BLG-00001",
        "inicio_em": "2026-10-21 08:00",
        "fim_em": "2026-10-21 11:20",
        "tarefa": (
            "Leitura da documentação-raiz e do trigger/23 para delimitar o "
            "Observatório Social Brasil multiunidade (escopo v1)."
        ),
        "observacao_conclusao": (
            "Fronteiras da v1 e referência técnica do 23 alinhadas antes da "
            "redação do documento oficial."
        ),
    },
    {
        "codigo": "BLG-00002",
        "inicio_em": "2026-10-21 11:23",
        "fim_em": "2026-10-21 13:15",
        "tarefa": (
            "Redação do DOCUMENTO-OFICIAL-PROJETO.md: domínio, multiunidade, "
            "Compras.gov/PNCP e regras de negócio."
        ),
        "observacao_conclusao": (
            "Documento oficial publicado como base de negócio e domínio da plataforma."
        ),
    },
    {
        "codigo": "BLG-00003",
        "inicio_em": "2026-10-21 13:40",
        "fim_em": "2026-10-21 15:20",
        "tarefa": (
            "Plano-mestre de execução e infraestrutura Lightsail; fechamento da "
            "decisão SQLite (WAL) para multi-tenant lógico."
        ),
        "observacao_conclusao": (
            "PLANO-MESTRE versionado com stack, topologia, fases e critérios de aceite."
        ),
    },
    {
        "codigo": "BLG-00004",
        "inicio_em": "2026-10-21 15:35",
        "fim_em": "2026-10-21 16:10",
        "tarefa": (
            "Fases 0–1: scaffold Docker/health/backup, auth com sessão e "
            "organização → matriz/filiais/papéis."
        ),
        "observacao_conclusao": (
            "Fundação e multiunidade operacionais; auth e org cobertos por testes."
        ),
    },
    {
        "codigo": "BLG-00005",
        "inicio_em": "2026-10-21 16:10",
        "fim_em": "2026-10-21 16:30",
        "tarefa": (
            "Fases 2–5: território IBGE/UASG, config herdada, sync Compras.gov e "
            "motor de coleta central com dedupe."
        ),
        "observacao_conclusao": (
            "Coleta central e configuração por herança disponíveis via API/testes."
        ),
    },
    {
        "codigo": "BLG-00006",
        "inicio_em": "2026-10-21 16:30",
        "fim_em": "2026-10-21 16:58",
        "tarefa": (
            "Fases 6–9: enriquecimento CNPJ/CEP, consultas por escopo, ops/Lightsail "
            "e alertas nativos (sem Power BI)."
        ),
        "observacao_conclusao": (
            "Plataforma v1 fechada em código: health fase 9, ops, alertas e RUNBOOK."
        ),
    },
    {
        "codigo": "BLG-00007",
        "inicio_em": "2026-10-21 18:13",
        "fim_em": "2026-10-21 19:00",
        "tarefa": (
            "UX shell no padrão trigger/23, correção de cadastro filial/CNPJ e "
            "roteiro TESTAR-AGORA."
        ),
        "observacao_conclusao": (
            "UI alinhada ao 23; filial e CNPJ cadastráveis; guia local de teste pronto."
        ),
    },
    {
        "codigo": "BLG-00008",
        "inicio_em": "2026-10-21 19:05",
        "fim_em": "2026-10-21 21:30",
        "tarefa": (
            "Validação manual (smoke) do fluxo organização → território → coleta "
            "na UI local."
        ),
        "observacao_conclusao": (
            "Fluxo inicial exercitado pelo operador; pendências restantes só de "
            "go-live na VM Lightsail."
        ),
    },
    {
        "codigo": "BLG-00009",
        "inicio_em": "2026-10-22 05:45",
        "fim_em": "2026-10-22 09:00",
        "tarefa": (
            "Módulo Backlog operacional: API BLG, menu, tela com data início/fim e "
            "observação de conclusão; lançamentos das melhorias do período."
        ),
        "observacao_conclusao": (
            "Backlog no menu Cadastros; histórico 21/10 08:00–22/10 09:00 registrado "
            "(sono 23:10–05:30 excluído)."
        ),
    },
    # —— 22/10/2026 09:00–18:20 (diurno; sono N/A) ——
    {
        "codigo": "BLG-00010",
        "inicio_em": "2026-10-22 09:00",
        "fim_em": "2026-10-22 09:25",
        "tarefa": (
            "Fechamento do módulo Backlog: testes de API, seed do histórico e "
            "validação da tela Cadastros → Backlog."
        ),
        "observacao_conclusao": (
            "BLG-00001…00009 persistidos; pytest do backlog verde; menu operacional."
        ),
    },
    {
        "codigo": "BLG-00011",
        "inicio_em": "2026-10-22 10:02",
        "fim_em": "2026-10-22 10:20",
        "tarefa": (
            "Redesenho do escopo: visão pelo login (ACL), sem «Unidade Ativa» como "
            "eixo; ajustes em auth, compras, alertas e documentação."
        ),
        "observacao_conclusao": (
            "Escopo operacional passa a seguir vínculos do usuário; filtro de visão "
            "só estreita o ACL; PLANO/README atualizados."
        ),
    },
    {
        "codigo": "BLG-00012",
        "inicio_em": "2026-10-22 10:27",
        "fim_em": "2026-10-22 10:58",
        "tarefa": (
            "Organização: editar e excluir vínculo usuário–unidade; reforço de "
            "testes org/auth."
        ),
        "observacao_conclusao": (
            "CRUD de vínculos na tela Organização; testes de org e auth passando."
        ),
    },
    {
        "codigo": "BLG-00013",
        "inicio_em": "2026-10-22 11:33",
        "fim_em": "2026-10-22 11:45",
        "tarefa": (
            "Alinhamento de acessos e visualizações: matriz (consolidado) × filial "
            "(consulta local) sem misturar papéis."
        ),
        "observacao_conclusao": (
            "Regras de distinção matriz/filial confirmadas no fluxo de escopo e UI."
        ),
    },
    {
        "codigo": "BLG-00014",
        "inicio_em": "2026-10-22 13:28",
        "fim_em": "2026-10-22 14:00",
        "tarefa": (
            "Indicadores: padronização dos cards (Contratações, Filiais, Municípios) "
            "e remoção do card CNPJ pendentes."
        ),
        "observacao_conclusao": (
            "Cards no mesmo padrão visual/explicativo; CNPJ pendentes retirado da grade."
        ),
    },
    {
        "codigo": "BLG-00015",
        "inicio_em": "2026-10-22 14:00",
        "fim_em": "2026-10-22 15:55",
        "tarefa": (
            "Indicadores matriz/filial: andamento por filial, comparativos da rede, "
            "card homologadas, limpeza de grupos e colunas de valor."
        ),
        "observacao_conclusao": (
            "Layouts rede e unidade estabilizados com totais/valores de contratações "
            "e homologadas nas tabelas e cards."
        ),
    },
    {
        "codigo": "BLG-00016",
        "inicio_em": "2026-10-22 16:58",
        "fim_em": "2026-10-22 17:20",
        "tarefa": (
            "Correção das métricas «Por porte» para bater quantidade/valor com "
            "homologados; testes de consultas."
        ),
        "observacao_conclusao": (
            "Agregação por porte alinhada às homologadas; test_consultas atualizado."
        ),
    },
    {
        "codigo": "BLG-00017",
        "inicio_em": "2026-10-22 17:20",
        "fim_em": "2026-10-22 18:16",
        "tarefa": (
            "Período temporal dos indicadores (presets/intervalo De–Até), ajuste de "
            "gráficos de valor e roteiro TESTAR-AGORA."
        ),
        "observacao_conclusao": (
            "Módulo periodo.py + UI de filtros; gráficos e textos de intervalo "
            "consistentes; guia local atualizado."
        ),
    },
    {
        "codigo": "BLG-00018",
        "inicio_em": "2026-10-22 18:16",
        "fim_em": "2026-10-22 18:20",
        "tarefa": (
            "Registro no Backlog das melhorias do período 22/10 09:00–18:20."
        ),
        "observacao_conclusao": (
            "BLG-00010…00018 lançados e concluídos; gaps de pausa (ex.: almoço) "
            "não registrados como atuação."
        ),
    },
    # —— 22/10 18:20 → 27/10 09:00 (exclui sono 23:10–05:30; 24–25/10 sem evidência) ——
    {
        "codigo": "BLG-00019",
        "inicio_em": "2026-10-22 18:20",
        "fim_em": "2026-10-22 18:55",
        "tarefa": (
            "Runtime oficial via Docker Compose; ajustes pontuais em org/período "
            "após o registro do backlog."
        ),
        "observacao_conclusao": (
            "Decisão: operar só por Compose; org/período e testes alinhados ao caminho Docker."
        ),
    },
    {
        "codigo": "BLG-00020",
        "inicio_em": "2026-10-22 20:11",
        "fim_em": "2026-10-22 21:40",
        "tarefa": (
            "Listagem unidades-osb.txt a partir do mapa OSB: unidades, presidentes e CNPJ."
        ),
        "observacao_conclusao": (
            "Arquivo-base com 72 unidades (mapa), presidentes e CNPJ pesquisados/validados."
        ),
    },
    {
        "codigo": "BLG-00021",
        "inicio_em": "2026-10-23 08:33",
        "fim_em": "2026-10-23 08:50",
        "tarefa": (
            "Import idempotente das filiais OSB + scripts docker-up/verify para o "
            "serviço sobreviver ao fechar o Cursor."
        ),
        "observacao_conclusao": (
            "import_unidades_osb + CLI/shell; docker-up.sh e run.sh no padrão Compose detached."
        ),
    },
    {
        "codigo": "BLG-00022",
        "inicio_em": "2026-10-26 10:31",
        "fim_em": "2026-10-26 10:45",
        "tarefa": (
            "Limpeza do banco local para recomeçar testes com base limpa."
        ),
        "observacao_conclusao": (
            "Base de desenvolvimento resetada; ambiente pronto para nova carga/import."
        ),
    },
    {
        "codigo": "BLG-00023",
        "inicio_em": "2026-10-26 11:42",
        "fim_em": "2026-10-26 12:30",
        "tarefa": (
            "Enriquecimento: fila de pendentes e ação discreta (ícone) no padrão da UI."
        ),
        "observacao_conclusao": (
            "Fila operacional revisada; botão grande substituído por ícone discreto."
        ),
    },
    {
        "codigo": "BLG-00024",
        "inicio_em": "2026-10-26 12:34",
        "fim_em": "2026-10-26 14:45",
        "tarefa": (
            "Rotina Processar pendentes (job/config) e evolução da tela Enriquecimento."
        ),
        "observacao_conclusao": (
            "Job/agendamento e APIs de enriquecimento endurecidos; tela alinhada ao fluxo."
        ),
    },
    {
        "codigo": "BLG-00025",
        "inicio_em": "2026-10-26 14:48",
        "fim_em": "2026-10-26 15:15",
        "tarefa": (
            "Indicadores matriz: Andamento por filial sem corte em 10; scroll vertical "
            "e início da limpeza da tela Início."
        ),
        "observacao_conclusao": (
            "por_filial retorna a rede completa; tabela com scroll; Início em revisão."
        ),
    },
    {
        "codigo": "BLG-00026",
        "inicio_em": "2026-10-26 17:00",
        "fim_em": "2026-10-26 17:25",
        "tarefa": (
            "Início sem blocos desnecessários; Coleta (botão/planejador/motor) e README."
        ),
        "observacao_conclusao": (
            "Início enxuto; coleta manual/planejada ajustada; README atualizado."
        ),
    },
    {
        "codigo": "BLG-00027",
        "inicio_em": "2026-10-26 17:39",
        "fim_em": "2026-10-26 19:10",
        "tarefa": (
            "Tela Compras.gov: UX e escopo (visível conforme unidade/matriz)."
        ),
        "observacao_conclusao": (
            "Compras.gov no padrão dos demais módulos; regras de menu/escopo aplicadas."
        ),
    },
    {
        "codigo": "BLG-00028",
        "inicio_em": "2026-10-26 19:17",
        "fim_em": "2026-10-26 19:45",
        "tarefa": (
            "Filtro de visão: só matriz e filiais reais — sem «visão geral»/plataforma "
            "como opção de UI."
        ),
        "observacao_conclusao": (
            "Filtro abre na matriz; opções genéricas removidas da lista de visão."
        ),
    },
    {
        "codigo": "BLG-00029",
        "inicio_em": "2026-10-26 22:44",
        "fim_em": "2026-10-26 22:55",
        "tarefa": (
            "Alertas no grupo Análise do menu; atualização do roteiro TESTAR-AGORA."
        ),
        "observacao_conclusao": (
            "Alertas ao lado de Início/Compras; guia de teste refletindo menu e visão."
        ),
    },
    {
        "codigo": "BLG-00030",
        "inicio_em": "2026-10-27 08:45",
        "fim_em": "2026-10-27 09:00",
        "tarefa": (
            "Registro no Backlog das melhorias 22/10 18:20–27/10 09:00."
        ),
        "observacao_conclusao": (
            "BLG-00019…00030 concluídos; sono 23:10–05:30 e 24–25/10 sem evidência "
            "excluídos dos períodos."
        ),
    },
    # —— 27/10/2026 09:00–17:20 (diurno; sono N/A) ——
    {
        "codigo": "BLG-00031",
        "inicio_em": "2026-10-27 09:00",
        "fim_em": "2026-10-27 09:20",
        "tarefa": (
            "Registro Backlog da manhã e correção do menu Alertas no grupo Análise."
        ),
        "observacao_conclusao": (
            "Histórico até BLG-00030 persistido; Alertas permanece em Análise (não em Dados)."
        ),
    },
    {
        "codigo": "BLG-00032",
        "inicio_em": "2026-10-27 09:31",
        "fim_em": "2026-10-27 09:50",
        "tarefa": (
            "Verificação e ajuste da Coleta (router/agendamento) com testes e README."
        ),
        "observacao_conclusao": (
            "Fluxo da tela Coleta validado; agendamento e testes fase 5 atualizados."
        ),
    },
    {
        "codigo": "BLG-00033",
        "inicio_em": "2026-10-27 09:56",
        "fim_em": "2026-10-27 10:35",
        "tarefa": (
            "Logo OSB no login/shell (tamanho), limpeza de textos do login e modo "
            "acesso restrito sob coleta (só admin)."
        ),
        "observacao_conclusao": (
            "Branding ajustado; ops/acesso.py bloqueia não-admin com app no ar."
        ),
    },
    {
        "codigo": "BLG-00034",
        "inicio_em": "2026-10-27 10:42",
        "fim_em": "2026-10-27 11:25",
        "tarefa": (
            "Início (visão filial) e menu CNPJs vencedores com tipografia alinhada a "
            "Compras.gov."
        ),
        "observacao_conclusao": (
            "Contratações da filial no Início; tela CNPJs vencedores no padrão da tabela Compras."
        ),
    },
    {
        "codigo": "BLG-00035",
        "inicio_em": "2026-10-27 11:38",
        "fim_em": "2026-10-27 12:00",
        "tarefa": (
            "Início sem bloco inicial desnecessário; base de distribuição geográfica "
            "(mapa/API) e compose."
        ),
        "observacao_conclusao": (
            "Layout Início enxuto; distribuicao/mapa + testes; docker-compose alinhado."
        ),
    },
    {
        "codigo": "BLG-00036",
        "inicio_em": "2026-10-27 14:04",
        "fim_em": "2026-10-27 14:15",
        "tarefa": (
            "Ordenação e paginação nas tabelas Compras.gov e CNPJs vencedores."
        ),
        "observacao_conclusao": (
            "Sort/paginação server-side cobertos por testes de vencedores/compras."
        ),
    },
    {
        "codigo": "BLG-00037",
        "inicio_em": "2026-10-27 14:40",
        "fim_em": "2026-10-27 15:00",
        "tarefa": (
            "Módulo Acompanhamento (usuário↔contratação) e cards Contratações com "
            "números/frases enxutas."
        ),
        "observacao_conclusao": (
            "API/UI de acompanhamento; cards sem quebra de linha nos totais homologados."
        ),
    },
    {
        "codigo": "BLG-00038",
        "inicio_em": "2026-10-27 15:18",
        "fim_em": "2026-10-27 15:45",
        "tarefa": (
            "Análise da filial Por UASG (código + descrição) e cards Com/Sem acomp. "
            "na visão matriz."
        ),
        "observacao_conclusao": (
            "UASG exibida como código à frente da descrição; KPIs de acompanhamento na matriz."
        ),
    },
    {
        "codigo": "BLG-00039",
        "inicio_em": "2026-10-27 15:53",
        "fim_em": "2026-10-27 16:30",
        "tarefa": (
            "Menu Propostas abertas (filial, filtro UASG da visão) e menu completo "
            "somente para admin."
        ),
        "observacao_conclusao": (
            "Módulo propostas_abertas + RBAC de menu: não-admin vê só o autorizado."
        ),
    },
    {
        "codigo": "BLG-00040",
        "inicio_em": "2026-10-27 16:38",
        "fim_em": "2026-10-27 17:00",
        "tarefa": (
            "Propostas abertas (filial), tela Distribuição geográfica na matriz e "
            "roteiro TESTAR-AGORA."
        ),
        "observacao_conclusao": (
            "UI/consultas de distribuição e propostas alinhadas; guia de teste atualizado."
        ),
    },
    {
        "codigo": "BLG-00041",
        "inicio_em": "2026-10-27 17:00",
        "fim_em": "2026-10-27 17:20",
        "tarefa": (
            "Análise do melhor caminho para liberar acesso a usuário determinado; "
            "registro Backlog 09:00–17:20."
        ),
        "observacao_conclusao": (
            "Caminho de permissões por vínculo/papel confirmado; BLG-00031…00041 lançados."
        ),
    },
    # —— 28/10/2026 (local · mapa / pós-coleta) ——
    {
        "codigo": "BLG-00042",
        "inicio_em": "2026-10-28 09:45",
        "fim_em": "2026-10-28 11:40",
        "tarefa": (
            "Distribuição geográfica (local): tooltips matriz/filial, calor por município "
            "só com homologadas e cards/valores alinhados à visão."
        ),
        "observacao_conclusao": (
            "Mapa e dicas de tela corrigidos; filial foca homologados; métricas sem balão vertical."
        ),
    },
    {
        "codigo": "BLG-00043",
        "inicio_em": "2026-10-28 10:15",
        "fim_em": "2026-10-28 11:00",
        "tarefa": (
            "Pós-coleta CNPJ (local): lotes sucessivos com descanso até ~06:00 BRT, "
            "sem impactar a coleta Compras.gov/PNCP."
        ),
        "observacao_conclusao": (
            "Hook pós-coleta com LIMIT/ATE_HORA documentado; enriquecimento em ondas na madrugada."
        ),
    },
    # —— 12/11/2026 (local · questionamento / distribuição) ——
    {
        "codigo": "BLG-00044",
        "inicio_em": "2026-11-12 11:10",
        "fim_em": "2026-11-12 15:00",
        "tarefa": (
            "Módulo Questionamento (local): API/UI de registro vinculado à contratação; "
            "correção do 404 em «Registrar questionamento»."
        ),
        "observacao_conclusao": (
            "Router/service questionamento no ar; registro pela UI sem Not Found."
        ),
    },
    {
        "codigo": "BLG-00045",
        "inicio_em": "2026-11-12 18:15",
        "fim_em": "2026-11-12 20:10",
        "tarefa": (
            "Menu Distribuição geográfica (local): tabela com estimadas/homologadas e "
            "vencedores locais × de fora no padrão do sistema."
        ),
        "observacao_conclusao": (
            "Opção de menu com colunas de valor e derivação emp. local/fora a partir das homologadas."
        ),
    },
    # —— 11–13/12/2026 (local · usuários, QSA, mail, MFA, IA) ——
    {
        "codigo": "BLG-00046",
        "inicio_em": "2026-12-11 10:50",
        "fim_em": "2026-12-11 13:00",
        "tarefa": (
            "Usuários locais: cristina.gomes e marco.santos com e-mail/telefone/CPF/nasc; "
            "fix do Editar usuário que não persistia CPF e data de nascimento."
        ),
        "observacao_conclusao": (
            "Contas criadas; PATCH de perfil salva CPF e nascimento; pronto para teste local."
        ),
    },
    {
        "codigo": "BLG-00047",
        "inicio_em": "2026-12-11 15:30",
        "fim_em": "2026-12-12 19:20",
        "tarefa": (
            "QSA → CNPJ (local): resolução de raiz (8 dig.) + nome, fila Enriquecimento, "
            "job isolado e estudo de APIs free / desdobramento sem quebrar a coleta."
        ),
        "observacao_conclusao": (
            "Fila QSA→CNPJ operacional; LIMIT auto=0 no D0; resolução manual/job sem impactar fase 07."
        ),
    },
    {
        "codigo": "BLG-00048",
        "inicio_em": "2026-12-13 11:20",
        "fim_em": "2026-12-13 21:30",
        "tarefa": (
            "Local: e-mail de acesso (SMTP), MFA TOTP (segno/QR), provedores de IA e "
            "preço de mercado em Propostas abertas (job auto off)."
        ),
        "observacao_conclusao": (
            "Mail/MFA/IA no código; MERCADO_IA_JOB_LIMIT=0; roteiro TESTAR-AGORA atualizado (osb50-129+)."
        ),
    },
    {
        "codigo": "BLG-00049",
        "inicio_em": "2026-12-13 16:00",
        "fim_em": "2026-12-13 21:45",
        "tarefa": (
            "Prep go-live: textos de acesso (compras públicas / PNCP + URL), sizing Lightsail "
            "2 GB e nome/tags da instância; auditoria de prontidão (jobs/auth/ops)."
        ),
        "observacao_conclusao": (
            "Produto Fase 9 pronto para soft-launch; QSA/IA auto desligados no D0; checklist VM aberto."
        ),
    },
    # —— 14/12/2026 (nuvem · soft-launch + estabilização) ——
    {
        "codigo": "BLG-00050",
        "inicio_em": "2026-12-14 08:45",
        "fim_em": "2026-12-14 10:35",
        "tarefa": (
            "Nuvem: soft-launch trigger/50 no Lightsail (18.228.153.43) substituindo o 23; "
            "DNS Wix A, Caddy HTTPS/LE, app só em 127.0.0.1:8096."
        ),
        "observacao_conclusao": (
            "https://licitacoes.osbrasiluberlandia.org/ no ar (health ok, cert LE, firewall 22/80/443)."
        ),
    },
    {
        "codigo": "BLG-00051",
        "inicio_em": "2026-12-14 10:32",
        "fim_em": "2026-12-14 10:45",
        "tarefa": (
            "Nuvem: réplica do SQLite local → produção (parada controlada) e sync das chaves "
            "Fernet MFA/IA."
        ),
        "observacao_conclusao": (
            "Base espelhada (~2496 contratações); chaves alinhadas; app recreado healthy."
        ),
    },
    {
        "codigo": "BLG-00052",
        "inicio_em": "2026-12-14 10:37",
        "fim_em": "2026-12-14 11:25",
        "tarefa": (
            "Nuvem: estabilização pós-sync — senha admin bootstrap, CARTO_BASEMAP, atribuição "
            "do mapa, SMTP mail e MFA obrigatório para todos."
        ),
        "observacao_conclusao": (
            "Login admin ok; mapa Rede geográfica ok; e-mail operacional; AUTH_MFA_REQUIRED=true."
        ),
    },
    {
        "codigo": "BLG-00053",
        "inicio_em": "2026-12-14 11:03",
        "fim_em": "2026-12-14 11:20",
        "tarefa": (
            "Local + nuvem: Compras.gov com data de Publicação PNCP; Propostas abertas com "
            "Encerramento só data (assets osb50-131)."
        ),
        "observacao_conclusao": (
            "Colunas/ordenação ajustadas sem quebrar layout; refletido em ambos os ambientes."
        ),
    },
    {
        "codigo": "BLG-00054",
        "inicio_em": "2026-12-14 11:17",
        "fim_em": "2026-12-14 13:50",
        "tarefa": (
            "Nuvem: diagnóstico diogo.osbudi (enrollment MFA); listagem Lucas/Emy no 23 antigo; "
            "criação lucas.cardoso e emy.santos (padrão diogo) com AUTH_MAX_CONSULTA=8."
        ),
        "observacao_conclusao": (
            "Usuários consulta+analista_filial@68 criados; e-mails enviados; compose passa MAX."
        ),
    },
    {
        "codigo": "BLG-00055",
        "inicio_em": "2026-12-14 13:50",
        "fim_em": "2026-12-14 15:00",
        "tarefa": (
            "Nuvem: auditoria RO dos jobs (coleta #69, pós-coleta 34/34, QSA/IA LIMIT=0) e "
            "sync git local↔nuvem; alerta do disparador in-process após recreate."
        ),
        "observacao_conclusao": (
            "Cadeia noturna isolada ok; exe 69 com 429 pontuais; risco thread_scheduler pós-recreate registrado."
        ),
    },
    {
        "codigo": "BLG-00056",
        "inicio_em": "2026-12-14 15:40",
        "fim_em": "2026-12-14 15:55",
        "tarefa": (
            "Registro no Backlog das ações locais e de nuvem até 14/12/2026 (pós BLG-00041)."
        ),
        "observacao_conclusao": (
            "BLG-00042…00056 lançados e concluídos; seed idempotente aplicado em local e produção."
        ),
    },
]


def garantir_seed_backlog(db: Session) -> int:
    """Insere itens seed ausentes (idempotente por código). Retorna quantos criou."""
    criados = 0
    for item in _SEED_ITENS:
        existe = (
            db.query(BacklogItem.id)
            .filter(BacklogItem.codigo == item["codigo"])
            .first()
        )
        if existe:
            continue
        criar(
            db,
            codigo=item["codigo"],
            tarefa=item["tarefa"],
            inicio_em=item["inicio_em"],
            fim_em=item["fim_em"],
            observacao_conclusao=item["observacao_conclusao"],
        )
        criados += 1
    return criados

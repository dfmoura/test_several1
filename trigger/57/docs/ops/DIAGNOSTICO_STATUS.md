# Status do diagnóstico pré-Lightsail (57 × 43)

Fechamento canônico do canvas `diagnostico-pre-prod-lightsail`.  
**Código/ops locais OK** para handoff; DNS/TLS/swap/A1 real ficam na thread Lightsail.

| ID | Área | Status | Evidência |
|----|------|--------|-----------|
| P0-01 | Pacote AWS | **Feito** | `docker-compose.aws.yml` · `aws-ready-check` · `lightsail-setup-swap` · `.env.aws*.example` · `LIGHTSAIL_E_DEPLOY.md` |
| P0-02 | Seed/debug boot | **Feito** | `entrypoint.sh` fail-closed homolog/prod |
| P0-03 | Webhook Inter | **Feito** | secret obrigatório + `throttle:webhook-inter` + Feature |
| P0-04 | Checkout público | **Feito** | RateLimiters nomeados + `limit_req` nginx |
| P0-05 | Memória / swap | **Feito** | script swap + mem_limits + docs Σ |
| P0-06 | SEFAZ fora TX | **Feito** | `NfeSaidaService` |
| P0-07 | Reemissão / nNF | **Feito** | consulta antes de reemitir; timeout nginx 180s |
| P0-08 | DF-e NSU | **Feito** | avança NSU com falhas pontuais |
| P0-09 | Redis fila | **Feito** | `noeviction` + Origin anônimo skip |
| P0-10 | Venda×Bolepix | **Feito** | bloqueio update PENDENTE/PAGA + `cobranca_valor==total` no FAT |
| P0-11 | Workers PHP | **Feito** | `PHP_CLI_SERVER_WORKERS≥4` no AWS |
| P0-12 | Backup/APP_KEY | **Feito** | `backup`/`restore`/`restore-dry` · entrypoint não regenera key fora de local |
| P0-13 | Driver fake | **Feito** | entrypoint+aws-ready recusam fake em production; simular só local |
| P1-01 | Throttle SEFAZ | **Feito** | `throttle:sefaz-acao` |
| P1-02 | Consultas externas | **Feito** | cache CNPJ + `throttle:consulta-externa` |
| P1-03 | Hardening compose/nginx | **Feito** | logging rotativo AWS · headers · `php.prod.ini` · `limit_req` |
| P1-04 | A1 CNPJ idêntico | **Feito** | default stage-aware + aws-ready exige `true` |
| P1-05 | LEITURA × ações | **Feito** | upload/sync/emit com `.conferir`/`.escrever`; seed lab só `local` |
| P1-06 | APP_KEY dual | **Feito** | AWS injeta `.env.aws`; sync-app-key documentado; fail-closed sem key |
| P1-07/12 | trustProxies | **Feito** | faixas privadas + X-Forwarded-Host sanitizado |
| P1-08 | Códigos corrida | **Feito** | `CodigoSequencia` + seed do MAX existente |
| P1-09 | Índices/paginação | **Feito** | migration índices + `meta` API + UI `per_page=100` |
| P1-10 | Idempotency Inter | **Feito** | chave estável por venda |
| P1-11 | Cooldown 656 | **Feito** | central em sync/buscar-xml/consChNFe |
| P2-01 | Correlation/backup | **Feito** | middleware + restore |
| P2-02 | Feature guards | **Feito** | `ApiGuardsP2Test` + `DeployGuardsDiagnosticoTest` |
| P2-03 | Docs deploy | **Feito** | `05` §10 + LIGHTSAIL + GO_NO_GO |
| P2-04 | Painel fan-out | **Feito** | `/painel/resumo` + SPA rebuild |
| P2-05 | Liberar sessão UI | **Feito** | `GET /usuarios/sessoes` + painel em Segurança |
| P3-01 | Lab residual | **Feito** | examples AWS com `TROCAR_*`; fake só local |

## Como validar agora (lab)

```bash
make preflight
make web-build   # após mudanças de UI
```

## Fora deste escopo (thread Lightsail)

- Criar `.env.aws` com `APP_KEY` preservada  
- `make aws-check` / swap / firewall / TLS  
- Ensaio A1+SEFAZ+Inter reais no host  

Ver: [`GO_NO_GO_LIGHTSAIL.md`](GO_NO_GO_LIGHTSAIL.md)

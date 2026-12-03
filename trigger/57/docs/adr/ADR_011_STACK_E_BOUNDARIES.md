# ADR-011 — Stack, boundaries e otimização

**Status:** Aceito  
**Data:** 2026-11-13

---

## Contexto

Precisamos da engenharia mais otimizada possível **com segurança**, dockerizada, lite. Há tentação de greenfield em outra linguagem; o domínio fiscal BR puxa na direção oposta.

## Decisão de stack

| Camada | Escolha |
|--------|---------|
| API | **Laravel 13** / PHP **8.4.27** (pin da imagem; Composer bloqueou 11.x por advisories) |
| SPA | React + TypeScript + Vite |
| DB | MySQL 8 |
| Cache/fila | Redis 7 (phpredis) |
| Proxy | Nginx 1.27 alpine |
| Runtime | Docker Compose (api, worker, scheduler, web/nginx, mysql, redis) |
| Fiscal XML/A1 | OpenSSL 3 + provider **legacy** (`docker/php/openssl.cnf`) |

### Emenda 2026-11-13 — BL-002

Portas locais isoladas do `../43`: web **8057**, api **8050**, mysql **33057**, redis host **63057**. Project name Compose: `literp57`.

## Boundaries

Ver [`../02_ARQUITETURA.md`](../02_ARQUITETURA.md). Resumo: um escritor por ledger; adapters para CNPJ API e SEFAZ; domínio livre de HTTP de provedor.

## Otimizações obrigatórias

1. Single-tenant → queries sem filtro multi-EMP (mais simples e rápidas).
2. Índices listados no modelo de dados.
3. DF-e e emissão pesada só em fila.
4. Paginação default em listagens.
5. Eager load em conferência XML.
6. Limite de tamanho de upload XML.
7. Healthchecks e resource limits no Compose.

## O que não fazer “para otimizar”

- Microserviços no MVP.
- CQRS completo sem dor.
- Event sourcing.
- Multi-region antes do product-market fit.

## Aceite

- [ ] Compose sobe com health verde
- [ ] Domínio não importa client HTTP do provedor CNPJ/SEFAZ diretamente nos Services de negócio

# Arquitetura — LITERP

**Status:** Aceito  
**ADR-mãe:** [`adr/ADR_011_STACK_E_BOUNDARIES.md`](adr/ADR_011_STACK_E_BOUNDARIES.md)

---

## 1. Forma do sistema

Monólito modular **single-tenant**, API + SPA, tudo em Docker Compose.

```
┌─────────────────────────────────────────────────────────┐
│  Nginx (TLS / reverse proxy)                            │
├──────────────────┬──────────────────────────────────────┤
│  SPA (React/TS)  │  API (Laravel 13 / PHP 8.4.27)        │
│  UX operacional  │  Domínio + fiscal + jobs              │
├──────────────────┴──────────────────────────────────────┤
│  MySQL 8          Redis (fila/cache)     Worker/queue   │
└─────────────────────────────────────────────────────────┘
         │                         │
         ▼                         ▼
   API CNPJ free            SEFAZ / AN (DF-e, emissão)
   (consulta)               via A1 do cofre
```

## 2. Por que esta stack (decisão)

| Opção | Avaliação | Decisão |
|-------|-----------|---------|
| Laravel + React + MySQL + Redis | Ecossistema fiscal BR maduro (OpenSSL PKCS#12, XML NFe); padrões validados em `../43`; time já alinhado | **Canônica** |
| NestJS / Go greenfield | Boa performance; libs fiscais BR menos maduras; reescrever todo o know-how A1/DF-e | Rejeitada no MVP |
| ERP low-code | Rápido na demo; frágil em fiscal e segurança do A1 | Rejeitada |

**Lite** = menos módulos e menos entidades — **não** = reinventar a pilha fiscal.

## 3. Módulos (bounded contexts)

| Módulo | Responsabilidade | Escritor único |
|--------|------------------|----------------|
| **Empresa** | Singleton fiscal + parâmetros | `EmpresaService` |
| **Identidade / Auth** | USR, sessão, RBAC | `Auth` |
| **Cofre A1** | Upload, cifra, materialização temp | `CertificadoA1Service` |
| **Parceiros** | FORNECEDOR / CLIENTE fiscal | `ParceiroService` |
| **Produtos** | SKU, NCM, unidade, estoqueável | `ProdutoService` |
| **Fiscal entrada** | Caixa DF-e, upload XML, espelho | `DfeCaixaService` / `XmlEntradaService` |
| **Estoque** | MOV, saldos, custo médio | `EstoqueMovimentoService` |
| **Vendas** | VEN a partir do saldo | `VendaService` |
| **Faturamento** | FAT + TIT/COB | `FaturamentoService` |
| **Fiscal saída** | DFS NF-e (homolog/prod) | `EmissaoNfeService` |
| **Financeiro** | TIT, COB, BX | `TituloService` |

## 4. Regras de fronteira

1. **Estoque** só muda via `EstoqueMovimentoService` (MOV).
2. **Financeiro** só muda via TIT/BX — FAT dispara TIT; não edita saldo “na mão”.
3. **Fiscal saída** não inventa número/chave; grava resposta SEFAZ.
4. **Entrada XML** nunca chama estoque sem conferência humana.
5. **A1** nunca sai do cofre em plaintext na API/UI/logs.
6. Integrações externas (CNPJ API, SEFAZ) atrás de **adapters** — domínio não conhece HTTP do provedor.

## 5. Performance (obrigações)

- DF-e: sync assíncrono; UI lê só banco local.
- Listagens: paginação + índices por chave/CNPJ/SKU.
- Upload XML: parse em memória limitada; rejeitar XML > teto configurável.
- Jobs com backoff em rate limit SEFAZ.
- Sem N+1 em telas de conferência (eager load explícito).

## 6. Observabilidade mínima

- Healthchecks Compose (`/health` API, MySQL, Redis).
- Audit log de atos sensíveis (A1 upload/delete, conferência, faturar, emitir).
- Correlation id por request.
- Sem PII/fiscal sensível em log (XML completo e senha A1 proibidos).

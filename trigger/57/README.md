# LITERP — ERP lite para compra e revenda

**LITERP** é um ERP **lite, single-tenant e dockerizado** para empresas que **compram e revendem** mercadoria: cadastro fiscal da empresa, certificado A1, entrada de NF-e/NFS-e, fornecedor e produto a partir do XML, estoque, cliente fiscal, venda e faturamento.

> Especificação em `docs/` + **bootstrap Docker (BL-002)** em `apps/` e `docker/`. Domínio fiscal ainda não implementado (próximo: BL-003). Referência de padrões: `../43` (somente leitura — **não alterar**).

## Princípio do produto

| Inclui (MVP canônico) | Fora de escopo (proposital) |
|-----------------------|-----------------------------|
| 1 empresa por instalação (1 CNPJ) | Multi-empresa / SaaS multi-conta |
| CNPJ → API free → ficha fiscal | Produção, OP, BOM, orçamento gráfico |
| Cofre certificado A1 | Hub Focus como dono do domínio |
| Caixa DF-e + upload XML NF-e/NFS-e | NEC/COT, industrialização, comodato |
| Fornecedor e produto a partir do XML | Contabilidade completa / SPED escrituração |
| Entrada → estoque (itens que vão a estoque) | WMS avançado, multi-depósito complexo |
| Cliente no padrão fiscal de saída | Marketplace, e-commerce nativo |
| Venda a partir do estoque → faturamento + NF-e | Comissão, roteirização, CRM |

## Documentação (índice)

| Doc | Papel |
|-----|--------|
| [`docs/00_VISAO_PRODUTO.md`](docs/00_VISAO_PRODUTO.md) | Visão, persona, valor, anti-escopo |
| [`docs/01_GLOSSARIO.md`](docs/01_GLOSSARIO.md) | Vocabulário travado |
| [`docs/02_ARQUITETURA.md`](docs/02_ARQUITETURA.md) | Stack, boundaries, módulos |
| [`docs/03_MODELO_INSTALACAO.md`](docs/03_MODELO_INSTALACAO.md) | 1 instalação = 1 empresa |
| [`docs/04_SEGURANCA.md`](docs/04_SEGURANCA.md) | A1, secrets, RBAC, SoD |
| [`docs/05_DOCKER_E_DEPLOY.md`](docs/05_DOCKER_E_DEPLOY.md) | Compose, stages, hardening |
| [`docs/06_MODELO_DADOS.md`](docs/06_MODELO_DADOS.md) | Entidades e prefixos |
| [`docs/07_MAPA_FLUXOS.md`](docs/07_MAPA_FLUXOS.md) | Fluxos ponta a ponta |
| [`docs/08_UX_JORNADAS.md`](docs/08_UX_JORNADAS.md) | Jornadas e telas |
| [`docs/09_API_SUPERFICIE.md`](docs/09_API_SUPERFICIE.md) | Superfície HTTP canônica |
| [`docs/10_BACKLOG.md`](docs/10_BACKLOG.md) | Fila BL-xxx (só docs por enquanto) |
| [`docs/adr/`](docs/adr/) | Decisões arquiteturais |
| [`docs/dominio/`](docs/dominio/) | Normas de domínio por módulo |
| [`docs/mapas/`](docs/mapas/) | Mapas de faturamento e entrada |
| [`docs/ux/`](docs/ux/) | Princípios UX |
| [`docs/ops/`](docs/ops/) | Operação e aceite |

## Decisões já fechadas (não reabrir sem ADR)

1. **Uma empresa por sistema** — instalação = 1 CNPJ; sem `empresa_id` multiplo.
2. **XML assiste; humano confirma** — upload/caixa nunca lança estoque sozinho.
3. **MOV é a única forma de alterar saldo** — nunca editar saldo direto.
4. **FAT ≠ NF** — faturamento comercial/financeiro separado da autorização SEFAZ.
5. **A1 no cofre cifrado** — sem download do PFX; sem plaintext.
6. **Tudo dockerizado** — api, web, db, redis, worker; zero dependência “na máquina do operador” para rodar o produto.
7. **Stack canônica** — API Laravel (PHP 8.3) · SPA React · MySQL 8 · Redis · Nginx — alinhada ao ecossistema fiscal BR e aos padrões validados em `../43`, **sem copiar código**.

## Subir e testar agora

```bash
cp -n .env.example .env
make up
make health
```

| | |
|--|--|
| App | **http://localhost:8057** |
| Login | `admin@literp.local` |
| Senha | `Admin@Literp57` |
| Roteiro | [`docs/ops/ROTEIRO_TESTE_LOCAL.md`](docs/ops/ROTEIRO_TESTE_LOCAL.md) |

Use **localhost** (não misturar com `127.0.0.1` na mesma sessão).  
Fluxo: login → Empresa → A1 → Entradas (XML) → **Confirmar** → **Estoque**.  


## Como usar esta pasta

| Intenção | Ação |
|----------|------|
| Só especificar / evoluir norma | Editar MDs; registrar BL no backlog |
| Implementar | Uma BL por vez (`Execute somente a BL-XXX`) |
| Olhar o exemplo 43 | **Somente leitura** — nunca escrever em `../43` |

## Fluxo feliz (resumo)

```
CNPJ → cadastro empresa (API free + dados fiscais)
  → upload A1 (cofre)
  → carregar NF-e/NFS-e (DF-e via A1 ou upload XML)
  → confirmar fornecedor + produtos (padrão fiscal)
  → gerar entrada de estoque (itens estoqueáveis)
  → cadastrar cliente fiscal
  → venda a partir do saldo
  → faturamento + emissão NF-e de saída
```

Detalhe: [`docs/07_MAPA_FLUXOS.md`](docs/07_MAPA_FLUXOS.md).

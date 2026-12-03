# Modelo de instalação — LITERP

**Status:** Aceito  
**ADR:** [`adr/ADR_001_EMPRESA_UNICA_CNPJ.md`](adr/ADR_001_EMPRESA_UNICA_CNPJ.md)

---

## Frase canônica

> **Uma instalação LITERP = um CNPJ = um livro operacional.** Outra empresa = outra stack / outro volume Docker / outro banco.

## Camadas (não misturar)

| Camada | Pergunta | Exemplo |
|--------|----------|---------|
| **Produto** | Qual sistema? | LITERP |
| **Licenciado** | Quem tem o contrato/uso? | Empresa revendedora X |
| **Instalação** | Onde roda? | 1 Compose / 1 VM |
| **Empresa** | Qual CNPJ? | O **único** desta instalação |
| **Stage** | Lab ou real? | `local` / `homolog` / `production` |

```
LITERP (produto)
 └── Licenciado (contrato)
      └── 1 instalação Docker
           └── 1 Empresa (CNPJ)
                ├── usuários
                ├── PAR / SKU / estoque
                └── VEN / FAT / DFS
```

## Por que single-tenant (decisão)

| Multi-EMP (estilo 43) | Single-tenant LITERP |
|-----------------------|----------------------|
| Isolamento por `empresa_id` | Sem coluna multi-EMP |
| Ideal SaaS TRIGGER | Ideal “ERP da minha empresa” |
| Complexidade de vínculo usuário↔EMP | Admin da instalação = da empresa |
| A1 por EMP | **Um** A1 no cofre |

Para revenda lite, multi-EMP adiciona custo sem benefício. Se no futuro houver grupo econômico: **nova instalação**, não segunda EMP no mesmo banco.

## Ambientes

| Stage | Dados | A1 / SEFAZ |
|-------|-------|------------|
| `local` | Seed / lab | Upload XML; emissão stub |
| `homolog` | Teste | A1 homolog + SEFAZ homolog |
| `production` | Reais | A1 produção + SEFAZ produção |

Virada homolog → prod = **mesmo artefato**; só `.env` + DNS/TLS + volumes.

## Proibido

1. Cadastrar segundo CNPJ “só para teste” na mesma instalação de produção.
2. Tratar stage como “outra empresa”.
3. Compartilhar volume do cofre A1 entre instalações.

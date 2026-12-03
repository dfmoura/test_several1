# ADR-012 — RBAC e segregação de funções (SoD)

**Status:** Aceito  
**Data:** 2026-11-13

---

## Contexto

Mesmo lite, atos fiscais e financeiros exigem permissões claras e trilha de auditoria.

## Decisão

### Permissões (catálogo mínimo)

| Permissão | Uso |
|-----------|-----|
| `empresa.gerir` | Ficha + parâmetros |
| `a1.gerir` | Upload/delete A1 |
| `parceiros.ler` / `parceiros.escrever` | PAR |
| `produtos.ler` / `produtos.escrever` | SKU |
| `entradas.ler` / `entradas.conferir` | Caixa/XML/confirmação |
| `estoque.ler` | Saldos/MOV |
| `vendas.ler` / `vendas.escrever` | VEN |
| `faturamento.escrever` | FAT / emitir |
| `financeiro.ler` / `financeiro.escrever` | TIT/BX |
| `usuarios.gerir` | Admin |
| `auditoria.ler` | Audit |

### Papéis seed

`ADMIN` · `COMPRAS` · `COMERCIAL` · `FINANCEIRO` · `FATURAMENTO` · `LEITURA`

### SoD

| Par proibido (mesmo usuário, mesma instalação) | Motivo |
|------------------------------------------------|--------|
| `entradas.conferir` + `financeiro.escrever` (baixa pagar) | Quem lança compra não quita sozinho |
| `a1.gerir` + usuários operacionais sem admin | A1 só admin |
| Lab | SoD pode ser relaxado com flag `SOD_ENFORCE=false` |

## Auditoria

Registrar: login falho, A1, confirmar entrada, faturar, emitir, estornar, baixar título, mudanças de CRT/IE/CNPJ.

## Proibido

1. Endpoint sensível só com “estar logado”.
2. Bypass SoD em production.
3. Logs com payload de senha/PFX.

## Aceite

- [x] Matriz papel×permissão documentada no seed (`RbacCatalog` + `RbacSeeder`)
- [x] Tentativa SoD → 403 (`SOD_TEST` lab; ADMIN bypass)
- [x] Eventos críticos em `auditoria_eventos`

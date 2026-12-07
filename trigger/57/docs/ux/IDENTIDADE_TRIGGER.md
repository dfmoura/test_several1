# Identidade TRIGGER × LITERP × empresa — padrão canônico

Norma de produto para o **LITERP** (instalação `trigger/57`). Espelha `trigger/43` e o modelo ecossistema × nó de `trigger/12`.

**Princípio:** a TRIGGER é **identificada de forma permanente e discreta** — nunca como herói do ambiente do cliente, nunca apagada.

---

## 1. Camadas (não misturar)

| Camada | Quem | Onde | Papel |
|--------|------|------|--------|
| Fornecedor / IP | TRIGGER Data Intelligence | Login, rodapé do shell, checkout, DANFE texto, favicon, `<title>` | Sempre presente, nunca dominante |
| Produto | LITERP | Wordmark login/sidebar, títulos | Herói operacional |
| Empresa | EMP cadastrada | Cadastro / contexto fiscal | Nunca marca do app |

Teste do herói: *se remover a atribuição TRIGGER, o viewport ainda é claramente LITERP.*

---

## 2. Fórmulas

| Superfície | Fórmula |
|------------|---------|
| Sidebar / login (byline) | `por Trigger Data Intelligence` |
| Login + shell (bloco) | **Desenvolvido por** + **TRIGGER Data Intelligence** + mark |
| Checkout público | mesmo bloco interativo sob o painel |
| DANFE | texto `LITERP · Powered by TRIGGER` |
| Favicon / aba | marca TRIGGER |
| `<title>` | `LITERP · TRIGGER` |

Proibido: Trigger como herói do cliente · inventar rótulos · CNPJ/razão social na UI · recolorir a mark · hardcode fora de `lib/brand.ts`.

---

## 3. Fonte única

- Front: `apps/web/src/lib/brand.ts` + `TriggerAttribution` / `BrandBar`
- Assets: `branding/trigger/` (fonte) · `apps/web/public/branding/trigger/` (servido)

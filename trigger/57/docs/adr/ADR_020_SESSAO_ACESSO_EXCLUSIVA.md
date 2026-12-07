# ADR-020 — Sessão de acesso exclusiva (única, teto, idle)

**Status:** Aceito  
**Data:** 2026-12-07  
**Relacionados:** [`ADR_019_MFA_TOTP_AUTHENTICATOR.md`](ADR_019_MFA_TOTP_AUTHENTICATOR.md) · [`../04_SEGURANCA.md`](../04_SEGURANCA.md) · referência [`../../../43/docs/ADR_SESSAO_ACESSO.md`](../../../43/docs/ADR_SESSAO_ACESSO.md)

---

## Contexto

O LITERP autentica por **cookie Sanctum SPA** (CSRF + Redis session), com MFA TOTP opt-in (ADR-019). O mesmo usuário podia manter várias sessões simultâneas. Precisávamos: (1) uma sessão viva por usuário; (2) teto de usuários distintos conectados; (3) idle por inatividade — sem migrar o modelo de auth nem estragar dados/MFA.

## Opções

| Opção | Prós | Contras | Decisão |
|-------|------|---------|---------|
| A. Migrar para Bearer PAT como no 43 | Cópia direta do serviço | Quebra CSRF/cookie, MFA pending em sessão, risco alto | Rejeitada |
| B. Claim em `users` (`sessao_id` + `sessao_visto_em`) sobre cookie | Mantém Sanctum SPA + MFA; dados preservados; queryable; idle sem cron | Duas noções (cookie + claim) precisam ficar alinhadas | **Escolhida** |
| C. Só `Auth::logoutOtherDevices` silencioso | Nativo Laravel | Sem 409/confirmação; UX pior; sem teto de assentos | Rejeitada |

## Decisão

1. **Manter** cookie Sanctum SPA + MFA (ADR-019).
2. **Claim** nullable em `users`: `sessao_id` (ID da sessão Laravel) + `sessao_visto_em` (idle/assento). Migração aditiva — não apaga dados.
3. **Uma sessão viva por usuário.** 2º login → **409** `SESSAO_OCUPADA`. Senha (+ MFA se ativo) + `encerrar_sessao_anterior=true` derruba a anterior.
4. **Teto** = `AUTH_MAX_USUARIOS_SIMULTANEOS` (padrão **1**). Próximo usuário distinto → **409** `SESSOES_LIMITE` (sem takeover).
5. **Idle** = `AUTH_IDLE_MINUTES` (padrão **30**), autoritativo no claim. Middleware `sessao` valida a cada request autenticada; `POST /auth/ping` renova presença.
6. **Presence SPA:** ping só com atividade recente na aba visível; banner «Manter sessão».
7. **`remember: false`** no login — alinhado ao idle (não ressuscita cookie órfão).
8. Admin: `POST /usuarios/{id}/liberar-sessao` (`usuarios.gerir`) — API pronta; UI de Usuários fica para quando o módulo existir.
9. Motor único: `SessaoAcessoService` + `SessaoAcessoException` + códigos estáveis.

```
Login (senha ok [, MFA ok])
  ├── claim vivo deste usuário e sessão ≠ atual?  → 409 SESSAO_OCUPADA  |  takeover → sobrescreve claim
  └── senão, assentos vivos ≥ teto? → 409 SESSOES_LIMITE
       senão Auth::login + regenerate + grava claim
```

## Fora de escopo

- Migrar para Bearer PAT
- Tela completa de Usuários (só endpoint de liberar)
- SSO / “lembrar-me”
- Limite de contas cadastradas (só simultâneas)

## Consequências

- `SESSION_LIFETIME` deve ser ≥ idle (recomendado igual a `AUTH_IDLE_MINUTES`).
- UI login: CTA **Encerrar sessão anterior e entrar**; hint de política; 401 global volta ao login com mensagem.
- Testes: `SessaoAcessoTest`.
- MFA: flag `encerrar_sessao_anterior` sobrevive no pending; 409 após TOTP não descarta o desafio.

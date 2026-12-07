# ADR-019 — MFA TOTP (Google Authenticator e compatíveis)

**Status:** Aceito  
**Data:** 2026-12-07  
**Relacionados:** [`../04_SEGURANCA.md`](../04_SEGURANCA.md) · [`ADR_012_RBAC_SOD.md`](ADR_012_RBAC_SOD.md) · [`ADR_011_STACK_E_BOUNDARIES.md`](ADR_011_STACK_E_BOUNDARIES.md)

---

## Contexto

Login atual: e-mail + senha + sessão Sanctum SPA (CSRF). Atos fiscais/A1 elevam o risco de conta comprometida. Pedido: autenticação via app **Authenticator** (TOTP), de graça, sem estragar dados nem o login legado.

## Opções

| Opção | Prós | Contras | Decisão |
|-------|------|---------|---------|
| A. MFA TOTP (RFC 6238) opt-in | Grátis; padrão; apps Google/Authy/1Password; Sanctum intacto | UX +1 passo no login | **Escolhida** |
| B. Login OAuth Google | SSO familiar | Identidade externa; Cloud project; foge do modelo USR/RBAC single-tenant | Rejeitada no MVP |
| C. SMS/e-mail OTP pago | Familiar | Custo; phishing; frágil | Rejeitada |
| D. MFA obrigatório já no dia 1 | Máxima segurança | Lockout de lab/seed sem onboarding | Rejeitada (fase 1 opt-in) |

## Decisão

1. **1º fator** permanece e-mail + senha (hash existente).
2. **2º fator** TOTP opcional por usuário (`mfa_enabled_at`).
3. Sem MFA ativo → comportamento **idêntico** ao atual (dados e sessões preservados).
4. Com MFA ativo → senha válida **não** abre sessão; challenge em sessão curta → código TOTP ou recovery code → então `Auth::login` + regenerate.
5. Segredo TOTP cifrado com `Crypt` (APP_KEY), nunca em log/audit payload.
6. Enrollment: QR (`otpauth://`) + segredo manual + confirmação com 1º código + **códigos de recuperação** (hash one-shot).
7. Desativar: senha + código TOTP atuais.
8. Rate limit em login e challenge MFA.
9. Sem pacote pago; TOTP em serviço de domínio (sem Socialite).

## Proibido

1. Enviar segredo TOTP a API externa de QR.
2. Logar secret / recovery em claro.
3. Autenticar sessão completa antes do 2º fator quando MFA está ativo.
4. OAuth Google como substituto da senha neste ADR.

## Aceite

- [x] Usuário sem MFA: login legado intacto
- [x] Usuário com MFA: exige código após senha
- [x] Setup em `/conta/seguranca` com QR + recovery
- [x] Migration aditiva (nullable) — sem wipe de users
- [x] Auditoria: `auth.mfa_*` sem secrets

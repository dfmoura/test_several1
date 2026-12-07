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

---

## Emenda 2026-12-07 — Fase 2: MFA obrigatório por ambiente (BL-044)

**Status:** Aceito  
**Motivo:** Em produção, senha sozinha não basta; o primeiro login sem Authenticator deve forçar enrollment **antes** da sessão Sanctum plena. Lab/seed permanecem opt-in.

### Decisão

1. Flag `AUTH_MFA_REQUIRED` / `literp.auth.mfa_required`.
2. Default: `false` em local/homolog; **`true` em `ERP_STAGE=production`** (fail-closed; sobrescrevível).
3. Login (senha ok):
   - MFA ativo → pending **challenge** (já existia) → TOTP/recovery → `completeLogin`
   - MFA off + flag on → pending **enroll** (TTL 15 min) → `POST /auth/mfa/enroll/setup|confirm` → ativa MFA + `completeLogin` + recovery one-shot
   - MFA off + flag off → login legado (fase 1 intacta)
4. **Proibido** abrir `Auth::login` / claim ADR-020 antes do challenge ou do confirm de enrollment.
5. Com flag on: `POST /auth/mfa/disable` recusado; UI Segurança omite desativar.
6. Sem migration nova — colunas MFA existentes bastam; dados atuais preservados.

### Aceite (fase 2)

- [x] Lab com `AUTH_MFA_REQUIRED=false`: comportamento BL-039 inalterado
- [x] Flag on + usuário sem MFA: enrollment no login; sem Sanctum pleno até confirmar
- [x] Flag on + usuário com MFA: fluxo challenge normal
- [x] Produção example com `AUTH_MFA_REQUIRED=true`

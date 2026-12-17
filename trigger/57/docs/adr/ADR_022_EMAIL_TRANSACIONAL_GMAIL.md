# ADR-022 — E-mail transacional da instalação (Gmail)

**Status:** Aceito  
**Data:** 2026-12-17  
**Norma:** [`ADR_011_STACK_E_BOUNDARIES.md`](ADR_011_STACK_E_BOUNDARIES.md) · referência `../43/docs/ADR_ORC_EMAIL_PROPOSTA.md`  
**Escopo:** motor de e-mail da instalação (local + nuvem), identidade From/Reply-To, diagnóstico ops.  
**Fora desta ADR:** disparos de negócio (DANFE/XML, checkout, licença) — cada um exige BL própria; SMTP self-service por EMP na UI; Resend/SES (pode supersedir o motor depois).

---

## Contexto

O LITERP já tem Laravel Mail (`config/mail.php`), worker Redis e campo `empresas.email`, mas o lab usa `MAIL_MAILER=log` e Compose **não** injetava `MAIL_*`. O projeto 43 já opera Gmail SMTP com padrão estável: motor na instalação, Reply-To comercial na EMP, fail-soft nos atos de domínio.

Pedido: Gmail, fácil trocar remetente, local e nuvem, sem gambiarra e sem estragar a plataforma.

## Decisão

| Escolha | Motivo |
|---------|--------|
| **Motor = `MAIL_*` da instalação** | Ops única; deliverability centralizada; espelho do 43 |
| **Provedor canônico MVP = Gmail SMTP** | `smtp.gmail.com:587` + App Password (2FA); sem novo vendor |
| **From = `MAIL_FROM_ADDRESS` / `MAIL_FROM_NAME`** | Remetente autenticado; deve ser a conta Gmail ou alias “Enviar como” |
| **Reply-To = `empresas.email`** | Admin troca identidade comercial na UI Empresa sem mexer em SMTP |
| **Destino = só cadastro** | `parceiros.email` / `email_xml` / conta — sem endereço avulso |
| **Fail-soft nos atos de negócio** | Falha SMTP **não** desfaz NF/venda/checkout/licença |
| **Sem SMTP na UI (MVP)** | Segredo fica em `.env` / `.env.aws`; cofre UI exigiria ADR nova |
| **Diagnóstico no `/health` sem afetar liveness** | Bloco `mail` informativo; `status` ok/degraded continua só api/db/redis |
| **Lab default = `log`** | Zero regressão; Gmail só quando ops preencher |

### Três identidades (não misturar)

```
Motor SMTP (MAIL_USER/PASS)  → autentica no Gmail
From (MAIL_FROM_*)           → envelope técnico / deliverability
Reply-To (empresas.email)    → “de quem é” para o cliente responder
```

Trocar “remetente” no dia a dia = editar e-mail da Empresa (Reply-To).  
Trocar a caixa Gmail = App Password novo + `MAIL_USERNAME` / `MAIL_PASSWORD` / `MAIL_FROM_*` + restart `api`/`worker`.

### Local vs nuvem

| Ambiente | Arquivo | Default esperado |
|----------|---------|------------------|
| Lab notebook | `.env` / `apps/api/.env` | `MAIL_MAILER=log` |
| Homolog/prod Lightsail | `.env.aws` | `MAIL_MAILER=smtp` + Gmail quando for enviar de verdade |
| CI / PHPUnit | `phpunit.xml` | `MAIL_MAILER=array` (já existente) |

Compose injeta `MAIL_*` no `api` (âncora `&api_env` → `worker` / `scheduler`). Entrypoint espelha no `.env` do container quando a variável de processo existir.

### Forma de código (quando houver BL de caso de uso)

1. `app/Mail/*Mailable` — Envelope (assunto + Reply-To) + Content (HTML + text)
2. `app/Services/…/*EmailService` — `tentarEnviar(): {enviado, destino, motivo}`
3. Motivos tipados: `desligado` · `sem_email_cadastro` · `falha_envio` · (futuro) `smtp_nao_pronto`
4. Controller **não** chama `Mail::` direto
5. Flag por caso em `config/literp.php` (ex.: `LITERP_*_EMAIL_AUTO`)

## Consequências

- Fundação (BL-046) **não** dispara e-mail sozinha — só motor + diagnóstico.
- Produção com Gmail exige 2FA + App Password; senha da conta Google **proibida**.
- From fora da conta/alias Gmail → rejeição SMTP ou spam — ops configura alias no Gmail se quiser domínio próprio.
- Evolução futura (SES/Resend): trocar `MAIL_MAILER`/transport; domínio e Reply-To permanecem.

## Emenda 2026-12-17 — Remetente da instalação (RFC)

| Campo | Valor |
|-------|--------|
| From / `MAIL_FROM_ADDRESS` | `robertofcarvalho1980@gmail.com` |
| `MAIL_USERNAME` (Gmail) | mesma conta |
| `MAIL_FROM_NAME` | `RFC Rotulos e Adesivos` (sem `&` no env — dotenv/entrypoint) |
| Reply-To | `empresas.email` (já alinhado a esta conta no cadastro) |

SMTP real só com **App Password** Gmail no `.env` / `.env.aws` — senha da conta Google proibida. Lab permanece `MAIL_MAILER=log` até o segredo existir (`smtp_pronto=false`).

## Aceite (fundação)

- [x] ADR aceita + BL-046
- [x] `MAIL_*` no Compose + exemplos local/AWS
- [x] `/api/v1/health` → `mail` sem segredo; liveness intacta
- [x] PHPUnit cobre estrutura do bloco `mail`
- [x] Remetente From = `robertofcarvalho1980@gmail.com` (esta instalação)
- [ ] Primeiro disparo de negócio = BL seguinte (fora deste ADR escopo runtime)

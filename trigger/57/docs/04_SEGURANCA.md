# Segurança — LITERP

**Status:** Aceito  
**Relacionados:** [`adr/ADR_002_CERTIFICADO_A1.md`](adr/ADR_002_CERTIFICADO_A1.md) · [`adr/ADR_012_RBAC_SOD.md`](adr/ADR_012_RBAC_SOD.md)

---

## 1. Princípios

1. **Least privilege** — permissão mínima por papel.
2. **Defense in depth** — TLS, cifra em repouso (A1), RBAC, SoD, audit.
3. **Fail closed** — sem A1 apto não emite / não sync DF-e em homolog/prod.
4. **Sem segredo em log** — senha A1, PFX, tokens, XML completo.
5. **Containers** — usuário non-root, read-only onde possível, secrets via env/file.

## 2. Certificado A1

| Regra | Detalhe |
|-------|---------|
| Upload | `.pfx`/`.p12` + senha; valida OpenSSL; rejeita vencido / senha errada |
| Armazenamento | Cifrado (APP_KEY / KMS); **não** path compartilhado legível |
| API | Só metadados (CN, validade, fingerprint, status) |
| Download | **Proibido** |
| Uso | Materializa temp 0600 em memória/disco efêmero; `liberar()` no `finally` |
| CNPJ | Em produção: CNPJ do cert **=** CNPJ da empresa (bloqueia divergência) |
| OpenSSL 3 | Provider **legacy** para A1 ICP-Brasil (3DES/RC2) |

## 3. Secrets e configuração

- `.env` fora do Git; exemplos em `.env.example`.
- `APP_KEY`, DB, Redis, tokens de API CNPJ — só env/secrets Docker.
- Integrações (SuperFrete / Inter): cofre cifrado opcional (BL-043) com fallback `.env`; API só metadados; write-only.
- E-mail instalação (ADR-022): `MAIL_PASSWORD` só em `.env` / `.env.aws` (Gmail **App Password**); nunca na UI; `/health.mail` sem segredo; From autenticado ≠ Reply-To comercial (`empresas.email`).
- Volumes nomeados para MySQL e storage privado; backup criptografado em produção.

## 4. Autenticação e sessão

- Login com senha forte (hash Argon2id/bcrypt).
- **MFA TOTP** (Google Authenticator e compatíveis) — ADR-019: opt-in no lab; **obrigatório** quando `AUTH_MFA_REQUIRED=true` (default em `ERP_STAGE=production`).
- Sem MFA + flag off: login legado idêntico.
- Sem MFA + flag on: senha válida só abre pending de **enrollment** (QR + confirm); sessão completa só após ativar.
- Com MFA ativo: senha válida só abre challenge; sessão completa após TOTP ou recovery (one-shot).
- Segredo TOTP cifrado (`Crypt` / APP_KEY); recovery codes só em hash; nunca em log.
- Sessão com timeout ocioso configurável; regeneração de session id.
- Rate limit em `/auth/login`, `/auth/mfa/*` e endpoints de A1/DF-e.
- CSRF na SPA (cookie Sanctum / double-submit conforme implementação).
- **Licença da instalação** (ADR-021): com `AUTH_LICENCA_ENFORCE` — aviso antes do vencimento; bloqueio (402 + tela Pix) se vencida. Papel `PLATAFORMA` (dono) não herda no `ADMIN`.

## 5. RBAC e SoD (resumo)

| Papel típico | Pode | Não pode |
|--------------|------|----------|
| Admin | Empresa, A1, usuários, parâmetros, backlog (consulta) | — |
| Compras | Caixa/XML, conferência entrada | Baixar títulos a pagar (SoD) |
| Estoque | Conferir MOV entrada/saída | Emitir NF / alterar A1 |
| Comercial | Cliente, venda | Lançar entrada de compra |
| Financeiro | TIT/COB/BX | Conferir estoque de compra (SoD opcional reforçado) |
| Faturamento | FAT + emitir NF | Upload A1 |

SoD mínimo: quem **confirma entrada de compra** ≠ quem **baixa título a pagar** no mesmo ato (padrão profissional; configurável em lab).

## 6. Dados fiscais e LGPD

- XML e documentos em storage **privado**.
- Retenção configurável; purge operacional documentado.
- Exportação para contador = ato auditado.
- Minimizar dados pessoais além do necessário ao fiscal/comercial.

## 7. Rede e Docker

- Só Nginx expõe portas; MySQL/Redis só rede interna Compose.
- TLS terminado no proxy (ou edge).
- Headers de segurança (HSTS em prod, CSP baseline, `X-Content-Type-Options`).
- Imagens pinadas por digest quando possível; rebuild reprodutível.

## 8. Proibido

1. Commitar `.env`, PFX, dumps com A1.
2. Endpoint GET do binário do certificado.
3. Rodar API como root no container.
4. Desligar validação CNPJ×A1 em `production`.

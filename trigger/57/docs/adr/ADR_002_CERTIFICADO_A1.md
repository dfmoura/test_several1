# ADR-002 — Cofre de certificado A1

**Status:** Aceito  
**Data:** 2026-11-13  
**Inspiração de padrão (somente leitura):** `../43/docs/ADR_CERTIFICADO_A1_EMPRESA.md`

---

## Contexto

Entrada DF-e e emissão NF-e exigem A1 (PKCS#12) da empresa. O certificado é o ativo mais sensível do sistema.

## Decisão

```
Empresa → guia Certificado A1
  → upload .pfx/.p12 + senha
  → valida PKCS#12 (OpenSSL + legacy provider)
  → rejeita vencido / senha errada
  → cifra PFX + senha
  → API só metadados (CN, validade, fingerprint, status, aviso_cadeia)
  → sem download do PFX
```

| Escolha | Motivo |
|---------|--------|
| 1 A1 ativo | Single-tenant |
| Cifrado no DB | Evita path frágil em disco compartilhado |
| Materialização efêmera | Temp 0600 + `liberar()` no finally |
| CNPJ idêntico em prod | Fail closed |
| Cadeia PEM para mTLS | Evita cStat 283 (folha+intermediárias+raiz do próprio PFX) |
| Status derivado | VIGENTE / A_VENCER / VENCIDO / AINDA_NAO_VALIDO |

### Gates

| Operação | local | homolog/prod |
|----------|-------|--------------|
| Upload XML manual | sim | sim |
| Sync DF-e | opcional/off | exige A1 apto |
| Emissão NF-e oficial | stub | exige A1 apto |

`Apto` = vigente + CNPJ do cert = CNPJ da empresa (+ cadeia utilizável para mTLS).

## Proibido

1. Devolver PFX/senha/cipher na API/UI/logs.
2. Gravar A1 em plaintext.
3. Confiar só em upload antigo sem revalidar na hora do uso.
4. Bloquear upload em local por CNPJ divergente (alerta); em production: recusar.

## Aceite

- [x] GET nunca retorna binário
- [x] PKCS#12 abre com OpenSSL 3 legacy (imagem + `OPENSSL_CONF`)
- [x] Status A_VENCER ≤ N dias (default 30) + banner no Painel

### Emenda 2026-11-13 — BL-004

Implementado: tabela `certificados_a1`, `CertificadoA1Service` (cofre + materializar/liberar), API GET/POST/DELETE `/api/v1/empresa/certificado-a1`, UI `/certificado-a1`. Fixture lab: `docs/fixtures/lab-a1-cnpj-bb.pfx`.

### Emenda 2026-11-13 — CNPJ do titular

Extração prioriza CN `NOME:CNPJ` / OID `2.16.76.1.3.3` / `serialNumber` e o CNPJ da empresa quando presente no cert. **Não** usa DN do emissor (evita CNPJ da AC). GET metadados reconcilia registro já gravado sem reupload.

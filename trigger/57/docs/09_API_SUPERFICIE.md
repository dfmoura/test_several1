# Superfície de API — LITERP

**Status:** Especificação (contrato alvo)  
**Base:** `/api/v1` · JSON · autenticação por sessão/token Sanctum

---

## Convenções

- Erros: `{ "message", "code", "errors?" }`
- Paginação: `page`, `per_page`, `meta`
- Idempotência: header `Idempotency-Key` em faturar / emitir / confirmar entrada
- Audit: atos sensíveis registram `actor_id`, ip, before/after seguro

## Auth

| Método | Path | Nota |
|--------|------|------|
| POST | `/auth/login` | rate limit · MFA ativo → `{ mfa_required }` · sem MFA + `AUTH_MFA_REQUIRED` → `{ mfa_enrollment_required }` (sem sessão completa) |
| POST | `/auth/mfa/challenge` | `{ code }` ou `{ recovery_code }` · completa login |
| POST | `/auth/mfa/enroll/setup` | pending enroll · QR/secret (sem Sanctum) |
| POST | `/auth/mfa/enroll/confirm` | `{ code }` · ativa MFA + completa login + recovery_codes |
| POST | `/auth/logout` | |
| GET | `/auth/me` | inclui `mfa_enabled` |
| GET | `/auth/mfa` | status + `mfa_required` (política) + recovery restantes |
| POST | `/auth/mfa/setup` | inicia enrollment autenticado · secret + otpauth_uri |
| POST | `/auth/mfa/confirm` | `{ code }` · ativa + recovery_codes (uma vez) |
| POST | `/auth/mfa/disable` | `{ password, code }` · bloqueado se `AUTH_MFA_REQUIRED` |
| GET | `/licenca/status` | snapshot gate (ok/aviso/bloqueado) |
| GET | `/licenca/fatura` | fatura aberta + discriminação + Pix |
| POST | `/licenca/sincronizar` | pull Inter |
| POST | `/licenca/simular-pagamento` | lab fake |
| GET/PUT | `/plataforma/licenca*` | console dono (catálogo · verbas · emitir · Inter) |
| POST | `/plataforma/licenca/inter/testar` | OAuth+mTLS cofre dono (sem emitir fatura) |

## Empresa

| Método | Path | Nota |
|--------|------|------|
| GET | `/empresa` | singleton |
| PUT | `/empresa` | atualiza ficha |
| POST | `/empresa/consultar-cnpj` | body `{ cnpj }` → dados API free |
| GET | `/empresa/aptidao` | checklist |

## Certificado A1

| Método | Path | Nota |
|--------|------|------|
| GET | `/empresa/certificado-a1` | só metadados |
| POST | `/empresa/certificado-a1` | multipart `arquivo`, `senha` |
| DELETE | `/empresa/certificado-a1` | auditado |

**Proibido:** qualquer GET que devolva binário/senha.

## Integrações (SuperFrete · API Cobrança)

| Método | Path | Nota |
|--------|------|------|
| GET | `/empresa/integracoes` | metadados SuperFrete + Cobrança (sem secrets) |
| GET | `/empresa/integracoes/superfrete/pedidos.txt` | export TXT TSV da conta SuperFrete (`?status=` opcional) |
| PUT | `/empresa/integracoes/superfrete` | driver · tokens write-only · `implantado` |
| PUT | `/empresa/integracoes/cobranca` | driver · client_id/secret · conta · PEM · `implantado` |

**Proibido:** GET com token/secret/PEM. Empty string no PUT = manter valor do cofre.

## Parceiros

| Método | Path |
|--------|------|
| GET/POST | `/parceiros` |
| GET/PUT | `/parceiros/{id}` |
| POST | `/parceiros/consultar-cnpj` |

Query: `papel=FORNECEDOR|CLIENTE|AMBOS`

## Consulta CEP (cadastros)

| Método | Path | Nota |
|--------|------|------|
| GET | `/consulta/cep/{cep}` | ViaCEP + BrasilAPI + OpenCEP · cache · perm `parceiros.escrever` ou `empresa.gerir` |

Resposta: `{ data: { cep, logradouro, bairro, localidade, uf, ibge, fonte, … } }` — sem geo/rota.

## Clientes (atalho fiscal — BL-009)

| Método | Path | Nota |
|--------|------|------|
| GET | `/clientes` | papel CLIENTE/AMBOS + aptidão |
| POST | `/clientes` | upsert por documento |
| GET/PUT | `/clientes/{id}` | |
| POST | `/clientes/consultar-cnpj` | mesmo adapter BrasilAPI da empresa |

## Produtos

| Método | Path |
|--------|------|
| GET/POST | `/produtos` |
| GET/PUT | `/produtos/{id}` |
| GET | `/produtos/{id}/saldos` |

## Entrada fiscal / DF-e

| Método | Path | Nota |
|--------|------|------|
| GET | `/entradas` | caixa local (upload + DFE) |
| GET | `/entradas/caixa/status` | NSU/sync/avisos |
| POST | `/entradas/caixa/sync` | enfileira job (local = no-op SEFAZ) |
| POST | `/entradas/upload` | XML manual → preview |
| GET | `/entradas/{id}` | metadados + preview + conferência (de-para) |
| POST | `/entradas/{id}/ignorar` | sem interesse (`IGNORADO`) |
| POST | `/entradas/{id}/reabrir` | `IGNORADO` → caixa |
| POST | `/entradas/{id}/garantir-fornecedor` | upsert emitente sem MOV |
| POST | `/entradas/{id}/preparar-itens` | SKU/de-para sem MOV |
| POST | `/entradas/{id}/confirmar` | humano confirma → MOV · opcional `itens[].composicao` / `volumes` (ADR_015) |

## Estoque

| Método | Path | Nota |
|--------|------|------|
| GET | `/estoque/saldos` | inclui `volumes_disponiveis` |
| GET | `/estoque/volumes` | query `produto_id`, `status` |
| GET | `/estoque/movimentos` | |
| POST | `/estoque/ajustes` | MOV AJUSTE · entrada opcional `composicao` / `volumes` / `qcom_significa` (ADR_015, mesmo padrão do confirmar NF) |

Sem `PUT` de saldo. Volumes não escrevem saldo.

## Vendas (BL-010)

| Método | Path | Nota |
|--------|------|------|
| GET/POST | `/vendas` | GET: `q`, `de`, `ate`, `status`, `cobranca` · `resumo` do filtro · POST: rascunho valida saldo |
| GET/PUT | `/vendas/{id}` | PUT só RASCUNHO |
| POST | `/vendas/{id}/confirmar` | revalida saldo; **sem MOV** |
| POST | `/vendas/{id}/cancelar` | RASCUNHO/CONFIRMADA sem FAT |
| POST | `/frete/cotar` | SuperFrete cotação (ADR_017); body parceiro + rolos |
| POST | `/frete/simular` | estimativa SuperFrete; body CEP destino + rolos; não grava venda |
| POST | `/vendas/{id}/checkout/link-frete` | ADR_018 · link tunnel para escolher frete |
| POST | `/vendas/{id}/checkout/cobranca` | ADR_018 · emite Bolepix + link pagamento |
| POST | `/vendas/{id}/checkout/dispensar` | BL-038 · `DISPENSADA` (venda direta / NF) |
| POST | `/vendas/{id}/checkout/sincronizar-pagamento` | consulta Inter → PAGA |
| GET | `/public/checkout/{token}` | sem auth · estado do link |
| POST | `/public/checkout/{token}/frete` | cliente escolhe frete |
| POST | `/public/checkout/{token}/cobranca` | após frete · emite Bolepix na sequência |
| POST | `/public/checkout/{token}/simular-pagamento` | só `INTER_COBRANCA_DRIVER=fake` |
| POST | `/public/checkout/{token}/sincronizar-pagamento` | pull Inter → PAGA |
| POST | `/webhooks/bancarios/inter` | webhook Inter (sem auth; secret opcional) |
| GET | `/checkout/status` | driver + configurado + URL webhook |

## Faturamento / fiscal saída (BL-011+)

| Método | Path | Nota |
|--------|------|------|
| POST | `/vendas/{id}/faturar/preview` | TIT planejados + DFS |
| POST | `/vendas/{id}/faturar` | FAT+TIT+DFS PLANEJADO; VEN→FATURADA |
| GET | `/faturamentos` | `q`, `de`, `ate`, `nf`, `pagamento`, `fat` · `resumo` do filtro |
| GET | `/faturamentos/{id}` | |
| POST | `/faturamentos/{id}/estornar` | só se DFS≠AUTORIZADO (ok após CANCELADO) |
| POST | `/faturamentos/{id}/emitir-nf` | body `{ modo: auto\|stub\|lab_oficial\|sefaz }` |
| POST | `/faturamentos/{id}/cancelar-nf` | `{ justificativa }` · evento 110111 · estorna estoque |
| POST | `/faturamentos/{id}/carta-correcao` | `{ texto, n_seq_evento? }` · 110110 |
| POST | `/faturamentos/{id}/consultar-sefaz` | consulta protocolo |
| GET | `/faturamentos/{id}/danfe` | DANFE HTML data (também CANCELADA) |
| GET | `/faturamentos/{id}/xml` | download nfeProc |
| POST | `/faturamentos/{id}/frete/etiqueta` | etiqueta SuperFrete pós-AUTORIZADO (TERCEIROS) |
| GET | `/fiscal/status` | capacidades emissão/eventos |

## Financeiro

| Método | Path | Nota |
|--------|------|------|
| GET | `/titulos` | |
| POST | `/titulos/{id}/baixar` | ABERTO→BAIXADO (`baixa_origem=MANUAL`); idempotente · pré-pago já nasce BAIXADO no FAT |

## Admin / segurança (BL-014)

| Método | Path | Nota |
|--------|------|------|
| GET | `/auditoria` | `auditoria.ler` |
| GET | `/backlog` | `backlog.ler` · lista só leitura (`q`, `situacao`) |
| GET | `/backlog/serie` | `backlog.ler` · tempo das concluídas por período (`agrupar`, `de`, `ate`) |
| GET/POST | `/usuarios` | BL futura |

Escrita do backlog: somente `php artisan backlog:registrar|concluir|listar|importar-historico|corrigir-historico` (ADR-031). Concluir exige a observação.

Rotas sensíveis exigem middleware `perm:…`. SoD: `entradas.conferir` × `financeiro.escrever` → 403 (exceto ADMIN).

## Health

| Método | Path |
|--------|------|
| GET | `/health` | público interno · `checks` (api/db/redis) · `mail` informativo (ADR-022; não afeta liveness) |

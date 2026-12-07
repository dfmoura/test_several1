# Aceite de implantação — LITERP

Checklist para declarar a instalação **apta a operar** (homolog → produção).

## F0 — Plataforma

- [ ] `make up` / Compose healthy
- [ ] TLS ok (prod)
- [ ] Backup configurado (`make backup`) e restore validado (`make restore-dry`; destrutivo só em clone)
- [ ] `.env` / `.env.aws` sem secrets no Git
- [ ] Usuário admin criado; SoD enforced em prod
- [ ] `make aws-check` OK (antes de `up-aws`)
- [ ] OPcache prod (`php.prod.ini`) ativo no overlay AWS
- [ ] Correlation-id + 403 JSON verificados
- [ ] Painel usa `/api/v1/painel/resumo` (sem fan-out)
- [ ] Go/No-Go: [`GO_NO_GO_LIGHTSAIL.md`](GO_NO_GO_LIGHTSAIL.md) sem FAIL
- [ ] `make preflight` verde no ambiente de origem

## F1 — Empresa

- [ ] CNPJ cadastrado e conferido
- [ ] CRT / IE / endereço / IBGE
- [ ] Série NF-e
- [ ] Checklist aptidão verde

## F2 — A1

- [ ] A1 vigente
- [ ] CNPJ do cert = CNPJ empresa
- [ ] Sem aviso crítico de cadeia (ou cadeia ok)

## F3 — Entrada

- [ ] Upload XML NF-e de teste/homolog ok
- [ ] (Homolog/prod) sync DF-e ok
- [ ] Conferência gera fornecedor + produto + MOV
- [ ] NFS-e (se usada) não mexe estoque mercadoria

## F4 — Saída

- [ ] Cliente apto
- [ ] Venda com saldo
- [ ] FAT + TIT
- [ ] NF-e homolog autorizada (ou stub documentado em lab)
- [ ] Estoque baixou só na autorização oficial

## F5 — Financeiro mínimo

- [ ] Listar títulos
- [ ] Baixa manual de um título de teste

## Assinatura de aceite

| Papel | Nome | Data |
|-------|------|------|
| Admin empresa | | |
| Responsável TI | | |
| Contador (ciência) | | |

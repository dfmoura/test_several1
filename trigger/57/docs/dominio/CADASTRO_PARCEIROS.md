# Domínio — Parceiros (fornecedor e cliente)

**ADRs:** ADR_004 · ADR_007 · ADR_010

## Objetivo

Um cadastro PAR com papéis, no padrão fiscal brasileiro, alimentado por XML (fornecedor) ou formulário/API (cliente).

## Papéis

`FORNECEDOR` · `CLIENTE` · `AMBOS`

## Regras

1. Documento (CNPJ/CPF) único quando preenchido.
2. Fornecedor da NF-e/NFS-e nasce na conferência.
3. Cliente exige checklist para faturar/emitir.
4. Soft delete se houver vínculos.
5. Snapshot fiscal no espelho ≠ estado atual do PAR.

## Subníveis CNPJ (PJ)

Mesmo adapter da empresa: persiste `cnae` + `cnaes_secundarios`; QSA só na consulta/UI (não grava).

## Fora

CRM, ranking, credit score, portal B2B.

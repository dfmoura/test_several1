# ADR-004 — Cadastro de fornecedor a partir do XML

**Status:** Aceito  
**Data:** 2026-11-13  
**Módulo:** Parceiros · Fiscal entrada

---

## Contexto

O XML da NF-e/NFS-e já traz o emitente/prestador com dados fiscais. O LITERP deve cadastrar ou atualizar o fornecedor **respeitando o padrão fiscal**, sem inventar campos.

## Decisão

Na conferência:

1. Extrair emitente (NF-e `emit`) ou prestador (NFS-e conforme schema).
2. Match por CNPJ/CPF:
   - existe → sugerir **atualizar** campos vazios / divergentes (diff humano);
   - não existe → **criar** PAR papel `FORNECEDOR` (ou `AMBOS` se já cliente).
3. Campos fiscais obrigatórios do fornecedor:
   - documento (CNPJ/CPF)
   - razão / nome
   - IE quando contribuinte
   - endereço + UF + município IBGE + CEP
4. Warnings (não bloqueiam por padrão): IE ausente em operação que exigiria; UF diferente da esperada.
5. Destinatário do XML deve ser o CNPJ da empresa — senão warning forte; em prod pode bloquear confirmação (`ENTRADA_DEST_DIVERGENTE`).

## Padrão fiscal (norma)

- Não cadastrar fornecedor só com nome fantasia sem documento.
- Não sobrescrever IE/endereço já validados sem confirmação.
- Guardar snapshot do emitente no espelho (auditoria), independente do PAR vivo.

## Proibido

1. Criar fornecedor “genérico” sem CNPJ para NF-e de PJ.
2. Misturar tomador/destinatário com emitente.
3. Apagar PAR com histórico de entrada.

## Aceite

- [ ] NF-e nova cria PAR fornecedor completo
- [ ] Segunda NF do mesmo CNPJ reutiliza PAR
- [ ] Diff de endereço exige aceite explícito para sobrescrever

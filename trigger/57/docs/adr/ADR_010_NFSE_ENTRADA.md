# ADR-010 — NFS-e de entrada (carregamento)

**Status:** Aceito  
**Data:** 2026-11-13  
**Módulo:** Fiscal entrada

---

## Contexto

Além de NF-e de mercadoria, a empresa pode receber NFS-e (serviços tomados). O LITERP deve carregar o XML, cadastrar o prestador e **não** tratar serviço como estoque de revenda.

## Decisão

1. Upload XML NFS-e (nacional ou municipal comum — parser adaptável; fase 1: schemas priorizados na BL-007).
2. Preview: prestador, tomador (deve ser a empresa), valores, discriminação.
3. Confirmação: cria/atualiza PAR fornecedor (prestador).
4. **Não** cria SKU de mercadoria nem MOV ENTRADA_COMPRA.
5. Opcional P2: TIT a pagar despesa de serviço + natureza gerencial de serviço tomado.
6. Espelho guardado para arquivo/auditoria.

## Proibido

1. Gerar estoque de produto a partir de NFS-e.
2. Misturar item de serviço no trilho de revenda de mercadoria.
3. Assumir um único schema municipal como universal sem adapter.

## Aceite

- [ ] NFS-e confirmada → PAR prestador existe; saldo inalterado
- [ ] XML persistido no espelho

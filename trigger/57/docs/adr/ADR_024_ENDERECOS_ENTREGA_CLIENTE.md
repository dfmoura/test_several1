# ADR-024 — Endereços de entrega do cliente

**Status:** Aceito  
**Data:** 2026-12-29  
**Módulo:** Parceiros · Vendas · Frete · Fiscal  
**Depende de:** ADR_007 · ADR_013 · ADR_017 · ADR_018

---

## Decisão

1. O endereço do cadastro (`parceiros`) continua sendo o endereço principal, fiscal e de cobrança.
2. `parceiro_enderecos_entrega` guarda apenas endereços alternativos (até 20), com no máximo um preferido.
3. `POST /clientes` só sincroniza a lista quando `enderecos_entrega` é enviado. Omitir preserva.
4. A venda (`PROPRIA` ou `TERCEIROS`) copia o endereço escolhido em `vendas.endereco_entrega_json`.
   `null` significa endereço principal. `RETIRAR` nunca grava endereço.
5. Troca permitida só em rascunho sem cobrança `PENDENTE`/`PAGA`. A troca descarta a cotação SuperFrete e o link de frete; frete manual é mantido.
6. Cotação e etiqueta usam o destino da venda. O link público mostra apenas bairro, cidade e UF.
7. NF-e inclui o grupo `<entrega>` somente com endereço alternativo. O DANFE mostra o destino nas informações adicionais.
8. Nesta etapa, o endereço de entrega deve estar na mesma UF do cliente, pois a tributação segue a UF do destinatário.

## Proibido

1. Substituir o endereço do destinatário ou do pagador pelo endereço de entrega.
2. Alterar a cópia de vendas já gravadas quando o cadastro muda.
3. Liberar entrega em outra UF sem validação fiscal.

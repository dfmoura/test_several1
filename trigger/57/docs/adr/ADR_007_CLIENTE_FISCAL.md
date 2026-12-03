# ADR-007 — Cadastro de cliente no padrão fiscal (saída NF-e)

**Status:** Aceito  
**Data:** 2026-11-13  
**Módulo:** Parceiros

---

## Contexto

Para emitir NF-e de venda, o destinatário precisa estar apto fiscalmente (documento, IE/indIEDest, endereço com IBGE, etc.).

## Decisão

Cliente = PAR com papel `CLIENTE` (ou `AMBOS`).

### Checklist “apto a NF-e”

| Item | PJ | PF |
|------|----|----|
| CNPJ/CPF válido | CNPJ | CPF |
| Nome / razão | sim | sim |
| IE ou ISENTO / não contribuinte | indIEDest coerente | tipicamente não contribuinte |
| Endereço + CEP + UF | sim | sim |
| Município IBGE | sim | sim |
| E-mail (recomendado) | sim | sim |

Consulta CNPJ free no mesmo adapter da empresa quando PJ.

### Bloqueios

- Venda pode ser rascunhada com cliente incompleto.
- **Faturar / emitir** exige checklist verde (ou override auditado só em local).

## Proibido

1. Emitir NF-e com município sem IBGE.
2. Cadastrar cliente só com telefone/WhatsApp.
3. Reutilizar fornecedor como destinatário sem papel CLIENTE/AMBOS.

## Aceite

- [x] UI mostra checklist item a item
- [ ] Faturamento bloqueia cliente inapto em homolog/prod _(BL-011)_
- [x] CNPJ preenche e permite correção humana

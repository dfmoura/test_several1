# ADR-001 — Empresa única por instalação + cadastro via CNPJ

**Status:** Aceito  
**Data:** 2026-11-13  
**Módulo:** Empresa

---

## Contexto

O LITERP serve qualquer empresa que compra e revende. O requisito explícito é **somente uma empresa por sistema**. O cadastro deve partir do CNPJ e enriquecer dados por **API free**, completando campos fiscais necessários à emissão e à entrada de documentos.

## Decisão

1. **Singleton:** tabela `empresas` com no máximo **uma** linha ativa. Não existe `empresa_id` nas demais tabelas.
2. **Alta:** `POST/PUT` da ficha exige CNPJ válido (algoritmo + formatação).
3. **Enriquecimento:** adapter `CnpjLookupPort` com implementação free (ex.: BrasilAPI / OpenCNPJ / equivalente estável — escolher na BL-003 pelo SLA e ToS). Fallback: preenchimento manual se API indisponível.
4. **Campos fiscais mínimos para “apta”:**
   - CNPJ, razão social, nome fantasia
   - CRT (regime tributário)
   - IE (ou ISENTO conforme regra UF)
   - Endereço completo + código IBGE município
   - UF, CEP
   - E-mail e telefone de contato fiscal
   - Série default NF-e
5. **Campos recomendados:** IM, CNAE principal + descrição, CNAEs secundários (JSON), site, inscrição SUFRAMA se houver.  
   **QSA (sócios):** retornado na consulta CNPJ e exibido na UI; **não** é persistido no cadastro EMP (dado volátil / LGPD) — padrão `trigger/43`.
6. **Troca de CNPJ:** só se **não** houver documentos fiscais/MOV/VEN. Caso contrário, nova instalação.
7. **API response** da consulta CNPJ nunca grava cegamente por cima de correções humanas sem diff explícito.

## Consequências

- Simplicidade operacional e de segurança (um A1, um livro).
- Grupo econômico = N instalações LITERP.
- Testes lab usam CNPJ de homologação / fixture — não segundo cadastro “empresa demo” paralelo em prod.

## Proibido

1. Multi-EMP “escondido” com flag.
2. Inventar IE/IBGE.
3. Dependência paga obrigatória no MVP da consulta CNPJ (free-first; pago só se free falhar de forma estrutural — nova ADR).

## Aceite

- [ ] Segundo POST de empresa distinta → 422 domínio
- [ ] Consulta CNPJ preenche e permite override
- [ ] Checklist aptidão bloqueia emissão/DF-e sync quando incompleto

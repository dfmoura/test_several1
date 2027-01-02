# Domínio — Cadastro da empresa

**ADRs:** ADR_001 · ADR_002 · ADR_028 · ADR_029

## Objetivo

Materializar o único CNPJ da instalação com dados fiscais suficientes para entrada DF-e e emissão NF-e.

## Regras

1. Uma empresa ativa.
2. CNPJ é a chave natural; validar dígitos.
3. Consulta API free é assistência; humano é dono do dado final.
4. Aptitude gates: emissão e sync DF-e.
5. Troca de CNPJ só sem histórico operacional.

## Campos (mínimo apto)

Ver ADR_001. Completar IE/CRT/IBGE antes de operar fiscalmente.

## Subníveis da API CNPJ (free)

| Dado | Persistência | UX |
|------|--------------|-----|
| CNAE principal + descrição | sim (`cnae`, `cnae_descricao`) | aba Atividades |
| CNAEs secundários | sim (`cnaes_secundarios` JSON) | aba Atividades |
| QSA (sócios) | **não** — só consulta | aba Sócios |
| Situação RFB / porte / natureza | só meta da consulta | faixa sob o formulário |

API free assiste; humano revisa e salva. Padrão alinhado a `trigger/43`.

## UX

Abas: Identificação · Atividades · Sócios · Setup fiscal · Histórico. Fluxo: CNPJ + buscar → revisar → salvar. Setup fiscal: rascunho + ativar (vigência). A prévia somente leitura mostra o que a próxima NF leva. No CRT 3 o IPI não tributado pede CST e cEnq do contador. A aptidão fica no cabeçalho, com `?`. CTA seguinte: certificado A1.

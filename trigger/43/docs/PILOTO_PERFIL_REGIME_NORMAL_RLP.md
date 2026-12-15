# Piloto — perfil fiscal regime normal (RLP · pós-parecer Maná)

**Norma:** `ADR_PERFIL_FISCAL_OPERACAO` Fase 1b · parecer Contabilidade Maná (NF-e 108/109, 08/12/2026)  
**EMP:** RLP ETIQUETAS AUTO ADESIVOS LTDA · CNPJ 01.423.183/0001-10  

## Objetivo

Ativar emissão de produção **sem inventar alíquota no código**. O contador confirma o enquadramento; o ERP só grava e emite.

## Pré-checagem (instalação)

1. Confirmar CRT e regime da EMP na ficha (o XML homolog analisado saiu com **CRT 3**). Se a EMP ainda estiver como Simples (CRT 1/4), alinhar com o contador **antes** de gravar perfil de regime normal.
2. Certificado A1 e hub SEFAZ homolog aptos (`PILOTO_NFE_SEFAZ_DIRETO.md`).
3. Deploy com Fase 1b: `cobr`/`pag` coerentes, PIS/COFINS/IPI do perfil, checklist CRT 3 completo.

## O que o contador confirma (não chutar)

| Campo | Pergunta à Maná | Uso no ERP |
|-------|-----------------|------------|
| ICMS | CST 00 + alíq. interna MG **ou** benefício (CST 40/41/50) + **dispositivo legal** | `cst_icms`, `p_icms`, `base_legal_icms` |
| ICMS-ST | NCM 3919.10 está na Parte 2 do Anexo VII RICMS/MG? | Se sim: ADR própria / perfil de exceção — **não** nesta tela |
| IPI | Alíquota TIPI do NCM 3919.10.90; CST 50 tributado ou CST NT (ex. 53) + `cEnq` | `cst_ipi`, `c_enq`, `p_ipi` |
| PIS/COFINS | Cumulativo 0,65%/3% ou não cumulativo 1,65%/7,6% → CST 01 | `cst_pis`/`p_pis`, `cst_cofins`/`p_cofins` |

## Ativação na UX

1. **Empresas** → EMP RLP → aba **Perfil fiscal**.
2. Finalidade `VENDA_PA` (e depois `VENDA_REV` se necessário).
3. Preencher CST/alíquotas/IPI/`cEnq` e, se CST isento, a base legal.
4. **Ativar perfil regime normal** (`POST /perfis-fiscais/regime-normal`).
5. Diagnóstico deve ficar **apto** (`apto_emissao_regime = true`).

## Ensaio homolog (revalidação)

1. Pedido PA interno (MG→MG), contribuinte, com embalagem confirmada.
2. Preferir quantidade em milheiro/`UN` se houver rolo incompleto (Onda 4).
3. Faturar com condição que tenha sinal + prazo (espelho do parecer) **e** condição só a prazo.
4. Emitir NF-e homolog e conferir no XML:
   - ICMS conforme perfil (não CST 40 silencioso)
   - Grupo IPI presente
   - PIS/COFINS CST 01 com BC/alíquota (se assim parametrizado)
   - `cobr` + `pag`: Σ dup = Σ detPag = `vNF`; `indPag` coerente com vencimento
   - `vNFTot` = `vNF` em 2026 (IBS/CBS só destaque)
5. Encaminhar XML + DANFE à Maná para revalidação **antes** de produção.

## Proibido

- Seed com 18% / TIPI inventados.
- Emitir produção com perfil incompleto.
- Reaproveitar NF-e 108/109 (homolog antigo) como modelo fiscal definitivo.

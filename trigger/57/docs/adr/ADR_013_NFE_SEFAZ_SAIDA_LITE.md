# ADR-013 — NF-e saída SEFAZ (lite)

**Status:** Aceito · **BL-020**  
**Inspiração:** `../43` ADR_EMISSAO_NFE_SEFAZ_DIRETO (sem clonar gráfica/Focus)

## Decisão

| Stage | Emissão |
|-------|---------|
| local | prévia (`stub`) ou `lab_oficial` (treina MOV; ≠ oficial) |
| homolog/prod | A1 + XML lite + assinatura + NFeAutorizacao (`NFE_DRIVER=sefaz`) |
| ensaio | `NFE_DRIVER=fake` (pipeline sem SEFAZ) |

FAT não espera SEFAZ. MOV `SAIDA_VENDA` só em AUTORIZADO (lab ou SEFAZ). Numeração atômica em `nfe_series_controle` (só sefaz/fake). Stub não consome série.

**Emenda BL-019:** cancelamento `110111` + CC-e `110110` em `ADR_014_NFE_CANCELAMENTO_CCE.md`.

## Proibido

Inventar chave como se fosse do fisco · consumir numeração no stub · chamar SEFAZ em local com driver sefaz · tocar `../43`.

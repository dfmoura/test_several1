# Piloto — aptidão Onda A (venda + compra)

**Norma:** `ADR_PERFIL_FISCAL_OPERACAO` Fase 1d · plano aptidão go-live  
**EMP:** RLP · CNPJ 01.423.183/0001-10  
**Software Onda A:** concluído (checklist go-live · pendências PED/FAT · aviso XML na compra)  
**ST / Difal / SPED:** fora — Onda C congelada

---

## Pré-checagem (1 min)

1. http://localhost:8043 → **Empresas → RLP → Perfil fiscal**  
2. Bloco **Aptidão go-live** deve estar **apto** (itens obrigatórios OK).  
3. Ambiente lab: `NFE_DRIVER=fake` autoriza teste sem SEFAZ. Homolog real: A1 + SEFAZ conforme `PILOTO_NFE_SEFAZ_DIRETO.md`.

---

## A2 — Ensaio venda (NF-e)

1. PED PA interno MG→MG, contribuinte, embalagem OK, status `PRODUZIDO`.  
2. Preview faturar → conferir bloco de pendências (deve estar limpo ou claro).  
3. Faturar → FAT CONFIRMADO → Emitir NF-e.  
4. Conferir prévia/XML: ICMS/PIS/IPI/`cobr` conforme perfil (não CST 40 silencioso).  
5. Em homolog SEFAZ: enviar XML + DANFE à Maná **antes** de produção.  
6. Norma detalhada: `PILOTO_PERFIL_REGIME_NORMAL_RLP.md` · `PILOTO_NFE_SEFAZ_DIRETO.md`.

**Pronto A2:** nota autorizada (fake ou homolog) sem pendência de cadastro/perfil.

---

## A3 — Ensaio compra

1. OC ABERTA com item MP/EMB.  
2. Anexar XML **ou** Caixa de NF-e → amarrar OC.  
3. Conferir assist → **Receber** (sem XML: confirmação pede aviso consciente).  
4. Verificar: MOV estoque · TIT a pagar · espelho em NF-e vinculadas (se houve XML).  
5. Norma: `ADR_ENTRADA_XML_ESPELHO` · `PILOTO_DFE_NFE_DESTINADAS.md`.

**Pronto A3:** entrada com estoque + pagar + espelho (quando XML presente).

---

## Fora desta onda

| Tema | Onda |
|------|------|
| Exceção NCM/grupo na UX | B |
| Interestadual / Difal / ST | B/C + parecer |
| ORC `imposto_pct` ↔ SEFAZ | B (ADR própria) |
| DEV- · faturamento parcial · SPED | C |

---

## Proibido

- Inventar alíquota no seed.  
- Receber mercadoria sem OC.  
- Tratar aviso “sem XML” como bug — é política consciente.  
- Abrir Onda C sem parecer escrito do contador.

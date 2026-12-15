# ADR — Perfil fiscal de operação (compra / venda / EMP)

**Status:** Aceito (Fases 0–1 nesta fatia; Fases 2–4 planejadas)  
**Data:** 2026-12-15  
**Contexto:** cadastro de impostos compra/venda e da EMP · espelho NF-e · emissão SEFAZ  
**Relacionada:** `ADR_ENTRADA_XML_ESPELHO.md` · `ADR_EMISSAO_NFE_SEFAZ_DIRETO.md` · `ADR_EMISSAO_NFE_NFSE.md` · `ADR_NATUREZAS_GERENCIAIS.md` · `ADR_OPERACOES_SAIDA.md` · estudo `../32` (`VERIFICACAO_IMPOSTO_ORCAMENTO.txt`)

---

## Contexto

O ERP já tem insumos fiscais (regime/CRT da EMP com vigência, contribuinte/finalidade do parceiro, NCM/CST/CFOP no SKU, espelho fiel do XML de compra). Não há motor de alíquotas de **venda** nem entidade de **natureza de operação fiscal**. A NF-e de saída usa defaults de Simples (`FiscalSaidaDefaults` + CSOSN 102); CRT ≠ 1/4 gerava CST 40 isento silencioso. Matriz cartesiana NCM × natureza × UF × destinatário **não cabe** nesta superfície e regressiria a emissão estável.

## Decisão

```
Compra: XML soberano (espelho) — ERP não recalcula imposto de entrada
Venda:  operação fiscal + perfil por EMP (vigência) → CFOP/CST/alíquotas
        resolução: NCM exceção > grupo tributário > default operação > FiscalSaidaDefaults
EMP:    regime/CRT vigentes; perfil só ativo com vigência válida
```

| Escolha | Motivo |
|---------|--------|
| **Grupo tributário + NCM só exceção** | Evita explosão NCM × natureza; cobre ~95% com poucas linhas |
| **Nome `operacoes_fiscais` / `perfis_fiscais`** | Não colidir com `naturezas_gerenciais` (NAT) nem `produto_grupos.natureza` |
| **Fallback = defaults atuais** | Zero regressão no Simples MG enquanto o perfil não existir |
| **Fase 0 antes do schema** | Travar CRT normal e NCM inválido sem inventar alíquota |
| **Compra sem motor** | ADR_ENTRADA_XML_ESPELHO: cópia fiel; perfil futuro só **sugere** CFOP/crédito |

### Fases

| Fase | Entrega | Estado |
|------|---------|--------|
| **0** | Checklist: CRT ∉ {1,4} bloqueia sem perfil; PA/REV sem NCM 8 dígitos bloqueia; espelho compra expõe `v_bc` / `p_ipi` | **Feito** |
| **1** | Tabelas `operacoes_fiscais` + `perfis_fiscais` (EMP, vigência); `grupo_tributario` no SKU; `PerfilFiscalResolver`; seed Simples = comportamento atual; Lucro Real inativo até contador ativar; checklist/emissão usam resolver; UX Empresas → Perfil fiscal | **Esta fatia** |
| **2** | ORC `imposto_pct` consome perfil (ADR própria; motor R1–R20) | Depois |
| **3** | Compra: perfil só sugere; OC estimativa pode usar perfil/TIPI como 3ª opção; confronto OC × XML | Depois |
| **4** | Virada Lucro Real: ativar perfis + créditos do espelho na mesma data | Depois |

### Fronteiras

- **NAT** (`naturezas_gerenciais`) = classificação de dinheiro — **não** é operação fiscal.  
- **natOp / CFOP** = saída da operação/perfil — **não** reutilizar tabela NAT.  
- **DANFE / prévia de venda:** BC/alíq. ICMS só quando o perfil de regime normal alimenta o XML (Fase 1); Simples permanece sem inventar.  
- **ORC:** `imposto_pct` comercial permanece desligado do SEFAZ até Fase 2.

### Superfície Fase 1

| Peça | Papel |
|------|--------|
| `operacoes_fiscais` (OFIS-) | Catálogo EMP: VENDA_PA / VENDA_REV + natOp + CFOP |
| `perfis_fiscais` | Vigência + `aplica_crt` + CSOSN ou CST/alíquotas; NCM/grupo opcionais |
| `produtos.grupo_tributario` | Gancho para exceção (resolução futura) |
| `PerfilFiscalResolver` | NCM > grupo > default op > `FiscalSaidaDefaults` |
| Seed canônico | CRT 1/4 ativo = CSOSN 102; CRT 3 sem perfil até `POST /perfis-fiscais/regime-normal` |
| UX | Empresas → aba **Perfil fiscal** (só edita regime normal com `empresas.gerir`) |

## Proibido

1. Matriz completa NCM × natureza × UF na Fase 0/1 sem contador e sem ADR de expansão.  
2. Recalcular imposto do XML de compra.  
3. Emitir CRT 2/3 como CST 40 “isento” silencioso.  
4. Fallback silencioso de NCM (`48211000`) na emissão quando o SKU PA/REV não tem NCM 8 dígitos.  
5. Fundir com `naturezas_gerenciais` ou reutilizar o nome `natureza_*` para operação fiscal.  
6. Colunas fiscais no DANFE de **venda** com valores inventados (zeros) fora do perfil.  
7. Ligar ORC ao perfil sem ADR própria da Fase 2.

## Fora de escopo (Fases 2+)

- `imposto_pct` do ORC · SPED · motor fiscal externo  
- Exceções NCM/grupo na UX (coluna e resolver já aceitam)  
- PIS/COFINS com BC/alíquota cheia no XML (CST permanece; valores 0 até expansão)

## Aceite (Fase 0)

- [x] Norma publicada  
- [x] Espelho compra: API + UI com BC ICMS, alíq. ICMS, alíq. IPI (cópia)  
- [x] Checklist bloqueia CRT ≠ 1/4 e NCM inválido em PA/REV  
- [x] Testes EntradaXmlAssist + emissão/checklist  

## Aceite (Fase 1)

- [x] Schema `operacoes_fiscais` + `perfis_fiscais` + `produtos.grupo_tributario`  
- [x] Seed Simples canônico no onboarding e backfill  
- [x] Checklist libera CRT 3 só com perfil CST completo  
- [x] `NfeXmlBuilder` consome resolver (sem CST 40 silencioso)  
- [x] API + aba Empresas → Perfil fiscal  
- [x] Testes resolver + emissão CRT 3 com perfil  

# ADR — Perfil fiscal de operação (compra / venda / EMP)

**Status:** Aceito (Fase 0 nesta fatia; Fases 1–4 planejadas)  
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
| **0** | Checklist: CRT ∉ {1,4} bloqueia sem perfil; PA/REV sem NCM 8 dígitos bloqueia; espelho compra expõe `v_bc` / `p_ipi` | **Esta fatia** |
| **1** | Tabelas `operacoes_fiscais` + `perfis_fiscais` (EMP, vigência); `grupo_tributario` no SKU; `PerfilFiscalResolver`; seed Simples = comportamento atual; Lucro Real inativo | Próxima |
| **2** | ORC `imposto_pct` consome perfil (ADR própria; motor R1–R20) | Depois |
| **3** | Compra: perfil só sugere; OC estimativa pode usar perfil/TIPI como 3ª opção; confronto OC × XML | Depois |
| **4** | Virada Lucro Real: ativar perfis + créditos do espelho na mesma data | Depois |

### Fronteiras

- **NAT** (`naturezas_gerenciais`) = classificação de dinheiro — **não** é operação fiscal.  
- **natOp / CFOP** = saída da operação/perfil — **não** reutilizar tabela NAT.  
- **DANFE / prévia de venda:** não exibir BC/alíq./valores ICMS·IPI inventados (zeros) até a Fase 1 alimentar o XML.  
- **ORC:** `imposto_pct` comercial permanece desligado do SEFAZ até Fase 2.

## Proibido

1. Matriz completa NCM × natureza × UF na Fase 0/1 sem contador e sem ADR de expansão.  
2. Recalcular imposto do XML de compra.  
3. Emitir CRT 2/3 como CST 40 “isento” silencioso.  
4. Fallback silencioso de NCM (`48211000`) na emissão quando o SKU PA/REV não tem NCM 8 dígitos.  
5. Fundir com `naturezas_gerenciais` ou reutilizar o nome `natureza_*` para operação fiscal.  
6. Colunas fiscais no DANFE de **venda** com valores inventados.  
7. Ligar ORC ao perfil sem ADR própria da Fase 2.

## Fora de escopo (esta fatia)

- Schema `operacoes_fiscais` / `perfis_fiscais`  
- Cálculo ICMS/IPI/PIS/COFINS no `NfeXmlBuilder`  
- Colunas BC/ICMS/IPI no DANFE de venda  
- `imposto_pct` do ORC · SPED · motor fiscal externo  

## Aceite (Fase 0)

- [x] Norma publicada  
- [x] Espelho compra: API + UI com BC ICMS, alíq. ICMS, alíq. IPI (cópia)  
- [x] Checklist bloqueia CRT ≠ 1/4 e NCM inválido em PA/REV  
- [x] Testes EntradaXmlAssist + emissão/checklist  

# ADR — Perfil fiscal de operação (compra / venda / EMP)

**Status:** Aceito (Fases 0–1 + **1b** + **1c** + **1d** aptidão go-live + **1e** ficha fiscal; Fases 2–4 planejadas)  
**Data:** 2026-12-15 · emenda 2026-12-17 · ficha 2026-12-25  
**Contexto:** cadastro de impostos compra/venda e da EMP · espelho NF-e · emissão SEFAZ  
**Relacionada:** `ADR_ENTRADA_XML_ESPELHO.md` · `ADR_EMISSAO_NFE_SEFAZ_DIRETO.md` · `ADR_EMISSAO_NFE_NFSE.md` · `ADR_NATUREZAS_GERENCIAIS.md` · `ADR_OPERACOES_SAIDA.md` · `ADR_NFE_MISTA_E_ACERVO_XML.md` · estudo `../32` (`VERIFICACAO_IMPOSTO_ORCAMENTO.txt`) · parecer Contabilidade Maná (NF-e 108/109)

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
| **0** | Checklist: CRT 3 bloqueia sem perfil; PA/REV sem NCM 8 dígitos bloqueia; espelho compra expõe `v_bc` / `p_ipi` | **Feito** |
| **1** | Tabelas `operacoes_fiscais` + `perfis_fiscais` (EMP, vigência); `grupo_tributario` no SKU; `PerfilFiscalResolver`; seed Simples = comportamento atual; Lucro Real inativo até contador ativar; checklist/emissão usam resolver; UX Empresas → Perfil fiscal | **Feito** |
| **1b** | Emissão regime normal: PIS/COFINS com BC/alíquota; grupo IPI (`cst_ipi`/`c_enq`/`p_ipi`); base legal ICMS se CST 40/41/50; base IBS/CBS exclui ICMS/PIS/COFINS; `cobr`/`pag` coerentes com TIT (sinal+saldo); DANFE ecoa o XML | **Feito** |
| **1c** | CRT 2 = Simples (CSOSN); seed `aplica_crt` [1,2,4]; checklist VENDA_REV só com item REV; diagnóstico PA/REV; UX finalidade + sugestão PIS pelo regime EMP; espelho de perfis vigentes | **Feito** |
| **1d** | Checklist aptidão go-live (EMP+perfil+A1+canal); pendências visíveis no PED/FAT; política XML na compra (aviso + confirm); piloto Onda A | **Feito** |
| **1e** | Ficha fiscal A4 só leitura da posição atual do setup (`GET /perfis-fiscais/ficha` + Empresas → Perfil fiscal). Sem menu novo. Fonte = resolver da NF-e | **Feito** |
| **2** | ORC `imposto_pct` consome perfil (ADR própria; motor R1–R20) | Depois — só com ADR do ORC |
| **2b** | Exceções NCM/grupo na UX (resolver já aceita) | Depois — quando contador pedir 2º enquadramento |
| **2c** | Alíquota/CFOP por UF ou tipo de destinatário | Depois — ADR própria; sem tabela 4/7/12% inventada |
| **3** | Compra: perfil só sugere; OC estimativa pode usar perfil/TIPI como 3ª opção; confronto OC × XML | Depois |
| **3b** | ICMS-ST / Difal / FCP | Depois — ADR própria (parecer Maná: NCM no anexo?) |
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
| Seed canônico | CRT 1/2/4 ativo = CSOSN 102; CRT 3 sem perfil até `POST /perfis-fiscais/regime-normal` |
| UX | Empresas → aba **Perfil fiscal** (só edita regime normal com `empresas.gerir`) |
| CRT Simples | `EmpresaFiscalRules::isCrtSimples` = {1,2,4} — alinhado ao Focus `opSimp`; CRT 2 **não** exige perfil CST |

### Superfície UX (contador)

Perguntas em português → códigos SEFAZ derivados no mesmo `perfis_fiscais` (sem inventar alíquota):

1. **ICMS** — tributado (CST 00 + alíquota) ou benefício (40/41/50 + base legal)  
2. **PIS/COFINS** — cumulativo 0,65%/3% ou não cumulativo 1,65%/7,6% (CST 01)  
3. **IPI** — não tributado (CST 53 + cEnq) ou tributado TIPI (CST 50 + alíquota + cEnq)  
4. **Resumo** + **Avançado** (CFOP/natOp/CST livres)

A API permanece `POST /perfis-fiscais/regime-normal` com os campos técnicos; a UI só mapeia presets.

## Caminho de implementação (travado)

Ordem: **1c (feita)** → 2b só com demanda → 2c/3b só com parecer → Fase 2 ORC com ADR própria → Fase 3 compra → Fase 4 virada.

Não pular para ST/Difal/matriz UF “porque o concorrente tem”. Não inventar alíquota no seed. Contador grava; ERP emite.

## Proibido

1. Matriz completa NCM × natureza × UF na Fase 0/1 sem contador e sem ADR de expansão.  
2. Recalcular imposto do XML de compra.  
3. Emitir CRT 3 como CST 40 “isento” silencioso; tratar CRT 2 como regime normal (CST).  
4. Fallback silencioso de NCM (`48211000`) na emissão quando o SKU PA/REV não tem NCM 8 dígitos.  
5. Fundir com `naturezas_gerenciais` ou reutilizar o nome `natureza_*` para operação fiscal.  
6. Colunas fiscais no DANFE de **venda** com valores inventados (zeros) fora do perfil.  
7. Ligar ORC ao perfil sem ADR própria da Fase 2.  
8. Exigir perfil VENDA_REV no gate do emitente quando o FAT não tem item de revenda.

## Fora de escopo (Fases 2+)

- `imposto_pct` do ORC · SPED · motor fiscal externo  
- Exceções NCM/grupo na UX (coluna e resolver já aceitam)  
- Inventar alíquota TIPI/RICMS no seed — contador grava no perfil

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

## Aceite (Fase 1b)

- [x] Schema IPI + `base_legal_icms` em `perfis_fiscais`  
- [x] PIS/COFINS com grupo/BC/alíquota a partir do perfil  
- [x] Grupo IPI só com CST+cEnq do perfil (sem inventar)  
- [x] Base IBS/CBS exclui ICMS/PIS/COFINS destacados  
- [x] `NfeCobrancaSaida`: `cobr`+`pag` = sinal + TIT FATURA = vNF  
- [x] Checklist CRT 3 exige PIS/COFINS + IPI (VENDA_PA) + base legal se isento  
- [x] DANFE: BC/ICMS do perfil; rótulo vNFTot sem sugerir cobrança ao cliente  
- [x] Testes cobranca parecer + perfil CRT 3 com IPI  

## Aceite (Fase 1c)

- [x] `isCrtSimples` / `isCrtRegimeNormal` — CRT 2 usa CSOSN, não exige perfil CST  
- [x] Seed canônico `aplica_crt` [1,2,4] + backfill de perfis [1,4]  
- [x] `perfilFinalidadeCompleto` + checklist REV só com item REV  
- [x] Diagnóstico `completo_venda_pa` / `completo_venda_rev`  
- [x] UX: finalidade no assistente · sugestão PIS pelo regime · lista de perfis vigentes  

## Aceite (Fase 1d)

- [x] `AptidaoFiscalGoLiveService` + painel `/perfis-fiscais` + `GET …/aptidao-go-live`  
- [x] `checklist_emissao` no detalhe do FAT  
- [x] UX: bloco de pendências no PED (preview) e no FAT; checklist go-live na aba Perfil fiscal  
- [x] Compra: alerta + confirm ao receber sem XML; handoff Perfil fiscal nas pendências  
- [x] `PILOTO_APTIDAO_ONDA_A.md` (ensaio A2 venda · A3 compra · B/C congelados)  

## Aceite (Fase 1e)

- [x] `GET /perfis-fiscais/ficha` — foto EMP + resolver PA/REV + venda mista + NCM + A1 sem PFX  
- [x] Ficha A4 `/empresas/:id/ficha-fiscal` no padrão das fichas; entrada só em Empresas → Perfil fiscal  
- [x] Perfis de outro CRT não entram como imposto vigente  
- [x] Testes `FichaFiscalTest` (resolver, isolamento, permissão, fallback CRT 3)  
- [x] Limites da ficha declaram a posição da amolação (`ADR_FACA_AMOLACAO.md`): ciclo no mapa; remessa 5915/6915 só com perfil `REMESSA_CONSERTO`; Simples grava CSOSN próprio em `POST /perfis-fiscais/remessa-simples`  

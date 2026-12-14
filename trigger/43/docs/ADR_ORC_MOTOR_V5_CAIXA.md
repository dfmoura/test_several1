# ADR-043-ORC-016 — Motor v5 · valor da caixa no ORC (catálogo)

**Status:** Aceito  
**Data:** 2026-12-14  
**Contexto 43:** comercial · motor ORC  
**Antecessor:** `ADR_ORC_MOTOR_V4_RV8.md` · `ADR_ORC_MOTOR_REGRAS.md` · estudo 32 `GERACAO_ORCAMENTO.txt` §4.11 / §5  
**`motor_version`:** **5**

---

## Contexto

A planilha oficial e o estudo 32 incluem `VALOR_CAIXA = CAIXAS × preco_caixa` no serviço da etiqueta.  
No motor v4 a caixa foi **zerada de propósito** (SKU físico escolhido na OP). O parâmetro `preco_caixa`, o empacotamento por tubete e a linha **Caixa** no breakdown permaneceram — só a álgebra R9 ficou desligada.

Isso deixa o preço comercial sem o custo de embalagem estimado, enquanto a OP já usa o snapshot para sugerir rolos/caixas.

---

## Decisão

Bump `MOTOR_VERSION` para **5**. Religa R9 no preço da etiqueta, com álgebra do **estudo 32** (não o VLOOKUP irregular da aba CAIXAS do Excel):

```
rolos          = qtd ÷ etiq_por_rolo
cap            = rolos_por_caixa(tubete)     // catálogo EMP / empacotamento
qtde_caixas    = ceil(rolos ÷ cap)
caixa_medida   = medida informada (canônica) ?? medida preferida do tubete
valor_caixa    = qtde_caixas × preco_caixa   // escalar EMP (default 7)
```

`valor_caixa` volta a somar em `valor_servico` → comissão / imposto → `valor_etiqueta` (ceiling).

### Fronteiras (não misturar eixos)

| Camada | Papel da caixa |
|--------|----------------|
| **ORC** | Estimativa comercial + medida sugerida no snapshot |
| **OP embalagem** | Humano confirma SKU `EMB-CX` e qtde reais (`ADR_PA_EMBALAGEM_BOBINA_CAIXA`) |
| **PED / FAT / TIT** | Preço travado do ORC; embalagem **não** altera `qtde_faturavel` nem preço |

Variação estimativa × caixa real no chão é aceita — igual tubete/rolos.

### O que melhora vs Excel

- Capacidade por tubete + `ceil` (estudo), não tabela `tubete∥rolos` com saltos irregulares.
- `preco_caixa` do catálogo EMP (editável), não literal `×7` / `×5` misturados na planilha.
- Sem amarrar SKU de estoque no cálculo comercial.

---

## O que **não** muda

| Item | Motivo |
|------|--------|
| Álgebra rv8 de perdas / tinta (R5b–R7 / tinta matriz) | Intacta (v4) |
| PRETO INTEIRO = cromia÷4 | Intacta |
| Gordura / frete / faca / artes | Pós-motor |
| Snapshot de ORCs já calculados | Imutável; recalcular só sob ação explícita |
| Escolha física na OP / baixa EMB-CX na NF | Fora do motor |
| Revenda (`valor_caixa` no precificador REV) | Fluxo próprio (`ADR_ORC_ITEM_REVENDA`) |

Emenda a `ADR_ORC_MOTOR_V4_RV8`: a linha “`valor_caixa = 0` / não recolocar” fica **superseded** por esta ADR.

---

## Faça

- ADR + `motor_version` 5 + golden / BRAHVA / feature tests juntos.
- Medida opcional no input só rotula sugestão; **não** muda `cap` nem preço.
- Diff de preço em staging (ORCs novos / recalculados sobem pela caixa).

## Não faça

- Copiar VLOOKUP da aba CAIXAS do xlsm.
- Preço por custo médio de estoque no motor ORC.
- Alterar PED/OP/FAT/ENT por causa desta religação.
- DSL / fórmula digitada.
- Force-recalc em massa de ORCs antigos.

---

## Rastreio

- `OrcamentoMotor` (R9) · `OrcamentoCatalogo::qtdeCaixas` / `precoCaixa` / empacotamento  
- `OrcamentoMotorRegras` · UI breakdown / Como calcula  
- Testes: `OrcamentoMotorTest` · `OrcamentoTest` · fixtures BRAHVA + rv8  

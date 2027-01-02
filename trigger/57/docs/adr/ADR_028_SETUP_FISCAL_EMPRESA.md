# ADR-028 — Setup fiscal da instalação (entrada e saída)

**Status:** Aceito  
**Data:** 2026-12-31  
**Módulo:** Empresa · Fiscal  
**Relacionada:** ADR_001 · ADR_003 · ADR_009 · ADR_013 · ADR_029 · referência `trigger/43` (`ADR_PERFIL_FISCAL_OPERACAO`, `ADR_ENTRADA_XML_ESPELHO`)

---

## Contexto

O LITERP já emite NF-e de revenda e recebe XML soberano. A tributação de saída vivia no SKU, com defaults silenciosos no config (ICMS 12% / PIS 1,65% / COFINS 7,65%) quando o CRT era 2 ou 3. A ficha da Empresa tinha CRT, mas não havia setup vigente da operação. Aptidão cobria CNPJ, IE, endereço, série e A1 — não o enquadramento.

O 43 mostrou o padrão profissional: operação fiscal + perfil com vigência, XML de compra só copiado, CRT 3 bloqueado até o contador gravar CST/alíquota, fallback igual ao Simples atual. O LITERP é uma instalação, uma empresa, só revenda. Não cabe clonar VENDA_PA, grupo tributário, matriz NCM×UF, ORC nem SPED.

## Decisão

```
Entrada: XML soberano — o ERP não recalcula imposto de compra
Saída:   setup fiscal vigente da instalação → CFOP / CSOSN ou CST / alíquotas
         resolução: SKU (exceção) > setup vigente > fallback CRT 1/4 atual
Empresa: CRT na ficha; setup com vigência; naturezas do Financeiro ≠ operação fiscal
```

| Escolha | Motivo |
|---------|--------|
| Tabela `setups_fiscais` sem `empresa_id` | ADR-001: uma empresa por instalação |
| Aba **Setup fiscal** em Empresa | Sem menu novo |
| Seed CRT 1/4 = CSOSN 102 + PIS/COFINS 07 | Zero regressão da emissão MEI/Simples |
| CRT 2: CST no ICMS; PIS/COFINS 07 | MOC: sublimite tira ICMS do DAS; PIS/COFINS permanecem no Simples |
| CRT 3: emissão só com setup ativo completo | Impede alíquota inventada |
| Contador grava alíquota | ERP não chuta 12% nem 18% |
| SKU continua exceção | Cadastro atual de produto permanece |
| IPI na NF | ADR-029: CRT 3 não tributado leva grupo IPINT; IPI tributado continua fora até o FAT alinhar |

### Resolução da NF de saída

1. Campo preenchido no SKU.  
2. Setup **ATIVO** cuja vigência cobre hoje e cujo CRT coincide com a empresa.  
3. Fallback só para CRT 1 e 4: CSOSN 102, PIS/COFINS 07, CFOP 5102/6102.  
4. CRT 2/3 sem setup completo: emissão bloqueada. Sem fallback de config.

### Entrada

O setup não calcula imposto de compra. Destinatário = CNPJ da instalação. Espelho e DANFE de entrada continuam copiando o XML. Conferência humana lança estoque e título.

### UX

Perguntas em português na aba Setup fiscal. Códigos SEFAZ no mesmo registro. Rascunho não altera a NF; **Ativar** encerra a vigência anterior. Mudança de CRT na ficha exige setup novo — o ERP não reescreve imposto em silêncio. A prévia somente leitura mostra o que a próxima NF leva, com o mesmo resolvedor da emissão.

## Proibido

1. Recalcular imposto do XML de compra.  
2. Inventar alíquota no seed ou no config.  
3. Tratar CRT 2 como CSOSN.  
4. Tratar CRT 2 como PIS/COFINS de regime normal.  
5. Fundir com naturezas gerenciais do Financeiro.  
6. Matriz NCM × UF nesta onda.  
7. Copiar multi-EMP, produção ou ORC do 43.

## Fora de escopo

SPED · apuração · ST/Difal/FCP · crédito de entrada · IPI tributado na NF e no FAT · exceção NCM na UX do setup.

## Emenda 2026-12-31

O grupo IPI não tributado do CRT 3 passou ao ADR-029. Esta ADR permanece a norma do setup, da vigência e da resolução SKU → setup → fallback CRT 1/4.

## Emenda 2026-12-31 — prévia da próxima NF

A aba Setup fiscal passa a mostrar, somente leitura, CFOP, CSOSN/CST, PIS/COFINS e IPI que a próxima NF leva. A prévia chama o resolvedor vigente, sem SKU. O rascunho não entra nessa prévia.

## Emenda 2027-01-01 — códigos na fonte

O setup deixa de pedir CST IPI, cEnq, CST IBS/CBS e cClassTrib só por digitação. A consulta usa catálogo local versionado a partir da fonte oficial: SVRS (CST/cClassTrib IBS/CBS) e MOC 7.0 (CST IPI e cEnq). O XML da NF-e desta onda permanece o mesmo. Alíquota legal do ano, fim dos defaults silenciosos e leiaute do Simples em março ficam para as ondas seguintes.

## Emenda 2027-01-01 — alíquotas do ano e classificação obrigatória no CRT 3

A NF-e de CRT 3 destaca IBS/CBS com a tabela legal da data de emissão: 2026 permanece ano-teste (UF 0,1%, município 0%, CBS 0,9%); 2027 usa UF 0,05%, município 0,05% e CBS 10,4%, com o redutor do cClassTrib e o grupo `gRed` quando a redução for maior que zero. CST e cClassTrib vazios deixam de virar `000`/`000001` em silêncio. CRT 3 só ativa e emite com classificação oficial apta para NF-e. A alíquota digitada de CBS fica como exceção; vazia usa a tabela do ano. `vNF`, pagamento, FAT e títulos continuam comerciais. `vItem` e `vNFTot` acompanham o comercial enquanto o destaque for teste. CRT 1 e 4 seguem sem grupo IBSCBS até 28/02/2027.

## Emenda 2027-01-01 — Simples a partir de 01/03/2027

O leiaute do CRT 1 a partir de 01/03/2027 passou ao ADR-030. MEI continua sem IBSCBS. Janeiro e fevereiro de 2027 não mudam a emissão do Simples.

## Emenda 2027-01-01 — ficha A4 do setup vigente

A aba Setup fiscal ganha **Imprimir ficha**: folha A4 só leitura da posição atual. A fonte é o mesmo resolvedor da prévia e da emissão, sem SKU na tabela principal. O rascunho não entra na foto. A ficha não grava seed, não mostra PFX nem senha do A1 e não altera XML, FAT ou títulos. Sem menu novo.

## Emenda 2027-01-01 — histórico do setup fiscal

A aba **Histórico** em Empresa lista, só leitura, os atos de setup fiscal. A fonte é a auditoria já gravada (`setup_fiscal.rascunho` e `setup_fiscal.ativar`) mais as vigências de `setups_fiscais` quando o seed criou o ativo sem evento. Não inventa ator antigo. O GET não grava seed. A tela Auditoria permanece para o administrador. Sem menu novo. Os próximos salvamentos passam a registrar CFOP, natureza, IPI e IBS/CBS no recorte de auditoria.

## Emenda 2027-01-01 — aptidão no cabeçalho da Empresa

A aptidão sai do cartão abaixo da ficha e passa ao cabeçalho, em texto humano, com `?` explicando a ficha mínima e o A1. O cálculo da API e o checklist do Painel permanecem. Sem menu novo.

## Aceite

- [x] CRT 4/1 emite como hoje (CSOSN 102 / PIS 07) após o seed  
- [x] Aba Setup fiscal grava rascunho e ativa vigência  
- [x] CRT 3 sem setup completo não emite  
- [x] XML de entrada permanece cópia  
- [x] SKU preenchido prevalece sobre o setup  
- [x] Dados operacionais (vendas, FAT, estoque) intactos  

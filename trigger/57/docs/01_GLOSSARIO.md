# Glossário — LITERP

Vocabulário **travado**. Usar estes termos em ADRs, backlog, API e UI.

| Dizer | Significa | Não dizer |
|-------|-----------|-----------|
| **LITERP** | Produto / sistema | “o ERP genérico”, “Flexo” |
| **Instalação** | Um deploy Docker (1 stack) | “ambiente” (reserve para stage) |
| **Empresa** | O único CNPJ desta instalação | “tenant”, “multi-EMP” |
| **Ambiente / stage** | `local` · `homolog` · `production` | “outra empresa” |
| **PAR** | Parceiro (fornecedor ou cliente) | “cadastro solto” |
| **Fornecedor** | PAR papel `FORNECEDOR` | misturar com cliente |
| **Cliente** | PAR papel `CLIENTE` | misturar com fornecedor |
| **SKU / Produto** | Item de mercadoria no padrão do sistema | “cProd do XML” (código do fornecedor) |
| **cProd** | Código do produto **no XML do emitente** | SKU interno |
| **De-para** | Ligação cProd ↔ SKU | “renomear produto” |
| **DF-e / Caixa** | Notas destinadas ao CNPJ via AN | “download Focus” |
| **Espelho** | Persistência do XML + metadados de entrada | “a NF inventada” |
| **Conferência** | Ato humano antes de lançar estoque | “auto-receber” |
| **MOV** | Movimento de estoque (única escrita de saldo) | “ajustar qtde na tabela” |
| **VEN-** | Venda / pedido de saída comercial | “OP”, “produção” |
| **FAT-** | Documento comercial/financeiro de faturamento | “a NF-e” |
| **DFS-** | Plano/execução do documento fiscal de saída | número SEFAZ inventado |
| **TIT-** | Título a pagar ou a receber | “boleto” (boleto = COB) |
| **COB-** | Cobrança bancária ligada a TIT | o próprio título |
| **BX-** | Baixa (quitação) de TIT | zerar saldo editando |
| **A1** | Certificado ICP-Brasil PKCS#12 da empresa | “senha do portal” |
| **Cofre** | Armazenamento cifrado do A1 | path em disco legível |
| **API CNPJ free** | Provedor público de dados cadastrais por CNPJ | “ReceitaWS pago obrigatório” |
| **Estoqueável** | Item da NF que **vai** para saldo | serviço / uso e consumo sem saldo de revenda |

## Prefixos de documento (canônicos)

| Prefixo | Objeto |
|---------|--------|
| `EMP-` | Empresa (singleton) |
| `PAR-` | Parceiro |
| `SKU-` / `PRD-` | Produto |
| `NFE-IN-` / `DFE-` | Documento fiscal de entrada / caixa |
| `MOV-` | Movimento de estoque |
| `VEN-` | Venda |
| `FAT-` | Faturamento |
| `DFS-` | Documento fiscal de saída |
| `TIT-` | Título |
| `COB-` | Cobrança |
| `BX-` | Baixa |
| `USR-` | Usuário |

## Frases proibidas na especificação

- “Lança estoque no upload”
- “Várias empresas no mesmo Literp”
- “Número da NF gerado pelo sistema como oficial”
- “Baixar o PFX pela API”
- “Editar saldo na tela de produto”

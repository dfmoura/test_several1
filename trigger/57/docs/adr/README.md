# ADRs — LITERP

Decisões arquiteturais. Status: Aceito | Proposto | Superseded.

| ADR | Título |
|-----|--------|
| [ADR_001](ADR_001_EMPRESA_UNICA_CNPJ.md) | Empresa única + CNPJ API free |
| [ADR_002](ADR_002_CERTIFICADO_A1.md) | Cofre A1 |
| [ADR_003](ADR_003_CAIXA_DFE_E_UPLOAD_XML.md) | Caixa DF-e + upload XML |
| [ADR_004](ADR_004_FORNECEDOR_DO_XML.md) | Fornecedor a partir do XML |
| [ADR_005](ADR_005_PRODUTO_DO_XML.md) | Produto a partir do XML NF-e |
| [ADR_006](ADR_006_ESTOQUE_ENTRADA.md) | Estoque na confirmação |
| [ADR_007](ADR_007_CLIENTE_FISCAL.md) | Cliente fiscal para NF-e |
| [ADR_008](ADR_008_VENDA_ESTOQUE.md) | Venda a partir do estoque |
| [ADR_009](ADR_009_FATURAMENTO_E_NFE.md) | Faturamento + NF-e saída |
| [ADR_010](ADR_010_NFSE_ENTRADA.md) | NFS-e entrada |
| [ADR_011](ADR_011_STACK_E_BOUNDARIES.md) | Stack e boundaries |
| [ADR_012](ADR_012_RBAC_SOD.md) | RBAC e SoD |
| [ADR_013](ADR_013_NFE_SEFAZ_SAIDA_LITE.md) | NF-e saída SEFAZ lite (BL-020) |
| [ADR_014](ADR_014_NFE_CANCELAMENTO_CCE.md) | Cancelamento 110111 + CC-e 110110 (BL-019) |
| [ADR_015](ADR_015_ESTOQUE_VOLUMES_ROLO.md) | Volumes (rolos) com qtde variável · saldo em UN (BL-022) |
| [ADR_016](ADR_016_MODELO_PRODUTO_ENTRADA.md) | Modelo comercial do produto na entrada (BL-026) |
| [ADR_017](ADR_017_ENTREGA_FRETE_SUPERFRETE.md) | Entrega na venda + frete terceiros SuperFrete (BL-028…031) + manual (BL-040) |
| [ADR_018](ADR_018_CHECKOUT_PUBLICO_COBRANCA_INTER.md) | Checkout público (tunnel) + pré-recebimento Inter Bolepix (BL-032…034) |
| [ADR_019](ADR_019_MFA_TOTP_AUTHENTICATOR.md) | MFA TOTP (Google Authenticator) opt-in + obrigatório por env (BL-039 · BL-044) |
| [ADR_020](ADR_020_SESSAO_ACESSO_EXCLUSIVA.md) | Sessão exclusiva (1 por usuário + teto + idle) sobre cookie Sanctum |
| [ADR_021](ADR_021_LICENCA_MENSALIDADE_INSTALACAO.md) | Licença/mensalidade da instalação (TRIGGER) + gate pós-MFA (BL-045) |
| [ADR_022](ADR_022_EMAIL_TRANSACIONAL_GMAIL.md) | E-mail transacional da instalação (Gmail) · From/Reply-To · BL-046 |

Alterar uma ADR aceita exige emenda datada ou nova ADR que a supersede — nunca editar história sem rastreio.

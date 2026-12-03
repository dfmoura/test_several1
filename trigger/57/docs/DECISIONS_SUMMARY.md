# Resumo das decisões (caminho escolhido)

Documento executivo. Detalhe nas ADRs.

| Tema | Opções consideradas | Escolha | Por quê |
|------|---------------------|---------|---------|
| Multi vs single empresa | Multi-EMP (43) × 1 CNPJ | **1 CNPJ / instalação** | Requisito + simplicidade lite |
| Stack | Nest/Go × Laravel+React | **Laravel + React + MySQL + Redis** | Fiscal BR + A1/OpenSSL + padrões validados |
| Runtime | Bare metal × Docker | **100% Docker Compose** | Reprodutibilidade e segurança |
| Entrada NF | Focus hub × DF-e+XML | **DF-e A1 + upload XML** | Empresa é dona do domínio de entrada |
| Estoque na entrada | Auto no upload × humano | **Humano confirma** | Integridade fiscal/operacional |
| Âncora de compra | OC obrigatória × NF | **NF confirmada (lite)** | Revenda sem burocracia de OC no MVP |
| Baixa estoque venda | No FAT × na NF oficial | **NF oficial** | Alinhado a boa prática fiscal |
| FAT vs SEFAZ | Esperar NF × paralelo | **FAT não espera SEFAZ** | Cobrança não trava |
| A1 storage | Disco × cofre cifrado | **Cofre cifrado, sem download** | Anti-exfiltração |
| CNPJ lookup | Pago × free | **API free-first** | Custo zero no MVP |
| NFS-e entrada | Ignorar × carregar | **Carregar sem estoque mercadoria** | Completo sem corromper revenda |
| Microserviços | Sim × monólito modular | **Monólito modular** | Otimização real no MVP |
| Código nesta pasta | MD → bootstrap | **BL-002 Feito** | Stack sobe; domínio na BL-003+ |
| Rolo × etiqueta | Fator RL no SKU × volume | **Volume com qtde variável; saldo UN** | NF prova 1000/500/550; ADR_015 |
| Laravel major | 11 × latest seguro | **Laravel 13** | Packagist bloqueou 11.x por advisories |
| Portas locais | Reusar 8043 × isolar | **8057 / 8050 / 33057** | Não colide com instalação 43 |

## Próximo passo recomendado

Operar cancelamento/CC-e já entregue (BL-019). Seguinte útil: **BL-018** (endurecer estorno comercial) ou ensaio homolog real de `cancelar-nf`. Manter `../43` intocado.

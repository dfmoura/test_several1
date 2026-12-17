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
| Frete na venda | WMS/ENT- × tipo na VEN | **tipo_entrega + SuperFrete só em TERCEIROS** | ADR_017; default RETIRAR preserva NF |
| Pagamento × FAT | TIT só pós-FAT × pré-recebimento | **Bolepix Inter na VEN libera FAT** | ADR_018; legado DISPENSADA |
| TIT × pré-pago | Sempre ABERTO × liquidar no FAT | **PAGA → TIT BAIXADO no FAT** | BL-042; DISPENSADA = ABERTO |
| Checkout cliente | Só ERP × link tunnel | **token público `/p/:token`** | frete (TERCEIROS) + cobrança |
| Credenciais SuperFrete/Inter | Só `.env` × UI | **cofre cifrado + fallback `.env`** (BL-043) | write-only · flag implantado |
| 2º fator no login | OAuth Google × SMS × TOTP | **TOTP Authenticator** | opt-in lab; obrigatório em prod (`AUTH_MFA_REQUIRED`); ADR-019 |
| Mensalidade instalação | Misturar com checkout × trilho próprio | **Licença isolada + Inter dono** | ADR-021; R$200/mês + implantação R$500 1ª + verbas |
| E-mail transacional | SMTP na UI × motor instalação × SES | **Gmail SMTP na instalação** | ADR-022; From=`MAIL_FROM_*`; Reply-To=`empresas.email`; lab=`log` |

## Próximo passo recomendado

Motor de e-mail pronto (BL-046). Lab: `MAIL_MAILER=log`. Nuvem: Gmail App Password no `.env.aws` quando for o 1º disparo (DANFE/XML ou checkout — BL seguinte). Produção: MFA + licença enforce; dono `PLATAFORMA` em `/plataforma/licenca`.

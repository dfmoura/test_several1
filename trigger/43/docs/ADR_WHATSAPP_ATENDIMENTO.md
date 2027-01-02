# ADR — Atendimento WhatsApp e pré-orçamento

**Status:** Aceito · **Data:** 2026-12-28  
**Norma:** `ADR_ORC_WHATSAPP_VIAZAP.md` · `LIGHTSAIL_E_FUTURO.md`  
**Escopo:** receber mensagens no WhatsApp da instalação e gerar pré-orçamento sem preço.

## Decisão

| Escolha | Motivo |
|---------|--------|
| Atendimento dentro do ERP | Usa cadastro, CEP/CNPJ, IA e MySQL que já existem. |
| WhatsApp por QR Code (Evolution) | Mesmo modo de conexão usado hoje; a equipe segue no celular. |
| Gateway enxuto em `whatsapp-gateway/`, numa VM própria de 2 GB | Isola a conexão do ERP. Mantém `POST /v1/messages`. |
| Fila própria `whatsapp` | Não atrasa as telas nem as tarefas do ERP. O worker só sobe com o atendimento ligado. |
| Desligado por padrão | Publicar o código não muda o comportamento atual. |

O envio da proposta continua igual. Na migração, só `VIAZAP_BASE_URL` e `VIAZAP_TOKEN` passam a apontar para o gateway novo.

Com o atendimento desligado, o menu **Pré-orçamentos** não aparece. Ele só entra na empresa definida em `WHATSAPP_EMPRESA_CODIGO`, e somente nos modos `teste` e `ativo`.

## Comportamento

- Cliente novo informa uso, tamanho, material (plástico ou papel), cores, acabamento, arte, quantidade e cadastro. Cliente existente pode repetir um pedido ou pedir uma etiqueta nova.
- A quantidade fica aberta: o cliente informa etiquetas ou rolos, sem mínimo e sem converter para 1.000 por rolo. "Não sei" em material, cores ou acabamento segue a conversa e deixa o item para o comercial.
- Acabamento pergunta só se tem ou não. O cadastro pede o CPF ou o CNPJ. No CPF, o nome pedido é o nome completo; no CNPJ, o responsável pelo contato. O WhatsApp é o da própria conversa.
- O pedido segue a estrutura do orçamento: cada etiqueta é um item; cada arte dessa etiqueta é um modelo com a sua quantidade. A conversa pergunta isso como etiqueta, arte e quantidade. O limite é 5 etiquetas e 8 artes por etiqueta; acima disso a equipe assume.
- Material, cores e acabamento informados pelo cliente não substituem a especificação de fábrica. Faca, papel do catálogo, cores e acabamento continuam no orçamento.
- O resultado é um pré-orçamento sem preço em **Comercial → Pré-orçamentos**. O comercial monta o orçamento no fluxo atual.
- A IA cadastrada em Administração ajuda a entender e a redigir. Sem IA, o roteiro fixo continua funcionando.
- Fornecedores e contatos internos não recebem resposta automática. No modo `teste`, eles simulam um cliente novo e o cadastro original não é alterado.
- O atendimento pausa por 12 horas quando o cliente pede uma pessoa, quando a equipe responde pelo celular ou quando o comercial assume a conversa.
- Documento já usado por outro parceiro não altera esse cadastro; o pré-orçamento chega para conferência.
- Mensagens são apagadas após 90 dias.

## Configuração no ERP

| Variável | Uso |
|----------|-----|
| `WHATSAPP_ATENDIMENTO_MODO` | `desligado`, `teste` ou `ativo` |
| `WHATSAPP_NUMEROS_TESTE` | Números liberados no modo teste, separados por vírgula |
| `WHATSAPP_NUMEROS_IGNORADOS` | Números que nunca recebem resposta automática |
| `WHATSAPP_WEBHOOK_SECRET` | Igual a `ERP_WEBHOOK_SECRET` do gateway |
| `WHATSAPP_GATEWAY_URL` / `WHATSAPP_GATEWAY_TOKEN` | Gateway do atendimento. Vazio usa `VIAZAP_*` |
| `WHATSAPP_EMPRESA_CODIGO` | Empresa que recebe os pré-orçamentos |
| `WHATSAPP_IA` | `false` desliga a IA no atendimento |

## Implantação

1. **Local.** Em `whatsapp-gateway/`, rode `./gerar-env.sh`, defina `ERP_WEBHOOK_URL=http://host.docker.internal:8043/api/v1/webhooks/whatsapp` e `GATEWAY_BIND=172.17.0.1`, e rode `docker compose up -d --build`. No `.env` do ERP, use modo `teste` e `WHATSAPP_GATEWAY_URL=http://host.docker.internal:8158`. Rode `make up` e conecte um número de teste em Pré-orçamentos, com um usuário que gerencia empresas, ou pelo `./conectar.sh` do gateway.
2. **ERP na AWS.** Publique o ERP com o atendimento desligado.
3. **VM do WhatsApp.** Lightsail Ubuntu de 2 GB em São Paulo, IP estático, portas 80 e 443, Docker e swap de 2 GB (`scripts/lightsail-setup-swap.sh`). Copie `whatsapp-gateway/`, rode `./gerar-env.sh`, preencha `DOMAIN`, `ACME_EMAIL` e `ERP_WEBHOOK_URL=https://flexoerp001.triggerti.com/api/v1/webhooks/whatsapp` e rode `./subir.sh`.
4. **Teste.** No `.env.aws` do ERP, ligue o modo `teste` com `WHATSAPP_GATEWAY_URL=https://<DOMAIN>` e `WHATSAPP_GATEWAY_TOKEN`. Rode `make up-aws`.
5. **Migração do envio.** Aponte `VIAZAP_BASE_URL` e `VIAZAP_TOKEN` para o gateway novo e limpe `WHATSAPP_GATEWAY_URL` e `WHATSAPP_GATEWAY_TOKEN` em `.env.aws` e em `apps/api/.env`. Mantenha o gateway antigo como reserva por alguns dias.
6. **Liberação.** Mude para `WHATSAPP_ATENDIMENTO_MODO=ativo`.

## Limites

A conexão por QR Code não é oficial e o número pode ser bloqueado pelo WhatsApp. O gateway envia no máximo 20 mensagens por minuto e o atendimento só responde a quem escreveu. O ERP pausa a conversa se ela passar de 60 respostas automáticas no mesmo minuto.

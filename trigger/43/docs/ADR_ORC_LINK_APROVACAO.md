# ADR — Link público de aprovação do orçamento (ORC)

**Status:** Aceito · **Data:** 2026-08-09 · emenda 2026-12-21 (complemento fiscal pós-aceite)  
**Norma:** `../32/APROVACAO_ORCAMENTO_CLIENTE.txt` · `../32/GERACAO_ORCAMENTO.txt` §6/§9 · protótipo `../33`  
**Escopo:** envio → link → aceite/recusa. **Fora:** WhatsApp API, PED, crédito, aceite manual gerente.

## Contexto

O 39 já persiste ORC em `RASCUNHO`/`CALCULADO` (editáveis). Falta o gatilho formal de aceite do cliente via link único — sem isso não há caminho seguro para PED.

## Decisão

| Escolha | Motivo |
|---------|--------|
| **Mesmo monólito** + rota SPA `/p/:token` | Um deploy; host oficial aponta para o mesmo app. Sem microserviço. |
| **Base URL configurável** `ORCAMENTO_PUBLIC_BASE_URL` | Local/ensaio: tunnel `flexorc`; **homolog/prod:** `https://flexoerp001.triggerti.com` (`ADR_HOST_INSTALACAO_FLEXOERP001`). |
| **Tabela `orcamento_links_aprovacao`** (1:1) | Token longo, validade, visualizações, `ativo`/`usado_em` — sem expor `id` sequencial. |
| **Destinatário = contato oficial autorizado** | Estudo §1.4 / §3.4: sem senha no link; identificação = canal + token. Proibido número/e-mail avulso no envio. Flag `parceiro_contatos.autorizado_aprovar`. |
| **Pré-condição: cadastro comercial do cliente** | Antes de gerar o link: identidade (tipo + CNPJ/CPF), endereço base, não-prospect, situação ativa. Motor: `ParceiroProntidaoProposta`. **Não** exige completude fiscal (IE/IBGE/finalidade) — isso fica no gate de NF. Rascunho/cálculo continua livre. |
| **Aviso fiscal interno, sem gate** | No envio, `GET …/destinatarios-aprovacao` também devolve `parceiro_fiscal` (`ParceiroFiscalRules`). UX avisa e aponta a aba Fiscal. **Não** impede gerar o link. |
| **Complemento do cliente só depois do aceite** | Aceite continua só nome + faixa. Depois, cartão opcional pede finalidade, e-mail da NF e IE se ainda vazios. Motor: `ParceiroComplementoFiscalAceite`. Não reabre a proposta, não altera status do ORC, não marca IE como OK. |
| **DTO só comercial no público** | Nunca custo, margem, comissão, imposto, gordura (estudo §3 · `ADR_ORC_GORDURA_COMERCIAL`). Página declara **quem** deve decidir. |
| **Clipboard + texto padrão + deep link do canal** | “Olá, [contato]! …” + botão Abrir WhatsApp/e-mail. E-mail automático: `ADR_ORC_EMAIL_PROPOSTA.md`. WhatsApp ViaZap: `ADR_ORC_WHATSAPP_VIAZAP.md` (fail-soft; clipboard intacto). |
| **Prévia interna ≠ link do cliente** | “Abrir proposta” no ERP abre `/orcamentos/{id}/proposta` (autenticado, `modo: preview`, sem decidir). Aprovar/recusar só em `/p/{token}`. |
| **Sem senha no link** | Estudo §3.4: atrito mataria adesão mobile; segurança = token longo + destinatário oficial + uso único. |
| **Sem host estático (R2/Pages) da proposta** | Fonte da verdade = ERP; aprovar/recusar atualiza o banco na hora. R2 só para anexos privados (futuro). |
| **URL da arte** | Retirada da superfície — ver `ADR_ORC_URL_ARTE.md` (legado no snapshot, sem UI). |
| **Sem PED automático** | Aceite grava status `APROVADO` + faixa; conversão PED é BL seguinte. |

## Quem pode aprovar (clareza operacional)

1. Comercial escolhe o **contato autorizado** do parceiro (WhatsApp ou e-mail).
2. Mensagem Ctrl+C é endereçada a essa pessoa.
3. Página pública: “enviada para aprovação de **X** — somente esta pessoa deve decidir”.
4. Aceite exige confirmação em 2 passos (nome + resumo da faixa).
5. Sem senha (adesão mobile); segurança = token + destinatário do cadastro + link único que some após decidir.

## Pré-condição de envio (cadastro do cliente)

Gate **duro** em `POST …/enviar-aprovacao` (depois do gate da EMP, antes do link), dono: `ParceiroProntidaoProposta`.

| Obrigatório | Fora deste gate |
|-------------|-----------------|
| Razão social / nome | IE, indIEDest, finalidade, regime |
| Tipo pessoa + CNPJ/CPF (ou ID estrangeiro) | Código IBGE, e-mail XML |
| Endereço base (logradouro, número, bairro, município, UF, CEP) | Limite de crédito, contas bancárias |
| Não prospect · situação ≠ INATIVO/BLOQUEADO | Completude fiscal para NF-e |

`GET …/destinatarios-aprovacao` devolve `parceiro_pronto` e `orcamento_pronto` (`{ apto, pendencias, bloqueios }`) para checklist no painel. UX: sem gerar link enquanto qualquer um estiver `apto = false`; links “Editar orçamento” e “Abrir cadastro do cliente”.

## Pré-condição de envio (documento)

Gate **duro** em `POST …/enviar-aprovacao` (depois do cadastro do cliente, antes do link), dono: `OrcamentoProntidaoProposta`. Só no **1º envio** e no **reenvio após recusa**. Lembrete (`ENVIADO`/`VISUALIZADO`) **não** reaplica — o documento já foi à rua.

| Obrigatório | Fora deste gate |
|-------------|-----------------|
| Condição + forma de pagamento (condição parseável pelo financeiro) | Frete / transportadora (“a definir” segue ADR) |
| Validade e prazo de entrega (> 0) | Vendedor (comissão é depois) |
| Snapshot com faixa qtde > 0 e valor > 0 | Observação, URL de arte |
| Toda posição persistida com cálculo | Completude fiscal / NF-e |
| Tipo homogêneo (não cessão; sem PA+SVC mistos) | Recalcular no envio (proibido) |
| Revenda: SKU `REV` ativo na mesma EMP | “Preço caro” — motor R1–R20 intacto |
| **Etiqueta:** faca declarada (mapa ou nova) | Geometria sozinha (medida/largura/puxada) |
| **Etiqueta:** spec mínima (papel, cores, tubete…) | Valor/prazo da faca nova; nomes das artes |
| **Etiqueta:** saída da bobina (`ESQUERDA`/`DIREITA`/`DEITADA`/`PE`) | Faca em serviço ou revenda |

Rascunho e cálculo continuam livres. Correção = editar + recalcular + salvar. Sem auto-preencher no clique.

## Máquina de estados (operacional)

```
RASCUNHO / CALCULADO  →  "Em preparação"     editável · excluível · cadastro pode estar incompleto
        │
        ▼  gate EMP + gate cadastro comercial + gate documento + destinatário
        ▼  enviar para aprovação (gera/reusa link)
ENVIADO / VISUALIZADO →  "Enviado p/ aprovação"  imutável
        │
        ├─ APROVAR  → APROVADO   (link inativo; pronto para PED futuro)
        └─ RECUSAR  → REPROVADO  (link inativo; editável → recalcula → reenvia)
```

| Status | Editar | Excluir | Link público |
|--------|--------|---------|--------------|
| RASCUNHO, CALCULADO | sim | sim | — |
| ENVIADO, VISUALIZADO | não | não | ativo até decidir/expirar |
| APROVADO | não | não | indisponível |
| REPROVADO | sim (vira CALCULADO) | sim | indisponível até novo envio |
| CANCELADO, VENCIDO | não | — | — |

Após recusar, GET do token responde **indisponível**. Após aprovar: se o PIX estiver pendente, `modo: pagamento`; senão, se ainda faltar dado fiscal que o cliente possa informar, `modo: complemento` (sem reabrir a proposta); senão **indisponível**.

A ficha do cliente e a prévia autenticada (`GET …/proposta-comercial`) trocam o título para **Proposta aprovada** (ou recusada) e a faixa da pessoa passa a dizer **Aprovado por**, com nome, função e data. É o mesmo lugar de “Aos cuidados de”; se o aprovador for outra pessoa, as duas linhas permanecem. Sem card novo, sem alterar a tabela. Sem IP, navegador, custo ou gordura. O link público não reabre a proposta; só a janela de PIX ou de complemento fiscal, quando couber.

## API

**Autenticada** (`orcamento.escrever` / `orcamento.ler`):

- `GET  /api/v1/orcamentos/{id}/destinatarios-aprovacao` → contatos elegíveis + `parceiro_pronto` + `orcamento_pronto` + `parceiro_fiscal` (aviso; não bloqueia)
- `POST /api/v1/orcamentos/{id}/enviar-aprovacao` → `{ parceiro_contato_id }` → `{ url, token, mensagem, canal_url, destinatario, … }` (422 se cadastro comercial **ou** documento incompleto; lembrete não reaplica o gate do documento)
- `GET  /api/v1/orcamentos/{id}/proposta-comercial` → mesma visão comercial, `modo: preview` / `somente_leitura` (não consome token, sem decidir)

**Pública** (throttle; sem Sanctum):

- `GET  /api/v1/publico/orcamentos/{token}` → proposta + `destinatario.instrucao`. Pós-aceite: `modo: pagamento` (PIX) ou `modo: complemento` (só dados fiscais faltantes; sem faixas)
- `POST /api/v1/publico/orcamentos/{token}/decidir` → `{ acao: APROVAR|RECUSAR, … }` — aceite **não** exige complemento fiscal
- `POST /api/v1/publico/orcamentos/{token}/complemento-fiscal` → `{ ie?, finalidade?, email_xml? }` só depois do aceite; só campo vazio da allowlist

## Consequências

- Nginx/Caddy: host `flexorc.*` serve o mesmo SPA; path `/p/*` e `/api/v1/publico/*`.
- DNS: `flexoerp001.triggerti.com` → Lightsail. Em homolog/prod: `ORCAMENTO_PUBLIC_BASE_URL=https://flexoerp001.triggerti.com`. Lab/ensaio: tunnel `flexorc` (`ADR_HOST_INSTALACAO_FLEXOERP001` · `ADR_ENSAIO_ASAAS_FLEXORC`).
- Nova versão após `REPROVADO` invalida link antigo (já inativo) e exige novo envio.
- PED / crédito / WhatsApp Business / object storage (R2) ficam explicitamente para BLs futuros.
- E-mail transacional ao enviar o link: `docs/ADR_ORC_EMAIL_PROPOSTA.md` (motor `MAIL_*` + Reply-To `empresas.email`).
- WhatsApp transacional (ViaZap): `docs/ADR_ORC_WHATSAPP_VIAZAP.md` (motor `VIAZAP_*`; fail-soft).
- Pós-aceite com adiantamento PIX: ver `docs/ADR_ORC_ADIANTAMENTO_PIX.md` (`financeiro_status`, COB, BankProvider). O status comercial permanece `APROVADO`; a BX libera prontidão financeira, não “reaprova” o ORC.
- Vocabulário: a página pública **não** é “webhook”; webhooks no ERP = Focus/banco/Meta.

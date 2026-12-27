# ADR — Link público de aprovação do orçamento (ORC)

**Status:** Aceito · **Data:** 2026-08-09 · emenda 2026-12-21 (complemento fiscal pós-aceite) · emenda 2026-12-23 (envio a prospect + cadastro no aceite)  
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
| **Pré-condição de envio: cadastro mínimo do prospect ou cadastro comercial do cliente** | Cliente já promovido: identidade (tipo + CNPJ/CPF), endereço base, situação ativa — motor `ParceiroProntidaoProposta::evaluateEnvio`. Prospect: nome, um canal (WhatsApp ou e-mail) e cidade/UF. **Não** exige CNPJ/endereço completo para gerar o link. Rascunho/cálculo continua livre. |
| **Cadastro comercial no aceite do prospect** | Aprovar exige identidade + endereço base e promove o **mesmo** PAR (`is_prospect=false`, `papel_cliente=true`). Recusar não pede cadastro. Dono: `ParceiroPromocaoAceite`. UF diferente da do orçamento, CNPJ/CPF já usado na EMP ou cadastro incompleto **não** gravam o aceite. |
| **Completar no painel de envio** | O comercial pode informar CNPJ/CPF e endereço no próprio orçamento (`POST …/completar-cadastro-cliente`) e enviar já como cliente. Mesmo PAR, mesmo código. |
| **Aviso fiscal interno, sem gate** | No envio, `GET …/destinatarios-aprovacao` também devolve `parceiro_fiscal` (`ParceiroFiscalRules`). UX avisa e aponta a aba Fiscal. **Não** impede gerar o link. |
| **Complemento fiscal do cliente só depois do aceite** | Cliente já completo: aceite com nome + faixa. Cliente novo: nome + faixa + CNPJ/CPF e endereço comercial. Depois, cartão opcional pede finalidade, e-mail da NF e IE se ainda vazios. Motor: `ParceiroComplementoFiscalAceite`. Não reabre a proposta, não altera status do ORC, não marca IE como OK. |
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

Gate **duro** em `POST …/enviar-aprovacao` (depois do gate da EMP, antes do link), dono: `ParceiroProntidaoProposta::assertEnvio`.

| Situação | Obrigatório no envio | Fora deste gate |
|----------|----------------------|-----------------|
| Prospect | Nome · WhatsApp ou e-mail · cidade/UF · situação ativa | CNPJ/CPF, endereço completo, IE, IBGE, finalidade |
| Cliente | Razão social · tipo + CNPJ/CPF (ou ID estrangeiro) · endereço base · situação ≠ INATIVO/BLOQUEADO | IE, indIEDest, finalidade, regime, IBGE, e-mail XML, crédito |

`GET …/destinatarios-aprovacao` devolve `parceiro_pronto` (envio), `cadastro_comercial` (completude para o aceite) e `orcamento_pronto`. UX: gerar link quando o envio estiver apto; se o comercial já tiver os dados, completa no painel sem sair do orçamento.

## Cadastro no aceite (prospect)

`POST …/decidir` com `APROVAR` exige `cadastro` quando `ParceiroProntidaoProposta::precisaCadastroNoAceite`. O DTO público traz `cadastro_aceite` (prefill do próprio PAR; sem dado de outro cadastro). Promoção e aceite na mesma transação, **antes** do PIX. Pedido só nasce depois da promoção (`PedidoService`).

| Bloqueio no aceite | Efeito |
|--------------------|--------|
| CNPJ/CPF inválido ou endereço incompleto | 422; link continua ativo |
| Documento já cadastrado em outro PAR da EMP | 422 genérico; comercial usa **Voltar para preparação**, troca o parceiro e reenvia |
| UF diferente da UF do cadastro no envio | 422; comercial reabre, recalcula e reenvia |

`POST …/reabrir-preparacao`: só `ENVIADO`/`VISUALIZADO` com parceiro ainda prospect. Invalida o link e volta a `CALCULADO`.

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
        ▼  gate EMP + gate de envio do parceiro + gate documento + destinatário
        ▼  enviar para aprovação (gera/reusa link)
ENVIADO / VISUALIZADO →  "Enviado p/ aprovação"  imutável
        │
        ├─ APROVAR  → APROVADO   (link inativo; prospect promove o mesmo PAR; pronto para PED)
        ├─ RECUSAR  → REPROVADO  (link inativo; editável → recalcula → reenvia)
        └─ VOLTAR À PREPARAÇÃO (só cliente novo) → CALCULADO (link inativo)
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

## Emenda 2026-12-27 — primeira coluna Etiquetas

Na ficha do cliente e no link enviado, a tabela de faixas da etiqueta sob medida começa por **Etiquetas** (quantidade da faixa). **Etiq. / por rolo** e **Rolos** continuam como leitura de embalagem. Serviço e revenda seguem com **Qtd**. Sem mudança de preço, aceite ou motor.

## API

**Autenticada** (`orcamento.escrever` / `orcamento.ler`):

- `GET  /api/v1/orcamentos/{id}/destinatarios-aprovacao` → contatos elegíveis + `parceiro_pronto` + `cadastro_comercial` + `cadastro_aceite` (prefill do próprio PAR) + `orcamento_pronto` + `parceiro_fiscal` (aviso; não bloqueia)
- `POST /api/v1/orcamentos/{id}/enviar-aprovacao` → `{ parceiro_contato_id }` → `{ url, token, mensagem, canal_url, destinatario, … }` (422 se envio do parceiro **ou** documento incompleto; lembrete não reaplica o gate do documento)
- `POST /api/v1/orcamentos/{id}/completar-cadastro-cliente` → promove o PAR do orçamento editável (`orcamento.escrever` e `parceiro.escrever`)
- `POST /api/v1/orcamentos/{id}/reabrir-preparacao` → prospect ainda aguardando cliente volta a `CALCULADO`
- `GET  /api/v1/orcamentos/{id}/proposta-comercial` → mesma visão comercial, `modo: preview` / `somente_leitura` (não consome token, sem decidir)

**Pública** (throttle; sem Sanctum):

- `GET  /api/v1/publico/orcamentos/{token}` → proposta + `destinatario.instrucao` + `cadastro_aceite` quando o PAR ainda precisa de documento e endereço. Pós-aceite: `modo: pagamento` (PIX) ou `modo: complemento` (só dados fiscais faltantes; sem faixas)
- `POST /api/v1/publico/orcamentos/{token}/decidir` → `{ acao: APROVAR|RECUSAR, cadastro?, … }` — aceite **não** exige complemento fiscal (IE/finalidade/e-mail XML). Prospect exige `cadastro` comercial (documento + endereço) no `APROVAR`.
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

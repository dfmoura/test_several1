# UX e jornadas — LITERP

**Status:** Aceito  
**Princípios:** [`ux/PRINCIPIOS_UX.md`](ux/PRINCIPIOS_UX.md)

---

## 1. Ideia de interface

Uma aplicação operacional **calma e direta**: poucas áreas de menu, empty states com próximo ato, progressive disclosure no fiscal.

### Menu canônico (MVP)

| Área | Telas |
|------|-------|
| Painel | Próximos passos (empresa, A1, primeira NF, primeira venda) |
| Empresa | Ficha fiscal · Certificado A1 · Integrações (frete/cobrança) · Parâmetros |
| Entradas | Caixa de NF · Upload XML · Conferências |
| Cadastros | Fornecedores · Clientes · Produtos |
| Estoque | Saldos · Movimentos |
| Vendas | Lista · Venda · Simular frete · Nova venda |
| Faturamento | Faturar · Documentos fiscais · Títulos |
| Sistema | Mensalidade · Segurança · Auditoria (leitura) · Backlog (leitura: demanda, início, fim, tempo e observação) · Licença (dono) |

## 2. Jornada 1 — Ativar empresa

1. Admin informa CNPJ.
2. Sistema consulta API free e preenche razão, fantasia, CNAE, endereço.
3. Admin completa IE, CRT, IM (se houver), e-mail/telefone, série NF-e.
4. Aba **Setup fiscal**: conferir seed Simples/MEI ou gravar CST/alíquotas com o contador e ativar. No CRT 3, IPI não tributado só ativa com CST e cEnq. No CRT 1, os campos do Simples (cAtivSN e alíquotas efetivas) podem ser gravados em janeiro; a NF só passa a levá-los em 01/03/2027. A prévia somente leitura mostra o que a próxima NF leva. **Imprimir ficha** abre a folha A4 da posição atual. A aba **Histórico** lista, só leitura, os atos do setup.
5. Salvar → o cabeçalho da Empresa mostra a aptidão em texto humano, com `?` explicando a ficha mínima e o A1. O checklist completo continua no Painel.
6. CTA claro: **Enviar certificado A1**.

## 3. Jornada 2 — A1

1. Upload PFX + senha (campos claros; senha nunca reexibida).
2. Feedback: vigente / a vencer / CNPJ divergente.
3. Sem botão de download.
4. Banner global se A_VENCER ou VENCIDO.

## 4. Jornada 3 — Primeira entrada NF-e

1. Entradas → **Carregar XML** (caminho principal; caixa do fisco é avançado).
2. Abrir documento em “Aguardando conferência” → preview: emitente, chave, totais, itens.
3. Confirmar → fornecedor + produtos + MOV → link para **Estoque**.
4. Opcional (ADR_015): declarar **rolos** por linha (Σ = qCom). Saldo continua em UN; cada rolo pode ter 1000, 500, 550…
5. Entrada **manual** no Estoque (AJUSTE) usa o **mesmo** bloco opcional de rolos — sem composição = flat como antes.
6. Caixa DF-e (recolhida): em local não busca SEFAZ; pasta lab opcional.

NFS-e: fluxo paralelo **sem** grade de produtos estoqueáveis (BL-007, congelado).

## 5. Jornada 4 — Cliente + venda

1. Cadastros → Cliente (CNPJ/API ou CPF manual fiscal). **Salvar cliente** fica no rodapé da ficha, no mesmo padrão de Produtos. Fornecedor usa o mesmo rodapé.
2. Checklist apto NF-e visível.
3. Opcional: Vendas → **Simular frete** com CEP e nº de rolos (estimativa; não gera VEN).
4. Vendas → Nova: selecionar cliente + itens com saldo. Salvar rascunho abre a aba **Venda**.
5. Bloquear qtde > saldo disponível.
6. Na Lista, o clique abre a aba **Venda** em altura cheia: itens, frete, cobrança, confirmar e faturar. **Voltar à lista** devolve a mesa inteira.
7. Confirmar venda → CTA **Faturar**.

## 6. Jornada 5 — Faturar

1. Preview: valores, condição, plano NF-e.
2. Confirmar → FAT criado; TIT gerados.
3. Emitir NF-e (ou ver prévia em local).
4. Quando autorizada: estoque baixado; DANFE/XML disponíveis.

## 7. Microcopy (diretrizes)

- Preferir “Confirmar entrada” a “Processar XML”.
- Preferir “Caixa de NF” a “DF-e destinadas”.
- Erros SEFAZ: mostrar código + mensagem humana + próximo passo.
- Nunca “sucesso” se parcial (ex.: FAT ok mas NF rejeitada) — dois status claros.

## 8. Acessibilidade e responsivo

- Desktop-first operacional; tabelas usáveis em notebook.
- Labels associados; foco visível; contraste AA.
- Mobile: consulta de saldos e status; atos pesados (conferência/A1) no desktop.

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
| Vendas | Nova venda · Lista |
| Faturamento | Faturar · Documentos fiscais · Títulos |
| Admin | Usuários · Auditoria (leitura) |

## 2. Jornada 1 — Ativar empresa

1. Admin informa CNPJ.
2. Sistema consulta API free e preenche razão, fantasia, CNAE, endereço.
3. Admin completa IE, CRT, IM (se houver), e-mail/telefone, série NF-e.
4. Salvar → checklist “empresa apta”.
5. CTA claro: **Enviar certificado A1**.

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

1. Cadastros → Cliente (CNPJ/API ou CPF manual fiscal).
2. Checklist apto NF-e visível.
3. Vendas → Nova: selecionar cliente + itens com saldo.
4. Bloquear qtde > saldo disponível.
5. Confirmar venda → CTA **Faturar**.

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

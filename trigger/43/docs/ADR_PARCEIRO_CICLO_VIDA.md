# ADR — Ciclo de vida do parceiro (PAR): situação · exclusão sem vínculo

**Status:** Aceito  
**Data:** 2026-12-23  
**Relacionada:** `ADR_PRODUTO_CICLO_VIDA.md` (mesmo padrão) · `MODELO_INSTALACAO_MULTI_EMPRESA.md`

---

## Decisão

| Caminho | Quando | Efeito |
|---------|--------|--------|
| **INATIVO / BLOQUEADO** | PAR já usado | Histórico preservado. Preferir sempre a excluir. |
| **Exclusão (soft-delete)** | Somente PAR **sem nenhum vínculo** | Sai das listas e buscas; `situacao=INATIVO`; `cnpj_cpf` é liberado; **código permanece reservado**. |

**Hard-delete pela tela/API: proibido.** Parte das FKs para `parceiros` é `nullOnDelete`: o banco apagaria a referência em silêncio (ex.: fornecedor do lote).

### Diferença em relação ao produto

O unique `(empresa_id, cnpj_cpf)` e as validações de cadastro/importação incluem soft-deleted. Sem limpar o documento, o mesmo CNPJ/CPF nunca mais poderia ser cadastrado. O valor original fica em `audit_logs.de` (`EXCLUIR`).

---

## Gate

`GET /parceiros/{id}/exclusao-preflight` → `{ pode_excluir, bloqueios[], mensagem }`.

- Bloqueia qualquer FK de `ParceiroExclusaoService::VINCULOS` e dois vínculos em JSON: `orcamentos.input_snapshot.transportador_id` e `estoque_ajustes.lote_payload[].fornecedor_id`.
- **Documento já excluído também bloqueia** (ex.: rascunho de ORC): o histórico dele ainda aponta para o PAR.
- Contatos, contas, endereços de entrega e histórico fiscal são partes do cadastro: não bloqueiam e permanecem com o registro excluído.
- FK nova para `parceiros` exige decisão explícita: `VINCULOS` ou `SATELITES` (há teste de guarda). Referência nova em JSON precisa de checagem própria.

---

## API / permissão

- `GET /parceiros/{parceiro}/exclusao-preflight` — `parceiro.escrever`
- `DELETE /parceiros/{parceiro}` — `parceiro.escrever` · trava o PAR e reavalia na mesma transação · audit `EXCLUIR`
- Isolamento: `assertEmpresa` + EMP do contexto

## UX

Botão **Excluir** na ficha do parceiro (aberta pela lista), desabilitado quando há vínculo, com os motivos e a orientação para **Inativo**. Sem botão por linha: exigiria avaliar os vínculos da lista inteira.

---

## Rastreio no código

- Service: `ParceiroExclusaoService`
- API: `ParceiroController::exclusaoPreflight` · `destroy`
- Web: `ParceiroFormPage`
- Teste: `tests/Feature/ParceiroExclusaoTest.php`

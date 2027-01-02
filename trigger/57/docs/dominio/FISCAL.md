# Domínio — Fiscal (entrada e saída)

**ADRs:** ADR_002 · ADR_003 · ADR_009 · ADR_010 · ADR_028 · ADR_029

## Entrada

- NF-e: DF-e e/ou XML → espelho → conferência.
- NFS-e: XML → espelho → prestador (sem estoque mercadoria).
- Destinatário/tomador deve ser o CNPJ da instalação.
- XML soberano: o setup fiscal não recalcula imposto de compra.

## Saída

- Apenas NF-e de mercadoria no MVP de revenda.
- Tributação: SKU (exceção) → setup fiscal vigente → fallback CRT 1/4 (CSOSN 102). CRT 2/3 sem setup completo não emite. Sem alíquota inventada.
- A aba Setup fiscal mostra a prévia da próxima NF com o mesmo resolvedor, sem SKU. O rascunho não altera essa prévia.
- **Imprimir ficha** gera a folha A4 só leitura da posição atual. A foto usa o setup ativo; o rascunho só aparece como aviso.
- A aba **Histórico** mostra quando o setup foi salvo ou ativado, quem fez e um resumo dos códigos. Seed sem auditoria aparece como vigência, sem inventar ator.
- CST IPI, cEnq, CST IBS/CBS e cClassTrib saem da consulta de catálogo oficial; o contador escolhe na lista.
- CRT 3 destaca IBS/CBS com a tabela legal do ano e a classificação do setup/SKU. Sem CST/cClassTrib a emissão bloqueia. O destaque não entra em vNF nem no total a pagar nesta onda.
- CRT 1 até 28/02/2027 e CRT 4 em qualquer data seguem sem IBSCBS. A partir de 01/03/2027 o CRT 1 informa cAtivSN, CST, cClassTrib e gTribSN com alíquotas efetivas do contador (ADR-030).
- IPI: CRT 1/2/4 sem grupo na NF. CRT 3 não tributado exige CST + cEnq do contador e emite IPINT com `vIPI 0.00`. IPI tributado permanece bloqueado até o FAT alinhar.
- Emissor: stub (local) / SEFAZ direto com A1 (homolog/prod).
- Numeração oficial só na resposta do autorizador.
- SAIDA_VENDA só com DFS AUTORIZADO oficial.

## Proibido

Inventar nfeProc · misturar entrada com DFS · Focus como dono da entrada · exfiltração A1.

## Cancelamento e CC-e (BL-019 / ADR_014)

- Cancelamento SEFAZ `110111`: justificativa ≥15, prazo 24h, DFS `CANCELADO`, estorna `SAIDA_VENDA`.
- CC-e `110110`: texto ≥15, seq 1–20; não mexe estoque nem FAT.
- Lab local: cancelamento sem SOAP (treino); não inventa protocolo SEFAZ.
- Estorno comercial do FAT só com DFS ≠ `AUTORIZADO` (inclui `CANCELADO`).

## Evolução (não MVP)

Inutilização, DEV- ponta a ponta, NFS-e de saída (se a empresa também prestar serviço) — backlog / nova ADR.

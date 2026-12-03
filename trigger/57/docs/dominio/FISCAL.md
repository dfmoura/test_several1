# Domínio — Fiscal (entrada e saída)

**ADRs:** ADR_002 · ADR_003 · ADR_009 · ADR_010

## Entrada

- NF-e: DF-e e/ou XML → espelho → conferência.
- NFS-e: XML → espelho → prestador (sem estoque mercadoria).
- Destinatário/tomador deve ser o CNPJ da instalação.

## Saída

- Apenas NF-e de mercadoria no MVP de revenda.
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

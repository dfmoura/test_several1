-- V006: Inscrição estadual no pré-cadastro de tomadores (aditivo — sem perda de dados)
-- Dado mestre de cadastro; NÃO entra no XML DPS da NFS-e Nacional (que usa IM, não IE).

ALTER TABLE tomador_cadastro
  ADD COLUMN IF NOT EXISTS inscricao_estadual VARCHAR(30);

-- V005: Persistir motivo de rejeição SEFIN na DPS (aditivo — sem perda de dados)
ALTER TABLE dps
  ADD COLUMN IF NOT EXISTS last_error TEXT;

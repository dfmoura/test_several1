# Runbook operacional — LITERP

## Subir / descer

```bash
make up
make health
make down
```

(Alvos existem após BL-002.)

## Incidentes comuns

| Sintoma | Verificação | Ação |
|---------|-------------|------|
| “Senha A1 incorreta” | OpenSSL legacy no container | Conferir `OPENSSL_CONF` |
| DF-e não atualiza | Empresa · A1 apto · worker · stage | `make dfe-check`; `make logs worker`; um re-sync |
| Empresa não cadastrada | Sem linha em `empresas` | UI Empresa → salvar CNPJ |
| A1 pendente | Sem PFX ou CNPJ divergente | UI Certificado A1 |
| Homolog sem NF real | AN homolog ≠ produção | upload XML **ou** virada consciente `ERP_STAGE=production` |
| cStat 656 | Consumo indevido | aguardar cooldown (`DFE_COOLDOWN_656_MIN`); não martelar |
| NF rejeitada | cStat + mensagem DFS | Corrigir cadastro; reemitir mesma ref |
| Saldo não bate | MOV do documento | Nunca editar saldo; ajuste só BL inventário |
| Upload XML falha | tamanho / encoding / schema | Validar arquivo no portal; reenviar |

## Rotina

- Diário: fila ok, disco, banner A1.
- Semanal: backup restore spot-check (homolog).
- Mensal: revisar usuários e SoD.

## Contato de escalação

Definir no deploy do licenciado (TI + contador).

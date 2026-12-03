# Piloto — Emitir NF-e SEFAZ homolog (LITERP)

**Norma:** padrão `../43` ADR_EMISSAO_NFE_SEFAZ_DIRETO · BL-020  
**Não toca** `../43`.

## 1. Ambiente

```env
ERP_STAGE=homolog
NFE_DRIVER=sefaz
DFE_DRIVER=sefaz
FISCAL_EMISSOR=sefaz
A1_EXIGE_CNPJ_IDENTICO=true
```

Compose precisa desses vars no serviço `api` (já mapeados). Depois: `docker compose up -d api worker scheduler`.

**CRT da empresa** deve bater com a RF (MEI=4 · Simples=1 · Normal=3). Rejeição 738 = CRT errado.

Ensaio sem SEFAZ (pipeline completo fake): `NFE_DRIVER=fake` (qualquer stage).

```bash
make up
docker compose exec api php artisan migrate --force
docker compose exec api php artisan nfe:serie status
```

**Pronto para emitir SEFAZ = SIM** exige A1 apto (CNPJ = empresa) + stage homolog/prod.

### Seed numeração (CNPJ já emitiu fora)

```bash
docker compose exec api php artisan nfe:serie seed --ultimo=1234 --serie=1
```

## 2. Ciclo na UI

1. **Entradas** → carregar XML → confirmar → estoque  
2. **Clientes** apto · **Vendas** → faturar  
3. **Títulos / NF-e** → botão **Emitir NF-e (SEFAZ homolog)**  
4. Após **AUTORIZADO** → **Ver DANFE** (imprimir/PDF) + **Baixar XML** (`nfeProc`)  

4. Status `AUTORIZADO` + chave/protocolo · estoque baixado  

Local: o botão principal é **Autorizar NF (lab local)**; “Só prévia” não baixa estoque.

## 3. Falhas comuns

| Sintoma | Ação |
|---------|------|
| SEFAZ indisponível | `ERP_STAGE=homolog` |
| A1 não apto | Certificado com CNPJ idêntico |
| URLs SEFAZ | UF da empresa (MG/SP/PR/RS/SVRS) |
| Numeração duplicada | `nfe:serie seed --ultimo=…` |

## 4. Fora deste piloto

Entrada DF-e AN: `ERP_STAGE=homolog` + A1 + **Atualizar do fisco** (ou `DFE_DRIVER=fake` para ensaio).  
Pré-voo: `make dfe-check` (empresa · A1 · bloqueio · NSU). Homolog **não** traz NF comercial real — use upload XML ou `ERP_STAGE=production` (virada consciente, padrão 43).  
Cancel/CC-e: BL-019 feito (`cancelar-nf` / `carta-correcao`, prazo 24h). Ainda fora: NFS-e saída (BL-007).

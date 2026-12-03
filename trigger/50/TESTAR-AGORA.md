# Pronto para testar — Funil Empresas (matriz + filial)

## Abrir agora

**http://localhost:8097/**

| Papel | Usuário | Senha |
|-------|---------|-------|
| Admin | `admin` | `admin123` |

**Ctrl+F5** (obrigatório · cache `osb50-104`).  
Se pedir sessão ativa → **Encerrar sessão anterior e entrar**.

---

## Checklist

### Início (matriz e filial)
1. KPI **Empresas** (antes “Vencedores”) · dual **Local · Fora**
2. Hint com total: `N CNPJ · local × fora` (ou `OSB × fora` na matriz)
3. Taxa: `N emp. · X% local`
4. Tooltip do card: funil Homologadas → Empresas → Local/Fora

### Consolidado (só matriz)
1. Menu **Consolidado** · ordem: Homologadas → Empresas → Local → Fora
2. Mesmo critério do KPI Empresas

### Distribuição geográfica (só filial)
1. Hint do mapa: *Mapa = contratações · KPI Empresas = CNPJ*
2. Footer do mapa com a mesma distinção no title

---

## Health

http://localhost:8097/api/health

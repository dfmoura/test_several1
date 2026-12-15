# Pronto para testar na nuvem — Homologadas por porte

## URL

**https://licitacoes.osbrasiluberlandia.org/**

| | |
|---|---|
| Login | usuário admin de **produção** (não use `admin123` de lab) |
| Cache | **Ctrl+F5** obrigatório · assets `osb50-135` |
| Health | https://licitacoes.osbrasiluberlandia.org/api/health → `fase: 9`, `power_bi: false` |

---

## 1) Publicar

**Já publicado nesta sessão** (`./scripts/deploy-cloud.sh` · `osb50-135` no ar).

Se precisar republicar:

```bash
cd /home/dfmoura/Documents/test_several1/trigger/50
./scripts/deploy-cloud.sh
```

O script:
1. Conecta na Lightsail (`ubuntu@18.228.153.43`)
2. Faz backup tar dos arquivos estáticos na VM
3. Faz **rsync** do código (preserva `.env` e `data/`)
4. Rebuild: `docker compose … --profile https up -d --build`
5. Valida health interno + público + presença de `osb50-135` / filtro porte

Chave padrão: `/home/dfmoura/Documents/sistemas/osb/LightsailDefaultKey-sa-east.pem`

---

## 2) Conferir na nuvem (após o deploy)

No HTML da home deve aparecer:

- `osb50-135`
- `ind-evo-plot` (colunas em pé na Evolução por porte)
- `ind-filtro-porte`
- `Evolução por porte`

```bash
curl -sf https://licitacoes.osbrasiluberlandia.org/api/health
curl -s https://licitacoes.osbrasiluberlandia.org/ \
  | grep -oE 'osb50-[0-9]+|ind-filtro-porte|ind-pane-evolucao|Evolução por porte' \
  | sort -u
```

---

## 3) Roteiro funcional

### Matriz
1. Login → filtro de visão **Matriz OSB**
2. **Início**
3. Card **Rede geográfica** (mapa amplo)
4. Filtro **Porte** + toggle **Quantidade/Valor**
5. Aba **Evolução por porte**

### Filial
1. Visão **OSB UBERLÂNDIA/MG** (ou outra com UASGs)
2. Abas **Comparativos · Mapa · Evolução por porte**
3. Porte **ME** → mapa e evolução restringem
4. Alternar **Valor**

### Esperado
- KPIs do topo só mudam com **período** (porte não distorce)
- Porte aplica-se a mapa + análise + evolução
- Sem tela em branco / sem erro 500 nas APIs

---

## 4) Lab local (opcional)

**http://localhost:8097/** · `admin` / `admin123` · Ctrl+F5  

Útil se a VM estiver inacessível; a nuvem é a fonte de verdade do teste.

---

## Se algo falhar

| Sintoma | Ação |
|---------|------|
| UI antiga / sem Porte | Rodar `./scripts/deploy-cloud.sh` + Ctrl+F5 |
| SSH “unreachable” | Rodar o script no terminal do host (não no sandbox) |
| Health 502 | `docker compose … logs --tail=80 app` na VM |
| Evolução vazia | Trocar período / filial com homologadas |

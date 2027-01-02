# Reta Etiquetas

Site institucional local da Reta Etiquetas, reconstruído a partir de [retaetiquetas.lovable.app](https://retaetiquetas.lovable.app/).

O projeto é estático: Astro, TypeScript e Tailwind CSS. Não há banco de dados. Os pedidos de orçamento abrem o WhatsApp com a mensagem pronta.

## Como executar com Docker

Produção local, servida pelo Nginx:

```bash
docker compose up --build -d
```

O site fica em [http://localhost:8080](http://localhost:8080).

Desenvolvimento, com recarga automática:

```bash
docker compose --profile dev up --build dev
```

O ambiente de desenvolvimento fica em [http://localhost:4321](http://localhost:4321).

Para encerrar:

```bash
docker compose --profile dev down
```

## URL pública

Sitemap, canonical e Open Graph usam `SITE_URL`. Copie `.env.example` se for publicar em outro domínio e informe o valor no build:

```bash
SITE_URL=https://www.exemplo.com.br docker compose up --build -d
```

## Organização

- `src/data`: empresa, menu e conteúdo da página inicial
- `src/content/products`: uma ficha JSON por produto
- `src/pages`: rotas do site
- `src/assets/images`: imagens otimizadas no build

Telefone, e-mail, endereço, CNPJ, razão social e data de fundação ficam em `src/data/company.ts`. Os anos de mercado e o ano do copyright são calculados automaticamente a partir dessa data e do calendário de Brasília. O telefone exibido no topo liga para o número fixo correspondente.

## Comandos locais, sem Docker

Use apenas se o Node 22 já estiver instalado na máquina:

```bash
npm install
npm run dev
npm run check
npm run build
```

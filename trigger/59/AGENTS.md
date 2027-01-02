# Desenvolvimento

Este site deve ser executado com Docker.

Produção local:

```bash
docker compose up --build -d
```

Desenvolvimento:

```bash
docker compose --profile dev up --build dev
```

Não inicie o servidor Astro no host como caminho padrão.

## Documentação

- Astro: https://docs.astro.build
- Rotas: https://docs.astro.build/en/guides/routing/
- Content collections: https://docs.astro.build/en/guides/content-collections/
- Tailwind: https://docs.astro.build/en/guides/styling/

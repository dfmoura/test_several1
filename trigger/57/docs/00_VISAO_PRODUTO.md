# Visão de produto — LITERP

**Status:** Canônico  
**Data:** 2026-11-13  
**Produto:** LITERP · **Instalação de especificação:** `trigger/57`

---

## 1. Problema

Empresas de **compra e revenda** (distribuição, atacado leve, comércio B2B) precisam:

- cadastrar a própria empresa com dados fiscais corretos;
- receber NF-e/NFS-e do fornecedor;
- transformar XML em cadastro (fornecedor/produto) e estoque;
- vender o que tem em saldo;
- faturar e emitir NF-e de saída.

ERPs genéricos são pesados (produção, multi-empresa, módulos que nunca usam). Planilhas + upload manual no portal SEFAZ não fecham o ciclo operacional.

## 2. Proposta de valor

> **LITERP** = o menor sistema completo que cobre **compra → estoque → venda → faturamento fiscal**, com **uma empresa por instalação**, **100% dockerizado** e **segurança de certificado A1 de nível profissional**.

| Promessa | Como |
|----------|------|
| Lite | Só o núcleo compra/revenda; zero OP/BOM/orçamento industrial |
| Rápido de implantar | CNPJ → API free → ficha; A1; primeira NF-e em horas, não semanas |
| Fiscalmente respeitoso | Padrões NFe/NFSe, PAR fiscal, NCM/CFOP, sem inventar número SEFAZ |
| Seguro | Cofre A1, secrets, RBAC/SoD, containers hardenados |
| Otimizado | Single-tenant, índices claros, jobs assíncronos para DF-e |

## 3. Persona e contexto

| Persona | Precisa |
|---------|---------|
| Dono / admin da empresa | Subir o sistema, cadastrar CNPJ, A1, usuários |
| Compras / estoque | Carregar NF, conferir, lançar estoque |
| Comercial / faturamento | Cliente fiscal, venda, FAT, NF-e |
| Contador (apoio) | Conferir dados fiscais; não opera o dia a dia no ERP |

**Não** é para: gráfica com industrialização, prestador puro de serviço, holding multi-CNPJ na mesma stack.

## 4. Escopo MVP (obrigatório)

1. Cadastro da **única** empresa (CNPJ + API free + campos fiscais).
2. Certificado **A1** no cofre.
3. Carregar **NF-e** e **NFS-e** emitidas contra o CNPJ (DF-e A1 e/ou upload XML).
4. A partir do XML: **fornecedor** (padrão fiscal) e, na NF-e, **produto**.
5. Gerar **estoque** para itens marcados como estoqueáveis.
6. Cadastro de **cliente** apto a receber NF-e.
7. **Venda** a partir do estoque → **faturamento** → plano de emissão NF-e.

## 5. Anti-escopo (explícito)

- Multi-empresa na mesma instalação.
- Produção, OP, apontamento, BOM.
- Orçamento paramétrico / motor de preço industrial.
- Focus NFe como dono de entrada (entrada = DF-e + XML local).
- Contabilidade, SPED, apuração de impostos no ERP.
- E-commerce, marketplace, app mobile nativo (fase futura opcional).
- Multi-depósito avançado / picking WMS (fase futura).

## 6. Critério de sucesso do produto

Uma empresa de revenda consegue, em homologação:

1. Cadastrar-se com CNPJ válido preenchido via API.
2. Subir A1 e ver status `VIGENTE`.
3. Importar uma NF-e de compra (upload ou DF-e).
4. Confirmar fornecedor + produtos + entrada de estoque.
5. Cadastrar um cliente e emitir uma venda faturada (prévia/homolog SEFAZ).

## 7. Relação com o exemplo `../43`

| | FLEXOERP / 43 | LITERP / 57 |
|--|---------------|-------------|
| Modelo | Multi-EMP / fatia comercial SaaS | **1 EMP = 1 instalação** |
| Domínio | Gráfica + ORC + produção | **Compra e revenda** |
| Papel desta pasta | Código + ADRs vivos | **Só especificação MD** |
| Reuso | Padrões (A1, XML, FAT≠NF, MOV) | Inspiração; **sem copiar código** |

## 8. Princípio de engenharia

Recomendar e decidir sempre o caminho **mais simples que ainda seja correto fiscalmente e seguro**. Preferir:

- menos entidades;
- um escritor por ledger (estoque, financeiro, fiscal);
- humano no loop em atos irreversíveis;
- Docker como única forma de subir o produto.

import { getCollection, getEntry, type CollectionEntry } from 'astro:content';

export type Product = CollectionEntry<'products'>;

export async function getProducts(): Promise<Product[]> {
  const products = await getCollection('products');
  const ids = new Set(products.map((product) => product.id));

  for (const product of products) {
    if (product.data.slug !== product.id) {
      throw new Error(`O slug de ${product.id} precisa coincidir com o nome do arquivo.`);
    }

    for (const related of product.data.related) {
      if (!ids.has(related.id)) {
        throw new Error(`Produto ${product.id} referencia um item inexistente: ${related.id}`);
      }
    }
  }

  return products.sort((a, b) => a.data.title.localeCompare(b.data.title, 'pt-BR'));
}

export async function getProduct(slug: string): Promise<Product> {
  const product = await getEntry('products', slug);

  if (!product) {
    throw new Error(`Produto não encontrado: ${slug}`);
  }

  return product;
}

export async function getRelatedProducts(product: Product): Promise<Product[]> {
  const related = await Promise.all(
    product.data.related.map(async (reference) => {
      const entry = await getEntry(reference);
      if (!entry) {
        throw new Error(`Relacionado não encontrado: ${reference.id}`);
      }
      return entry;
    }),
  );

  return related;
}

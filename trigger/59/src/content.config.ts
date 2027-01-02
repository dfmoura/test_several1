import { defineCollection, reference } from 'astro:content';
import { glob } from 'astro/loaders';
import { z } from 'astro/zod';

const products = defineCollection({
  loader: glob({ pattern: '**/*.json', base: './src/content/products' }),
  schema: z.object({
    slug: z.string(),
    group: z.enum(['Etiquetas', 'Ribbons', 'Rótulos']),
    seoTitle: z.string(),
    seoDescription: z.string(),
    eyebrow: z.string(),
    title: z.string(),
    lead: z.string(),
    image: z.string(),
    sections: z.array(
      z.object({
        heading: z.string(),
        body: z.string().optional(),
        bullets: z.array(z.string()).optional(),
      }),
    ),
    specs: z
      .array(
        z.object({
          label: z.string(),
          value: z.string(),
        }),
      )
      .optional(),
    related: z.array(reference('products')),
  }),
});

export const collections = { products };

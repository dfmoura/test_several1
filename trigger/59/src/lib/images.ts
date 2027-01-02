import type { ImageMetadata } from 'astro';

const modules = import.meta.glob<{ default: ImageMetadata }>(
  '../assets/images/*.{png,jpg,jpeg,webp}',
  { eager: true },
);

export function imageByFile(file: string): ImageMetadata {
  const match = Object.entries(modules).find(([path]) => path.endsWith(`/${file}`));

  if (!match) {
    throw new Error(`Imagem não encontrada: ${file}`);
  }

  return match[1].default;
}

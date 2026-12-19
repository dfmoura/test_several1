/**
 * Resolução canônica de arte por modelo (`arte_url`).
 * http(s) externo, path público, path autenticado ou ref `orc-arte:{emp}/{uuid}.ext`.
 * Usado pelo overlay e pela Ficha da OP (páginas de arte).
 */
import { getEmpresaId, getToken } from './api';

export type ResolvedArte =
  | { kind: 'svg'; markup: string; bytes: number }
  | { kind: 'raster'; src: string; revoke: boolean; bytes: number };

export type ArteMedidaSalva = {
  largura: number;
  altura: number;
  /**
   * Unidade do arquivo. Raster e SVG com width/height (mesmo sem sufixo) = px.
   * SVG só com viewBox fica sem unidade: são coordenadas do desenho, não pixels.
   */
  unidade: string;
};

function isHttpUrl(value: string): boolean {
  return /^https?:\/\//i.test(value);
}

function isInternalRef(value: string): boolean {
  return value.startsWith('orc-arte:');
}

function isPublicArtePath(value: string): boolean {
  return value.includes('/publico/orcamentos/') && value.includes('/arte/');
}

function isAuthArtePath(value: string): boolean {
  return (
    value.startsWith('/api/v1/orc-arte-modelos/') || value.startsWith('/orc-arte-modelos/')
  );
}

function parseInternalRef(ref: string): { empresa: number; arquivo: string } | null {
  const m = /^orc-arte:(\d+)\/([0-9a-f-]+\.(?:svg|png|jpe?g|webp))$/i.exec(ref.trim());
  if (!m) return null;
  return { empresa: Number(m[1]), arquivo: m[2].toLowerCase() };
}

function looksLikeSvg(url: string, contentType?: string | null): boolean {
  if (/\.svg(\?|#|$)/i.test(url) || url.includes('image/svg')) return true;
  if ((contentType ?? '').includes('svg')) return true;
  return false;
}

/** Remove scripts / handlers; SVG de arte comercial (Corel etc.). */
export function sanitizeSvgMarkup(raw: string): string {
  let s = raw.replace(/<!DOCTYPE[^>]*>/gi, '');
  s = s.replace(/<\?xml[^>]*\?>/gi, '');
  s = s.replace(/<script[\s\S]*?<\/script>/gi, '');
  s = s.replace(/\son[a-z]+\s*=\s*("[^"]*"|'[^']*'|[^\s>]+)/gi, '');
  s = s.replace(/javascript:/gi, '');
  return s.trim();
}

function authFetchHeaders(): Record<string, string> {
  const headers: Record<string, string> = {
    Accept: 'image/svg+xml,image/*,application/octet-stream,*/*',
  };
  const token = getToken();
  if (token) headers.Authorization = `Bearer ${token}`;
  const emp = getEmpresaId();
  if (emp) headers['X-Empresa-Id'] = String(emp);
  return headers;
}

function toFetchUrl(pathOrUrl: string): string {
  if (isHttpUrl(pathOrUrl) || pathOrUrl.startsWith('/api/')) return pathOrUrl;
  if (pathOrUrl.startsWith('/')) return `/api/v1${pathOrUrl}`;
  return `/api/v1/${pathOrUrl}`;
}

export async function resolveArte(url: string | null | undefined): Promise<ResolvedArte | null> {
  const raw = (url ?? '').trim();
  if (!raw) return null;

  let fetchUrl: string | null = null;
  let skipAuth = false;

  if (isHttpUrl(raw) || isPublicArtePath(raw)) {
    fetchUrl = raw.startsWith('/') ? raw : raw;
    skipAuth = isPublicArtePath(raw) || isHttpUrl(raw);
  } else if (isInternalRef(raw)) {
    const parsed = parseInternalRef(raw);
    if (!parsed) return null;
    fetchUrl = `/api/v1/orc-arte-modelos/${parsed.empresa}/${parsed.arquivo}`;
  } else if (isAuthArtePath(raw)) {
    fetchUrl = toFetchUrl(raw);
  } else {
    return null;
  }

  const response = await fetch(toFetchUrl(fetchUrl), {
    headers: skipAuth ? { Accept: '*/*' } : authFetchHeaders(),
  });
  if (!response.ok) throw new Error(`Erro ${response.status}`);

  const ctype = response.headers.get('content-type');
  const isSvg = looksLikeSvg(fetchUrl, ctype) || looksLikeSvg(raw, ctype);

  if (isSvg) {
    const buf = await response.arrayBuffer();
    const text = new TextDecoder('utf-8').decode(buf);
    if (!text.toLowerCase().includes('<svg')) {
      const blob = new Blob([buf], { type: ctype ?? 'image/svg+xml' });
      return {
        kind: 'raster',
        src: URL.createObjectURL(blob),
        revoke: true,
        bytes: buf.byteLength,
      };
    }
    return { kind: 'svg', markup: sanitizeSvgMarkup(text), bytes: buf.byteLength };
  }

  const blob = await response.blob();
  return {
    kind: 'raster',
    src: URL.createObjectURL(blob),
    revoke: true,
    bytes: blob.size,
  };
}

function parseSvgLength(raw: string | null): { value: number; unidade: string } | null {
  if (!raw) return null;
  const m = /^\s*([+-]?(?:\d+\.?\d*|\.\d+))(px|mm|cm|in|pt|pc)?\s*$/i.exec(raw);
  if (!m) return null;
  const value = Number(m[1]);
  if (!Number.isFinite(value) || value <= 0) return null;
  return { value, unidade: (m[2] ?? '').toLowerCase() };
}

/** Medida gravada no arquivo SVG (width/height ou viewBox), antes do enquadramento do overlay. */
export function svgMedidaSalva(markup: string): ArteMedidaSalva | null {
  const tag = /<svg\b[^>]*>/i.exec(markup)?.[0];
  if (!tag) return null;
  const attr = (name: string) => {
    const m = new RegExp(`\\b${name}\\s*=\\s*("([^"]*)"|'([^']*)')`, 'i').exec(tag);
    return m?.[2] ?? m?.[3] ?? null;
  };
  const w = parseSvgLength(attr('width'));
  const h = parseSvgLength(attr('height'));
  if (w && h) {
    const unidade = w.unidade && w.unidade === h.unidade ? w.unidade : w.unidade || h.unidade;
    // SVG: comprimento sem sufixo é pixel.
    return { largura: w.value, altura: h.value, unidade: unidade || 'px' };
  }
  const vb = (attr('viewBox') ?? '').trim().split(/[\s,]+/).map(Number);
  if (vb.length === 4 && vb[2] > 0 && vb[3] > 0 && vb.every(Number.isFinite)) {
    return { largura: vb[2], altura: vb[3], unidade: '' };
  }
  return null;
}

function formatMedidaNumero(value: number): string {
  const rounded = Math.round(value * 100) / 100;
  return Number.isInteger(rounded)
    ? String(rounded)
    : rounded.toLocaleString('pt-BR', { maximumFractionDigits: 2 });
}

export function formatarBytesArquivo(bytes: number): string {
  if (!Number.isFinite(bytes) || bytes < 0) return '';
  if (bytes < 1024) return `${Math.round(bytes)} B`;
  if (bytes < 1024 * 1024) {
    const kb = bytes / 1024;
    const texto = kb < 10 ? kb.toFixed(1).replace('.', ',') : String(Math.round(kb));
    return `${texto} KB`;
  }
  return `${(bytes / (1024 * 1024)).toFixed(1).replace('.', ',')} MB`;
}

/** Legenda do arquivo já gravado: medidas e peso. */
export function formatarTamanhoImagemSalva(
  medida: ArteMedidaSalva | null,
  bytes: number | null,
): string | null {
  const partes: string[] = [];
  if (medida && medida.largura > 0 && medida.altura > 0) {
    const unidade = medida.unidade ? ` ${medida.unidade}` : '';
    partes.push(`${formatMedidaNumero(medida.largura)} × ${formatMedidaNumero(medida.altura)}${unidade}`);
  }
  if (bytes != null && bytes >= 0) {
    const peso = formatarBytesArquivo(bytes);
    if (peso) partes.push(peso);
  }
  return partes.length > 0 ? partes.join(' · ') : null;
}

function contentBBox(svg: SVGSVGElement): { x: number; y: number; width: number; height: number } | null {
  const vb = svg.viewBox.baseVal;
  const pageW = vb && vb.width > 0 ? vb.width : 0;
  const pageH = vb && vb.height > 0 ? vb.height : 0;

  let minX = Infinity;
  let minY = Infinity;
  let maxX = -Infinity;
  let maxY = -Infinity;
  let found = false;

  const nodes = svg.querySelectorAll(
    'path, polygon, polyline, circle, ellipse, text, tspan, use, image',
  );
  nodes.forEach((node) => {
    if (!(node instanceof SVGGraphicsElement)) return;
    try {
      const b = node.getBBox();
      if (!(b.width > 0 && b.height > 0) || !Number.isFinite(b.x)) return;
      if (pageW > 0 && pageH > 0 && b.width >= pageW * 0.82 && b.height >= pageH * 0.82) {
        return;
      }
      found = true;
      minX = Math.min(minX, b.x);
      minY = Math.min(minY, b.y);
      maxX = Math.max(maxX, b.x + b.width);
      maxY = Math.max(maxY, b.y + b.height);
    } catch {
      // ignore
    }
  });

  if (found && maxX > minX && maxY > minY) {
    return { x: minX, y: minY, width: maxX - minX, height: maxY - minY };
  }

  try {
    const b = svg.getBBox();
    if (b.width > 0 && b.height > 0) {
      return { x: b.x, y: b.y, width: b.width, height: b.height };
    }
  } catch {
    // ignore
  }
  return null;
}

/** Ajusta viewBox ao conteúdo e força meet — preview e ficha impressa. */
export function fitSvgToContent(svg: SVGSVGElement): void {
  const bbox = contentBBox(svg);
  if (bbox) {
    const pad = Math.max(bbox.width, bbox.height) * 0.08;
    svg.setAttribute(
      'viewBox',
      `${bbox.x - pad} ${bbox.y - pad} ${bbox.width + 2 * pad} ${bbox.height + 2 * pad}`,
    );
  }
  svg.removeAttribute('width');
  svg.removeAttribute('height');
  svg.style.width = '100%';
  svg.style.height = '100%';
  svg.setAttribute('preserveAspectRatio', 'xMidYMid meet');
}

/** Miniatura: http direto; ref interna vira blob (raster ou SVG). */
export async function resolveArteThumbSrc(
  url: string,
): Promise<{ src: string | null; revoke: boolean }> {
  const raw = url.trim();
  if (!raw) return { src: null, revoke: false };
  if (isHttpUrl(raw) || isPublicArtePath(raw)) {
    return { src: raw, revoke: false };
  }
  try {
    const resolved = await resolveArte(raw);
    if (!resolved) return { src: null, revoke: false };
    if (resolved.kind === 'raster') {
      return { src: resolved.src, revoke: resolved.revoke };
    }
    const blob = new Blob([resolved.markup], { type: 'image/svg+xml' });
    return { src: URL.createObjectURL(blob), revoke: true };
  } catch {
    return { src: null, revoke: false };
  }
}

/**
 * Resolução canônica de arte por modelo (`arte_url`).
 * http(s) externo, path público, path autenticado ou ref `orc-arte:{emp}/{uuid}.ext`.
 * Usado pelo overlay e pela Ficha da OP (páginas de arte).
 */
import { getEmpresaId, getToken } from './api';

export type ResolvedArte =
  | { kind: 'svg'; markup: string }
  | { kind: 'raster'; src: string; revoke: boolean };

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
    const text = await response.text();
    if (!text.toLowerCase().includes('<svg')) {
      const blob = new Blob([text], { type: ctype ?? 'image/svg+xml' });
      return { kind: 'raster', src: URL.createObjectURL(blob), revoke: true };
    }
    return { kind: 'svg', markup: sanitizeSvgMarkup(text) };
  }

  const blob = await response.blob();
  return { kind: 'raster', src: URL.createObjectURL(blob), revoke: true };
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

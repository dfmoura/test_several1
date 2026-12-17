/**
 * Impressão canônica térmica — ADR_CADASTRO_INSUMO_VOLUME F3 (volume) e F4 (vão)
 * · ADR_PA_EMBALAGEM_BOBINA_CAIXA (BOB/CX).
 *
 * Hardware: Elgin L42 Pro Full · mídia 50 × 40 mm.
 * Canal: browser `window.print()` (sem DomPDF / ZPL no monólito).
 * No driver Windows: papel/etiqueta 50×40 mm, escala 100%, sem “ajustar à página”.
 *
 * Hierarquia da face: texto legível (SKU / L#### / modelo) é o herói;
 * QR é acessório de confirmação — mínimo confiável no chão, sem roubar a coluna de meta.
 * Volume (F3): SKU + lote + dim + NF · QR VOL + HRI — sem vão impresso.
 * Local (F4): código L#### · QR END — mesma mídia/driver.
 * PA: hero do volume · QR BOB/CX compacto · meta densa.
 */

/** Famílias de face na mesma mídia 50×40. */
export type EtiquetaFaceKind = 'vol' | 'vao' | 'pa';

/**
 * Métricas de QR por face (mm no layout CSS).
 * Fonte única — `enableVolumeEtiquetaPrintMode` espelha em CSS vars.
 */
export const VOLUME_ETIQUETA_FACE = {
  /** Bobina MP — braço curto; prioriza meta (SKU/lote/dim). */
  vol: { qrMm: 16 },
  /** Local — um pouco maior (prateleira); código L#### continua herói. */
  vao: { qrMm: 17 },
  /** BOB/CX — densidade alta; já validado no canal. */
  pa: { qrMm: 15.5 },
} as const;

export const VOLUME_ETIQUETA_PRINTER = {
  model: 'Elgin L42 Pro Full',
  widthMm: 50,
  heightMm: 40,
  /**
   * Raster do QR (px). Sobreamostrado p/ 203 dpi nas faces (maior = 17 mm ≈ 136 px).
   * O tamanho impresso vem do CSS (`--etiq-*-qr`), não deste valor.
   */
  qrRenderPx: 220,
  /** Quiet zone em módulos (ISO sugere 4; 2 = compromisso térmico sem inflar a caixa). */
  qrQuietModules: 2,
  bodyClass: 'etiqueta-volume-print-mode',
  styleId: 'etiqueta-volume-elgin-50x40-page',
  faceStyleId: 'etiqueta-face-metrics',
  faces: VOLUME_ETIQUETA_FACE,
} as const;

export const VOLUME_ETIQUETA_PRINT_HINT =
  `${VOLUME_ETIQUETA_PRINTER.model} · ${VOLUME_ETIQUETA_PRINTER.widthMm}×${VOLUME_ETIQUETA_PRINTER.heightMm} mm · escala 100% · sem ajustar à página`;

/** Opções canônicas do gerador `qrcode` — mesmas em unitária, lote e PA. */
export function volumeEtiquetaQrOptions(): {
  width: number;
  margin: number;
  errorCorrectionLevel: 'M';
  color: { dark: string; light: string };
} {
  return {
    width: VOLUME_ETIQUETA_PRINTER.qrRenderPx,
    margin: VOLUME_ETIQUETA_PRINTER.qrQuietModules,
    errorCorrectionLevel: 'M',
    color: { dark: '#000000', light: '#ffffff' },
  };
}

/** `width`/`height` do `<img>` — CSS define o mm impresso. */
export function volumeEtiquetaQrImgSize(): { width: number; height: number } {
  const s = VOLUME_ETIQUETA_PRINTER.qrRenderPx;
  return { width: s, height: s };
}

export type VolumeEtiquetaFace = {
  lote_id: number;
  codigo: string;
  produto: { id: number; codigo: string; descricao_fiscal: string } | null;
  qtde: string;
  unidade: string;
  largura_mm: string | null;
  comprimento_m: string | null;
  nf_numero: string | null;
  data_entrada: string | null;
  endereco: { id: number; codigo: string } | null;
};

/** Exibição: remove zeros à direita sem alterar a precisão persistida. */
function trimDimNum(v: string): string {
  if (!/^-?\d+(\.\d+)?$/.test(v)) return v;
  return v.replace(/(\.\d*?)0+$/, '$1').replace(/\.$/, '');
}

export function formatVolumeDimensao(
  larguraMm: string | null,
  comprimentoM: string | null,
): string {
  if (larguraMm && comprimentoM) {
    return `${trimDimNum(larguraMm)} mm × ${trimDimNum(comprimentoM)} m`;
  }
  if (larguraMm) return `${trimDimNum(larguraMm)} mm`;
  return '—';
}

/** Injeta mm das faces em CSS vars (idempotente; não remove no unmount — páginas compartilham). */
function ensureEtiquetaFaceCssVars(): void {
  const { faceStyleId, faces } = VOLUME_ETIQUETA_PRINTER;
  let style = document.getElementById(faceStyleId) as HTMLStyleElement | null;
  if (!style) {
    style = document.createElement('style');
    style.id = faceStyleId;
    document.head.appendChild(style);
  }
  style.textContent = `:root {
  --etiq-vol-qr: ${faces.vol.qrMm}mm;
  --etiq-vao-qr: ${faces.vao.qrMm}mm;
  --etiq-pa-qr: ${faces.pa.qrMm}mm;
}`;
}

/**
 * Ativa modo de impressão térmica: body class + `@page` 50×40 mm + CSS vars das faces
 * (named pages sozinhas não são confiáveis em todos os browsers para mm custom).
 * Retorna cleanup para o useEffect da página.
 */
export function enableVolumeEtiquetaPrintMode(): () => void {
  const { bodyClass, styleId, widthMm, heightMm } = VOLUME_ETIQUETA_PRINTER;
  document.body.classList.add(bodyClass);
  ensureEtiquetaFaceCssVars();

  let style = document.getElementById(styleId) as HTMLStyleElement | null;
  if (!style) {
    style = document.createElement('style');
    style.id = styleId;
    style.textContent = `@page { size: ${widthMm}mm ${heightMm}mm; margin: 0; }`;
    document.head.appendChild(style);
  }

  return () => {
    document.body.classList.remove(bodyClass);
    document.getElementById(styleId)?.remove();
  };
}

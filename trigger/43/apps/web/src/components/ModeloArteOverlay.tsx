import {
  useCallback,
  useEffect,
  useId,
  useLayoutEffect,
  useRef,
  useState,
  type ChangeEvent,
  type DragEvent,
  type KeyboardEvent,
} from 'react';
import { createPortal } from 'react-dom';
import { api } from '../lib/api';
import {
  fitSvgToContent,
  formatarTamanhoImagemSalva,
  resolveArte,
  resolveArteThumbSrc,
  svgMedidaSalva,
  type ArteMedidaSalva,
} from '../lib/arteModeloResolve';
import type { AcaoModeloCliente, DecisaoModeloCliente } from '../lib/modeloDecisao';
import { isSaidaEtiqueta } from '../lib/saidaEtiqueta';
import { IconClose } from './NavIcons';
import { ModeloDecisaoSelo } from './ModeloDecisaoSelo';
import { SaidaEtiquetaFigura } from './SaidaEtiquetaFigura';

type Props = {
  open: boolean;
  onClose: () => void;
  titulo: string;
  arteUrl: string | null | undefined;
  /** Eco discreto do item (Medida). Ausente = overlay inalterado. */
  caption?: string | null;
  /** Código da saída na bobina — compõe com a arte uma imagem só (arte | saída). */
  saidaEtiqueta?: string | null;
  editable?: boolean;
  onChange?: (next: { arte_url: string | null; preview_url?: string | null }) => void;
  /** Selo já gravado. No link do cliente, os botões ficam no mesmo modal. */
  decisao?: DecisaoModeloCliente | null;
  onDecidir?: (acao: AcaoModeloCliente) => void;
  decidindo?: boolean;
};

/** Eco comercial da medida no overlay da arte. */
export function modeloArteCaptionFromMedida(medida?: string | null): string | undefined {
  const m = (medida ?? '').trim();
  return m ? `Medida · ${m}` : undefined;
}

const ZOOM_MIN = 0.75;
const ZOOM_MAX = 4;
const ZOOM_STEPS = [0.75, 1, 1.25, 1.5, 2, 2.5, 3, 4];

function clampZoom(value: number): number {
  return Math.min(ZOOM_MAX, Math.max(ZOOM_MIN, value));
}

function touchDistance(touches: TouchList): number {
  const a = touches[0];
  const b = touches[1];
  if (!a || !b) return 0;
  return Math.hypot(a.clientX - b.clientX, a.clientY - b.clientY);
}

function focusablesIn(root: HTMLElement): HTMLElement[] {
  const nodes = root.querySelectorAll<HTMLElement>(
    'button:not(:disabled), [href], input:not(:disabled), select:not(:disabled), textarea:not(:disabled), [tabindex]:not([tabindex="-1"])',
  );
  return [...nodes].filter((el) => !el.classList.contains('sr-only') && el.tabIndex !== -1);
}

export function ModeloArteOverlay({
  open,
  onClose,
  titulo,
  arteUrl,
  caption,
  saidaEtiqueta,
  editable = false,
  onChange,
  decisao = null,
  onDecidir,
  decidindo = false,
}: Props) {
  const [rasterSrc, setRasterSrc] = useState<string | null>(null);
  const [svgMarkup, setSvgMarkup] = useState<string | null>(null);
  const [medidaSalva, setMedidaSalva] = useState<ArteMedidaSalva | null>(null);
  const [bytesSalvos, setBytesSalvos] = useState<number | null>(null);
  const [zoom, setZoom] = useState(1);
  const [busy, setBusy] = useState(false);
  const [erro, setErro] = useState<string | null>(null);
  const [dragOver, setDragOver] = useState(false);
  const fileRef = useRef<HTMLInputElement>(null);
  const painelRef = useRef<HTMLDivElement>(null);
  const frameRef = useRef<HTMLDivElement>(null);
  const zoomRef = useRef(1);
  const titleId = useId();
  const captionId = useId();
  const captionText = (caption ?? '').trim();
  const saidaOk = isSaidaEtiqueta(saidaEtiqueta);
  const blobRef = useRef<string | null>(null);
  const svgHostRef = useRef<HTMLDivElement>(null);
  const rasterImgRef = useRef<HTMLImageElement>(null);
  const origemFoco = useRef<HTMLElement | null>(null);
  const resolveGen = useRef(0);

  zoomRef.current = zoom;

  const clearBlob = () => {
    if (blobRef.current) {
      URL.revokeObjectURL(blobRef.current);
      blobRef.current = null;
    }
  };

  const resolvePreview = useCallback(async (url: string | null | undefined) => {
    const gen = ++resolveGen.current;
    clearBlob();
    setRasterSrc(null);
    setSvgMarkup(null);
    setMedidaSalva(null);
    setBytesSalvos(null);
    setZoom(1);
    try {
      const resolved = await resolveArte(url);
      if (gen !== resolveGen.current) {
        if (resolved?.kind === 'raster' && resolved.revoke) URL.revokeObjectURL(resolved.src);
        return;
      }
      if (!resolved) return;
      setBytesSalvos(resolved.bytes);
      if (resolved.kind === 'svg') {
        setSvgMarkup(resolved.markup);
        setMedidaSalva(svgMedidaSalva(resolved.markup));
      } else {
        if (resolved.revoke) blobRef.current = resolved.src;
        setRasterSrc(resolved.src);
      }
    } catch {
      if (gen !== resolveGen.current) return;
      setRasterSrc(null);
      setSvgMarkup(null);
      setMedidaSalva(null);
      setBytesSalvos(null);
    }
  }, []);

  useEffect(() => {
    if (!open) return;
    origemFoco.current =
      document.activeElement instanceof HTMLElement ? document.activeElement : null;
    setErro(null);
    void resolvePreview(arteUrl);
    const t = window.setTimeout(() => painelRef.current?.focus(), 0);
    return () => {
      resolveGen.current += 1;
      window.clearTimeout(t);
      clearBlob();
      origemFoco.current?.focus();
    };
  }, [open, arteUrl, resolvePreview]);

  useLayoutEffect(() => {
    if (!open || !svgMarkup || !svgHostRef.current) return;
    const host = svgHostRef.current;
    host.innerHTML = svgMarkup;
    const svg = host.querySelector('svg');
    if (!(svg instanceof SVGSVGElement)) return;
    // Dois frames: layout + bbox estável (Corel / A4).
    requestAnimationFrame(() => {
      fitSvgToContent(svg);
      requestAnimationFrame(() => fitSvgToContent(svg));
    });
  }, [open, svgMarkup]);

  useLayoutEffect(() => {
    const frame = frameRef.current;
    if (!open || !frame) return;
    frame.scrollLeft = Math.max(0, (frame.scrollWidth - frame.clientWidth) / 2);
    frame.scrollTop = Math.max(0, (frame.scrollHeight - frame.clientHeight) / 2);
  }, [open, zoom, svgMarkup, rasterSrc]);

  useLayoutEffect(() => {
    if (!open || !rasterSrc) return;
    marcarMedidaRaster(rasterImgRef.current);
  }, [open, rasterSrc]);

  useEffect(() => {
    if (!open) return;
    const onKey = (e: globalThis.KeyboardEvent) => {
      if (e.key === 'Escape') {
        e.preventDefault();
        onClose();
        return;
      }
      if (e.key === '+' || e.key === '=') {
        e.preventDefault();
        setZoom((z) => ZOOM_STEPS.find((s) => s > z + 0.01) ?? z);
        return;
      }
      if (e.key === '-' || e.key === '_') {
        e.preventDefault();
        setZoom((z) => [...ZOOM_STEPS].reverse().find((s) => s < z - 0.01) ?? z);
        return;
      }
      if (e.key !== 'Tab' || !painelRef.current) return;
      const items = focusablesIn(painelRef.current);
      if (items.length === 0) {
        e.preventDefault();
        painelRef.current.focus();
        return;
      }
      const first = items[0];
      const last = items[items.length - 1];
      const active = document.activeElement;
      if (e.shiftKey && (active === first || active === painelRef.current)) {
        e.preventDefault();
        last.focus();
      } else if (!e.shiftKey && active === last) {
        e.preventDefault();
        first.focus();
      }
    };
    document.addEventListener('keydown', onKey);

    const body = document.body;
    const scrollY = window.scrollY;
    const prev = {
      overflow: body.style.overflow,
      position: body.style.position,
      top: body.style.top,
      width: body.style.width,
    };
    body.style.overflow = 'hidden';
    body.style.position = 'fixed';
    body.style.top = `-${scrollY}px`;
    body.style.width = '100%';

    return () => {
      document.removeEventListener('keydown', onKey);
      body.style.overflow = prev.overflow;
      body.style.position = prev.position;
      body.style.top = prev.top;
      body.style.width = prev.width;
      window.scrollTo(0, scrollY);
    };
  }, [open, onClose]);

  const hasPreview = Boolean(svgMarkup || rasterSrc);
  const tamanhoSalvo = hasPreview ? formatarTamanhoImagemSalva(medidaSalva, bytesSalvos) : null;

  useEffect(() => {
    const frame = frameRef.current;
    if (!open || !hasPreview || !frame) return;
    let startDist = 0;
    let startZoom = 1;
    const onStart = (e: TouchEvent) => {
      if (e.touches.length === 2) {
        startDist = touchDistance(e.touches);
        startZoom = zoomRef.current;
      }
    };
    const onMove = (e: TouchEvent) => {
      if (e.touches.length !== 2 || startDist <= 0) return;
      e.preventDefault();
      const dist = touchDistance(e.touches);
      if (dist <= 0) return;
      setZoom(clampZoom(startZoom * (dist / startDist)));
    };
    const onEnd = (e: TouchEvent) => {
      if (e.touches.length < 2) startDist = 0;
    };
    frame.addEventListener('touchstart', onStart, { passive: true });
    frame.addEventListener('touchmove', onMove, { passive: false });
    frame.addEventListener('touchend', onEnd);
    frame.addEventListener('touchcancel', onEnd);
    return () => {
      frame.removeEventListener('touchstart', onStart);
      frame.removeEventListener('touchmove', onMove);
      frame.removeEventListener('touchend', onEnd);
      frame.removeEventListener('touchcancel', onEnd);
    };
  }, [open, hasPreview]);

  const uploadFile = async (file: File) => {
    if (!editable || !onChange) return;
    setBusy(true);
    setErro(null);
    try {
      const fd = new FormData();
      fd.append('file', file);
      const res = await api.postForm<{
        data: { arte_url: string; preview_url: string };
      }>('/orc-arte-modelos', fd);
      onChange({ arte_url: res.data.arte_url, preview_url: res.data.preview_url });
      await resolvePreview(res.data.arte_url);
    } catch (e) {
      setErro(e instanceof Error ? e.message : 'Falha ao enviar a arte.');
    } finally {
      setBusy(false);
    }
  };

  const onFileInput = (e: ChangeEvent<HTMLInputElement>) => {
    const file = e.target.files?.[0];
    e.target.value = '';
    if (file) void uploadFile(file);
  };

  const onDrop = (e: DragEvent) => {
    e.preventDefault();
    setDragOver(false);
    const file = e.dataTransfer.files?.[0];
    if (file) void uploadFile(file);
  };

  const abrirArquivo = () => {
    if (!editable || busy) return;
    fileRef.current?.click();
  };

  const marcarMedidaRaster = (img: HTMLImageElement | null) => {
    if (!img || img.naturalWidth <= 0 || img.naturalHeight <= 0) return;
    setMedidaSalva({
      largura: img.naturalWidth,
      altura: img.naturalHeight,
      unidade: 'px',
    });
  };

  const limpar = () => {
    if (!editable || !onChange) return;
    resolveGen.current += 1;
    clearBlob();
    setRasterSrc(null);
    setSvgMarkup(null);
    setMedidaSalva(null);
    setBytesSalvos(null);
    onChange({ arte_url: null, preview_url: null });
  };

  const zoomIn = () => setZoom((z) => ZOOM_STEPS.find((s) => s > z + 0.01) ?? z);
  const zoomOut = () =>
    setZoom((z) => [...ZOOM_STEPS].reverse().find((s) => s < z - 0.01) ?? z);
  const zoomReset = () => setZoom(1);

  const mostrarDecisao = Boolean(onDecidir || decisao);
  const modoCliente = Boolean(onDecidir);
  const tituloOk = titulo.trim() || 'Arte do modelo';

  if (!open || typeof document === 'undefined') return null;

  return createPortal(
    <div
      className={`modelo-arte-preview${modoCliente ? ' modelo-arte-preview--decidir' : ''}${
        editable ? ' modelo-arte-preview--editar' : ''
      }`}
      role="dialog"
      aria-modal="true"
      aria-labelledby={titleId}
      aria-describedby={captionText ? captionId : undefined}
      aria-busy={busy || decidindo || undefined}
    >
      <button
        type="button"
        className="modelo-arte-preview__backdrop"
        aria-label="Fechar"
        onClick={onClose}
      />
      <div
        className="modelo-arte-preview__panel"
        ref={painelRef}
        tabIndex={-1}
      >
        <div className="modelo-arte-preview__head">
          <div className="modelo-arte-preview__title">
            <h2 id={titleId}>{tituloOk}</h2>
            {captionText ? (
              <div id={captionId} className="form-hint modelo-arte-preview__caption">
                <span>{captionText}</span>
              </div>
            ) : null}
          </div>
          {hasPreview ? (
            <div className="modelo-arte-preview__zoom" role="group" aria-label={saidaOk ? 'Zoom da arte e da saída' : 'Zoom da arte'}>
              <button
                type="button"
                className="btn btn-ghost"
                onClick={zoomOut}
                title="Diminuir"
                aria-label="Diminuir zoom"
              >
                −
              </button>
              <button
                type="button"
                className="btn btn-ghost modelo-arte-preview__zoom-val"
                onClick={zoomReset}
                title="Ajustar à arte"
                aria-label="Ajustar zoom à arte"
              >
                {Math.round(zoom * 100)}%
              </button>
              <button
                type="button"
                className="btn btn-ghost"
                onClick={zoomIn}
                title="Ampliar"
                aria-label="Ampliar zoom"
              >
                +
              </button>
            </div>
          ) : null}
          <button
            type="button"
            className="btn-icon modelo-arte-preview__close"
            onClick={onClose}
            title="Fechar"
            aria-label="Fechar"
          >
            <IconClose />
          </button>
        </div>

        <div className="modelo-arte-preview__body">
          <div
            className={`modelo-arte-preview__quadros${
              saidaOk && !hasPreview ? ' modelo-arte-preview__quadros--dupla' : ''
            }`}
          >
            {hasPreview ? (
              <div
                className={`modelo-arte-preview__frame${
                  saidaOk ? ' modelo-arte-preview__frame--composta' : ''
                }`}
                ref={frameRef}
              >
                <div
                  className={`modelo-arte-preview__stage${
                    saidaOk ? ' modelo-arte-preview__stage--composta' : ''
                  }`}
                  style={{ width: `${zoom * 100}%`, height: `${zoom * 100}%` }}
                >
                  {svgMarkup ? (
                    <div ref={svgHostRef} className="modelo-arte-preview__svg-host" />
                  ) : (
                    <img
                      ref={rasterImgRef}
                      src={rasterSrc!}
                      alt={tituloOk}
                      className="modelo-arte-preview__img"
                      onLoad={(e) => marcarMedidaRaster(e.currentTarget)}
                    />
                  )}
                  {saidaOk ? <SaidaEtiquetaFigura code={saidaEtiqueta} /> : null}
                </div>
              </div>
            ) : (
              <div
                className={`modelo-arte-preview__empty${dragOver ? ' is-drag' : ''}${
                  editable ? ' is-editable' : ''
                }`}
                onDragOver={
                  editable
                    ? (e) => {
                        e.preventDefault();
                        setDragOver(true);
                      }
                    : undefined
                }
                onDragLeave={editable ? () => setDragOver(false) : undefined}
                onDrop={editable ? onDrop : undefined}
                onClick={editable ? abrirArquivo : undefined}
                onKeyDown={
                  editable
                    ? (e) => {
                        if (e.key === 'Enter' || e.key === ' ') {
                          e.preventDefault();
                          abrirArquivo();
                        }
                      }
                    : undefined
                }
                role={editable ? 'button' : undefined}
                tabIndex={editable ? 0 : undefined}
              >
                {editable ? (
                  <>
                    <strong>Escolher arquivo</strong>
                    <span>Toque, clique ou arraste SVG, PNG, JPG ou WebP · até 2 MB · opcional</span>
                  </>
                ) : modoCliente ? (
                  'Sem arte anexada neste modelo. Você ainda pode aprovar ou reprovar.'
                ) : (
                  'Sem arte anexada neste modelo'
                )}
              </div>
            )}
            {saidaOk && !hasPreview ? (
              <SaidaEtiquetaFigura
                code={saidaEtiqueta}
                className="modelo-arte-preview__saida"
              />
            ) : null}
          </div>

          {tamanhoSalvo ? (
            <p className="form-hint modelo-arte-preview__tamanho">
              Tamanho da imagem salva: {tamanhoSalvo}
            </p>
          ) : null}

          {erro ? <p className="form-error">{erro}</p> : null}
        </div>

        {editable || mostrarDecisao ? (
          <div className="modelo-arte-preview__foot">
            {editable ? (
              <div
                className={`modelo-arte-preview__drop${dragOver ? ' is-drag' : ''}`}
                onDragOver={(e) => {
                  e.preventDefault();
                  setDragOver(true);
                }}
                onDragLeave={() => setDragOver(false)}
                onDrop={onDrop}
              >
                <input
                  ref={fileRef}
                  type="file"
                  accept=".svg,.png,.jpg,.jpeg,.webp,image/svg+xml,image/png,image/jpeg,image/webp"
                  className="sr-only"
                  onChange={onFileInput}
                />
                <button
                  type="button"
                  className="btn btn-primary"
                  disabled={busy}
                  onClick={abrirArquivo}
                >
                  {busy ? 'Enviando…' : hasPreview ? 'Trocar arquivo' : 'Escolher arquivo'}
                </button>
                {hasPreview ? (
                  <button type="button" className="btn btn-ghost" disabled={busy} onClick={limpar}>
                    Remover arte
                  </button>
                ) : null}
                <p className="form-hint modelo-arte-preview__hint">
                  SVG, PNG, JPG ou WebP · até 2&nbsp;MB · opcional · pinça ou +/− para ampliar
                </p>
              </div>
            ) : null}

            {mostrarDecisao ? (
              <div className="modelo-arte-preview__decisao">
                <div className="modelo-arte-preview__decisao-topo">
                  <ModeloDecisaoSelo decisao={decisao} pendente={Boolean(onDecidir)} />
                  {onDecidir ? (
                    <p className="form-hint modelo-arte-preview__hint">
                      Confira a arte e decida este modelo. Pode trocar até aprovar ou recusar a
                      proposta.
                    </p>
                  ) : null}
                </div>
                {onDecidir ? (
                  <div className="modelo-arte-preview__acoes">
                    <button
                      type="button"
                      className="btn btn-primary"
                      aria-pressed={decisao === 'APROVADO'}
                      disabled={decidindo}
                      onClick={() => onDecidir('APROVAR')}
                    >
                      {decidindo ? 'Registrando…' : 'Aprovar modelo'}
                    </button>
                    <button
                      type="button"
                      className="btn btn-secondary"
                      aria-pressed={decisao === 'REPROVADO'}
                      disabled={decidindo}
                      onClick={() => onDecidir('REPROVAR')}
                    >
                      Reprovar modelo
                    </button>
                  </div>
                ) : null}
              </div>
            ) : null}
          </div>
        ) : null}
      </div>
    </div>,
    document.body,
  );
}

type TriggerProps = {
  nome: string;
  arteUrl: string | null | undefined;
  previewSrc?: string | null;
  caption?: string | null;
  saidaEtiqueta?: string | null;
  editable?: boolean;
  onChange?: (next: { arte_url: string | null }) => void;
  dense?: boolean;
  decisao?: DecisaoModeloCliente | null;
  onDecidir?: (acao: AcaoModeloCliente) => void;
  decidindo?: boolean;
  /** Abre o modal mesmo sem arquivo — o cliente decide o modelo ali. */
  abrirSemArte?: boolean;
  /** selo: o próprio status abre o modal (link do cliente). */
  aparencia?: 'miniatura' | 'selo';
};

export function ModeloArteTrigger({
  nome,
  arteUrl,
  previewSrc: previewSrcProp,
  caption,
  saidaEtiqueta,
  editable = false,
  onChange,
  dense = false,
  decisao = null,
  onDecidir,
  decidindo = false,
  abrirSemArte = false,
  aparencia = 'miniatura',
}: TriggerProps) {
  const [open, setOpen] = useState(false);
  const [thumb, setThumb] = useState<string | null>(null);
  const blobRef = useRef<string | null>(null);
  const hasArt = Boolean((arteUrl ?? '').trim() || (previewSrcProp ?? '').trim());

  useEffect(() => {
    let cancelled = false;
    const clear = () => {
      if (blobRef.current) {
        URL.revokeObjectURL(blobRef.current);
        blobRef.current = null;
      }
    };
    clear();
    const source = (previewSrcProp ?? arteUrl ?? '').trim();
    if (!source) {
      setThumb(null);
      return;
    }
    void resolveArteThumbSrc(source).then(({ src, revoke }) => {
      if (cancelled) {
        if (revoke && src) URL.revokeObjectURL(src);
        return;
      }
      if (revoke && src) blobRef.current = src;
      setThumb(src);
    });
    return () => {
      cancelled = true;
      clear();
    };
  }, [arteUrl, previewSrcProp]);

  const onTriggerKey = (e: KeyboardEvent<HTMLButtonElement>) => {
    if (e.key === 'Enter' || e.key === ' ') {
      e.preventDefault();
      setOpen(true);
    }
  };

  const label =
    aparencia === 'selo'
      ? `Decidir modelo: ${nome || 'modelo'}`
      : hasArt
        ? `Ver arte: ${nome || 'modelo'}`
        : editable
          ? `Anexar arte: ${nome || 'modelo'}`
          : `Sem arte: ${nome || 'modelo'}`;

  return (
    <>
      <button
        type="button"
        className={
          aparencia === 'selo'
            ? 'modelo-decisao-abrir'
            : `modelo-arte-trigger${dense ? ' modelo-arte-trigger--dense' : ''}${
                hasArt ? ' has-art' : ''
              }`
        }
        onClick={() => setOpen(true)}
        onKeyDown={onTriggerKey}
        title={
          aparencia === 'selo'
            ? 'Abrir para aprovar ou reprovar'
            : hasArt
              ? 'Ampliar arte'
              : editable
                ? 'Anexar arte'
                : 'Sem arte'
        }
        aria-label={label}
      >
        {aparencia === 'selo' ? (
          <ModeloDecisaoSelo decisao={decisao} pendente />
        ) : thumb ? (
          <img src={thumb} alt="" className="modelo-arte-trigger__img" />
        ) : (
          <span className="modelo-arte-trigger__placeholder" aria-hidden>
            {editable ? '+' : abrirSemArte ? 'Ver' : '·'}
          </span>
        )}
      </button>
      <ModeloArteOverlay
        open={open}
        onClose={() => setOpen(false)}
        titulo={nome}
        arteUrl={arteUrl || previewSrcProp}
        caption={caption}
        saidaEtiqueta={saidaEtiqueta}
        editable={editable}
        decisao={decisao}
        onDecidir={onDecidir}
        decidindo={decidindo}
        onChange={
          onChange
            ? (next) => {
                onChange({ arte_url: next.arte_url });
              }
            : undefined
        }
      />
    </>
  );
}

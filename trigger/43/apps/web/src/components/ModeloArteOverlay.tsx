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
  resolveArte,
  resolveArteThumbSrc,
} from '../lib/arteModeloResolve';
import type { AcaoModeloCliente, DecisaoModeloCliente } from '../lib/modeloDecisao';
import { isSaidaEtiqueta } from '../lib/saidaEtiqueta';
import { ModeloDecisaoSelo } from './ModeloDecisaoSelo';
import { SaidaEtiquetaBadge } from './SaidaEtiquetaBadge';

type Props = {
  open: boolean;
  onClose: () => void;
  titulo: string;
  arteUrl: string | null | undefined;
  /** Eco discreto do item (Medida). Ausente = overlay inalterado. */
  caption?: string | null;
  /** Código da saída na bobina — desenho canônico + rótulo. */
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

const ZOOM_STEPS = [0.75, 1, 1.25, 1.5, 2, 2.5, 3, 4];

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
  const [zoom, setZoom] = useState(1);
  const [busy, setBusy] = useState(false);
  const [erro, setErro] = useState<string | null>(null);
  const [dragOver, setDragOver] = useState(false);
  const fileRef = useRef<HTMLInputElement>(null);
  const closeRef = useRef<HTMLButtonElement>(null);
  const titleId = useId();
  const captionId = useId();
  const captionText = (caption ?? '').trim();
  const saidaOk = isSaidaEtiqueta(saidaEtiqueta);
  const hasCaption = Boolean(captionText || saidaOk);
  const blobRef = useRef<string | null>(null);
  const svgHostRef = useRef<HTMLDivElement>(null);

  const clearBlob = () => {
    if (blobRef.current) {
      URL.revokeObjectURL(blobRef.current);
      blobRef.current = null;
    }
  };

  const resolvePreview = useCallback(async (url: string | null | undefined) => {
    clearBlob();
    setRasterSrc(null);
    setSvgMarkup(null);
    setZoom(1);
    try {
      const resolved = await resolveArte(url);
      if (!resolved) return;
      if (resolved.kind === 'svg') {
        setSvgMarkup(resolved.markup);
      } else {
        if (resolved.revoke) blobRef.current = resolved.src;
        setRasterSrc(resolved.src);
      }
    } catch {
      setRasterSrc(null);
      setSvgMarkup(null);
    }
  }, []);

  useEffect(() => {
    if (!open) return;
    setErro(null);
    void resolvePreview(arteUrl);
    queueMicrotask(() => closeRef.current?.focus());
    return () => clearBlob();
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

  useEffect(() => {
    if (!open) return;
    const onKey = (e: globalThis.KeyboardEvent) => {
      if (e.key === 'Escape') {
        e.preventDefault();
        onClose();
      }
      if (e.key === '+' || e.key === '=') {
        e.preventDefault();
        setZoom((z) => ZOOM_STEPS.find((s) => s > z + 0.01) ?? z);
      }
      if (e.key === '-' || e.key === '_') {
        e.preventDefault();
        setZoom((z) => [...ZOOM_STEPS].reverse().find((s) => s < z - 0.01) ?? z);
      }
    };
    document.addEventListener('keydown', onKey);
    const prev = document.body.style.overflow;
    document.body.style.overflow = 'hidden';
    return () => {
      document.removeEventListener('keydown', onKey);
      document.body.style.overflow = prev;
    };
  }, [open, onClose]);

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

  const limpar = () => {
    if (!editable || !onChange) return;
    clearBlob();
    setRasterSrc(null);
    setSvgMarkup(null);
    onChange({ arte_url: null, preview_url: null });
  };

  const zoomIn = () => setZoom((z) => ZOOM_STEPS.find((s) => s > z + 0.01) ?? z);
  const zoomOut = () =>
    setZoom((z) => [...ZOOM_STEPS].reverse().find((s) => s < z - 0.01) ?? z);
  const zoomReset = () => setZoom(1);

  const hasPreview = Boolean(svgMarkup || rasterSrc);
  const mostrarDecisao = Boolean(onDecidir || decisao);

  if (!open || typeof document === 'undefined') return null;

  return createPortal(
    <div
      className="modelo-arte-preview"
      role="dialog"
      aria-modal="true"
      aria-labelledby={titleId}
      aria-describedby={hasCaption ? captionId : undefined}
    >
      <button
        type="button"
        className="modelo-arte-preview__backdrop"
        aria-label="Fechar"
        onClick={onClose}
      />
      <div className="modelo-arte-preview__panel">
        <div className="modelo-arte-preview__head">
          <div className="modelo-arte-preview__title">
            <h2 id={titleId}>{titulo.trim() || 'Arte do modelo'}</h2>
            {hasCaption ? (
              <div id={captionId} className="form-hint modelo-arte-preview__caption">
                {captionText ? <span>{captionText}</span> : null}
                {saidaOk ? (
                  <SaidaEtiquetaBadge
                    code={saidaEtiqueta}
                    variant="dense"
                    className="modelo-arte-preview__saida"
                  />
                ) : null}
              </div>
            ) : null}
          </div>
          <div className="modelo-arte-preview__zoom">
            <button type="button" className="btn btn-ghost" onClick={zoomOut} title="Diminuir">
              −
            </button>
            <button
              type="button"
              className="btn btn-ghost modelo-arte-preview__zoom-val"
              onClick={zoomReset}
              title="Ajustar à arte"
            >
              {Math.round(zoom * 100)}%
            </button>
            <button type="button" className="btn btn-ghost" onClick={zoomIn} title="Ampliar">
              +
            </button>
          </div>
          <button
            ref={closeRef}
            type="button"
            className="btn btn-ghost modelo-arte-preview__close"
            onClick={onClose}
          >
            Fechar
          </button>
        </div>

        <div className="modelo-arte-preview__body">
          {mostrarDecisao ? (
            <div className="modelo-arte-preview__decisao">
              <ModeloDecisaoSelo decisao={decisao} pendente={Boolean(onDecidir)} />
              {onDecidir ? (
                <>
                  <div className="btn-row">
                    <button
                      type="button"
                      className="btn btn-primary"
                      aria-pressed={decisao === 'APROVADO'}
                      disabled={decidindo}
                      onClick={() => onDecidir('APROVAR')}
                    >
                      Aprovar modelo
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
                  <p className="form-hint modelo-arte-preview__hint">
                    Pode trocar esta decisão até aprovar ou recusar a proposta.
                  </p>
                </>
              ) : null}
            </div>
          ) : null}

          {hasPreview ? (
            <div className="modelo-arte-preview__frame">
              <div
                className="modelo-arte-preview__stage"
                style={{ transform: `scale(${zoom})` }}
              >
                {svgMarkup ? (
                  <div ref={svgHostRef} className="modelo-arte-preview__svg-host" />
                ) : (
                  <img
                    src={rasterSrc!}
                    alt={titulo.trim() || 'Arte do modelo'}
                    className="modelo-arte-preview__img"
                  />
                )}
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
            >
              {editable
                ? 'Arraste um SVG/PNG aqui ou use Buscar arquivo'
                : 'Sem arte anexada neste modelo'}
            </div>
          )}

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
                className="btn"
                disabled={busy}
                onClick={() => fileRef.current?.click()}
              >
                {busy ? 'Enviando…' : 'Buscar arquivo'}
              </button>
              {hasPreview ? (
                <button type="button" className="btn btn-ghost" disabled={busy} onClick={limpar}>
                  Remover arte
                </button>
              ) : null}
              <p className="form-hint modelo-arte-preview__hint">
                SVG, PNG, JPG ou WebP · até 2&nbsp;MB · opcional · use +/− para zoom
              </p>
            </div>
          ) : null}

          {erro ? <p className="form-error">{erro}</p> : null}
        </div>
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

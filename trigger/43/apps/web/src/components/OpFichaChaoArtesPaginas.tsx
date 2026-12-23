import { useEffect, useLayoutEffect, useMemo, useRef, useState } from 'react';
import {
  fitSvgToContent,
  resolveArte,
  type ResolvedArte,
} from '../lib/arteModeloResolve';
import type { OpFichaChaoArteLinha } from '../lib/opFichaChao';
import { isSaidaEtiqueta, type SaidaEtiquetaCodigo } from '../lib/saidaEtiqueta';
import { SaidaEtiquetaFigura } from './SaidaEtiquetaFigura';

/**
 * Páginas de arte após a folha operacional da Ficha da OP.
 * Com saída no item → uma linha por arte: arte à esquerda, figura da saída à direita
 *   (1 arte = folha inteira; 2+ = 2 linhas por página).
 * Sem saída → 1 arte em página única; 2+ em grade 2×2 (até 4 por página).
 * Sem arte → não renderiza.
 */

type ResolvedSlot = {
  key: string;
  nome: string;
  resolved: ResolvedArte | null;
};

const QUADRANTS = 4;
/** Com a saída ao lado, cada arte ocupa uma linha da folha. */
const LINHAS_POR_PAGINA = 2;

function chunkArtes<T>(items: T[], size: number): T[][] {
  if (items.length === 0) return [];
  const pages: T[][] = [];
  for (let i = 0; i < items.length; i += size) {
    pages.push(items.slice(i, i + size));
  }
  return pages;
}

function ArteVisual({
  resolved,
  nome,
  className,
}: {
  resolved: ResolvedArte;
  nome: string;
  className?: string;
}) {
  const hostRef = useRef<HTMLDivElement>(null);

  useLayoutEffect(() => {
    if (resolved.kind !== 'svg' || !hostRef.current) return;
    const host = hostRef.current;
    host.innerHTML = resolved.markup;
    const svg = host.querySelector('svg');
    if (!(svg instanceof SVGSVGElement)) return;
    requestAnimationFrame(() => {
      fitSvgToContent(svg);
      requestAnimationFrame(() => fitSvgToContent(svg));
    });
  }, [resolved]);

  if (resolved.kind === 'raster') {
    return (
      <img
        className={className}
        src={resolved.src}
        alt={nome}
        decoding="async"
      />
    );
  }

  return (
    <div
      ref={hostRef}
      className={`op-chao-artes-svg-host ${className ?? ''}`.trim()}
      role="img"
      aria-label={nome}
    />
  );
}

function ArteMedia({ slot, loaded }: { slot: ResolvedSlot; loaded: boolean }) {
  if (!loaded) return null;
  if (!slot.resolved) return <span className="op-chao-artes-falha">Arte indisponível</span>;
  return <ArteVisual resolved={slot.resolved} nome={slot.nome} className="op-chao-artes-media" />;
}

function ArteCell({ slot, loaded }: { slot: ResolvedSlot | null; loaded: boolean }) {
  if (!slot) {
    return <div className="op-chao-artes-cell op-chao-artes-cell--vazio" aria-hidden />;
  }
  return (
    <div className="op-chao-artes-cell">
      <p className="op-chao-artes-nome">{slot.nome}</p>
      <div className="op-chao-artes-frame">
        <ArteMedia slot={slot} loaded={loaded} />
      </div>
    </div>
  );
}

function ArteSaidaLinha({
  slot,
  loaded,
  saidaCodigo,
}: {
  slot: ResolvedSlot;
  loaded: boolean;
  saidaCodigo: SaidaEtiquetaCodigo;
}) {
  return (
    <div className="op-chao-artes-linha">
      <p className="op-chao-artes-nome">{slot.nome}</p>
      <div className="op-chao-artes-dupla">
        <div className="op-chao-artes-frame">
          <ArteMedia slot={slot} loaded={loaded} />
        </div>
        <SaidaEtiquetaFigura code={saidaCodigo} className="op-chao-artes-saida" />
      </div>
    </div>
  );
}

export function OpFichaChaoArtesPaginas({
  artes,
  saidaCodigo = null,
}: {
  artes: OpFichaChaoArteLinha[];
  saidaCodigo?: SaidaEtiquetaCodigo | null;
}) {
  const [slots, setSlots] = useState<ResolvedSlot[]>([]);
  const signature = useMemo(
    () => artes.map((a) => `${a.key}|${a.arteUrl}`).join('\n'),
    [artes],
  );

  useEffect(() => {
    if (artes.length === 0) {
      setSlots([]);
      return;
    }
    let cancelled = false;
    const owned: string[] = [];

    void (async () => {
      const next: ResolvedSlot[] = [];
      for (const arte of artes) {
        let resolved: ResolvedArte | null = null;
        try {
          resolved = await resolveArte(arte.arteUrl);
          if (resolved?.kind === 'raster' && resolved.revoke) {
            if (cancelled) {
              URL.revokeObjectURL(resolved.src);
              resolved = null;
            } else {
              owned.push(resolved.src);
            }
          }
        } catch {
          resolved = null;
        }
        if (cancelled) continue;
        next.push({ key: arte.key, nome: arte.nome, resolved });
      }
      if (!cancelled) setSlots(next);
    })();

    return () => {
      cancelled = true;
      owned.forEach((src) => URL.revokeObjectURL(src));
    };
    // signature cobre a lista; artes omitido de propósito (evita refetch por ref).
    // eslint-disable-next-line react-hooks/exhaustive-deps -- signature é a chave estável
  }, [signature]);

  if (artes.length === 0) return null;

  const loaded = slots.length === artes.length;
  const ready: ResolvedSlot[] = loaded
    ? slots
    : artes.map((a) => ({ key: a.key, nome: a.nome, resolved: null }));

  if (saidaCodigo && isSaidaEtiqueta(saidaCodigo)) {
    const solo = ready.length === 1;
    return (
      <>
        {chunkArtes(ready, LINHAS_POR_PAGINA).map((page, pageIndex) => (
          <section
            key={`artes-saida-p${pageIndex}`}
            className={`op-chao-artes-pagina op-chao-artes-pagina--linhas${
              solo ? ' op-chao-artes-pagina--linha-unica' : ''
            }`}
            aria-label={
              solo
                ? `Arte e saída do modelo ${page[0].nome}`
                : `Artes e saída dos modelos · página ${pageIndex + 1}`
            }
          >
            {page.map((slot) => (
              <ArteSaidaLinha
                key={slot.key}
                slot={slot}
                loaded={loaded}
                saidaCodigo={saidaCodigo}
              />
            ))}
          </section>
        ))}
      </>
    );
  }

  if (ready.length === 1) {
    const slot = ready[0];
    return (
      <section
        className="op-chao-artes-pagina op-chao-artes-pagina--solo"
        aria-label={`Arte do modelo ${slot.nome}`}
      >
        <p className="op-chao-artes-nome">{slot.nome}</p>
        <div className="op-chao-artes-solo-frame">
          <ArteMedia slot={slot} loaded={loaded} />
        </div>
      </section>
    );
  }

  const pages = chunkArtes(ready, QUADRANTS);

  return (
    <>
      {pages.map((page, pageIndex) => {
        const cells: Array<ResolvedSlot | null> = [
          page[0] ?? null,
          page[1] ?? null,
          page[2] ?? null,
          page[3] ?? null,
        ];
        return (
          <section
            key={`artes-p${pageIndex}`}
            className="op-chao-artes-pagina op-chao-artes-pagina--grade"
            aria-label={`Artes dos modelos · página ${pageIndex + 1}`}
          >
            {cells.map((slot, i) => (
              <ArteCell
                key={slot?.key ?? `vazio-${pageIndex}-${i}`}
                slot={slot}
                loaded={loaded}
              />
            ))}
          </section>
        );
      })}
    </>
  );
}

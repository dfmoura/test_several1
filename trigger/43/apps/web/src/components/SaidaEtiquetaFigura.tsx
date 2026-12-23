import { saidaEtiquetaAsset, saidaEtiquetaLabel } from '../lib/saidaEtiqueta';

type Props = {
  code: string | null | undefined;
  className?: string;
};

/**
 * Figura canônica da saída em quadro inteiro, com rótulo — par da arte do modelo.
 * Ocupa o espaço do contêiner sem distorcer. Código inválido → não renderiza.
 */
export function SaidaEtiquetaFigura({ code, className = '' }: Props) {
  const asset = saidaEtiquetaAsset(code);
  const rotulo = saidaEtiquetaLabel(code);
  if (!asset || !rotulo) return null;

  return (
    <figure className={`saida-etiqueta-figura ${className}`.trim()}>
      {/* Rótulo visível no figcaption — alt vazio evita leitura em dobro. */}
      <img src={asset} alt="" className="saida-etiqueta-figura__img" />
      <figcaption className="saida-etiqueta-figura__rotulo">{rotulo}</figcaption>
    </figure>
  );
}

import {
  alocarQuantidadePorModelo,
  reconciliarMatrizFaixaRow,
  somaValorArteModelos,
  type ModeloComposicaoForm,
} from '../lib/orcamentoForm';
import { formatCurrency } from '../lib/format';
import { normalizeTintas } from '../lib/modeloTintas';
import {
  decisaoModeloCliente,
  type AcaoModeloCliente,
  type DecisaoModeloCliente,
} from '../lib/modeloDecisao';
import {
  modeloNaturezaLabel,
  normalizeModeloNatureza,
  type ModeloNatureza,
} from '../lib/modeloNatureza';
import { ModeloArteTrigger } from './ModeloArteOverlay';
import { ModeloDecisaoSelo } from './ModeloDecisaoSelo';
import { ModeloTintasTags } from './ModeloTintasTags';

export type ModeloComposicaoRow = {
  ordem?: number;
  nome?: string;
  percentual?: number;
  valor_arte?: number;
  arte_url?: string | null;
  tintas?: string[] | null;
  natureza?: ModeloNatureza | string | null;
  decisao?: DecisaoModeloCliente | null;
  decidido_em?: string | null;
};

/** Faixa de quantidade do ORC — base do rateio inteiro por modelo. */
export type FaixaQuantidadeRef = {
  key: string | number;
  quantidade: number;
  /** Destaca a coluna da faixa selecionada (proposta ao cliente). */
  highlighted?: boolean;
};

type Variant = 'pub' | 'data' | 'ficha';

type Props = {
  modelos: ModeloComposicaoRow[];
  /** 1+ faixas do ORC; quantidade inteira por arte (rateio canônico). */
  faixas?: FaixaQuantidadeRef[];
  /** Matriz [faixaIdx][modeloIdx] do snapshot — colunas independentes por faixa. */
  quantidadesPorFaixa?: number[][];
  variant?: Variant;
  className?: string;
  /** Omitir título quando o pai já renderiza o heading. */
  title?: string | null;
  hint?: string | null;
  /** Exibir coluna Vlr. Arte (default: só se algum valor > 0). */
  showValorArte?: boolean;
  /** Exibir coluna Cores da arte (default: se houver tinta, ou fora do variant data). */
  showTintas?: boolean;
  /** Exibir coluna Natureza (default: fora da proposta pública). */
  showNatureza?: boolean;
  /** Eco discreto no overlay da arte (proposta / ficha-cliente). */
  arteCaption?: string | null;
  /** Código de saída do item — desenho + rótulo no overlay. */
  arteSaida?: string | null;
  /** Miniatura/overlay da arte. Ficha PED contratual: off. */
  showArtePreview?: boolean;
  /**
   * auto: coluna só se alguma linha já foi decidida.
   * selo: sempre (ficha / prévia depois do envio), sem botão.
   * decidir: link do cliente — modal aprova ou reprova.
   */
  decisaoModo?: 'auto' | 'selo' | 'decidir';
  onDecidirModelo?: (modeloOrdem: number, acao: AcaoModeloCliente) => void;
  modeloDecidindoOrdem?: number | null;
};

function formatQtd(value: number): string {
  return Math.max(0, Math.floor(value) || 0).toLocaleString('pt-BR');
}

function toFormRows(modelos: ModeloComposicaoRow[]): ModeloComposicaoForm[] {
  return modelos.map((m, i) => ({
    ordem: Number(m.ordem) || i + 1,
    nome: String(m.nome ?? '').trim(),
    percentual: Number(m.percentual) || 0,
    valor_arte: Math.max(0, Number(m.valor_arte) || 0),
    arte_url: String(m.arte_url ?? '').trim() || null,
    tintas: normalizeTintas(m.tintas),
    natureza: normalizeModeloNatureza(m.natureza),
    decisao: decisaoModeloCliente(m.decisao),
    decidido_em: m.decidido_em ?? null,
  }));
}

/**
 * Tabela canônica: nome + valor da arte + quantidade(s) inteira(s) por faixa.
 * Visual apenas — matriz quando houver; senão `alocarQuantidadePorModelo` (equal-split se %).
 */
export function ModelosComposicaoTable({
  modelos,
  faixas = [],
  quantidadesPorFaixa,
  variant = 'data',
  className,
  title = 'Composição dos modelos',
  hint,
  showValorArte,
  showTintas,
  showNatureza,
  arteCaption,
  arteSaida,
  showArtePreview = true,
  decisaoModo = 'auto',
  onDecidirModelo,
  modeloDecidindoOrdem = null,
}: Props) {
  const rows = toFormRows(modelos).filter((m) => m.nome !== '');
  if (rows.length === 0) return null;

  const faixasOk = faixas.filter((f) => Number.isFinite(f.quantidade) && f.quantidade > 0);
  const alocPorFaixa = faixasOk.map((fx) => {
    const faixaIdx = typeof fx.key === 'number' ? fx.key : Number(fx.key) || 0;
    const stored = quantidadesPorFaixa?.[faixaIdx];
    const qs =
      Array.isArray(stored) && stored.length === rows.length
        ? reconciliarMatrizFaixaRow(stored, fx.quantidade)
        : alocarQuantidadePorModelo(fx.quantidade, rows).map((r) => r.quantidade);
    return { ...fx, qs };
  });

  const somaArtes = somaValorArteModelos(rows);
  const exibirArte = showValorArte ?? somaArtes > 0;
  const exibirTintas =
    showTintas ?? (rows.some((m) => (m.tintas?.length ?? 0) > 0) || variant !== 'data');
  /** Interna (data/ficha): sim. Proposta ao cliente: não. */
  const exibirNatureza = showNatureza ?? variant !== 'pub';
  /** Tela (data): coluna própria. Pub/ficha: miniatura no nome, só se houver arquivo. */
  const colunaPreview = showArtePreview && variant === 'data';
  const previewNoNome = showArtePreview && variant !== 'data';
  const decidir = decisaoModo === 'decidir' && Boolean(onDecidirModelo);
  const exibirDecisao =
    decisaoModo === 'selo' ||
    decidir ||
    rows.some((m) => m.decisao === 'APROVADO' || m.decisao === 'REPROVADO');
  const leadingCols =
    (colunaPreview ? 3 : 2) + (exibirNatureza ? 1 : 0) + (exibirDecisao ? 1 : 0);

  const defaultHint =
    variant === 'pub'
      ? null
      : alocPorFaixa.length === 0
        ? 'Distribuição da quantidade por arte neste serviço.'
        : alocPorFaixa.length === 1
          ? 'Quantidade de cada arte neste serviço.'
          : 'Quantidade de cada arte em cada faixa de quantidade.';

  const isPub = variant === 'pub';
  const tableClass = isPub
    ? 'orc-pub-modelos-table'
    : variant === 'ficha'
      ? 'ficha-table'
      : 'data-table orc-modelos-table';

  const wrapClass = isPub
    ? `orc-pub-modelos${className ? ` ${className}` : ''}`
    : `orc-modelos-detalhe${className ? ` ${className}` : ''}`;

  const TitleTag = isPub ? 'h3' : 'h4';
  /** Pub: mesmo subtítulo denso de Faixas (`orc-pub-item-sub`). */
  const titleClass = isPub ? 'orc-pub-item-sub' : 'orc-subsection-title';
  const numClass = isPub ? 'orc-pub-num orc-modelo-qtd-col' : 'orc-modelo-qtd-col';
  const arteClass = isPub ? 'orc-pub-num orc-modelo-arte-col' : 'orc-modelo-arte-col';
  const resolvedHint = hint !== undefined ? hint : defaultHint;

  return (
    <div className={wrapClass}>
      {title ? (
        <TitleTag
          className={titleClass}
          style={variant === 'data' ? { marginBottom: '0.35rem' } : undefined}
        >
          {title}
        </TitleTag>
      ) : null}
      {resolvedHint ? (
        <p
          className={isPub ? 'orc-pub-hint orc-pub-hint--tight' : 'form-hint'}
          style={{ marginTop: title ? 0 : undefined, marginBottom: '0.45rem' }}
        >
          {resolvedHint}
        </p>
      ) : null}
      <div className={isPub || variant === 'data' ? 'table-wrap' : undefined}>
        <table className={tableClass}>
          <thead>
            <tr>
              <th
                className={isPub ? 'orc-pub-modelos-ord' : undefined}
                style={variant === 'ficha' ? { width: '3rem' } : undefined}
              >
                #
              </th>
              {colunaPreview ? <th className="orc-modelo-arte-preview-col">Arte</th> : null}
              <th>{isPub ? 'Modelo' : 'Modelo (arte)'}</th>
              {exibirNatureza ? (
                <th className="orc-modelo-natureza-col" title="Natureza comercial desta arte">
                  Natureza
                </th>
              ) : null}
              {exibirDecisao ? <th className="orc-modelo-decisao-col">Cliente</th> : null}
              {exibirTintas ? (
                <th
                  className="orc-modelo-tintas-col"
                  title="Cores nomeadas desta arte — distintas das estações de impressão"
                >
                  Cores da arte
                </th>
              ) : null}
              {exibirArte ? (
                <th className={arteClass}>{isPub ? 'Arte' : 'Vlr. Arte'}</th>
              ) : null}
              {alocPorFaixa.length === 0 ? (
                <th className={numClass}>{isPub ? 'Qtd' : 'Quantidade'}</th>
              ) : (
                alocPorFaixa.map((fx) => (
                  <th
                    key={fx.key}
                    className={`${numClass}${fx.highlighted ? ' is-active' : ''}`}
                    title={
                      alocPorFaixa.length > 1
                        ? `Quantidade inteira na faixa de ${formatQtd(fx.quantidade)}`
                        : 'Quantidade inteira por arte'
                    }
                  >
                    {alocPorFaixa.length === 1
                      ? isPub
                        ? 'Qtd'
                        : 'Quantidade'
                      : formatQtd(fx.quantidade)}
                  </th>
                ))
              )}
            </tr>
          </thead>
          <tbody>
            {rows.map((m, i) => (
              <tr key={`${m.ordem}-${m.nome}`}>
                <td className={isPub ? 'orc-pub-modelos-ord' : undefined}>
                  {m.ordem || i + 1}
                </td>
                {colunaPreview ? (
                  <td className="orc-modelo-arte-preview-col">
                    <ModeloArteTrigger
                      nome={m.nome}
                      arteUrl={m.arte_url}
                      caption={arteCaption}
                      saidaEtiqueta={arteSaida}
                      decisao={m.decisao}
                    />
                  </td>
                ) : null}
                <td>
                  <span className="orc-modelo-nome-com-arte">
                    {previewNoNome && ((m.arte_url || '').trim() || decidir) ? (
                      <ModeloArteTrigger
                        nome={m.nome}
                        arteUrl={m.arte_url}
                        dense
                        caption={arteCaption}
                        saidaEtiqueta={arteSaida}
                        decisao={m.decisao}
                        abrirSemArte={decidir}
                        decidindo={decidir && modeloDecidindoOrdem === (m.ordem || i + 1)}
                        onDecidir={
                          decidir
                            ? (acao) => onDecidirModelo?.(m.ordem || i + 1, acao)
                            : undefined
                        }
                      />
                    ) : null}
                    <span>{m.nome}</span>
                  </span>
                </td>
                {exibirNatureza ? (
                  <td className="orc-modelo-natureza-col">{modeloNaturezaLabel(m.natureza)}</td>
                ) : null}
                {exibirDecisao ? (
                  <td className="orc-modelo-decisao-col">
                    {decidir ? (
                      <ModeloArteTrigger
                        nome={m.nome}
                        arteUrl={m.arte_url}
                        caption={arteCaption}
                        saidaEtiqueta={arteSaida}
                        decisao={m.decisao}
                        aparencia="selo"
                        decidindo={modeloDecidindoOrdem === (m.ordem || i + 1)}
                        onDecidir={(acao) => onDecidirModelo?.(m.ordem || i + 1, acao)}
                      />
                    ) : (
                      <ModeloDecisaoSelo decisao={m.decisao} pendente={exibirDecisao} />
                    )}
                  </td>
                ) : null}
                {exibirTintas ? (
                  <td className="orc-modelo-tintas-col">
                    <ModeloTintasTags tintas={m.tintas} empty="—" />
                  </td>
                ) : null}
                {exibirArte ? (
                  <td className={arteClass}>
                    {m.valor_arte > 0 ? formatCurrency(m.valor_arte) : '—'}
                  </td>
                ) : null}
                {alocPorFaixa.length === 0 ? (
                  <td className={numClass}>—</td>
                ) : (
                  alocPorFaixa.map((fx) => (
                    <td
                      key={fx.key}
                      className={`${numClass}${fx.highlighted ? ' is-active' : ''}`}
                    >
                      {formatQtd(fx.qs[i] ?? 0)}
                    </td>
                  ))
                )}
              </tr>
            ))}
          </tbody>
          {alocPorFaixa.length > 1 || exibirArte ? (
            <tfoot>
              <tr className="orc-modelos-table-total">
                <td colSpan={leadingCols}>Total</td>
                {exibirTintas ? <td className="orc-modelo-tintas-col" /> : null}
                {exibirArte ? (
                  <td className={arteClass}>{formatCurrency(somaArtes)}</td>
                ) : null}
                {alocPorFaixa.length === 0 ? (
                  <td className={numClass}>—</td>
                ) : (
                  alocPorFaixa.map((fx) => (
                    <td
                      key={fx.key}
                      className={`${numClass}${fx.highlighted ? ' is-active' : ''}`}
                    >
                      {formatQtd(fx.quantidade)}
                    </td>
                  ))
                )}
              </tr>
            </tfoot>
          ) : null}
        </table>
      </div>
    </div>
  );
}

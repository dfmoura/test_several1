import { Fragment, useEffect, useMemo, useRef, useState, type CSSProperties, type KeyboardEvent } from 'react';
import { Link } from 'react-router-dom';
import type { OrcamentoFaixaResult, OrcamentoResult } from '../lib/api';
import { formatCurrency } from '../lib/format';
import { prazoUtilLabel } from '../lib/prazoEntrega';
import type { ModeloComposicaoForm, OrcOverrides } from '../lib/orcamentoForm';
import {
  aplicarDraftParametros,
  buildParametrosAjusteLinhas,
  parseTarifasResolvidas,
  valorOverrideAtual,
  type ParametroAjusteId,
} from '../lib/orcamentoParametrosAjuste';
import {
  entregaComercialTexto,
  formatValorFrete,
  freteMotivoLabel,
  modoComFrete,
  totalPropostaFaixa,
} from '../lib/orcamentoFrete';
import {
  buildGuiaProducaoLinhas,
  GUIA_PRODUCAO_GRUPO_LABEL,
  type OrcGuiaProducaoEspec,
} from '../lib/orcamentoGuiaProducao';
import { useTableSort } from '../lib/useTableSort';
import { ModelosComposicaoTable } from './ModelosComposicaoTable';
import { modeloArteCaptionFromMedida } from './ModeloArteOverlay';
import { descontoAplicadoNoTotal, facasFromSnapshot, labelFerramentalAddOn, somaValorFacas } from '../lib/orcamentoForm';
import {
  buildItensResultadoUi,
  documentoMistoRevendaFabrica,
  documentoSomenteRevenda,
  indicePrimeiraRevenda,
  isOrcMultiItem,
  itemResultadoEhRevenda,
  necessidadeItemOrc,
  resumoTotaisItem,
  revendaLinhaResumo,
  rotuloItemOrc,
  rotuloPosicaoResultado,
  type OrcResultadoItemUi,
} from '../lib/orcamentoResultadoItens';
import { SortableTh } from './SortableTh';
import { NumericInput } from './NumericInput';

type AbaResultado = 'comercial' | 'interno' | 'producao';

export type ParametrosAjusteCtx = {
  papel: string;
  acabamento: string;
  maquina: string;
  cores: string;
  tubete: string;
  tipoTroca: string;
  rebobinacaoNome?: string;
  impostoPct: number;
  /** Comissão da faixa ativa (ou fallback). */
  comissaoPct: number;
  /** Comissão por índice de faixa — preferido quando há várias. */
  comissaoPctByFaixa?: number[];
  overrides: OrcOverrides;
};

export type ParametrosAjusteApply = {
  overrides: OrcOverrides;
  imposto_pct: number;
  comissao_pct: number;
  faixaIndex: number;
  /** Comissão por índice quando o usuário ajustou mais de uma faixa de uma vez. */
  comissaoPctByFaixa?: number[];
};

type Props = {
  calculo: OrcamentoResult;
  prazoEntregaDias?: number;
  validadeDias?: number;
  toleranciaQtdPct?: number | string;
  /** Composição nome+% — mesma visão da proposta ao cliente */
  modelosComposicao?: ModeloComposicaoForm[] | null;
  /** Matriz [faixaIdx][modeloIdx] — colunas independentes por escada. */
  modelosComposicaoQuantidades?: number[][] | null;
  /**
   * Especificação do ORC (form ou input_snapshot) — alimenta a Guia de produção.
   * Sem isto a aba mostra aviso; não atrapalha as outras abas.
   */
  guiaEspec?: OrcGuiaProducaoEspec | null;
  /**
   * true (padrão): prévia CONSOLIDADO após Calcular (modelos, prazo).
   * false: o detalhe já mostrou spec/condições — só números do motor
   * (estudo 32 · GERACAO §1.5: cálculo ≠ eco da ficha).
   * Geometria da faca fica na seção Faca (edição e orçamento salvo) — não na aba comercial.
   */
  echoEspecificacao?: boolean;
  /** Desconto do documento (cabeçalho). Não altera as linhas do motor. */
  valorDesconto?: number;
  /**
   * Prestação de serviço: sem breakdown de papel/faca e sem guia de produção.
   * Revenda não entra aqui — o documento só esconde fábrica quando todas as posições são REV.
   */
  modoServico?: boolean;
  /**
   * Contexto para ajustar parâmetros “ao seu entendimento” (só formulário editável).
   * Sem isto o painel é somente leitura (detalhe / snapshot).
   */
  parametrosAjuste?: ParametrosAjusteCtx | null;
  onAplicarParametros?: (a: ParametrosAjusteApply) => void | Promise<void>;
  /**
   * Pad interno do item (`valor_gordura`). Na edição dos Totais é o mesmo campo
   * da especificação: um valor, todas as faixas, enrich pós-motor.
   */
  valorGordura?: number;
  onCommitGordura?: (valor: number) => void | Promise<void>;
  /** Baixa interna do item (`valor_reducao`). Mesmo enrich da gordura. */
  valorReducao?: number;
  onCommitReducao?: (valor: number) => void | Promise<void>;
  aplicandoParametros?: boolean;
  /**
   * Contextos por item (form/show). Quando omitido e calculo.itens existe, monta só com result.
   * N=1: ignorado (fluxo clássico).
   */
  itensUi?: OrcResultadoItemUi[] | null;
  /**
   * Ordem 1-based do item em foco na Composição e na Guia.
   * Formulário e detalhe usam isto para a posição visível.
   */
  itemFocoOrdem?: number;
  /** Quando o seletor do resultado muda a posição, o pai acompanha. */
  onItemFocoOrdem?: (ordem: number) => void;
  /** Ordem 1-based do item editável no formulário — composição só ajusta este. */
  itemEdicaoOrdem?: number;
};

function formatParamValue(v: number | null, unidade: string): string {
  if (v == null || !Number.isFinite(v)) return '—';
  const n = v.toLocaleString('pt-BR', {
    minimumFractionDigits: unidade === '%' || unidade === 'min' || unidade === 'h' ? 0 : 2,
    maximumFractionDigits: 6,
  });
  return `${n} ${unidade}`;
}

/** Mesmo texto da coluna Qtde / unidade da Guia de produção, por nome do componente. */
function qtdeGuiaDoComponente(
  porItem: Map<string, string> | undefined,
  label: string,
): string {
  const qtde = porItem?.get(label)?.trim();
  return qtde ? qtde : '—';
}

type LinhaTotalComposicao = {
  label: string;
  valor: (fx: OrcamentoFaixaResult) => string;
  destaque?: boolean;
  nota?: string;
  /** Mesmo `valor_gordura` do item. */
  gordura?: boolean;
  /** Mesmo `valor_reducao` do item. */
  reducao?: boolean;
};

function linhasTotaisComposicao(opts: {
  calculo: OrcamentoResult;
  facaNova: boolean;
  valorArtes: number;
  mostrarFerramental: boolean;
  labelFerramental: string;
  mostrarFrete: boolean;
  editarGordura: boolean;
  editarReducao: boolean;
}): LinhaTotalComposicao[] {
  const {
    calculo,
    facaNova,
    valorArtes,
    mostrarFerramental,
    labelFerramental,
    mostrarFrete,
    editarGordura,
    editarReducao,
  } = opts;
  const gorduraAplicada = Number(calculo.valor_gordura) > 0;
  const reducaoAplicada = Number(calculo.valor_reducao) > 0;
  const linhas: LinhaTotalComposicao[] = [
    gorduraAplicada || reducaoAplicada
      ? {
          label: 'Serviço (base)',
          valor: (fx) => formatCurrency(fx.valor_etiqueta_base ?? fx.valor_etiqueta),
        }
      : {
          label: 'Serviço arredondado',
          valor: (fx) => formatCurrency(fx.valor_etiqueta),
        },
  ];
  if (gorduraAplicada || editarGordura) {
    linhas.push({
      label: 'Gordura',
      nota: 'interno — cliente não vê',
      gordura: true,
      valor: (fx) => formatCurrency(fx.valor_gordura ?? calculo.valor_gordura ?? 0),
    });
  }
  if (reducaoAplicada || editarReducao) {
    linhas.push({
      label: 'Redução',
      nota: 'interno — cliente não vê',
      reducao: true,
      valor: (fx) => formatCurrency(fx.valor_reducao ?? calculo.valor_reducao ?? 0),
    });
  }
  linhas.push({
    label: 'Matriz',
    valor: (fx) => formatCurrency(fx.valor_matriz),
  });
  if (mostrarFerramental) {
    linhas.push({
      label: labelFerramental,
      valor: (fx) => formatCurrency(fx.valor_faca_nova ?? calculo.valor_faca_nova ?? 0),
    });
  }
  if (valorArtes > 0) {
    linhas.push({
      label: 'Vlr. Arte',
      valor: (fx) => formatCurrency(fx.valor_artes ?? calculo.valor_artes ?? 0),
    });
  }
  if (mostrarFrete) {
    linhas.push({
      label: 'Frete',
      valor: (fx) =>
        formatValorFrete(fx.valor_frete, {
          aDefinir: modoComFrete(calculo.frete?.modo),
        }),
    });
  }
  linhas.push({
    label: 'Total da proposta',
    destaque: true,
    valor: (fx) =>
      formatCurrency(totalPropostaFaixa(fx, facaNova, calculo.valor_faca_nova, valorArtes)),
  });
  return linhas;
}

function leituraEmbalagemFaixa(
  fx: OrcamentoFaixaResult,
  etiqPorRolo: number | null,
  tubete: string | null,
): string | null {
  const q = Number(fx.quantidade);
  const rolos = Number(fx.rolos);
  if (!Number.isFinite(q) || q <= 0 || !Number.isFinite(rolos) || rolos <= 0) return null;
  const etiq = etiqPorRolo != null && etiqPorRolo > 0 ? etiqPorRolo : Math.round(q / rolos);
  const rolosTxt = Math.round(rolos).toLocaleString('pt-BR');
  const tub = (tubete ?? '').trim();
  const caixas = Number(fx.qtde_caixas);
  const cap = Number(fx.rolos_por_caixa);
  const medida = (fx.caixa_medida ?? '').trim();
  const partes = [
    `${Math.round(q).toLocaleString('pt-BR')} etiquetas`,
    `${etiq.toLocaleString('pt-BR')} por rolo`,
    `${rolosTxt} rolos`,
    tub ? `${rolosTxt} tubetes de ${tub}` : `${rolosTxt} tubetes`,
  ];
  if (Number.isFinite(caixas) && caixas > 0) {
    const detalhe = [
      medida || null,
      Number.isFinite(cap) && cap > 0 ? `${Math.round(cap).toLocaleString('pt-BR')} rolos por caixa` : null,
    ]
      .filter(Boolean)
      .join(', ');
    const caixaTxt = `${Math.round(caixas).toLocaleString('pt-BR')} ${Math.round(caixas) === 1 ? 'caixa' : 'caixas'}`;
    partes.push(detalhe ? `${caixaTxt} (${detalhe})` : caixaTxt);
  }
  return partes.join(' · ');
}

function ParametrosCalculoPanel({
  faixas,
  snapshot,
  motorVersion,
  calculo,
  parametrosAjuste,
  onAplicarParametros,
  aplicandoParametros,
  guiaEspec,
  modelosComposicao,
  valorGordura = 0,
  onCommitGordura,
  valorReducao = 0,
  onCommitReducao,
}: {
  faixas: OrcamentoFaixaResult[];
  snapshot?: Record<string, unknown>;
  motorVersion: number;
  calculo: OrcamentoResult;
  parametrosAjuste?: ParametrosAjusteCtx | null;
  onAplicarParametros?: (a: ParametrosAjusteApply) => void | Promise<void>;
  aplicandoParametros?: boolean;
  guiaEspec?: OrcGuiaProducaoEspec | null;
  modelosComposicao?: ModeloComposicaoForm[] | null;
  valorGordura?: number;
  onCommitGordura?: (valor: number) => void | Promise<void>;
  valorReducao?: number;
  onCommitReducao?: (valor: number) => void | Promise<void>;
}) {
  const [globalDraft, setGlobalDraft] = useState<Partial<Record<ParametroAjusteId, string>>>({});
  const [comissaoDraftByFaixa, setComissaoDraftByFaixa] = useState<Record<number, string>>({});
  const editavel = Boolean(parametrosAjuste && onAplicarParametros);

  const tarifas = useMemo(() => parseTarifasResolvidas(snapshot), [snapshot]);
  const impostoPct =
    parametrosAjuste?.impostoPct ??
    (typeof snapshot?.imposto_pct === 'number'
      ? snapshot.imposto_pct
      : Number(snapshot?.imposto_pct) || 16);

  useEffect(() => {
    setGlobalDraft({});
    setComissaoDraftByFaixa({});
  }, [snapshot, parametrosAjuste?.overrides, faixas]);

  const draftDirty =
    Object.keys(globalDraft).length > 0 || Object.keys(comissaoDraftByFaixa).length > 0;

  const comparativoScrollRef = useRef<HTMLDivElement | null>(null);
  const [comparativoOverflow, setComparativoOverflow] = useState(false);

  useEffect(() => {
    const el = comparativoScrollRef.current;
    if (!el) {
      setComparativoOverflow(false);
      return;
    }
    const medir = () => {
      setComparativoOverflow(el.scrollWidth - el.clientWidth > 1);
    };
    medir();
    const obs = typeof ResizeObserver !== 'undefined' ? new ResizeObserver(medir) : null;
    obs?.observe(el);
    if (el.firstElementChild) obs?.observe(el.firstElementChild);
    window.addEventListener('resize', medir);
    return () => {
      obs?.disconnect();
      window.removeEventListener('resize', medir);
    };
  }, [faixas.length, editavel]);

  const deslocarComparativo = (event: KeyboardEvent<HTMLDivElement>) => {
    if (event.target !== event.currentTarget) return;
    if (event.altKey || event.ctrlKey || event.metaKey) return;
    if (event.key !== 'ArrowLeft' && event.key !== 'ArrowRight') return;
    const el = event.currentTarget;
    if (el.scrollWidth - el.clientWidth <= 1) return;
    event.preventDefault();
    el.scrollBy({ left: event.key === 'ArrowRight' ? 80 : -80 });
  };

  const setDraftField = (faixaIndex: number, id: ParametroAjusteId, value: string) => {
    if (id === 'comissao') {
      setComissaoDraftByFaixa((prev) => ({ ...prev, [faixaIndex]: value }));
      return;
    }
    setGlobalDraft((prev) => ({ ...prev, [id]: value }));
  };

  const handleAplicar = () => {
    if (!parametrosAjuste || !onAplicarParametros || faixas.length === 0) return;

    const firstFaixa = faixas[0];
    const tintaUsaAcima =
      tarifas.tinta_faixa_m2 != null
        ? Number(firstFaixa.m2) > Number(tarifas.tinta_faixa_m2)
        : true;

    const mergedDraft: Partial<Record<ParametroAjusteId, string>> = { ...globalDraft };
    const comissaoPctByFaixa = faixas.map((_, i) => {
      const raw = comissaoDraftByFaixa[i];
      if (raw !== undefined && raw.trim() !== '') {
        const n = Number(raw.replace(',', '.'));
        if (Number.isFinite(n) && n >= 0) return n;
      }
      return parametrosAjuste.comissaoPctByFaixa?.[i] ?? parametrosAjuste.comissaoPct;
    });

    let applyFaixaIndex = 0;
    for (let i = 0; i < faixas.length; i += 1) {
      if (i in comissaoDraftByFaixa) {
        mergedDraft.comissao = comissaoDraftByFaixa[i];
        applyFaixaIndex = i;
        break;
      }
    }

    const applied = aplicarDraftParametros({
      draft: mergedDraft,
      overridesBase: parametrosAjuste.overrides,
      ctx: {
        papel: parametrosAjuste.papel,
        acabamento: parametrosAjuste.acabamento,
        maquina: parametrosAjuste.maquina,
        cores: parametrosAjuste.cores,
        tubete: parametrosAjuste.tubete,
        tipoTroca: parametrosAjuste.tipoTroca,
        rebobinacaoNome: parametrosAjuste.rebobinacaoNome ?? tarifas.rebobinacao ?? 'REBOBINAÇÃO',
        comissaoPct: comissaoPctByFaixa[applyFaixaIndex] ?? parametrosAjuste.comissaoPct,
        impostoPct: parametrosAjuste.impostoPct,
        tintaUsaAcima,
      },
    });

    void onAplicarParametros({
      ...applied,
      faixaIndex: applyFaixaIndex,
      comissaoPctByFaixa,
    });
  };

  const facaNova = Boolean(calculo.faca_nova);
  const valorArtes = Number(calculo.valor_artes) || 0;
  const facasRows = facasFromSnapshot({
    facas: calculo.facas,
    faca_nova: calculo.faca_nova,
    formato_faca: calculo.formato_faca,
    valor_faca_nova: calculo.valor_faca_nova,
  });
  const valorFerramental =
    somaValorFacas(facasRows) || Number(calculo.valor_faca_nova) || 0;
  const labelFerramental = labelFerramentalAddOn({
    facaNova,
    valor: valorFerramental,
    count: facasRows.length,
  });
  const mostrarFerramental = facaNova || valorFerramental > 0;
  const mostrarFrete = Boolean(calculo.frete);

  const faixasComLinhas = useMemo(
    () =>
      faixas.map((detalhe, faixaIndex) => {
        const comissaoPct =
          parametrosAjuste?.comissaoPctByFaixa?.[faixaIndex] ??
          parametrosAjuste?.comissaoPct ??
          0;
        return {
          detalhe,
          faixaIndex,
          quantidadeLabel: Number(detalhe.quantidade).toLocaleString('pt-BR'),
          comissaoPct,
          linhas: buildParametrosAjusteLinhas({
            tarifas,
            detalhe,
            comissaoPct,
            impostoPct,
          }),
        };
      }),
    [faixas, tarifas, impostoPct, parametrosAjuste?.comissaoPct, parametrosAjuste?.comissaoPctByFaixa],
  );

  const qtdePorFaixa = useMemo(
    () =>
      faixas.map((fx) => {
        const porItem = new Map<string, string>();
        for (const ln of buildGuiaProducaoLinhas(guiaEspec, fx, modelosComposicao)) {
          if (!porItem.has(ln.item)) porItem.set(ln.item, ln.quantidade);
        }
        return porItem;
      }),
    [faixas, guiaEspec, modelosComposicao],
  );

  const componenteRows = useMemo(() => {
    if (faixasComLinhas.length === 0) return [];
    return faixasComLinhas[0].linhas.map((base) => ({
      id: base.id,
      label: base.label,
      parametro: base.parametro,
      unidade: base.unidade,
      draftKey: base.draftKey,
      celulas: faixasComLinhas.map((fx) => ({
        faixaIndex: fx.faixaIndex,
        quantidadeLabel: fx.quantidadeLabel,
        detalhe: fx.detalhe,
        comissaoPct: fx.comissaoPct,
        qtde: qtdeGuiaDoComponente(qtdePorFaixa[fx.faixaIndex], base.label),
        linha: fx.linhas.find((ln) => ln.id === base.id)!,
      })),
    }));
  }, [faixasComLinhas, qtdePorFaixa]);

  const subtotalAteCaixa = useMemo(() => {
    const ateCaixa = new Set<ParametroAjusteId>([
      'papel',
      'maquina',
      'troca_produto',
      'troca_bobina',
      'tinta',
      'acabamento',
      'rebobinacao',
      'tubete',
      'caixa',
    ]);
    return faixasComLinhas.map((fx) => {
      let algum = false;
      let soma = 0;
      for (const ln of fx.linhas) {
        if (!ateCaixa.has(ln.id)) continue;
        if (ln.resultadoRs == null || !Number.isFinite(ln.resultadoRs)) continue;
        algum = true;
        soma += ln.resultadoRs;
      }
      return algum ? soma : null;
    });
  }, [faixasComLinhas]);

  const faixaBandClass = (faixaIndex: number) =>
    faixaIndex % 2 === 1 ? 'orc-params-faixa-band' : '';

  const colsPorFaixa = editavel ? 4 : 3;
  const faixaBorderClass = (faixaIndex: number) =>
    faixaIndex > 0 ? 'orc-params-faixa-border' : '';

  const comparativoStyle = {
    '--orc-faixas': faixas.length,
  } as CSSProperties;

  const faixaGridSpan = (faixaIndex: number) => ({
    gridColumn: `${2 + faixaIndex * colsPorFaixa} / span ${colsPorFaixa}`,
  });

  const renderAjusteInput = (cell: (typeof componenteRows)[number]['celulas'][number]) => {
    if (!parametrosAjuste) return null;
    const ln = cell.linha;
    if (ln.draftKey == null) {
      return (
        <div className="orc-params-input-wrap orc-params-input-wrap--estrutural">
          <span className="orc-params-estrutural" title={ln.parametro}>
            {ln.valorUsado != null
              ? ln.valorUsado.toLocaleString('pt-BR', {
                  minimumFractionDigits: 2,
                  maximumFractionDigits: 2,
                })
              : '—'}
          </span>
          <span className="orc-params-unidade" title={ln.unidade}>
            {ln.unidade}
          </span>
        </div>
      );
    }
    const tintaUsaAcima =
      tarifas.tinta_faixa_m2 != null
        ? Number(cell.detalhe.m2) > Number(tarifas.tinta_faixa_m2)
        : true;
    const existente = valorOverrideAtual(ln.id, parametrosAjuste.overrides, {
      papel: parametrosAjuste.papel,
      acabamento: parametrosAjuste.acabamento,
      maquina: parametrosAjuste.maquina,
      cores: parametrosAjuste.cores,
      tubete: parametrosAjuste.tubete,
      tipoTroca: parametrosAjuste.tipoTroca,
      rebobinacaoNome: parametrosAjuste.rebobinacaoNome ?? tarifas.rebobinacao ?? 'REBOBINAÇÃO',
      comissaoPct: cell.comissaoPct,
      impostoPct,
      tintaUsaAcima,
    });
    const draftVal =
      ln.id === 'comissao' ? comissaoDraftByFaixa[cell.faixaIndex] : globalDraft[ln.draftKey];
    const showDraft =
      draftVal !== undefined ? draftVal : existente != null ? String(existente) : '';
    return (
      <div className="orc-params-input-wrap">
        <input
          type="text"
          inputMode="decimal"
          className="orc-params-input"
          aria-label={`Ajuste ${ln.label} · ${cell.quantidadeLabel} un. (${ln.unidade})`}
          placeholder={
            ln.valorUsado != null
              ? ln.valorUsado.toLocaleString('pt-BR', { maximumFractionDigits: 6 })
              : 'default'
          }
          value={showDraft}
          onChange={(e) => setDraftField(cell.faixaIndex, ln.draftKey!, e.target.value)}
        />
        <span className="orc-params-unidade" title={ln.unidade}>
          {ln.unidade}
        </span>
      </div>
    );
  };

  return (
    <div className="orc-parametros-calculo">
      <p className="orc-result-meta" style={{ margin: '0 0 0.85rem' }}>
        Rastreio interno · motor v{motorVersion} · parâmetros do snapshot deste ORC (não da tarifa
        atual do catálogo).{' '}
        <Link to="/orcamentos/como-calcula">Ver regras →</Link>
      </p>

      <h3 className="orc-fluxo-subtitulo">Parâmetros utilizados no cálculo</h3>
      <p className="orc-result-meta" style={{ margin: '0 0 0.75rem' }}>
        {editavel
          ? 'Valor usado = default do catálogo (ou ajuste já gravado neste ORC). Em Ajustar, digite em qualquer faixa — parâmetros de custo alteram o ORC inteiro; comissão e imposto estim. alteram a faixa correspondente. Vazio volta ao default. Gordura sobe e Redução desce o serviço: internas, iguais em todas as faixas, e recalculam ao sair do campo.'
          : 'Fotografia das tarifas efetivas neste orçamento (somente leitura).'}
      </p>

      {comparativoOverflow ? (
        <p id="orc-params-overflow-hint" className="orc-params-overflow-hint">
          Deslize para ver as demais faixas.
        </p>
      ) : null}

      <div
        className={`orc-params-comparativo ${editavel ? '' : 'orc-params-comparativo--leitura'}`}
        style={comparativoStyle}
      >
        <div
          className="orc-params-comparativo-scroll"
          ref={comparativoScrollRef}
          role="table"
          aria-label="Parâmetros utilizados no cálculo por faixa"
          tabIndex={comparativoOverflow ? 0 : undefined}
          aria-describedby={comparativoOverflow ? 'orc-params-overflow-hint' : undefined}
          onKeyDown={comparativoOverflow ? deslocarComparativo : undefined}
        >
          <div className="orc-params-grid orc-params-grid--faixa-labels" role="row">
            <div className="orc-params-cell orc-params-cell-comp orc-params-sticky" role="columnheader" />
            {faixasComLinhas.map((fx) => (
              <div
                key={fx.faixaIndex}
                className={`orc-params-cell orc-params-faixa-label ${faixaBorderClass(fx.faixaIndex)} ${faixaBandClass(fx.faixaIndex)}`}
                style={faixaGridSpan(fx.faixaIndex)}
                role="columnheader"
              >
                {fx.quantidadeLabel} un.
              </div>
            ))}
          </div>

          <div className="orc-params-grid orc-params-grid--head" role="row">
            <div
              className="orc-params-cell orc-params-cell-comp orc-params-sticky orc-params-head-comp"
              role="columnheader"
            >
              Componente
            </div>
            {faixasComLinhas.map((fx) => (
              <Fragment key={fx.faixaIndex}>
                <div
                  className={`orc-params-cell orc-params-head-sub ${faixaBorderClass(fx.faixaIndex)} ${faixaBandClass(fx.faixaIndex)}`}
                  role="columnheader"
                >
                  Qtde / unidade
                </div>
                <div
                  className={`orc-params-cell orc-params-head-sub ${faixaBandClass(fx.faixaIndex)}`}
                  role="columnheader"
                >
                  Valor usado
                </div>
                <div
                  className={`orc-params-cell orc-params-head-sub ${faixaBandClass(fx.faixaIndex)}`}
                  role="columnheader"
                >
                  Resultado
                </div>
                {editavel ? (
                  <div
                    className={`orc-params-cell orc-params-head-sub ${faixaBandClass(fx.faixaIndex)}`}
                    role="columnheader"
                  >
                    Ajustar
                  </div>
                ) : null}
              </Fragment>
            ))}
          </div>

          {componenteRows.map((row) => (
            <Fragment key={row.id}>
            <div className="orc-params-grid orc-params-grid--body" role="row">
              <div
                className="orc-params-cell orc-params-cell-comp orc-params-sticky"
                role="rowheader"
              >
                <strong>{row.label}</strong>
                <div className="field-note">{row.parametro}</div>
              </div>
              {row.celulas.map((cell) => (
                <Fragment key={cell.faixaIndex}>
                  <div
                    className={`orc-params-cell orc-params-qtde num ${faixaBorderClass(cell.faixaIndex)} ${faixaBandClass(cell.faixaIndex)}`}
                    role="cell"
                  >
                    {cell.qtde}
                  </div>
                  <div
                    className={`orc-params-cell orc-params-valor num ${faixaBandClass(cell.faixaIndex)}`}
                    role="cell"
                  >
                    {formatParamValue(cell.linha.valorUsado, cell.linha.unidade)}
                  </div>
                  <div
                    className={`orc-params-cell orc-params-resultado num ${faixaBandClass(cell.faixaIndex)}`}
                    role="cell"
                  >
                    {cell.linha.resultadoRs != null
                      ? formatCurrency(cell.linha.resultadoRs)
                      : '—'}
                  </div>
                  {editavel ? (
                    <div
                      className={`orc-params-cell orc-params-ajuste-cell ${faixaBandClass(cell.faixaIndex)}`}
                      role="cell"
                    >
                      {renderAjusteInput(cell)}
                    </div>
                  ) : null}
                </Fragment>
              ))}
            </div>
            {row.id === 'caixa' ? (
              <div
                className="orc-params-grid orc-params-grid--body orc-params-grid--subtotal"
                role="row"
              >
                <div
                  className="orc-params-cell orc-params-cell-comp orc-params-sticky"
                  role="rowheader"
                >
                  <strong>Subtotal</strong>
                  <div className="field-note">até Caixa</div>
                </div>
                {row.celulas.map((cell) => (
                  <Fragment key={cell.faixaIndex}>
                    <div
                      className={`orc-params-cell orc-params-qtde num ${faixaBorderClass(cell.faixaIndex)} ${faixaBandClass(cell.faixaIndex)}`}
                      role="cell"
                    />
                    <div
                      className={`orc-params-cell orc-params-valor num ${faixaBandClass(cell.faixaIndex)}`}
                      role="cell"
                    />
                    <div
                      className={`orc-params-cell orc-params-resultado num ${faixaBandClass(cell.faixaIndex)}`}
                      role="cell"
                    >
                      <strong>
                        {subtotalAteCaixa[cell.faixaIndex] != null
                          ? formatCurrency(subtotalAteCaixa[cell.faixaIndex]!)
                          : '—'}
                      </strong>
                    </div>
                    {editavel ? (
                      <div
                        className={`orc-params-cell orc-params-ajuste-cell ${faixaBandClass(cell.faixaIndex)}`}
                        role="cell"
                      />
                    ) : null}
                  </Fragment>
                ))}
              </div>
            ) : null}
            </Fragment>
          ))}

          <h3 className="orc-fluxo-subtitulo orc-params-totais-titulo">Totais</h3>

          <div className="orc-params-totais-divider" aria-hidden="true" />

          <div className="orc-params-grid orc-params-grid--totais orc-params-grid--totais-head" role="row">
            <div className="orc-params-cell orc-params-cell-comp orc-params-sticky" role="columnheader" />
            {faixasComLinhas.map((fx) => (
              <div
                key={fx.faixaIndex}
                className={`orc-params-cell orc-params-faixa-label ${faixaBorderClass(fx.faixaIndex)} ${faixaBandClass(fx.faixaIndex)}`}
                style={faixaGridSpan(fx.faixaIndex)}
                role="columnheader"
              >
                {fx.quantidadeLabel} un.
              </div>
            ))}
          </div>

          {linhasTotaisComposicao({
            calculo,
            facaNova,
            valorArtes,
            mostrarFerramental,
            labelFerramental,
            mostrarFrete,
            editarGordura: Boolean(onCommitGordura),
            editarReducao: Boolean(onCommitReducao),
          }).map((linha) => (
            <div
              key={linha.label}
              className={`orc-params-grid orc-params-grid--totais ${linha.destaque ? 'orc-params-grid--totais-destaque' : ''} ${linha.gordura || linha.reducao ? 'orc-params-grid--gordura' : ''}`}
              role="row"
            >
              <div
                className="orc-params-cell orc-params-cell-comp orc-params-sticky"
                role="rowheader"
              >
                {linha.label}
                {linha.nota ? <div className="field-note">{linha.nota}</div> : null}
                {linha.gordura && onCommitGordura ? (
                  <NumericInput
                    className="orc-params-input orc-params-gordura-input"
                    aria-label="Gordura em reais, interna, igual em todas as faixas"
                    min={0}
                    step="0.01"
                    value={Math.max(0, Number(valorGordura) || 0)}
                    emptyCommit={0}
                    blankZero
                    placeholder="0,00"
                    disabled={aplicandoParametros}
                    onCommit={(v) => {
                      void onCommitGordura(v === '' ? 0 : Math.max(0, v));
                    }}
                  />
                ) : null}
                {linha.reducao && onCommitReducao ? (
                  <NumericInput
                    className="orc-params-input orc-params-reducao-input"
                    aria-label="Redução em reais, interna, igual em todas as faixas"
                    min={0}
                    step="0.01"
                    value={Math.max(0, Number(valorReducao) || 0)}
                    emptyCommit={0}
                    blankZero
                    placeholder="0,00"
                    disabled={aplicandoParametros}
                    onCommit={(v) => {
                      void onCommitReducao(v === '' ? 0 : Math.max(0, v));
                    }}
                  />
                ) : null}
              </div>
              {faixas.map((fx, i) => (
                <Fragment key={i}>
                  <div
                    className={`orc-params-cell orc-params-qtde num ${faixaBorderClass(i)} ${faixaBandClass(i)}`}
                    style={{ gridColumn: 2 + i * colsPorFaixa }}
                    role="cell"
                  >
                    —
                  </div>
                  <div
                    className={`orc-params-cell orc-params-total-valor num ${faixaBandClass(i)}`}
                    style={{
                      gridColumn: `${3 + i * colsPorFaixa} / span ${colsPorFaixa - 1}`,
                    }}
                    role="cell"
                  >
                    {linha.destaque ? <strong>{linha.valor(fx)}</strong> : linha.valor(fx)}
                  </div>
                </Fragment>
              ))}
            </div>
          ))}
        </div>
      </div>

      {mostrarFrete && modoComFrete(calculo.frete?.modo) ? (
        <p className="orc-result-meta" style={{ margin: '0.55rem 0 0' }}>
          {freteMotivoLabel(calculo.frete?.motivo) ??
            'Frete informativo — não entra no total nem no unitário.'}
        </p>
      ) : null}

      {editavel ? (
        <div className="btn-row" style={{ marginTop: '0.85rem' }}>
          <button
            type="button"
            className="btn btn-primary btn-sm"
            disabled={aplicandoParametros || !draftDirty}
            onClick={handleAplicar}
          >
            {aplicandoParametros ? 'Recalculando…' : 'Aplicar e recalcular'}
          </button>
          {draftDirty ? (
            <button
              type="button"
              className="btn btn-secondary btn-sm"
              disabled={aplicandoParametros}
              onClick={() => {
                setGlobalDraft({});
                setComissaoDraftByFaixa({});
              }}
            >
              Descartar rascunho
            </button>
          ) : null}
        </div>
      ) : null}
    </div>
  );
}

function ComercialFaixasTable({
  faixas,
  facaNova,
  valorFacaNova,
  valorArtes,
  labelFaca = 'Ferramental',
  mostrarFrete,
  freteADefinir,
  modoServico,
  etiqPorRolo,
  tubete,
}: {
  faixas: OrcamentoFaixaResult[];
  facaNova: boolean;
  valorFacaNova?: number;
  valorArtes?: number;
  labelFaca?: string;
  mostrarFrete: boolean;
  freteADefinir?: boolean;
  modoServico?: boolean;
  /** Embalagem comercial (input) — constante em todas as faixas. */
  etiqPorRolo?: number | null;
  tubete?: string | null;
}) {
  const etiqRolo = Number(etiqPorRolo);
  const etiqRoloOk = Number.isFinite(etiqRolo) && etiqRolo > 0;

  const sortGetters = useMemo(
    () => ({
      quantidade: (fx: OrcamentoFaixaResult) => Number(fx.quantidade) || 0,
      etiqueta: (fx: OrcamentoFaixaResult) => Number(fx.valor_etiqueta) || 0,
      etiq_por_rolo: () => (etiqRoloOk ? etiqRolo : 0),
      rolos: (fx: OrcamentoFaixaResult) => Number(fx.rolos) || 0,
      etiquetas: (fx: OrcamentoFaixaResult) => Number(fx.quantidade) || 0,
      total_etiquetas: (fx: OrcamentoFaixaResult) => Number(fx.valor_etiqueta) || 0,
      unitario: (fx: OrcamentoFaixaResult) => {
        const q = Number(fx.quantidade) || 1;
        return (Number(fx.valor_etiqueta) || 0) / q;
      },
      valor_rolo: (fx: OrcamentoFaixaResult) => {
        const et = Number(fx.valor_etiqueta) || 0;
        const rolos = Number(fx.rolos) || 0;
        return rolos > 0 ? et / rolos : 0;
      },
      matriz: (fx: OrcamentoFaixaResult) => Number(fx.valor_matriz) || 0,
      total: (fx: OrcamentoFaixaResult) =>
        totalPropostaFaixa(fx, facaNova, valorFacaNova, valorArtes),
    }),
    [facaNova, valorFacaNova, valorArtes, etiqRolo, etiqRoloOk],
  );

  const { sorted, sorts, sortKey, sortDir, requestSort } = useTableSort(faixas, sortGetters);

  if (modoServico) {
    return (
      <div className="table-wrap orc-faixas-comerciais-wrap">
        <table className="data-table orc-faixas-comerciais-table">
          <thead>
            <tr>
              <SortableTh
                column="quantidade"
                sorts={sorts}
                sortKey={sortKey}
                sortDir={sortDir}
                onSort={requestSort}
                className="num"
                label="Quantidade"
              >
                Qtd
              </SortableTh>
              <SortableTh
                column="etiqueta"
                sorts={sorts}
                sortKey={sortKey}
                sortDir={sortDir}
                onSort={requestSort}
                className="num"
                label="Total das etiquetas"
              >
                Total
              </SortableTh>
              <SortableTh
                column="unitario"
                sorts={sorts}
                sortKey={sortKey}
                sortDir={sortDir}
                onSort={requestSort}
                className="num"
                label="Unitário"
              >
                Unit
              </SortableTh>
              {(valorArtes ?? 0) > 0 ? (
                <th className="num" title="Valor da arte">
                  Arte
                </th>
              ) : null}
              {facaNova ? (
                <th className="num" title={labelFaca}>
                  {labelFaca}
                </th>
              ) : null}
              {mostrarFrete ? <th className="num">Frete</th> : null}
              <SortableTh
                column="total"
                sorts={sorts}
                sortKey={sortKey}
                sortDir={sortDir}
                onSort={requestSort}
                className="num"
                label="Total da proposta"
              >
                Total
              </SortableTh>
            </tr>
          </thead>
          <tbody>
            {sorted.map((fx, i) => {
              const q = Number(fx.quantidade) || 1;
              const et = Number(fx.valor_etiqueta) || 0;
              const total = totalPropostaFaixa(fx, facaNova, valorFacaNova, valorArtes);
              return (
                <tr key={i}>
                  <td className="num">{q.toLocaleString('pt-BR')}</td>
                  <td className="num">{formatCurrency(et)}</td>
                  <td className="num">{formatCurrency(et / q)}</td>
                  {(valorArtes ?? 0) > 0 ? (
                    <td className="num">
                      {formatCurrency(fx.valor_artes ?? valorArtes)}
                    </td>
                  ) : null}
                  {facaNova ? (
                    <td className="num">
                      {formatCurrency(fx.valor_faca_nova ?? valorFacaNova ?? 0)}
                    </td>
                  ) : null}
                  {mostrarFrete ? (
                    <td className="num">
                      {formatValorFrete(fx.valor_frete, { aDefinir: freteADefinir })}
                    </td>
                  ) : null}
                  <td className="num">
                    <strong>{formatCurrency(total)}</strong>
                  </td>
                </tr>
              );
            })}
          </tbody>
        </table>
      </div>
    );
  }

  const mostrarArtes = (valorArtes ?? 0) > 0;
  return (
    <>
    <div className="table-wrap orc-faixas-comerciais-wrap">
      <table className="data-table orc-faixas-comerciais-table">
        <thead>
          <tr>
            <SortableTh
              column="etiq_por_rolo"
              sorts={sorts}
              sortKey={sortKey}
              sortDir={sortDir}
              onSort={requestSort}
              className="num"
              label="Etiquetas por rolo"
            >
              <>
                Etiq.
                <span className="orc-faixas-th-sub">por rolo</span>
              </>
            </SortableTh>
            <SortableTh
              column="rolos"
              sorts={sorts}
              sortKey={sortKey}
              sortDir={sortDir}
              onSort={requestSort}
              className="num"
            >
              Rolos
            </SortableTh>
            <SortableTh
              column="etiquetas"
              sorts={sorts}
              sortKey={sortKey}
              sortDir={sortDir}
              onSort={requestSort}
              className="num"
            >
              Etiquetas
            </SortableTh>
            <SortableTh
              column="total_etiquetas"
              sorts={sorts}
              sortKey={sortKey}
              sortDir={sortDir}
              onSort={requestSort}
              className="num"
              label="Subtotal das etiquetas"
            >
              Subtotal
            </SortableTh>
            <SortableTh
              column="unitario"
              sorts={sorts}
              sortKey={sortKey}
              sortDir={sortDir}
              onSort={requestSort}
              className="num"
              label="Unitário"
            >
              Unit
            </SortableTh>
            <SortableTh
              column="valor_rolo"
              sorts={sorts}
              sortKey={sortKey}
              sortDir={sortDir}
              onSort={requestSort}
              className="num"
              label="Valor do rolo"
            >
              <>
                Valor
                <span className="orc-faixas-th-sub">rolo</span>
              </>
            </SortableTh>
            <SortableTh
              column="matriz"
              sorts={sorts}
              sortKey={sortKey}
              sortDir={sortDir}
              onSort={requestSort}
              className="num"
              label="Matriz / clichê"
            >
              Matriz
            </SortableTh>
            {mostrarArtes ? (
              <th className="num" title="Valor da arte">
                Arte
              </th>
            ) : null}
            {facaNova ? (
              <th className="num" title={labelFaca}>
                {labelFaca}
              </th>
            ) : null}
            {mostrarFrete ? <th className="num">Frete</th> : null}
            <SortableTh
              column="total"
              sorts={sorts}
              sortKey={sortKey}
              sortDir={sortDir}
              onSort={requestSort}
              className="num"
              label="Total da proposta"
            >
              Total
            </SortableTh>
          </tr>
        </thead>
        <tbody>
          {sorted.map((fx, i) => {
            const q = Number(fx.quantidade) || 1;
            const et = Number(fx.valor_etiqueta) || 0;
            const rolos = Number(fx.rolos) || 0;
            const valorRolo = rolos > 0 ? et / rolos : null;
            const etiqFaixa = etiqRoloOk
              ? etiqRolo
              : rolos > 0 && q > 0
                ? Math.round(q / rolos)
                : null;
            const total = totalPropostaFaixa(fx, facaNova, valorFacaNova, valorArtes);
            return (
              <tr key={i}>
                <td className="num">
                  {etiqFaixa != null ? etiqFaixa.toLocaleString('pt-BR') : '—'}
                </td>
                <td className="num">
                  {rolos > 0 ? Math.round(rolos).toLocaleString('pt-BR') : '—'}
                </td>
                <td className="num">{q.toLocaleString('pt-BR')}</td>
                <td className="num">{formatCurrency(et)}</td>
                <td className="num">{formatCurrency(et / q)}</td>
                <td className="num">
                  {valorRolo != null ? formatCurrency(valorRolo) : '—'}
                </td>
                <td className="num">{formatCurrency(fx.valor_matriz)}</td>
                {mostrarArtes ? (
                  <td className="num">
                    {formatCurrency(fx.valor_artes ?? valorArtes)}
                  </td>
                ) : null}
                {facaNova ? (
                  <td className="num">
                    {formatCurrency(fx.valor_faca_nova ?? valorFacaNova ?? 0)}
                  </td>
                ) : null}
                {mostrarFrete ? (
                  <td className="num">
                    {formatValorFrete(fx.valor_frete, { aDefinir: freteADefinir })}
                  </td>
                ) : null}
                <td className="num">
                  <strong>{formatCurrency(total)}</strong>
                </td>
              </tr>
            );
          })}
        </tbody>
      </table>
    </div>
    {sorted.some((fx) => leituraEmbalagemFaixa(fx, etiqRoloOk ? etiqRolo : null, tubete ?? null)) ? (
      <ul className="orc-result-meta" style={{ margin: '0.75rem 0 0', paddingLeft: '1.1rem' }}>
        {sorted.map((fx, i) => {
          const leitura = leituraEmbalagemFaixa(fx, etiqRoloOk ? etiqRolo : null, tubete ?? null);
          if (!leitura) return null;
          return <li key={i}>{leitura}</li>;
        })}
      </ul>
    ) : null}
  </>
  );
}

function GuiaProducaoPanel({
  espec,
  faixa,
  faixas,
  faixaIndex,
  onFaixa,
  modelosComposicao,
}: {
  espec: OrcGuiaProducaoEspec | null | undefined;
  faixa: OrcamentoFaixaResult | undefined;
  faixas: OrcamentoFaixaResult[];
  faixaIndex: number;
  onFaixa: (i: number) => void;
  modelosComposicao?: ModeloComposicaoForm[] | null;
}) {
  const linhas = useMemo(
    () => buildGuiaProducaoLinhas(espec, faixa, modelosComposicao),
    [espec, faixa, modelosComposicao],
  );

  return (
    <>
      <p className="orc-result-meta">
        Lista operacional na mesma sequência da composição comercial — consumos
        físicos, sem preços. Troca produto e troca bobina em linhas próprias;
        faca e artes ao final.
      </p>
      {faixas.length > 1 ? (
        <div className="btn-row" style={{ marginBottom: '0.75rem' }}>
          {faixas.map((fx, i) => (
            <button
              key={i}
              type="button"
              className={`btn btn-sm ${faixaIndex === i ? 'btn-primary' : 'btn-secondary'}`}
              onClick={() => onFaixa(i)}
            >
              {Number(fx.quantidade).toLocaleString('pt-BR')} un.
            </button>
          ))}
        </div>
      ) : null}
      {!espec || linhas.length === 0 ? (
        <p className="form-hint" style={{ margin: 0 }}>
          Calcule com a especificação completa para montar a guia desta faixa.
        </p>
      ) : (
        <>
        <div className="table-wrap">
          <table className="data-table orc-guia-producao-table">
            <thead>
              <tr>
                <th>Grupo</th>
                <th>Item</th>
                <th>Especificação</th>
                <th>Qtde / unidade</th>
                <th>Nota</th>
              </tr>
            </thead>
            <tbody>
              {linhas.map((ln, i) => (
                <tr key={`${ln.grupo}-${ln.item}-${i}`}>
                  <td>
                    <span className="orc-guia-grupo">{GUIA_PRODUCAO_GRUPO_LABEL[ln.grupo]}</span>
                  </td>
                  <td>
                    <strong>{ln.item}</strong>
                  </td>
                  <td>{ln.especificacao}</td>
                  <td className="orc-guia-qtd">{ln.quantidade}</td>
                  <td className="orc-guia-nota">{ln.nota ?? '—'}</td>
                </tr>
              ))}
            </tbody>
          </table>
        </div>
        </>
      )}
    </>
  );
}

function PropostaItemBloco({
  item,
  modoServico,
  defaultOpen,
}: {
  item: OrcResultadoItemUi;
  modoServico: boolean;
  defaultOpen: boolean;
}) {
  const result = item.result;
  const faixas = result.faixas ?? [];
  const facasRows = facasFromSnapshot({
    facas: result.facas,
    faca_nova: result.faca_nova,
    formato_faca: result.formato_faca,
    valor_faca_nova: result.valor_faca_nova,
  });
  const valorFerramental =
    somaValorFacas(facasRows) || Number(result.valor_faca_nova) || 0;
  const facaNova = Boolean(result.faca_nova);
  const mostrarFerramental = facaNova || valorFerramental > 0;
  const labelFerramental = labelFerramentalAddOn({
    facaNova,
    valor: valorFerramental,
    count: facasRows.length,
  });
  const valorArtes = Number(result.valor_artes) || 0;
  const modelos = item.modelosComposicao;
  const { total } = resumoTotaisItem(result);

  return (
    <details className="orc-item-detalhe" open={defaultOpen}>
      <summary className="orc-item-detalhe-summary">
        <strong>{rotuloPosicaoResultado(item)}</strong>
        <span className="orc-result-meta" style={{ margin: 0 }}>
          {formatCurrency(total)}
          {valorFerramental > 0 ? ` · facas ${formatCurrency(valorFerramental)}` : ''}
          {valorArtes > 0 ? ` · artes ${formatCurrency(valorArtes)}` : ''}
        </span>
      </summary>
      <div className="orc-item-detalhe-body">
        {modelos.length > 0 ? (
          <ModelosComposicaoTable
            variant="data"
            className="orc-modelos-resultado"
            hint={null}
            showValorArte
            arteCaption={modeloArteCaptionFromMedida(item.guiaEspec?.medida)}
            arteSaida={item.guiaEspec?.saida_etiqueta}
            modelos={modelos}
            faixas={faixas.map((fx, i) => ({
              key: i,
              quantidade: Number(fx.quantidade) || 0,
            }))}
            quantidadesPorFaixa={item.quantidadesPorFaixa}
          />
        ) : null}
        <ComercialFaixasTable
          faixas={faixas}
          facaNova={mostrarFerramental}
          valorFacaNova={result.valor_faca_nova}
          valorArtes={valorArtes}
          labelFaca={labelFerramental}
          mostrarFrete={false}
          freteADefinir={false}
          modoServico={modoServico}
          etiqPorRolo={
            item.guiaEspec?.etiq_por_rolo != null && item.guiaEspec.etiq_por_rolo !== ''
              ? Number(item.guiaEspec.etiq_por_rolo)
              : null
          }
          tubete={item.guiaEspec?.tubete ?? null}
        />
      </div>
    </details>
  );
}

export function OrcamentoResultado({
  calculo,
  prazoEntregaDias,
  validadeDias,
  toleranciaQtdPct,
  modelosComposicao,
  modelosComposicaoQuantidades,
  guiaEspec,
  echoEspecificacao = true,
  valorDesconto = 0,
  modoServico = false,
  parametrosAjuste = null,
  onAplicarParametros,
  valorGordura = 0,
  onCommitGordura,
  valorReducao = 0,
  onCommitReducao,
  aplicandoParametros = false,
  itensUi: itensUiProp = null,
  itemFocoOrdem,
  onItemFocoOrdem,
  itemEdicaoOrdem,
}: Props) {
  const servico = modoServico || calculo.tipo_operacao === 'SERVICO';
  const [aba, setAba] = useState<AbaResultado>('comercial');
  const [faixaDetalhe, setFaixaDetalhe] = useState(0);
  /** Multi vale para qualquer N>1 de venda (misto ou só REV). Serviço permanece homogêneo. */
  const multi = !servico && isOrcMultiItem(calculo);
  const fechamentoDoc = descontoAplicadoNoTotal(
    valorDesconto,
    Number(calculo.totais?.soma_primeira_faixa_proposta) || 0,
  );

  const itensUi = useMemo(() => {
    if (!multi) {
      return buildItensResultadoUi(calculo, [
        {
          ordem: 1,
          modelosComposicao: modelosComposicao ?? [],
          guiaEspec: guiaEspec ?? null,
          necessidade:
            itensUiProp?.[0]?.necessidade ?? necessidadeItemOrc(calculo),
        },
      ]);
    }
    return itensUiProp && itensUiProp.length > 0
      ? itensUiProp
      : buildItensResultadoUi(calculo);
  }, [multi, calculo, itensUiProp, modelosComposicao, guiaEspec]);

  const somenteRevenda = !servico && documentoSomenteRevenda(itensUi);
  const mistoRevendaFabrica = !servico && documentoMistoRevendaFabrica(itensUi);
  /** Serviço ou orçamento inteiro de revenda: só proposta comercial, sem fábrica. */
  const comercialInformado = servico || somenteRevenda;

  const [itemAbaLivre, setItemAbaLivre] = useState(0);
  useEffect(() => {
    setItemAbaLivre(0);
    setFaixaDetalhe(0);
  }, [calculo.itens?.length, calculo.totais?.soma_primeira_faixa_proposta]);

  useEffect(() => {
    setFaixaDetalhe(0);
  }, [itemFocoOrdem]);

  const indiceFoco =
    multi && itemFocoOrdem != null
      ? itensUi.findIndex((it) => it.ordem === itemFocoOrdem)
      : -1;
  const itemAba =
    indiceFoco >= 0
      ? indiceFoco
      : Math.min(itemAbaLivre, Math.max(0, itensUi.length - 1));

  const itemAtivo = itensUi[itemAba] ?? itensUi[0];
  const itemAtivoRevenda = !servico && itemResultadoEhRevenda(itemAtivo);
  const resultAtivo = itemAtivo?.result ?? calculo;
  const faixas = resultAtivo.faixas ?? [];
  const detalhe = faixas[faixaDetalhe] ?? faixas[0];
  const indiceRevendaGrupo = indicePrimeiraRevenda(itensUi);

  const valorArtes = Number(resultAtivo.valor_artes) || 0;
  const facasRows = facasFromSnapshot({
    facas: resultAtivo.facas,
    faca_nova: resultAtivo.faca_nova,
    formato_faca: resultAtivo.formato_faca,
    valor_faca_nova: resultAtivo.valor_faca_nova,
  });
  const valorFerramental =
    somaValorFacas(facasRows) || Number(resultAtivo.valor_faca_nova) || 0;
  const labelFerramental = labelFerramentalAddOn({
    facaNova: Boolean(resultAtivo.faca_nova),
    valor: valorFerramental,
    count: facasRows.length,
  });
  const mostrarFerramental = Boolean(resultAtivo.faca_nova) || valorFerramental > 0;
  const modelosVisiveis = multi
    ? itemAtivo?.modelosComposicao ?? []
    : (modelosComposicao ?? []).filter((m) => String(m.nome ?? '').trim() !== '');

  const abaAtiva: AbaResultado = comercialInformado ? 'comercial' : aba;
  const podeAjustarItem =
    !multi ||
    itemEdicaoOrdem == null ||
    itemAtivo?.ordem === itemEdicaoOrdem;

  /** Composição/Guia: misto = guias de etiqueta + uma guia REV (ADR_ORC_ITEM_REVENDA). */
  const seletorItens =
    multi && itensUi.length > 1 ? (
      <div
        className="orc-modo-tabs orc-modo-tabs-sub orc-modo-tabs-itens"
        role="tablist"
        aria-label="Itens do resultado"
        style={{ marginBottom: '0.85rem' }}
      >
        {(mistoRevendaFabrica
          ? itensUi.filter((it) => !itemResultadoEhRevenda(it))
          : itensUi
        ).map((it) => {
          const i = itensUi.findIndex((x) => x.ordem === it.ordem);
          const rotuloGuia = rotuloItemOrc(it.ordem, it.rotulo);
          return (
            <button
              key={it.ordem}
              type="button"
              role="tab"
              aria-selected={itemAba === i}
              className={itemAba === i ? 'active' : ''}
              title={rotuloGuia}
              onClick={() => {
                setItemAbaLivre(i);
                setFaixaDetalhe(0);
                onItemFocoOrdem?.(it.ordem);
              }}
            >
              {rotuloGuia}
            </button>
          );
        })}
        {mistoRevendaFabrica && indiceRevendaGrupo >= 0 ? (
          <button
            type="button"
            role="tab"
            aria-selected={itemAtivoRevenda}
            className={itemAtivoRevenda ? 'active' : ''}
            title="Produtos de revenda"
            onClick={() => {
              const rev = itensUi[indiceRevendaGrupo];
              setItemAbaLivre(indiceRevendaGrupo);
              setFaixaDetalhe(0);
              onItemFocoOrdem?.(rev.ordem);
            }}
          >
            Produtos de revenda
          </button>
        ) : null}
      </div>
    ) : null;

  return (
    <section className="card orc-resultado">
      <div className="card-body">
        <div className="orc-result-tabs" role="tablist" aria-label="Visões do orçamento">
          <button
            type="button"
            role="tab"
            aria-selected={abaAtiva === 'comercial'}
            className={abaAtiva === 'comercial' ? 'active' : ''}
            onClick={() => setAba('comercial')}
          >
            Proposta comercial
          </button>
          {comercialInformado ? null : (
            <>
              <button
                type="button"
                role="tab"
                aria-selected={abaAtiva === 'interno'}
                className={abaAtiva === 'interno' ? 'active' : ''}
                onClick={() => setAba('interno')}
              >
                Composição comercial
              </button>
              <button
                type="button"
                role="tab"
                aria-selected={abaAtiva === 'producao'}
                className={abaAtiva === 'producao' ? 'active' : ''}
                onClick={() => setAba('producao')}
              >
                Guia de produção
              </button>
            </>
          )}
        </div>

        {abaAtiva !== 'producao' ? (
          <p className="orc-result-meta">
            {servico ? (
              <>
                Preço comercial informado · arredondamento para cima em múltiplo de R$ 10
                {prazoEntregaDias != null
                  ? ` · ${prazoUtilLabel(
                      calculo.prazo_efetivo_dias ?? prazoEntregaDias,
                      calculo.data_entrega_prevista,
                    )}`
                  : ''}
                {validadeDias != null ? ` · validade ${validadeDias} dias` : ''}
                {toleranciaQtdPct != null ? ` · ±${toleranciaQtdPct}%` : ''}
              </>
            ) : somenteRevenda ? (
              <>
                Preço comercial da revenda · NF-e, sem produção
                {prazoEntregaDias != null
                  ? ` · ${prazoUtilLabel(
                      calculo.prazo_efetivo_dias ?? prazoEntregaDias,
                      calculo.data_entrega_prevista,
                    )}`
                  : ''}
                {validadeDias != null ? ` · validade ${validadeDias} dias` : ''}
              </>
            ) : multi ? (
              <>
                {calculo.totais?.n_itens ?? itensUi.length} itens neste orçamento
                {prazoEntregaDias != null
                  ? ` · ${prazoUtilLabel(
                      calculo.prazo_efetivo_dias ?? prazoEntregaDias,
                      calculo.data_entrega_prevista,
                    )}`
                  : ''}
                {validadeDias != null ? ` · validade ${validadeDias} dias` : ''}
                {toleranciaQtdPct != null ? ` · ±${toleranciaQtdPct}%` : ''}
                {calculo.frete
                  ? ` · ${entregaComercialTexto({
                      modo: calculo.frete.modo,
                      valorFrete: calculo.frete.valor_informado,
                      modFrete: calculo.frete.mod_frete,
                      transportadorNome: calculo.frete.transportador_nome,
                    })}${
                      calculo.frete.destino_label ? ` (${calculo.frete.destino_label})` : ''
                    }`
                  : ''}
              </>
            ) : (
              <>
                Matriz:{' '}
                {calculo.cobra_matriz ? formatCurrency(calculo.valor_matriz) : 'Isenta'}
                {(() => {
                  const snap = calculo.catalog_snapshot?.matriz_cm2;
                  const tarifa =
                    typeof snap === 'number'
                      ? snap
                      : typeof snap === 'string' && snap !== ''
                        ? Number(snap)
                        : null;
                  return tarifa != null && Number.isFinite(tarifa)
                    ? ` · tarifa ${Number(tarifa).toLocaleString('pt-BR', {
                        style: 'currency',
                        currency: 'BRL',
                        minimumFractionDigits: 2,
                        maximumFractionDigits: 6,
                      })}/cm²`
                    : '';
                })()}
                {mostrarFerramental
                  ? ` · ${labelFerramental} ${formatCurrency(calculo.valor_faca_nova ?? 0)}${
                      calculo.prazo_faca_dias != null ? ` (+${calculo.prazo_faca_dias}d)` : ''
                    }`
                  : ''}
                {valorArtes > 0 ? ` · Vlr. Arte ${formatCurrency(valorArtes)}` : ''}
                {echoEspecificacao && prazoEntregaDias != null
                  ? ` · ${prazoUtilLabel(
                      calculo.prazo_efetivo_dias ?? prazoEntregaDias,
                      calculo.data_entrega_prevista,
                    )}`
                  : ''}
                {echoEspecificacao && validadeDias != null ? ` · validade ${validadeDias} dias` : ''}
                {echoEspecificacao && toleranciaQtdPct != null
                  ? ` · ±${toleranciaQtdPct}%`
                  : ''}
                {calculo.frete
                  ? ` · ${entregaComercialTexto({
                      modo: calculo.frete.modo,
                      valorFrete: calculo.frete.valor_informado,
                      modFrete: calculo.frete.mod_frete,
                      transportadorNome: calculo.frete.transportador_nome,
                    })}${
                      calculo.frete.destino_label ? ` (${calculo.frete.destino_label})` : ''
                    }`
                  : ''}
              </>
            )}
          </p>
        ) : null}

        {abaAtiva === 'comercial' ? (
          <>
            {multi && calculo.totais ? (
              <div className="orc-multi-resumo" style={{ marginBottom: '1rem' }}>
                <h4 className="orc-fluxo-subtitulo" style={{ marginTop: 0 }}>
                  Total do orçamento
                </h4>
                <p className="orc-result-meta" style={{ margin: '0.25rem 0 0.75rem' }}>
                  <strong style={{ fontSize: '1.2rem' }}>
                    {formatCurrency(fechamentoDoc.total)}
                  </strong>
                  <span className="field-note">
                    {' '}
                    · {calculo.totais.n_itens} itens · 1ª quantidade de cada item
                    {fechamentoDoc.desconto > 0
                      ? ` · desconto ${formatCurrency(fechamentoDoc.desconto)}`
                      : ''}
                  </span>
                </p>
                <div className="table-wrap">
                  <table className="data-table">
                    <thead>
                      <tr>
                        {somenteRevenda ? (
                          <>
                            <th>Produto</th>
                            <th className="num">Qtde</th>
                            <th className="num">Unitário</th>
                          </>
                        ) : (
                          <>
                            <th>Item</th>
                            <th className="num">Facas</th>
                            <th className="num">Artes</th>
                          </>
                        )}
                        <th className="num">Total</th>
                      </tr>
                    </thead>
                    <tbody>
                      {itensUi.map((it) => {
                        const r = resumoTotaisItem(it.result);
                        const rev = somenteRevenda ? revendaLinhaResumo(it.result) : null;
                        return (
                          <tr key={it.ordem}>
                            {rev ? (
                              <>
                                <td>{rev.produto}</td>
                                <td className="num">{rev.quantidade.toLocaleString('pt-BR')}</td>
                                <td className="num">{formatCurrency(rev.unitario)}</td>
                              </>
                            ) : (
                              <>
                                <td>{rotuloItemOrc(it.ordem, it.rotulo)}</td>
                                <td className="num">{formatCurrency(r.valorFacas)}</td>
                                <td className="num">{formatCurrency(r.valorArtes)}</td>
                              </>
                            )}
                            <td className="num">{formatCurrency(rev ? rev.total : r.total)}</td>
                          </tr>
                        );
                      })}
                    </tbody>
                  </table>
                </div>
                <p className="field-note" style={{ marginTop: '0.65rem' }}>
                  {somenteRevenda
                    ? 'Frete, validade e condições são do orçamento (não se repetem por item).'
                    : 'Frete, validade e condições são do orçamento (não se repetem por item). Abra cada item para ver faixas e composição.'}
                </p>
              </div>
            ) : null}

            {multi ? (
              <div className="orc-itens-acordeao">
                {itensUi.map((it, i) => (
                  <PropostaItemBloco
                    key={it.ordem}
                    item={it}
                    modoServico={servico || itemResultadoEhRevenda(it)}
                    defaultOpen={i === 0}
                  />
                ))}
              </div>
            ) : (
              <>
                {modelosVisiveis.length > 0 ? (
                  <ModelosComposicaoTable
                    variant="data"
                    className="orc-modelos-resultado"
                    hint={null}
                    showValorArte
                    arteCaption={modeloArteCaptionFromMedida(guiaEspec?.medida)}
                    arteSaida={guiaEspec?.saida_etiqueta}
                    modelos={modelosVisiveis}
                    faixas={faixas.map((fx, i) => ({
                      key: i,
                      quantidade: Number(fx.quantidade) || 0,
                    }))}
                    quantidadesPorFaixa={modelosComposicaoQuantidades ?? undefined}
                  />
                ) : null}
                <ComercialFaixasTable
                  faixas={faixas}
                  facaNova={mostrarFerramental}
                  valorFacaNova={resultAtivo.valor_faca_nova}
                  valorArtes={valorArtes}
                  labelFaca={labelFerramental}
                  mostrarFrete={Boolean(calculo.frete)}
                  freteADefinir={modoComFrete(calculo.frete?.modo)}
                  modoServico={comercialInformado}
                  etiqPorRolo={
                    guiaEspec?.etiq_por_rolo != null && guiaEspec.etiq_por_rolo !== ''
                      ? Number(guiaEspec.etiq_por_rolo)
                      : null
                  }
                  tubete={guiaEspec?.tubete ?? null}
                />
              </>
            )}

            {calculo.frete ? (
              <p className="orc-result-meta" style={{ marginTop: '0.65rem' }}>
                {[
                  entregaComercialTexto({
                    modo: calculo.frete.modo,
                    valorFrete: calculo.frete.valor_informado,
                    modFrete: calculo.frete.mod_frete,
                    transportadorNome: calculo.frete.transportador_nome,
                  }),
                  calculo.frete.destino_label || null,
                  freteMotivoLabel(calculo.frete.motivo),
                ]
                  .filter(Boolean)
                  .join(' · ')}{' '}
                · informativo, fora do total e do unitário
              </p>
            ) : null}
          </>
        ) : null}

        {abaAtiva === 'interno' ? (
          <>
            {seletorItens}
            {itemAtivoRevenda ? (
              <p className="form-hint" style={{ marginTop: 0 }}>
                {mistoRevendaFabrica
                  ? 'Produtos de revenda: preço comercial, sem composição de fábrica. A fábrica vale só para a etiqueta sob medida.'
                  : `${rotuloItemOrc(itemAtivo.ordem, itemAtivo.rotulo)} é produto de revenda: preço comercial, sem composição de fábrica.`}
              </p>
            ) : (
              <>
            {multi && !podeAjustarItem ? (
              <p className="field-note" style={{ marginTop: 0 }}>
                Ajuste de parâmetros só no item em edição no formulário (
                {rotuloItemOrc(itemEdicaoOrdem ?? 1)}). Aqui a visão é somente leitura.
              </p>
            ) : null}
            {multi ? (
              <p className="orc-result-meta" style={{ marginTop: 0 }}>
                Composição de custo — {rotuloItemOrc(itemAtivo.ordem, itemAtivo.rotulo)}
                {resultAtivo.cobra_matriz
                  ? ` · matriz ${formatCurrency(resultAtivo.valor_matriz)}`
                  : ' · matriz isenta'}
              </p>
            ) : null}
            <ParametrosCalculoPanel
              faixas={faixas}
              calculo={resultAtivo}
              guiaEspec={multi ? itemAtivo?.guiaEspec : guiaEspec}
              modelosComposicao={modelosVisiveis}
              snapshot={resultAtivo.catalog_snapshot}
              parametrosAjuste={podeAjustarItem ? parametrosAjuste : null}
              onAplicarParametros={podeAjustarItem ? onAplicarParametros : undefined}
              valorGordura={podeAjustarItem ? valorGordura : Number(resultAtivo.valor_gordura) || 0}
              onCommitGordura={podeAjustarItem ? onCommitGordura : undefined}
              valorReducao={podeAjustarItem ? valorReducao : Number(resultAtivo.valor_reducao) || 0}
              onCommitReducao={podeAjustarItem ? onCommitReducao : undefined}
              aplicandoParametros={aplicandoParametros}
              motorVersion={
                typeof resultAtivo.motor_version === 'number'
                  ? resultAtivo.motor_version
                  : typeof resultAtivo.catalog_snapshot?.motor_version === 'number'
                    ? (resultAtivo.catalog_snapshot.motor_version as number)
                    : 1
              }
            />
              </>
            )}
          </>
        ) : null}

        {abaAtiva === 'producao' ? (
          <>
            {seletorItens}
            {itemAtivoRevenda ? (
              <p className="form-hint" style={{ marginTop: 0 }}>
                {mistoRevendaFabrica
                  ? 'Produtos de revenda: sem guia de produção. A fábrica vale só para a etiqueta sob medida.'
                  : `${rotuloItemOrc(itemAtivo.ordem, itemAtivo.rotulo)} é produto de revenda: sem guia de produção. A fábrica vale só para a etiqueta sob medida.`}
              </p>
            ) : (
              <>
            {multi ? (
              <p className="orc-result-meta" style={{ marginTop: 0 }}>
                Guia operacional — {rotuloItemOrc(itemAtivo.ordem, itemAtivo.rotulo)}
              </p>
            ) : null}
            <GuiaProducaoPanel
              espec={multi ? itemAtivo.guiaEspec : guiaEspec}
              faixa={detalhe}
              faixas={faixas}
              faixaIndex={Math.min(faixaDetalhe, Math.max(0, faixas.length - 1))}
              onFaixa={setFaixaDetalhe}
              modelosComposicao={modelosVisiveis}
            />
              </>
            )}
          </>
        ) : null}
      </div>
    </section>
  );
}

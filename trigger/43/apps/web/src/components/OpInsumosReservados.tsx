import { useMemo, useRef, useState, type ReactNode } from 'react';
import { Link } from 'react-router-dom';
import { LocalSaldoCampo } from './LocalSaldoCampo';
import { OpEscolhaOverlay } from './OpEscolhaOverlay';
import { OpConsumoBobina } from './OpConsumoBobina';
import { OpRetornoBobinas } from './OpRetornoBobinas';
import { PartidaDivisaoQuadro } from './PartidaDivisaoQuadro';
import { SeparacaoVolumesOverlay } from './SeparacaoVolumesOverlay';
import {
  ApiError,
  api,
  type OpInsumoOpcao,
  type OpRetiradaVolume,
  type OrdemProducao,
  type OrdemProducaoMaterial,
} from '../lib/api';
import type { EstoqueQrVolumeInfo } from '../lib/estoqueQrFila';
import { formatDecimalBr } from '../lib/format';
import {
  balancoMetragem,
  bloqueioSaidaKitCritico,
  faltaCoberturaVolumes,
  formatLeituraBobina,
  textoBalancoSaida,
  formatLotePick,
  formatQtdePick,
  formatVolumeDimensao,
  insumoComMetragem,
  larguraMmDoMaterial,
  larguraMmNecessidadeOp,
  linhaConfirmarSugerida,
  m2ParaMetros,
  metrosParaM2,
  modoRetirada,
  nomeProdutoLinha,
  qtdeLinhaPick,
  qtdeVolumeTotal,
  rotuloPolegada,
  rotuloProdutoVolume,
  qtdeContadaDigitada,
  qtdeContadaExibida,
  qtdeContadaInteira,
  qtdeContadaTeto,
  unidadeContada,
  unidadeExibicao,
  volumeCabeNaLinha,
  volumesParaEscolha,
  type VolumePickMarca,
} from '../lib/producaoPick';
import {
  baldesDoPlanoPartida,
  impactoPerdaPartida,
  type BaldesAreaM2,
} from '../lib/partidaPerdaImpacto';
import {
  hrefFichaEstoque,
  OP_COMPONENTE_ORDEM,
  opComponenteForaDoKit,
  opComponenteLabel,
  opKitEstado,
  opKitEstadoLabel,
  opKitNome,
  parseQtdeDigitada,
} from '../lib/producaoUi';
import {
  bobinasRetornoPendentes,
  metrosConsumoDoPlano,
  passaRetornoDoPlanoM2,
  planosConsumoNoChao,
} from '../lib/partidaUi';
type VolumeLinha = { lote_id: number; qtde: string };

type Props = {
  op: OrdemProducao;
  podeEstoque: boolean;
  canWrite: boolean;
  podeProducao?: boolean;
  onOp: (data: OrdemProducao) => void;
};

/**
 * Carrinho da OP começa vazio — sugestão FEFO não é escolha.
 * «Usar sugestão» preenche a partir de `retirada.volumes` (já filtrados pela largura do papel).
 */
function volumesIniciais(_m: OrdemProducaoMaterial): VolumeLinha[] {
  return [];
}

/** Payload FEFO da API (volumes sugeridos que cobrem a necessidade). */
function volumesDaSugestao(m: OrdemProducaoMaterial): VolumeLinha[] {
  return (m.retirada?.volumes ?? [])
    .filter((v) => v.lote_id && parseQtdeDigitada(v.qtde_retirar) > 0)
    .map((v) => ({
      lote_id: v.lote_id as number,
      qtde: String(parseQtdeDigitada(v.qtde_retirar)),
    }));
}

function qtdeUnidadeInicial(m: OrdemProducaoMaterial): string {
  const n = qtdeLinhaPick(m) || parseQtdeDigitada(m.qtde_planejada);
  if (!(n > 0)) return '';
  if (unidadeContada(m.unidade)) return qtdeContadaExibida(n);
  return String(n);
}

function divergeDoSugerido(atual: VolumeLinha[], inicial: VolumeLinha[]): boolean {
  if (atual.length !== inicial.length) return true;
  const ids = (rows: VolumeLinha[]) => rows.map((row) => row.lote_id).sort((a, b) => a - b);
  const a = ids(atual);
  const b = ids(inicial);
  return a.some((id, i) => id !== b[i]);
}

function picksDe(materiais: OrdemProducaoMaterial[] | undefined) {
  const vols: Record<number, VolumeLinha[]> = {};
  const uns: Record<number, string> = {};
  const produtos: Record<number, number> = {};
  for (const m of materiais ?? []) {
    if (modoRetirada(m) === 'volume') vols[m.id] = volumesIniciais(m);
    else uns[m.id] = qtdeUnidadeInicial(m);
    if (m.produto?.id && opKitEstado(m) !== 'sem_estoque') produtos[m.id] = m.produto.id;
  }
  return { vols, uns, produtos };
}

function agrupar(linhas: OrdemProducaoMaterial[]) {
  const map = new Map<string, OrdemProducaoMaterial[]>();
  for (const m of linhas) {
    const key = (m.componente ?? 'OUTRO').trim().toUpperCase() || 'OUTRO';
    const arr = map.get(key) ?? [];
    arr.push(m);
    map.set(key, arr);
  }
  return [...map.keys()]
    .sort((a, b) => {
      const ia = OP_COMPONENTE_ORDEM.indexOf(a as (typeof OP_COMPONENTE_ORDEM)[number]);
      const ib = OP_COMPONENTE_ORDEM.indexOf(b as (typeof OP_COMPONENTE_ORDEM)[number]);
      if (ia === -1 && ib === -1) return a.localeCompare(b, 'pt-BR');
      if (ia === -1) return 1;
      if (ib === -1) return -1;
      return ia - ib;
    })
    .map((key) => ({
      key,
      label: opComponenteLabel(key),
      linhas: map.get(key) ?? [],
    }));
}

type ApontadoGuia = {
  componente: string;
  origem_texto: string;
  qtde?: string;
  unidade?: string;
  metragem?: string | null;
  motivo?: string;
};

function textoApontado(a: ApontadoGuia): string {
  const n = parseQtdeDigitada(a.qtde);
  const metros = parseQtdeDigitada(a.metragem);
  const un = (a.unidade ?? '').toUpperCase();
  const area = un === 'M2' || un === 'M²';
  if (!(n > 0) && !(metros > 0)) return '—';
  if (area && metros > 0) return `${formatQtdePick(n, 'm²')} · ${formatQtdePick(metros, 'm')}`;
  if (area) return formatQtdePick(n, 'm²');
  return formatQtdePick(n, unidadeExibicao(a.unidade));
}

function LinhaApontada({ a }: { a: ApontadoGuia }) {
  return (
    <div className="orc-faixas-bloco">
      <div className="orc-section-head">
        <h4 className="orc-subsection-title">
          {opKitNome({ componente: a.componente, origem_texto: a.origem_texto })}
          <span className="muted" style={{ fontWeight: 500, marginLeft: 8 }}>
            {a.motivo ? 'Sem cadastro' : 'Apontado no orçamento'}
          </span>
        </h4>
      </div>
      <p className="op-insumo-balanco">
        <span>
          <em>Precisa</em>
          <strong>{textoApontado(a)}</strong>
        </span>
      </p>
      {a.motivo ? <p className="form-hint" style={{ marginTop: 0 }}>{a.motivo}</p> : null}
    </div>
  );
}

function BalancoPapel({
  material,
  op,
  linhas,
  saiu = false,
}: {
  material: OrdemProducaoMaterial;
  op: OrdemProducao;
  linhas: Array<{ vol?: OpRetiradaVolume; qtde: string | number }>;
  saiu?: boolean;
}) {
  const saldoBase = balancoMetragem(material, op, linhas);
  if (!saldoBase) return null;
  // Com plano oficial: Passa = Σ area_retorno (não Saiu−Precisa — evita fantasma pós-perda).
  const passaPlano = saiu ? passaRetornoDoPlanoM2(material) : null;
  const L = larguraMmDoMaterial(material) || larguraMmNecessidadeOp(material, op);
  const saldo =
    passaPlano == null
      ? saldoBase
      : {
          ...saldoBase,
          passaM2: passaPlano,
          passaM: L > 0 ? passaPlano / (L / 1000) : saldoBase.passaM,
        };
  let nRetorno = bobinasRetornoPendentes(material).length;
  if (nRetorno <= 0) {
    // Antes da saída: preview nos volumes escolhidos.
    for (const { vol } of linhas) {
      const p = vol?.partida_preview;
      if (!p) continue;
      if (p.refile && parseQtdeDigitada(p.refile.qtde) > 0) nRetorno += 1;
      if (p.sobra && parseQtdeDigitada(p.sobra.qtde) > 0) nRetorno += 1;
    }
  }
  const texto = textoBalancoSaida(saldo, saiu, {
    retornoBobinas: nRetorno > 0 ? nRetorno : undefined,
  });
  return (
    <p
      className="op-insumo-balanco"
      aria-live="polite"
      title={
        nRetorno > 1
          ? `Passa = ${nRetorno} bobinas a devolver (refile + sobra). Detalhe em «O que volta ao estoque».`
          : 'Precisa é a metragem da ordem. Escolhido é a bobina inteira: metro do rolo e área do volume.'
      }
    >
      <span>
        <em>Precisa</em>
        <strong>{texto.precisa}</strong>
      </span>
      <span>
        <em>{texto.marcadoRotulo}</em>
        <strong>{texto.marcado}</strong>
      </span>
      <span className={`op-insumo-balanco__${texto.tom}`}>
        <em>{texto.coberturaRotulo}</em>
        <strong>{texto.cobertura}</strong>
      </span>
    </p>
  );
}

function rotuloMedidaLinha(origem: string | null | undefined): string | null {
  const nums = (origem ?? '').match(/\d+/g) ?? [];
  if (nums.length < 2) return null;
  return nums.slice(0, 3).join('x');
}

function rotuloOpcao(o: OpInsumoOpcao, unidade?: string): string {
  const codigo = o.codigo.trim();
  const desc = o.descricao.trim();
  const nome = codigo && desc ? `${codigo} — ${desc}` : desc || codigo || '—';
  if (!unidade) return nome;
  const qtde = parseQtdeDigitada(o.qtde_disponivel);
  return qtde > 0 ? `${nome} · ${formatQtdePick(qtde, unidade)}` : nome;
}

function OutroGrupoEscolha({
  opcoes,
  unidade,
  disabled,
  onConfirm,
}: {
  opcoes: OpInsumoOpcao[];
  unidade?: string;
  disabled?: boolean;
  onConfirm: (produtoId: number, motivo: string) => void;
}) {
  const [aberto, setAberto] = useState(false);
  const [produtoId, setProdutoId] = useState('');
  const [motivo, setMotivo] = useState('');
  if (!aberto) {
    return (
      <button
        type="button"
        className="btn btn-secondary btn-sm"
        disabled={disabled}
        onClick={() => setAberto(true)}
      >
        Outro grupo
      </button>
    );
  }
  const motivoOk = motivo.trim().length >= 3 && produtoId !== '';
  return (
    <div className="form-group" style={{ marginBottom: '0.75rem' }}>
      <label>Bobina de outro grupo</label>
      <select
        value={produtoId}
        disabled={disabled}
        aria-label="Bobina de outro grupo"
        onChange={(e) => setProdutoId(e.target.value)}
      >
        <option value="">Escolher</option>
        {opcoes.map((o) => (
          <option key={o.produto_id} value={o.produto_id}>
            {rotuloOpcao(o, unidade)}
          </option>
        ))}
      </select>
      <label style={{ marginTop: '0.5rem' }}>Motivo</label>
      <input
        value={motivo}
        disabled={disabled}
        placeholder="Por que esta bobina, e não a do grupo"
        onChange={(e) => setMotivo(e.target.value)}
      />
      <button
        type="button"
        className="btn btn-secondary btn-sm"
        style={{ marginTop: '0.5rem' }}
        disabled={disabled || !motivoOk}
        onClick={() => onConfirm(Number(produtoId), motivo.trim())}
      >
        Usar este item
      </button>
    </div>
  );
}

function OpcoesBobina({
  opcoes,
  grupo,
  unidade,
}: {
  opcoes: OpInsumoOpcao[];
  grupo?: { codigo: string; nome: string } | null;
  unidade?: string;
}) {
  const item = (o: OpInsumoOpcao) => (
    <option key={o.produto_id} value={o.produto_id}>
      {rotuloOpcao(o, unidade)}
    </option>
  );
  const codigo = grupo?.codigo ?? '';
  if (!codigo) return <>{opcoes.map(item)}</>;
  const doGrupo = opcoes.filter((o) => (o.detalhe ?? '') === codigo);
  const demais = opcoes.filter((o) => (o.detalhe ?? '') !== codigo);
  if (demais.length === 0) return <>{opcoes.map(item)}</>;
  const rotuloGrupo = grupo?.nome ? `${codigo} · ${grupo.nome}` : codigo;
  return (
    <>
      {doGrupo.length > 0 ? <optgroup label={rotuloGrupo}>{doGrupo.map(item)}</optgroup> : null}
      <optgroup label="Outras bobinas">{demais.map(item)}</optgroup>
    </>
  );
}

type CelulaInsumo = {
  key: string;
  label: string;
  title?: string;
  num?: boolean;
  /** Largura da coluna. O produto fica sem token e ocupa o resto do cartão. */
  w?: string;
  node: ReactNode;
};

function classeCelula(c: CelulaInsumo): string | undefined {
  const partes = [c.num ? 'num' : '', c.key === 'produto' ? 'op-insumo-produto' : ''].filter(Boolean);
  return partes.length > 0 ? partes.join(' ') : undefined;
}

/** Uma linha por registro, na largura do cartão. O texto que não cabe fica no tooltip. */
function TabelaRegistro({ linhas }: { linhas: { id: string | number; cols: CelulaInsumo[] }[] }) {
  const cab = linhas[0]?.cols ?? [];
  if (cab.length === 0) return null;
  return (
    <div className="table-wrap op-insumo-linha">
      <table className="data-table">
        <colgroup>
          {cab.map((c) => (
            <col key={c.key} className={c.w ?? (c.key === 'produto' ? undefined : `op-insumo-w--${c.key}`)} />
          ))}
        </colgroup>
        <thead>
          <tr>
            {cab.map((c) => (
              <th key={c.key} className={classeCelula(c)} title={c.title}>
                {c.label || <span className="sr-only">Ação</span>}
              </th>
            ))}
          </tr>
        </thead>
        <tbody>
          {linhas.map((linha) => (
            <tr key={linha.id}>
              {linha.cols.map((c) => (
                <td key={c.key} className={classeCelula(c)}>
                  {typeof c.node === 'string' ? <span title={c.node}>{c.node}</span> : c.node}
                </td>
              ))}
            </tr>
          ))}
        </tbody>
      </table>
    </div>
  );
}

function colunasVolume(args: {
  produto: string;
  volume: string;
  local: string;
  polegada: string | null;
  medida: string | null;
  m2: string | null;
  metros: string | null;
  qtdeLabel: string;
  qtde: ReactNode;
  acao?: ReactNode;
}): CelulaInsumo[] {
  const cols: CelulaInsumo[] = [
    {
      key: 'produto',
      label: 'Produto',
      node: <span title={args.produto}>{args.produto}</span>,
    },
    { key: 'volume', label: 'Lote', node: args.volume },
    { key: 'local', label: 'Local', node: args.local },
  ];
  if (args.polegada) cols.push({ key: 'polegada', label: 'Polegada', node: args.polegada });
  if (args.medida != null) cols.push({ key: 'medida', label: 'Medida', node: args.medida });
  if (args.m2 != null) {
    cols.push({ key: 'm2', label: 'm²', title: 'Metro quadrado', num: true, node: args.m2 });
  }
  if (args.metros != null) {
    cols.push({ key: 'ml', label: 'm', title: 'Metro linear', num: true, node: args.metros });
  }
  cols.push({ key: 'qtde', label: 'Qtde', title: args.qtdeLabel, num: true, node: args.qtde });
  if (args.acao) cols.push({ key: 'acao', label: '', node: args.acao });
  return cols;
}

/**
 * Insumos já apontados no kit da ordem, grupo a grupo.
 * Cada item escolhido fica numa linha, dentro da largura do cartão.
 * Bobina: o que a ordem precisa em m² e metro linear, abatido pela escolha.
 * Tubete e caixa fora do kit — pacote e embalagem PA (pós-conclusão).
 */
function materiaisDoKit(linhas: OrdemProducaoMaterial[] | undefined): OrdemProducaoMaterial[] {
  return (linhas ?? []).filter((m) => !opComponenteForaDoKit(m.componente));
}

export function OpInsumosReservados({ op, podeEstoque, canWrite, podeProducao = false, onOp }: Props) {
  const materiais = useMemo(() => materiaisDoKit(op.materiais), [op.materiais]);
  const grupos = useMemo(() => agrupar(materiais), [materiais]);
  const apontados = useMemo(() => {
    const tem = new Set(materiais.map((m) => (m.componente ?? '').trim().toUpperCase()));
    const lista: ApontadoGuia[] = [
      ...(op.disponibilidade?.componentes_nao_casados ?? []),
      ...(op.disponibilidade?.guia_apontada ?? []),
    ];
    return lista.filter((a) => {
      const comp = (a.componente ?? '').trim().toUpperCase();
      return !opComponenteForaDoKit(comp) && !tem.has(comp);
    });
  }, [materiais, op.disponibilidade]);
  const assinatura = useMemo(
    () =>
      (materiais ?? [])
        .map(
          (m) =>
            `${m.id}:${m.saida_movimento_id ?? ''}:${m.qtde_requisitada}:${m.qtde_avaria ?? 0}:${m.pendente}:${JSON.stringify(m.avaria_lotes ?? [])}`,
        )
        .join('|'),
    [materiais],
  );

  const inicial = picksDe(materiais);
  const [epoch, setEpoch] = useState(assinatura);
  const [volumes, setVolumes] = useState<Record<number, VolumeLinha[]>>(inicial.vols);
  const [unidades, setUnidades] = useState<Record<number, string>>(inicial.uns);
  const [produtos, setProdutos] = useState<Record<number, number>>(inicial.produtos);
  const [motivos, setMotivos] = useState<Record<number, string>>({});
  const [busy, setBusy] = useState(false);
  const [err, setErr] = useState<string | null>(null);
  const [overlayMaterialId, setOverlayMaterialId] = useState<number | null>(null);
  /** Devolver “Já saiu” na OP (mesmo motor ENTRADA_SOBRA / ADR ficha kit). */
  const [devolverMaterialId, setDevolverMaterialId] = useState<number | null>(null);
  /** Desfazer 100% da saída do kit (orquestra devolver). */
  const [desfazerAberto, setDesfazerAberto] = useState(false);
  const [motivoDesfazer, setMotivoDesfazer] = useState('');
  /** Reposição após perda: overlay confirma complementar na hora. */
  const [reposicaoMaterialId, setReposicaoMaterialId] = useState<number | null>(null);
  const [perda, setPerda] = useState<{
    materialId: number;
    loteId: number;
    /** Restante ainda fora (m² / unidade canônica do MOV). */
    restaM2: number;
    /** Valor digitado: metros se bobina com L; senão unidade do MOV. Vazio = obrigatório digitar. */
    qtdeInput: string;
    label: string;
    unidade: string;
    /** Largura mm do volume — se > 0, input em metros lineares. */
    larguraMm: number;
    /** Baldes do plano pendente do pai — preview Sobra→Refile→Produção. */
    baldes?: BaldesAreaM2 | null;
    /** Vários volumes elegíveis — seletor na exceção. */
    opcoes?: Array<{
      loteId: number;
      label: string;
      restaM2: number;
      larguraMm: number;
      baldes?: BaldesAreaM2 | null;
    }>;
  } | null>(null);
  const [motivoPerda, setMotivoPerda] = useState('');
  const [catalogoOverlay, setCatalogoOverlay] = useState<OpRetiradaVolume[]>([]);
  const [conhecidos, setConhecidos] = useState<Record<number, OpRetiradaVolume>>({});
  const [overlayBusy, setOverlayBusy] = useState(false);
  const overlayTicket = useRef(0);

  if (epoch !== assinatura) {
    const next = picksDe(materiais);
    setEpoch(assinatura);
    setVolumes(next.vols);
    setUnidades(next.uns);
    setProdutos(next.produtos);
    setMotivos({});
  }

  const aberta = ['ABERTA', 'EM_ANDAMENTO'].includes(op.status);
  const pendentes = (materiais ?? []).filter((m) => {
    const estado = opKitEstado(m);
    if (estado === 'falta_pegar') return true;
    if (estado !== 'sem_estoque') return false;
    const produtoId = produtos[m.id] ?? 0;
    const opcao = (m.opcoes ?? []).find((o) => o.produto_id === produtoId);
    return Boolean(opcao && parseQtdeDigitada(opcao.qtde_disponivel) > 0);
  });
  /** Linhas críticas que esta tela já montou (SKU/volume) — liberam o gate (espelho da API). */
  const liberandoCritico = (materiais ?? [])
    .filter((m) => {
      const comp = (m.componente ?? '').toUpperCase();
      if (comp !== 'PAPEL' && comp !== 'ACABAMENTO') return false;
      if (opKitEstado(m) === 'ja_saiu') return false;
      const precisaLiberar =
        Boolean(m.escolher_produto) || !m.produto?.id || opKitEstado(m) === 'sem_estoque';
      if (!precisaLiberar) return false;
      const produtoLocal = produtos[m.id] ?? 0;
      const vols = (volumes[m.id] ?? []).filter((v) => parseQtdeDigitada(v.qtde) > 0);
      return produtoLocal > 0 || vols.length > 0;
    })
    .map((m) => m.id);
  const bloqueioKit = bloqueioSaidaKitCritico(materiais, liberandoCritico);

  const lembrar = (lista: OpRetiradaVolume[]) => {
    setConhecidos((prev) => {
      let mudou = false;
      const next = { ...prev };
      for (const v of lista) {
        if (!v.lote_id || next[v.lote_id] === v) continue;
        next[v.lote_id] = v;
        mudou = true;
      }
      return mudou ? next : prev;
    });
  };

  const volDo = (m: OrdemProducaoMaterial, loteId: number) =>
    conhecidos[loteId] ?? volumesParaEscolha(m).find((v) => v.lote_id === loteId);

  const qtdeEfetiva = (m: OrdemProducaoMaterial, loteId: number, qtde: string) => {
    if (!insumoComMetragem(m)) return qtde;
    const vol = volDo(m, loteId);
    const total = vol ? qtdeVolumeTotal(vol) : 0;
    return total > 0 ? String(total) : qtde;
  };

  const volumesEfetivos = (m: OrdemProducaoMaterial, linhas: VolumeLinha[]) =>
    linhas.map((v) => ({
      lote_id: v.lote_id,
      qtde: parseQtdeDigitada(qtdeEfetiva(m, v.lote_id, v.qtde)).toFixed(4),
    }));

  const bloqueioFaltaMetragem = useMemo(() => {
    for (const m of pendentes) {
      if (modoRetirada(m) !== 'volume' && !insumoComMetragem(m)) continue;
      const escolhidos = (volumes[m.id] ?? []).filter((v) => parseQtdeDigitada(v.qtde) > 0);
      if (escolhidos.length === 0) continue;
      if (
        faltaCoberturaVolumes(
          m,
          op,
          escolhidos.map((linha) => ({
            vol: volDo(m, linha.lote_id),
            qtde: qtdeEfetiva(m, linha.lote_id, linha.qtde),
          })),
        )
      ) {
        return `Os volumes de ${opKitNome(m)} não cobrem a metragem da ordem.`;
      }
    }
    return null;
  }, [pendentes, volumes, conhecidos, op]);

  const juntarCatalogo = (base: OpRetiradaVolume[], extra: OpRetiradaVolume[]) => {
    const seen = new Set<number>();
    const out: OpRetiradaVolume[] = [];
    for (const v of [...base, ...extra]) {
      if (!v.lote_id || seen.has(v.lote_id)) continue;
      seen.add(v.lote_id);
      out.push(v);
    }
    return out;
  };

  const abrirOverlay = (m: OrdemProducaoMaterial, modo: 'escolha' | 'reposicao' = 'escolha') => {
    const ticket = overlayTicket.current + 1;
    overlayTicket.current = ticket;
    const base = volumesParaEscolha(m);
    lembrar(base);
    setCatalogoOverlay(base);
    setOverlayMaterialId(m.id);
    setReposicaoMaterialId(modo === 'reposicao' ? m.id : null);
    if (modo === 'reposicao') {
      setVolumes((prev) => ({ ...prev, [m.id]: [] }));
    }
    setOverlayBusy(true);
    const produtoMarcado = (volumes[m.id] ?? [])
      .map((v) => conhecidos[v.lote_id]?.produto_id ?? 0)
      .find((id) => id > 0) ?? 0;
    const produtoQuery =
      (m.escolher_produto ? (produtos[m.id] ?? 0) : 0) ||
      ((m.componente ?? '').toUpperCase() === 'ACABAMENTO' ? produtoMarcado : 0) ||
      (m.produto?.id ?? 0);
    void api
      .get<{ data: OpRetiradaVolume[] }>(
        `/ordens-producao/${op.id}/volumes-escolha?material_id=${m.id}${
          produtoQuery > 0 ? `&produto_id=${produtoQuery}` : ''
        }`,
      )
      .then((res) => {
        if (overlayTicket.current !== ticket) return;
        const lista = juntarCatalogo(base, res.data ?? []).filter((v) => volumeCabeNaLinha(m, v));
        lembrar(lista);
        setCatalogoOverlay(lista);
      })
      .catch(() => {
        /* o preview do kit já abre a lista */
      })
      .finally(() => {
        if (overlayTicket.current === ticket) setOverlayBusy(false);
      });
  };

  const confirmarPerdaVolume = async () => {
    if (!perda) return;
    if (motivoPerda.trim().length < 3) {
      setErr('Informe o motivo da perda (mínimo 3 caracteres).');
      return;
    }
    const digitado = parseQtdeDigitada(perda.qtdeInput);
    if (!(digitado > 0)) {
      setErr('Informe a quantidade da perda (maior que zero).');
      return;
    }
    let qtdeM2 = digitado;
    if (perda.larguraMm > 0) {
      const conv = metrosParaM2(digitado, perda.larguraMm);
      if (conv == null || !(conv > 0)) {
        setErr('Não foi possível converter metros lineares em m².');
        return;
      }
      qtdeM2 = conv;
    }
    if (qtdeM2 > perda.restaM2 + 1e-6) {
      setErr(
        perda.larguraMm > 0
          ? `A perda não pode passar do restante (${formatQtdePick(
              m2ParaMetros(perda.restaM2, perda.larguraMm) ?? perda.restaM2,
              'm',
            )}).`
          : `A perda não pode passar do restante (${formatQtdePick(perda.restaM2, perda.unidade)}).`,
      );
      return;
    }
    const qtdeCanon = Math.min(qtdeM2, perda.restaM2).toFixed(4);
    setBusy(true);
    setErr(null);
    try {
      // Mesmo motor; RBAC estoque.escrever (quem baixa também aponta perda do volume).
      const res = await api.post<{ data: OrdemProducao }>(`/estoque/retiradas/${op.id}/avaria`, {
        material_id: perda.materialId,
        motivo: motivoPerda.trim(),
        volumes: [{ lote_id: perda.loteId, qtde: qtdeCanon }],
      });
      onOp(res.data);
      const material = (res.data.materiais ?? []).find((m) => m.id === perda.materialId);
      setPerda(null);
      setMotivoPerda('');
      if (material?.precisa_complementar) {
        abrirOverlay(material, 'reposicao');
      }
    } catch (e) {
      setErr(e instanceof Error ? e.message : 'Falha ao registrar a perda.');
    } finally {
      setBusy(false);
    }
  };

  const confirmarReposicao = async () => {
    const materialId = reposicaoMaterialId;
    if (materialId == null) return;
    const material = (materiais ?? []).find((m) => m.id === materialId);
    if (!material) return;
    const escolhidos = (volumes[materialId] ?? []).filter((v) => parseQtdeDigitada(v.qtde) > 0);
    if (escolhidos.length === 0) {
      setErr('Marque o volume substituto.');
      return;
    }
    const vols = volumesEfetivos(material, escolhidos);
    const soma = vols.reduce((acc, v) => acc + parseQtdeDigitada(v.qtde), 0);
    setBusy(true);
    setErr(null);
    try {
      const res = await api.post<{ data: OrdemProducao }>(`/estoque/retiradas/${op.id}/confirmar`, {
        linhas: [
          {
            material_id: materialId,
            qtde: soma.toFixed(4),
            complementar: true,
            volumes: vols,
            volumes_motivo: 'Substituição após perda do volume',
          },
        ],
      });
      onOp(res.data);
      overlayTicket.current += 1;
      setOverlayMaterialId(null);
      setReposicaoMaterialId(null);
      setVolumes((prev) => ({ ...prev, [materialId]: [] }));
    } catch (e) {
      setErr(e instanceof Error ? e.message : 'Falha ao baixar o substituto.');
    } finally {
      setBusy(false);
    }
  };

  const gravarEscolha = (materialId: number, produtoId: number | null, grupoMotivo?: string) => {
    void api
      .post<{ data: OrdemProducao }>(`/ordens-producao/${op.id}/escolha`, {
        material_id: materialId,
        produto_id: produtoId,
        ...(grupoMotivo ? { grupo_motivo: grupoMotivo } : {}),
      })
      .then((res) => {
        onOp(res.data);
        const next = picksDe(res.data.materiais);
        setVolumes((prev) => {
          if ((prev[materialId] ?? []).length > 0 || !next.vols[materialId]) return prev;
          return { ...prev, [materialId]: next.vols[materialId] };
        });
      })
      .catch((e: unknown) => {
        setErr(e instanceof Error ? e.message : 'Não foi possível gravar o item.');
      });
  };

  const aplicarMarcas = (materialId: number, marcas: VolumePickMarca[]) => {
    const linhas = marcas
      .filter((marca) => marca.marcado && parseQtdeDigitada(marca.qtde) > 0)
      .map((marca) => ({ lote_id: marca.lote_id, qtde: marca.qtde }));
    setVolumes((prev) => ({ ...prev, [materialId]: linhas }));
    const material = (materiais ?? []).find((item) => item.id === materialId);
    // Reposição complementar: só monta o carrinho; confirma no overlay.
    if (!material || (material.saida_movimento_id && reposicaoMaterialId !== materialId)) return;
    const volumeDireto =
      (material.componente ?? '').toUpperCase() === 'ACABAMENTO' && Boolean(material.escolher_produto);
    if (!volumeDireto) return;
    const ids = new Set<number>();
    for (const linha of linhas) {
      const id = volDo(material, linha.lote_id)?.produto_id ?? 0;
      if (id > 0) ids.add(id);
    }
    const atual = material.produto?.id ?? 0;
    if (ids.size === 1 && [...ids][0] !== atual) gravarEscolha(materialId, [...ids][0]);
    else if (ids.size === 0 && linhas.length === 0 && atual > 0) gravarEscolha(materialId, null);
  };

  const marcasDoOverlay = (materialId: number): VolumePickMarca[] => {
    const escolhidos = new Map((volumes[materialId] ?? []).map((v) => [v.lote_id, v.qtde]));
    const vistos = new Set<number>();
    const out: VolumePickMarca[] = [];
    for (const v of catalogoOverlay) {
      if (!v.lote_id || vistos.has(v.lote_id)) continue;
      vistos.add(v.lote_id);
      const qtdeEscolhida = escolhidos.get(v.lote_id);
      out.push({
        lote_id: v.lote_id,
        qtde:
          qtdeEscolhida ??
          String(qtdeVolumeTotal(v) || parseQtdeDigitada(v.qtde_retirar) || ''),
        marcado: qtdeEscolhida != null,
      });
    }
    return out;
  };

  const lerQrOverlay = async (payload: string) => {
    const material = (materiais ?? []).find((m) => m.id === overlayMaterialId);
    if (!material) return;
    try {
      const res = await api.get<{ data: EstoqueQrVolumeInfo }>(
        `/estoque/retiradas/${op.id}/volume?payload=${encodeURIComponent(payload)}`,
      );
      const vol = res.data;
      const linha: OpRetiradaVolume = {
        lote_id: vol.lote_id,
        codigo: vol.codigo,
        nf_numero: vol.nf_numero,
        qtde_volume: vol.qtde,
        qtde_retirar: vol.qtde,
        unidade: vol.unidade,
        data_entrada: vol.data_entrada,
        data_validade: null,
        status: null,
        status_label: null,
        largura_mm: null,
        comprimento_m: null,
        endereco: vol.endereco,
        sugerido: false,
        motivo: 'ESTOQUE',
        ordem_politica: null,
        sku: vol.produto?.codigo ?? null,
        produto_id: vol.produto?.id ?? null,
        descricao: vol.produto?.descricao_fiscal ?? null,
      };
      if (!volumeCabeNaLinha(material, linha)) {
        throw new Error('Volume de outro produto.');
      }
      lembrar([linha]);
      setCatalogoOverlay((prev) => juntarCatalogo(prev, [linha]));
      const volumeDireto =
        (material.componente ?? '').toUpperCase() === 'ACABAMENTO' &&
        Boolean(material.escolher_produto) &&
        !material.saida_movimento_id;
      const produtoDoVolume = vol.produto?.id ?? 0;
      if (volumeDireto && produtoDoVolume > 0 && produtoDoVolume !== (material.produto?.id ?? 0)) {
        const outros = (volumes[material.id] ?? [])
          .map((item) => volDo(material, item.lote_id)?.produto_id ?? 0)
          .filter((id) => id > 0 && id !== produtoDoVolume);
        if (outros.length === 0) gravarEscolha(material.id, produtoDoVolume);
      }
      setVolumes((prev) => {
        const atuais = prev[material.id] ?? [];
        if (atuais.some((v) => v.lote_id === vol.lote_id)) return prev;
        return {
          ...prev,
          [material.id]: [...atuais, { lote_id: vol.lote_id, qtde: vol.qtde }],
        };
      });
    } catch (e) {
      if (e instanceof ApiError) throw e;
      throw e instanceof Error ? e : new Error('Volume não reconhecido.');
    }
  };

  const ressincronizar = async () => {
    const atual = await api.get<{ data: OrdemProducao }>(`/ordens-producao/${op.id}`);
    onOp(atual.data);
  };

  const confirmar = async () => {
    if (bloqueioKit) {
      setErr(bloqueioKit);
      return;
    }
    type Linha = {
      material_id: number;
      qtde: string;
      produto_id?: number;
      volumes?: { lote_id: number; qtde: string }[];
      volumes_motivo?: string;
    };
    const fila: Linha[] = [];
    let algumaAjuste = false;

    for (const m of pendentes) {
      const produtoEscolhido = produtos[m.id] ?? 0;
      const opcaoEscolhida = (m.opcoes ?? []).find((o) => o.produto_id === produtoEscolhido);
      const volumeDireto =
        (m.componente ?? '').toUpperCase() === 'ACABAMENTO' && Boolean(m.escolher_produto);
      if (volumeDireto) {
        const escolhidos = (volumes[m.id] ?? []).filter((v) => parseQtdeDigitada(v.qtde) > 0);
        if (escolhidos.length === 0) {
          setErr(`Escolha um volume de ${opKitNome(m)}.`);
          return;
        }
        const produtosDaLinha = new Set<number>();
        for (const linha of escolhidos) {
          const idVol = volDo(m, linha.lote_id)?.produto_id;
          if (idVol) produtosDaLinha.add(idVol);
        }
        if (produtosDaLinha.size !== 1) {
          setErr(`Em ${opKitNome(m)}, escolha volumes de um só produto.`);
          return;
        }
        const vols = volumesEfetivos(m, escolhidos);
        if (
          faltaCoberturaVolumes(
            m,
            op,
            escolhidos.map((linha) => ({
              vol: volDo(m, linha.lote_id),
              qtde: qtdeEfetiva(m, linha.lote_id, linha.qtde),
            })),
          )
        ) {
          setErr(
            `Os volumes de ${opKitNome(m)} não cobrem a metragem da ordem. Pode sobrar bobina; não pode faltar.`,
          );
          return;
        }
        const soma = vols.reduce((acc, v) => acc + parseQtdeDigitada(v.qtde), 0);
        fila.push({
          material_id: m.id,
          qtde: soma.toFixed(4),
          produto_id: [...produtosDaLinha][0],
          volumes: vols,
        });
        algumaAjuste = true;
        continue;
      }
      if (m.escolher_produto && opcaoEscolhida?.controla_lote) {
        const escolhidos = (volumes[m.id] ?? []).filter((v) => parseQtdeDigitada(v.qtde) > 0);
        if (escolhidos.length === 0) {
          setErr(`Escolha um volume de ${opKitNome(m)}.`);
          return;
        }
        const produtosDaLinha = new Set<number>();
        for (const linha of escolhidos) {
          const produtoId = volDo(m, linha.lote_id)?.produto_id;
          if (produtoId) produtosDaLinha.add(produtoId);
        }
        if (produtosDaLinha.size > 1 || [...produtosDaLinha].some((id) => id !== opcaoEscolhida.produto_id)) {
          setErr(`Em ${opKitNome(m)}, escolha volumes do item selecionado.`);
          return;
        }
        const vols = volumesEfetivos(m, escolhidos);
        if (
          faltaCoberturaVolumes(
            m,
            op,
            escolhidos.map((linha) => ({
              vol: volDo(m, linha.lote_id),
              qtde: qtdeEfetiva(m, linha.lote_id, linha.qtde),
            })),
          )
        ) {
          setErr(
            `Os volumes de ${opKitNome(m)} não cobrem a metragem da ordem. Pode sobrar bobina; não pode faltar.`,
          );
          return;
        }
        const soma = vols.reduce((acc, v) => acc + parseQtdeDigitada(v.qtde), 0);
        fila.push({
          material_id: m.id,
          qtde: soma.toFixed(4),
          produto_id: opcaoEscolhida.produto_id,
          volumes: vols,
        });
        continue;
      }
      if (modoRetirada(m) === 'volume') {
        const escolhidos = (volumes[m.id] ?? []).filter((v) => parseQtdeDigitada(v.qtde) > 0);
        if (escolhidos.length === 0) {
          setErr(`Escolha os volumes de ${opKitNome(m)} (ou use a sugestão).`);
          return;
        }
        const produtosDaLinha = new Set<number>();
        for (const linha of escolhidos) {
          const produtoId = volDo(m, linha.lote_id)?.produto_id;
          if (produtoId) produtosDaLinha.add(produtoId);
        }
        if (produtosDaLinha.size > 1) {
          setErr(`Em ${opKitNome(m)}, escolha volumes de um só produto.`);
          return;
        }
        const sugeridos = volumesDaSugestao(m);
        const segueSugestao = !divergeDoSugerido(escolhidos, sugeridos);
        const temPartida = escolhidos.some((linha) => volDo(m, linha.lote_id)?.faixa === 'partida');
        const motivo = (motivos[m.id] ?? '').trim();
        // Partida (L maior) é caminho legítimo — sem motivo FEFO.
        if (!segueSugestao && !temPartida && motivo.length < 3) {
          setErr(`Informe o motivo da troca em ${opKitNome(m)}.`);
          return;
        }
        const vols = volumesEfetivos(m, escolhidos);
        const linhasBalanco = escolhidos.map((linha) => ({
          vol: volDo(m, linha.lote_id),
          qtde: qtdeEfetiva(m, linha.lote_id, linha.qtde),
        }));
        if (faltaCoberturaVolumes(m, op, linhasBalanco)) {
          setErr(
            `Os volumes de ${opKitNome(m)} não cobrem a metragem da ordem. Pode sobrar bobina; não pode faltar.`,
          );
          return;
        }
        const soma = vols.reduce((acc, v) => acc + parseQtdeDigitada(v.qtde), 0);
        fila.push({
          material_id: m.id,
          qtde: soma.toFixed(4),
          volumes: vols,
          ...(segueSugestao || temPartida ? {} : { volumes_motivo: motivo }),
        });
        algumaAjuste = true;
        continue;
      }
      const qtde = parseQtdeDigitada(unidades[m.id] ?? '');
      const peca = unidadeContada(m.unidade || m.retirada?.unidade);
      if (peca && qtde > 0 && !qtdeContadaInteira(qtde)) {
        setErr(`A quantidade de ${opKitNome(m)} tem de ser inteira.`);
        return;
      }
      const planejada = qtdeLinhaPick(m);
      const produtoId =
        opKitEstado(m) === 'sem_estoque' ? (produtos[m.id] ?? 0) : (produtos[m.id] ?? m.produto?.id ?? 0);
      if (opKitEstado(m) === 'sem_estoque' && !(produtoId > 0)) {
        setErr(`Escolha o produto de ${opKitNome(m)}.`);
        return;
      }
      if (m.escolher_produto && produtoId > 0) {
        if (!(qtde > 0)) {
          setErr(`Informe a quantidade de ${opKitNome(m)}.`);
          return;
        }
        fila.push({
          material_id: m.id,
          qtde: qtde.toFixed(4),
          produto_id: produtoId,
        });
        algumaAjuste = true;
        continue;
      }
      const trocou = Boolean(produtoId && m.produto?.id && produtoId !== m.produto.id);
      const opcao = (m.opcoes ?? []).find((o) => o.produto_id === produtoId);
      const teto = opcao
        ? parseQtdeDigitada(opcao.qtde_disponivel)
        : parseQtdeDigitada(m.qtde_disponivel);
      if (!trocou && Math.abs(qtde - planejada) <= 1e-4) {
        const sugerida = linhaConfirmarSugerida(m);
        if (sugerida) fila.push(sugerida);
        continue;
      }
      if (!(qtde > 0)) {
        setErr(`Informe a quantidade de ${opKitNome(m)}.`);
        return;
      }
      if (teto > 0 && qtde > teto + 1e-4) {
        setErr(`A quantidade de ${opKitNome(m)} passa do que há em estoque.`);
        return;
      }
      fila.push({
        material_id: m.id,
        qtde: qtde.toFixed(4),
        ...(trocou ? { produto_id: produtoId } : {}),
      });
      algumaAjuste = true;
    }

    if (fila.length === 0) {
      setErr('Nenhum volume ou unidade com saldo para confirmar.');
      return;
    }

    setBusy(true);
    setErr(null);
    try {
      const abertos = (materiais ?? []).filter((m) => opKitEstado(m) !== 'ja_saiu');
      const tudoSugerido =
        !algumaAjuste && abertos.length > 0 && abertos.every((m) => linhaConfirmarSugerida(m));
      if (tudoSugerido) {
        const res = await api.post<{ data: OrdemProducao }>(
          `/estoque/retiradas/${op.id}/confirmar-pendentes`,
        );
        onOp(res.data);
        return;
      }
      for (const linha of fila) {
        const res = await api.post<{ data: OrdemProducao }>(`/estoque/retiradas/${op.id}/confirmar`, {
          linhas: [linha],
        });
        onOp(res.data);
      }
    } catch (e) {
      try {
        await ressincronizar();
      } catch {
        /* a mensagem abaixo cobre a falha */
      }
      setErr(e instanceof Error ? e.message : 'Falha ao confirmar a saída.');
    } finally {
      setBusy(false);
    }
  };

  const cta =
    op.status === 'CANCELADA' && op.pedido
      ? { to: `/pedidos/${op.pedido.id}`, label: `Voltar ao pedido ${op.pedido.codigo}` }
        : op.status === 'CONCLUIDA' && op.pedido
          ? { to: `/pedidos/${op.pedido.id}`, label: `Continuar no pedido ${op.pedido.codigo}` }
          : null;

  const desfazerSaida = async () => {
    if (!canWrite || !aberta || !op.pode_desfazer_saida) return;
    if (motivoDesfazer.trim().length < 3) {
      setErr('Informe o motivo (mínimo 3 caracteres).');
      return;
    }
    setBusy(true);
    setErr(null);
    try {
      const res = await api.post<{ data: OrdemProducao }>(
        `/estoque/retiradas/${op.id}/desfazer-saida`,
        { motivo: motivoDesfazer.trim() },
      );
      onOp(res.data);
      setDesfazerAberto(false);
      setMotivoDesfazer('');
    } catch (e) {
      setErr(
        e instanceof ApiError
          ? (e.details ? Object.values(e.details)[0]?.[0] : undefined) ?? e.message
          : e instanceof Error
            ? e.message
            : 'Não foi possível desfazer a saída.',
      );
    } finally {
      setBusy(false);
    }
  };

  return (
    <section className="op-insumos" aria-label="O que sai do estoque">
      <div className="orc-section-head">
        <h3 className="orc-subsection-title" style={{ fontSize: '1.05rem' }}>
          O que sai do estoque
        </h3>
        {aberta && canWrite && op.pode_desfazer_saida ? (
          <div className="btn-row" style={{ margin: 0, gap: '0.35rem' }}>
            {!desfazerAberto ? (
              <button
                type="button"
                className="btn btn-secondary btn-sm"
                disabled={busy}
                title="Devolve tudo o que saiu e a ordem volta a Falta pegar"
                onClick={() => {
                  setErr(null);
                  setDesfazerAberto(true);
                }}
              >
                Desfazer saída
              </button>
            ) : null}
          </div>
        ) : null}
      </div>

      {desfazerAberto ? (
        <div className="card" style={{ marginBottom: '0.75rem' }}>
          <div className="card-body">
            <p className="form-hint" style={{ marginTop: 0 }}>
              Devolve <strong>tudo</strong> o que ainda está fora da prateleira (mesmo caminho de
              Devolver). A ordem volta a «Falta pegar». O histórico de movimentos permanece.
              Não use se houver perda apontada.
            </p>
            <div className="form-group">
              <label htmlFor="op-desfazer-motivo">Motivo</label>
              <input
                id="op-desfazer-motivo"
                value={motivoDesfazer}
                disabled={busy}
                placeholder="Ex.: saiu o volume errado"
                onChange={(e) => setMotivoDesfazer(e.target.value)}
              />
            </div>
            <div className="btn-row" style={{ marginTop: '0.5rem' }}>
              <button
                type="button"
                className="btn btn-primary btn-sm"
                disabled={busy || motivoDesfazer.trim().length < 3}
                onClick={() => void desfazerSaida()}
              >
                Confirmar desfazer
              </button>
              <button
                type="button"
                className="btn btn-secondary btn-sm"
                disabled={busy}
                onClick={() => {
                  setDesfazerAberto(false);
                  setMotivoDesfazer('');
                }}
              >
                Cancelar
              </button>
            </div>
          </div>
        </div>
      ) : null}

      {err ? <div className="alert alert-error">{err}</div> : null}

      {grupos.length === 0 && apontados.length === 0 ? (
        <p className="muted">Ainda sem insumos nesta ordem.</p>
      ) : (
        grupos.map((grupo) => (
          <div key={grupo.key} className="card">
            <div className="card-body">
              <h4 className="orc-subsection-title" style={{ marginBottom: '0.75rem' }}>
                {grupo.label}
              </h4>
              {grupo.linhas.map((m) => {
                const estado = opKitEstado(m);
                const volumeDireto = Boolean(
                  m.escolher_produto &&
                    (m.componente ?? '').toUpperCase() === 'ACABAMENTO' &&
                    estado !== 'ja_saiu',
                );
                const produtoPedidoPre =
                  estado === 'sem_estoque' ? (produtos[m.id] ?? 0) : (produtos[m.id] ?? m.produto?.id ?? 0);
                const opcaoPre = (m.opcoes ?? []).find((o) => o.produto_id === produtoPedidoPre) ?? null;
                const porVolume =
                  volumeDireto ||
                  modoRetirada(m) === 'volume' ||
                  Boolean(m.escolher_produto && opcaoPre?.controla_lote);
                const podeEditar = Boolean(
                  aberta &&
                    canWrite &&
                    (volumeDireto ||
                      estado === 'falta_pegar' ||
                      (m.escolher_produto && produtoPedidoPre > 0)),
                );
                const opcoes = m.opcoes ?? [];
                const produtoPedido =
                  estado === 'sem_estoque' ? (produtos[m.id] ?? 0) : (produtos[m.id] ?? m.produto?.id ?? 0);
                const opcao = opcoes.find((o) => o.produto_id === produtoPedido) ?? null;
                const produtoId = estado === 'sem_estoque' && produtoPedido > 0 && !opcao ? 0 : produtoPedido;
                const localDaEscolha =
                  opcao?.local ?? (produtoId > 0 && produtoId === m.produto?.id ? m.local : null);
                const podeTrocar = Boolean(
                  !porVolume &&
                    aberta &&
                    canWrite &&
                    opcoes.length > 0 &&
                    (estado === 'sem_estoque' || (estado === 'falta_pegar' && opcoes.length > 1)),
                );
                const escolherProduto = (raw: string) => {
                  const id = Number(raw);
                  const atual = m.produto?.id ?? 0;
                  if (!id) {
                    setVolumes((prev) => ({ ...prev, [m.id]: [] }));
                    setProdutos((prev) => {
                      const next = { ...prev };
                      delete next[m.id];
                      return next;
                    });
                    if (atual > 0 && !m.saida_movimento_id) gravarEscolha(m.id, null);
                    return;
                  }
                  const prox = opcoes.find((o) => o.produto_id === id);
                  const tetoSaldo = parseQtdeDigitada(prox?.qtde_disponivel);
                  setVolumes((prev) => ({ ...prev, [m.id]: [] }));
                  setProdutos((prev) => ({ ...prev, [m.id]: id }));
                  if (id !== atual && !m.saida_movimento_id) gravarEscolha(m.id, id);
                  setUnidades((prev) => {
                    const planejada = qtdeLinhaPick(m);
                    const pecaLinha = unidadeContada(m.unidade || m.retirada?.unidade);
                    const atualQtde = parseQtdeDigitada(prev[m.id] ?? '');
                    const base = atualQtde > 0 ? atualQtde : planejada;
                    const n = pecaLinha ? Number(qtdeContadaExibida(base) || 0) : base;
                    const teto = pecaLinha ? qtdeContadaTeto(tetoSaldo) : tetoSaldo;
                    const qtde = teto > 0 && n > teto ? String(teto) : n > 0 ? String(n) : '';
                    return { ...prev, [m.id]: qtde };
                  });
                };
                const saldoOpcao = opcao
                  ? parseQtdeDigitada(opcao.qtde_disponivel)
                  : parseQtdeDigitada(m.qtde_disponivel);
                const podeEditarQtde = Boolean(
                  !porVolume &&
                    aberta &&
                    canWrite &&
                    (estado === 'falta_pegar' || (podeTrocar && saldoOpcao > 0)),
                );
                const escolhidos = volumes[m.id] ?? [];
                const sugestaoFefo = volumesDaSugestao(m);
                const poolLargura = volumesParaEscolha(m);
                const papelMm = larguraMmNecessidadeOp(m, op);
                const rotuloPapelMm =
                  papelMm > 0 ? `${formatDecimalBr(papelMm, 0)} mm` : null;
                /** Já saiu: todos os volumes baixados (inclui perda). Devolver usa volumes_a_devolver na API. */
                const baixados = m.retirada?.volumes_baixados ?? [];
                const un = unidadeExibicao(m.unidade || m.retirada?.unidade);
                const peca = unidadeContada(m.unidade || m.retirada?.unidade);
                const metragem = insumoComMetragem(m);
                const balancoSaiuBase =
                  estado === 'ja_saiu' && metragem
                    ? balancoMetragem(
                        m,
                        op,
                        baixados.map((vol) => ({
                          vol,
                          qtde: parseQtdeDigitada(vol.qtde_retirar || vol.qtde_volume),
                        })),
                      )
                    : null;
                const passaPlanoM2 =
                  estado === 'ja_saiu' && metragem ? passaRetornoDoPlanoM2(m) : null;
                const Lpassa = larguraMmDoMaterial(m) || papelMm;
                const balancoSaiu =
                  balancoSaiuBase == null
                    ? null
                    : passaPlanoM2 == null
                      ? balancoSaiuBase
                      : {
                          ...balancoSaiuBase,
                          passaM2: passaPlanoM2,
                          passaM: Lpassa > 0 ? passaPlanoM2 / (Lpassa / 1000) : null,
                        };
                const polegada = rotuloPolegada(
                  m.origem_texto ?? m.produto?.descricao_comercial ?? m.produto?.descricao_fiscal,
                );
                const componente = (m.componente ?? '').toUpperCase();
                const ehTubete = componente === 'TUBETE';
                const ehCaixa = componente === 'CAIXA';
                const medidaCaixaRotulo = ehCaixa ? rotuloMedidaLinha(m.origem_texto) : null;
                const localSomenteLeitura = ehTubete || ehCaixa;
                const rotuloLocal =
                  localDaEscolha?.nome?.trim() || localDaEscolha?.codigo?.trim() || '';
                const qtdeLabel = `Quantidade (${un})`;
                const mostrarMedidaPendentes =
                  metragem ||
                  escolhidos.some((linha) => Boolean(formatVolumeDimensao(volDo(m, linha.lote_id))));
                const mostrarMedidaBaixados =
                  metragem || baixados.some((vol) => Boolean(formatVolumeDimensao(vol)));

                const rotuloEstado =
                  m.escolher_produto && estado !== 'ja_saiu'
                    ? !volumeDireto && produtoId <= 0
                      ? 'Escolher'
                      : 'Falta pegar'
                    : opKitEstadoLabel(estado);
                const estadoVisual = rotuloEstado === 'Falta pegar' ? 'falta_pegar' : estado;

                return (
                  <div key={m.id} className={`orc-faixas-bloco op-insumo-bloco op-insumo-bloco--${estadoVisual}`}>
                    <div className="orc-section-head">
                      <h4 className="orc-subsection-title">
                        {opKitNome(m)}
                        <span className={`op-insumo-estado op-kit-lista__st--${estadoVisual}`}>
                          {rotuloEstado}
                        </span>
                      </h4>
                      <div className="btn-row" style={{ margin: 0, gap: '0.35rem' }}>
                        {estado === 'ja_saiu' &&
                        aberta &&
                        canWrite &&
                        !(metragem && (balancoSaiu?.passaM2 ?? 0) > 1e-4) ? (
                          <button
                            type="button"
                            className="btn btn-secondary btn-sm"
                            disabled={busy}
                            onClick={() => {
                              setErr(null);
                              setDevolverMaterialId(m.id);
                            }}
                          >
                            Devolver
                          </button>
                        ) : null}
                        {estado === 'ja_saiu' &&
                        aberta &&
                        canWrite &&
                        metragem &&
                        (balancoSaiu?.passaM2 ?? 0) > 1e-4 ? (
                          <span className="form-hint" style={{ margin: 0 }}>
                            Passa abaixo · Confirmar devolução
                          </span>
                        ) : null}
                        {estado === 'ja_saiu' && aberta && !canWrite && podeEstoque ? (
                          <Link
                            className="btn btn-secondary btn-sm"
                            to={hrefFichaEstoque(op.id, { materialId: m.id })}
                          >
                            Devolver no estoque
                          </Link>
                        ) : null}
                        {podeEditar && porVolume ? (
                          <button
                            type="button"
                            className="btn btn-secondary btn-sm"
                            disabled={busy}
                            onClick={() => abrirOverlay(m)}
                          >
                            + volume
                          </button>
                        ) : null}
                      </div>
                    </div>
                    {m.escolher_produto && !volumeDireto && estado !== 'ja_saiu' ? (
                      <div className="form-group" style={{ marginBottom: '0.75rem' }}>
                        <label>
                          {m.grupo
                            ? `Item do grupo ${m.grupo.codigo}${m.grupo.nome ? ` · ${m.grupo.nome}` : ''}`
                            : 'Item'}
                        </label>
                        <select
                          value={produtoId > 0 ? String(produtoId) : ''}
                          disabled={busy || !canWrite}
                          aria-label={`Escolher item de ${m.grupo?.codigo ?? 'matéria-prima'}`}
                          onChange={(e) => escolherProduto(e.target.value)}
                        >
                          <option value="">Escolher</option>
                          <OpcoesBobina opcoes={opcoes} grupo={m.grupo} unidade={un} />
                        </select>
                        {opcoes.length === 0 ? (
                          <p className="form-hint">
                            {m.grupo
                              ? 'Nenhum item com saldo neste grupo.'
                              : 'Sem grupo de matéria-prima no catálogo.'}
                          </p>
                        ) : null}
                      </div>
                    ) : null}

                    {m.escolher_produto && !volumeDireto && estado !== 'ja_saiu' && (m.opcoes_fora ?? []).length > 0 ? (
                      <OutroGrupoEscolha
                        opcoes={m.opcoes_fora ?? []}
                        unidade={un}
                        disabled={busy || !canWrite}
                        onConfirm={(produtoId, motivo) => gravarEscolha(m.id, produtoId, motivo)}
                      />
                    ) : null}

                    {metragem ? (
                      <BalancoPapel
                        material={m}
                        op={op}
                        saiu={estado === 'ja_saiu'}
                        linhas={
                          estado === 'ja_saiu'
                            ? baixados.map((vol) => ({
                                vol,
                                qtde: parseQtdeDigitada(vol.qtde_retirar || vol.qtde_volume),
                              }))
                            : escolhidos.map((linha) => ({
                                vol: volDo(m, linha.lote_id),
                                qtde: qtdeEfetiva(m, linha.lote_id, linha.qtde),
                              }))
                        }
                      />
                    ) : null}

                    {estado !== 'ja_saiu' &&
                    metragem &&
                    escolhidos
                      .map((linha) => volDo(m, linha.lote_id))
                      .filter((v) => v?.partida_preview)
                      .map((v) => (
                        <PartidaDivisaoQuadro
                          key={`kit-div-${v!.lote_id}`}
                          preview={v!.partida_preview!}
                          titulo={
                            v!.faixa === 'partida' || v!.partida_preview?.tipo === 'partida'
                              ? 'Partida — divisão da bobina'
                              : 'Passa — o que consome e o que volta'
                          }
                        />
                      ))}

                    {estado === 'ja_saiu' && metragem && aberta ? (
                      <OpConsumoBobina
                        op={op}
                        material={m}
                        podeAcertar={canWrite || podeProducao}
                        busy={busy}
                        onBusy={setBusy}
                        onOp={onOp}
                        onErr={setErr}
                      />
                    ) : null}

                    {estado === 'ja_saiu' && metragem
                      ? (() => {
                          const pend = planosConsumoNoChao(m.partida_prevista).filter(
                            (p) => p.L_n || p.refile || p.sobra || p.C_u_real || p.C_u_previsto,
                          );
                          if (pend.length === 0) return null;
                          const toPreview = (p: (typeof pend)[number]) => ({
                            tipo: p.tipo,
                            L_p: String(p.L_p ?? ''),
                            C_p: String(p.C_p ?? ''),
                            L_n: String(p.L_n ?? ''),
                            C_u: metrosConsumoDoPlano(p),
                            area_consumida: p.area_consumida,
                            area_retorno: p.area_retorno,
                            refile: p.refile,
                            sobra: p.sobra,
                            avaria_aplicada: p.avaria_aplicada ?? null,
                          });
                          // N planos (Passa exata ou partida): um quadro — consumo total + cada VOL:.
                          const passaExata = pend.filter(
                            (p) =>
                              (p.tipo === 'sobra_comprimento' || !p.refile) && Boolean(p.sobra),
                          );
                          const partidas = pend.filter((p) => !passaExata.includes(p));
                          return (
                            <>
                              {passaExata.length > 0 ? (
                                <PartidaDivisaoQuadro
                                  key={`kit-saiu-passa-${m.id}`}
                                  previews={passaExata.map(toPreview)}
                                  titulo={
                                    passaExata.length > 1
                                      ? 'Passa — consumo e bobinas que voltam'
                                      : 'Divisão da bobina (já saiu)'
                                  }
                                />
                              ) : null}
                              {partidas.length > 0 ? (
                                <PartidaDivisaoQuadro
                                  key={`kit-saiu-partida-${m.id}`}
                                  previews={partidas.map(toPreview)}
                                  titulo={
                                    partidas.length > 1
                                      ? 'Partida — consumo, refiles e sobras que voltam'
                                      : 'Partida — divisão da bobina (já saiu)'
                                  }
                                />
                              ) : null}
                            </>
                          );
                        })()
                      : null}

                    {estado === 'ja_saiu' && metragem ? (
                      <OpRetornoBobinas
                        op={op}
                        material={m}
                        passaM2={balancoSaiu?.passaM2 ?? 0}
                        passaM={balancoSaiu?.passaM ?? null}
                        larguraMm={larguraMmDoMaterial(m)}
                        baixados={baixados}
                        podeEstoque={podeEstoque}
                        canWrite={canWrite}
                        busy={busy}
                        onBusy={setBusy}
                        onOp={onOp}
                        onErr={setErr}
                      />
                    ) : null}

                    {porVolume && estado !== 'ja_saiu' ? (
                      escolhidos.length === 0 ? (
                        volumeDireto && poolLargura.length === 0 ? (
                          <p className="form-hint" style={{ marginTop: 0 }}>
                            Sem saldo nesta largura
                            {rotuloPapelMm ? ` (${rotuloPapelMm})` : ''}. Confira L×C dos volumes no
                            estoque.
                          </p>
                        ) : volumeDireto ? (
                          <p className="form-hint" style={{ marginTop: 0 }}>
                            Escolha o volume da largura do papel desta ordem
                            {rotuloPapelMm ? ` (${rotuloPapelMm})` : ''}.
                          </p>
                        ) : m.escolher_produto && produtoId <= 0 ? (
                          <p className="form-hint" style={{ marginTop: 0 }}>
                            Escolha o item antes dos volumes.
                          </p>
                        ) : poolLargura.length === 0 ? (
                          <>
                            {m.produto ? (
                              <p className="op-insumo-previsto">
                                <span>Produto</span>
                                <strong>{nomeProdutoLinha(m.produto)}</strong>
                              </p>
                            ) : null}
                            <p className="form-hint" style={{ marginTop: 0 }}>
                              Sem saldo nesta largura
                              {rotuloPapelMm ? ` (${rotuloPapelMm})` : ''}. Confira L×C dos volumes no
                              estoque.
                            </p>
                          </>
                        ) : (
                          <>
                            {m.produto ? (
                              <p className="op-insumo-previsto">
                                <span>Produto</span>
                                <strong>{nomeProdutoLinha(m.produto)}</strong>
                              </p>
                            ) : null}
                            {sugestaoFefo.length > 0 ? (
                              <div className="op-insumo-sugestao" style={{ display: 'flex', gap: '0.5rem', alignItems: 'center', flexWrap: 'wrap' }}>
                                <p className="form-hint" style={{ margin: 0 }}>
                                  Sugestão FEFO · {sugestaoFefo.length}{' '}
                                  {sugestaoFefo.length === 1 ? 'bobina' : 'bobinas'}
                                  {rotuloPapelMm ? ` · ${rotuloPapelMm}` : ''}
                                  — ainda não escolhida.
                                </p>
                                {podeEditar ? (
                                  <button
                                    type="button"
                                    className="btn btn-secondary btn-sm"
                                    disabled={busy}
                                    onClick={() =>
                                      setVolumes((prev) => ({
                                        ...prev,
                                        [m.id]: sugestaoFefo,
                                      }))
                                    }
                                  >
                                    Usar sugestão
                                  </button>
                                ) : null}
                              </div>
                            ) : (
                              <p className="form-hint" style={{ marginTop: 0 }}>
                                Sem sugestão FEFO nesta largura
                                {rotuloPapelMm ? ` (${rotuloPapelMm})` : ''} — escolha o volume (+
                                volume).
                              </p>
                            )}
                          </>
                        )
                      ) : (
                        <TabelaRegistro
                          linhas={escolhidos.map((linha) => {
                            const vol = volDo(m, linha.lote_id);
                            const max = vol ? qtdeVolumeTotal(vol) : 0;
                            const qtdeMostrada = qtdeEfetiva(m, linha.lote_id, linha.qtde);
                            const leitura = vol
                              ? formatLeituraBobina(vol, qtdeMostrada, larguraMmDoMaterial(m))
                              : null;
                            const medidaVol = vol ? formatVolumeDimensao(vol) : null;
                            return {
                              id: linha.lote_id,
                              cols: colunasVolume({
                                produto: rotuloProdutoVolume(vol, m.produto),
                                volume: vol ? formatLotePick(vol) : `Lote ${linha.lote_id}`,
                                local: vol?.endereco?.codigo ?? '—',
                                polegada: ehTubete && polegada ? polegada : null,
                                medida: ehCaixa
                                  ? medidaCaixaRotulo
                                  : mostrarMedidaPendentes
                                    ? medidaVol ?? '—'
                                    : null,
                                m2: metragem ? leitura?.m2 ?? '—' : null,
                                metros: metragem ? leitura?.metros ?? '—' : null,
                                qtdeLabel,
                                qtde: metragem ? (
                                  String(parseQtdeDigitada(qtdeMostrada))
                                ) : (
                                  <input
                                    inputMode="decimal"
                                    disabled={!podeEditar || busy}
                                    value={linha.qtde}
                                    aria-label={qtdeLabel}
                                    onChange={(e) => {
                                      const raw = e.target.value;
                                      const n = parseQtdeDigitada(raw);
                                      const qtde = max > 0 && n > max ? String(max) : raw;
                                      setVolumes((prev) => ({
                                        ...prev,
                                        [m.id]: (prev[m.id] ?? []).map((v) =>
                                          v.lote_id === linha.lote_id ? { ...v, qtde } : v,
                                        ),
                                      }));
                                    }}
                                  />
                                ),
                                acao: podeEditar ? (
                                  <button
                                    type="button"
                                    className="btn btn-secondary btn-sm"
                                    disabled={busy}
                                    onClick={() =>
                                      setVolumes((prev) => ({
                                        ...prev,
                                        [m.id]: (prev[m.id] ?? []).filter(
                                          (v) => v.lote_id !== linha.lote_id,
                                        ),
                                      }))
                                    }
                                  >
                                    Remover
                                  </button>
                                ) : undefined,
                              }),
                            };
                          })}
                        />
                      )
                    ) : null}

                    {porVolume && estado === 'ja_saiu' ? (
                      baixados.length === 0 ? (
                        <p className="form-hint" style={{ marginTop: 0 }}>
                          Já saiu da prateleira.
                        </p>
                      ) : (
                        <>
                          <TabelaRegistro
                            linhas={baixados.map((vol) => {
                              const qtde = String(parseQtdeDigitada(vol.qtde_retirar || vol.qtde_volume));
                              const leitura = metragem
                                ? formatLeituraBobina(vol, qtde, larguraMmDoMaterial(m))
                                : null;
                              const medidaVol = formatVolumeDimensao(vol);
                              const avariado = Boolean(vol.avariado);
                              const podeSubstituir = aberta && canWrite && avariado;
                              return {
                                id: vol.lote_id ?? vol.codigo ?? qtde,
                                cols: colunasVolume({
                                  produto: rotuloProdutoVolume(vol, m.produto),
                                  volume: formatLotePick(vol),
                                  local: vol.endereco?.codigo ?? '—',
                                  polegada: ehTubete && polegada ? polegada : null,
                                  medida: ehCaixa
                                    ? medidaCaixaRotulo
                                    : mostrarMedidaBaixados
                                      ? medidaVol ?? '—'
                                      : null,
                                  m2: metragem ? leitura?.m2 ?? '—' : null,
                                  metros: metragem ? leitura?.metros ?? '—' : null,
                                  qtdeLabel,
                                  qtde: avariado ? (
                                    <span className="op-insumo-perda" title={vol.qtde_avaria ?? qtde}>
                                      Perda
                                      {vol.qtde_avaria
                                        ? ` · ${formatQtdePick(parseQtdeDigitada(vol.qtde_avaria), un)}`
                                        : ''}
                                    </span>
                                  ) : (
                                    qtde
                                  ),
                                  // Happy path: sem ícone de perda na grade (exceção fica abaixo).
                                  acao: podeSubstituir ? (
                                    <button
                                      type="button"
                                      className="btn btn-secondary btn-sm"
                                      disabled={busy}
                                      title="Baixar outro volume no lugar deste (perda já apontada)"
                                      onClick={() => abrirOverlay(m, 'reposicao')}
                                    >
                                      Substituir
                                    </button>
                                  ) : undefined,
                                }),
                              };
                            })}
                          />
                          {(() => {
                            // Exceção: só volumes ainda no pool a devolver (evita erro pós-Passa materializada).
                            const aDevIds = new Set(
                              (m.retirada?.volumes_a_devolver ?? [])
                                .map((v) => v.lote_id)
                                .filter((id): id is number => typeof id === 'number' && id > 0),
                            );
                            const elegiveis = baixados.filter((vol) => {
                              const loteId = vol.lote_id ?? 0;
                              if (loteId <= 0 || vol.avariado) return false;
                              if (!aDevIds.has(loteId)) return false;
                              const qBaixa = parseQtdeDigitada(vol.qtde_retirar || vol.qtde_volume);
                              const qAv = parseQtdeDigitada(vol.qtde_avaria);
                              return qBaixa - qAv > 1e-6;
                            });
                            if (!aberta || !canWrite || elegiveis.length === 0) return null;
                            return (
                              <p className="form-hint op-insumo-excecao-perda" style={{ marginTop: '0.5rem' }}>
                                Volume danificado depois de sair?{' '}
                                <button
                                  type="button"
                                  className="btn btn-secondary btn-sm"
                                  disabled={busy}
                                  title="Exceção: marca perda e bloqueia Desfazer saída até substituir"
                                  onClick={() => {
                                    setErr(null);
                                    setMotivoPerda('');
                                    const vol = elegiveis[0];
                                    const loteId = vol.lote_id as number;
                                    const qBaixa = parseQtdeDigitada(
                                      vol.qtde_retirar || vol.qtde_volume,
                                    );
                                    const qAv = parseQtdeDigitada(vol.qtde_avaria);
                                    const resta = Math.max(0, qBaixa - qAv);
                                    const L =
                                      parseQtdeDigitada(vol.largura_mm) ||
                                      (metragem ? larguraMmDoMaterial(m) : 0);
                                    const emMetros = metragem && L > 0;
                                    const baldesDe = (lote: number): BaldesAreaM2 | null => {
                                      const plano = (m.partida_prevista ?? []).find(
                                        (p) =>
                                          p.status === 'pendente' &&
                                          Number(p.lote_pai_id) === lote,
                                      );
                                      return plano ? baldesDoPlanoPartida(plano) : null;
                                    };
                                    setPerda({
                                      materialId: m.id,
                                      loteId,
                                      restaM2: resta,
                                      // Vazio de propósito: pré-preencher o restante inteiro era armadilha
                                      // (um Enter registrava bobina quase toda como perda).
                                      qtdeInput: '',
                                      label: formatLotePick(vol),
                                      unidade: un,
                                      larguraMm: emMetros ? L : 0,
                                      baldes: baldesDe(loteId),
                                      opcoes:
                                        elegiveis.length > 1
                                          ? elegiveis.map((v) => {
                                              const id = v.lote_id as number;
                                              return {
                                                loteId: id,
                                                label: formatLotePick(v),
                                                restaM2: Math.max(
                                                  0,
                                                  parseQtdeDigitada(
                                                    v.qtde_retirar || v.qtde_volume,
                                                  ) - parseQtdeDigitada(v.qtde_avaria),
                                                ),
                                                larguraMm:
                                                  parseQtdeDigitada(v.largura_mm) ||
                                                  (metragem ? larguraMmDoMaterial(m) : 0),
                                                baldes: baldesDe(id),
                                              };
                                            })
                                          : undefined,
                                    });
                                  }}
                                >
                                  Apontar perda…
                                </button>
                              </p>
                            );
                          })()}
                        </>
                      )
                    ) : null}

                    {!m.escolher_produto && !porVolume && estado === 'sem_estoque' && produtoId <= 0 ? (
                      !podeTrocar ? (
                        <p className="form-hint" style={{ marginTop: 0 }}>
                          Sem saldo neste item.
                        </p>
                      ) : (
                        <TabelaRegistro
                          linhas={[
                            {
                              id: m.id,
                              cols: [
                                {
                                  key: 'produto',
                                  label: 'Produto',
                                  node: (
                                    <select
                                      value=""
                                      disabled={busy}
                                      aria-label="Escolher produto"
                                      onChange={(e) => escolherProduto(e.target.value)}
                                    >
                                      <option value="">Escolher</option>
                                      {opcoes.map((o) => (
                                        <option key={o.produto_id} value={o.produto_id}>
                                          {rotuloOpcao(o, un)}
                                        </option>
                                      ))}
                                    </select>
                                  ),
                                },
                              ],
                            },
                          ]}
                        />
                      )
                    ) : null}

                    {!porVolume && !(estado === 'sem_estoque' && produtoId <= 0) ? (
                      <TabelaRegistro
                        linhas={[
                          {
                            id: m.id,
                            cols: [
                              {
                                key: 'produto',
                                label: 'Produto',
                                node: podeTrocar && !m.escolher_produto ? (
                                  <select
                                    value={produtoId > 0 ? String(produtoId) : ''}
                                    disabled={busy}
                                    title={opcao ? rotuloOpcao(opcao) : undefined}
                                    aria-label="Escolher produto"
                                    onChange={(e) => escolherProduto(e.target.value)}
                                  >
                                    {estado === 'sem_estoque' ? <option value="">Escolher</option> : null}
                                    {opcoes.map((o) => (
                                      <option key={o.produto_id} value={o.produto_id}>
                                        {rotuloOpcao(o, un)}
                                      </option>
                                    ))}
                                  </select>
                                ) : (
                                  <span title={opcao ? rotuloOpcao(opcao) : nomeProdutoLinha(m.produto)}>
                                    {opcao ? rotuloOpcao(opcao) : nomeProdutoLinha(m.produto)}
                                  </span>
                                ),
                              },
                              ...(opcao?.detalhe && (ehTubete || componente === 'CAIXA')
                                ? [
                                    {
                                      key: 'detalhe',
                                      label: ehTubete ? 'Polegada' : 'Medida',
                                      node: opcao.detalhe,
                                    },
                                  ]
                                : []),
                              ...(!m.produto?.controla_lote &&
                              (opcao || m.produto?.id) &&
                              (!localSomenteLeitura || rotuloLocal !== '')
                                ? [
                                    {
                                      key: 'local',
                                      label: 'Local',
                                      w:
                                        !localSomenteLeitura && aberta && canWrite && produtoId > 0
                                          ? 'op-insumo-w--lugar'
                                          : undefined,
                                      node: localSomenteLeitura ? (
                                        rotuloLocal
                                      ) : aberta && canWrite && produtoId > 0 ? (
                                        <LocalSaldoCampo
                                          produtoId={produtoId}
                                          local={localDaEscolha}
                                          disabled={busy}
                                          onSaved={() => void ressincronizar()}
                                        />
                                      ) : (
                                        rotuloLocal || 'Sem local'
                                      ),
                                    },
                                  ]
                                : []),
                              ...(opcoes.length > 0
                                ? [
                                    {
                                      key: 'estoque',
                                      label: 'Em estoque',
                                      num: true,
                                      node: saldoOpcao > 0 ? formatQtdePick(saldoOpcao, un) : 'Sem saldo',
                                    },
                                  ]
                                : []),
                              {
                                key: 'qtde',
                                label: 'Qtde',
                                title: qtdeLabel,
                                num: true,
                                node:
                                  estado === 'ja_saiu' ? (
                                    String(parseQtdeDigitada(m.qtde_requisitada))
                                  ) : (
                                    <input
                                      inputMode={peca ? 'numeric' : 'decimal'}
                                      disabled={!podeEditarQtde || busy}
                                      value={unidades[m.id] ?? ''}
                                      aria-label={qtdeLabel}
                                      onChange={(e) => {
                                        const raw = peca ? qtdeContadaDigitada(e.target.value) : e.target.value;
                                        const n = parseQtdeDigitada(raw);
                                        const teto = peca ? qtdeContadaTeto(saldoOpcao) : saldoOpcao;
                                        const qtde = teto > 0 && n > teto ? String(teto) : raw;
                                        setUnidades((prev) => ({ ...prev, [m.id]: qtde }));
                                      }}
                                    />
                                  ),
                              },
                            ],
                          },
                        ]}
                      />
                    ) : null}

                    {podeEditar &&
                    escolhidos.length > 0 &&
                    divergeDoSugerido(escolhidos, volumesDaSugestao(m)) &&
                    !escolhidos.some((linha) => volDo(m, linha.lote_id)?.faixa === 'partida') ? (
                      <div className="form-group" style={{ maxWidth: 480, marginTop: '0.35rem' }}>
                        <label>Motivo da troca</label>
                        <input
                          value={motivos[m.id] ?? ''}
                          disabled={busy}
                          placeholder="Volume diferente da sugestão"
                          onChange={(e) =>
                            setMotivos((prev) => ({ ...prev, [m.id]: e.target.value }))
                          }
                        />
                      </div>
                    ) : null}
                  </div>
                );
              })}
              {apontados
                .filter((a) => (a.componente ?? '').trim().toUpperCase() === grupo.key)
                .map((a) => (
                  <LinhaApontada key={`${a.componente}-${a.origem_texto}`} a={a} />
                ))}
            </div>
          </div>
        ))
      )}
      {apontados
        .filter((a) => !grupos.some((g) => g.key === (a.componente ?? '').trim().toUpperCase()))
        .reduce<Array<{ key: string; linhas: ApontadoGuia[] }>>((acc, a) => {
          const key = (a.componente ?? '').trim().toUpperCase() || 'OUTRO';
          const grupo = acc.find((g) => g.key === key);
          if (grupo) grupo.linhas.push(a);
          else acc.push({ key, linhas: [a] });
          return acc;
        }, [])
        .sort((a, b) => {
          const ia = OP_COMPONENTE_ORDEM.indexOf(a.key as (typeof OP_COMPONENTE_ORDEM)[number]);
          const ib = OP_COMPONENTE_ORDEM.indexOf(b.key as (typeof OP_COMPONENTE_ORDEM)[number]);
          if (ia === -1 && ib === -1) return a.key.localeCompare(b.key, 'pt-BR');
          if (ia === -1) return 1;
          if (ib === -1) return -1;
          return ia - ib;
        })
        .map((grupo) => (
          <div key={grupo.key} className="card">
            <div className="card-body">
              <h4 className="orc-subsection-title" style={{ marginBottom: '0.75rem' }}>
                {opComponenteLabel(grupo.key)}
              </h4>
              {grupo.linhas.map((a) => (
                <LinhaApontada key={`${a.componente}-${a.origem_texto}`} a={a} />
              ))}
            </div>
          </div>
        ))}

      {aberta && canWrite && pendentes.length > 0 ? (
        <div className="btn-row" style={{ flexDirection: 'column', alignItems: 'flex-start', gap: '0.5rem' }}>
          {bloqueioKit ? <p className="muted" style={{ margin: 0 }}>{bloqueioKit}</p> : null}
          {bloqueioFaltaMetragem ? (
            <p className="muted" style={{ margin: 0 }}>{bloqueioFaltaMetragem}</p>
          ) : null}
          <button
            type="button"
            className="btn btn-primary"
            disabled={busy || Boolean(bloqueioKit) || Boolean(bloqueioFaltaMetragem)}
            onClick={() => void confirmar()}
          >
            Confirmar saída
          </button>
        </div>
      ) : null}

      {aberta && !canWrite && pendentes.length > 0 && podeEstoque ? (
        <div className="btn-row" style={{ flexDirection: 'column', alignItems: 'flex-start', gap: '0.5rem' }}>
          {bloqueioKit ? <p className="muted" style={{ margin: 0 }}>{bloqueioKit}</p> : null}
          {bloqueioKit ? null : (
            <Link to={hrefFichaEstoque(op.id)} className="btn btn-primary">
              Confirmar saída no estoque
            </Link>
          )}
        </div>
      ) : null}

      {cta ? (
        <div className="btn-row">
          <Link to={cta.to} className="btn btn-secondary">
            {cta.label}
          </Link>
        </div>
      ) : null}

      {perda ? (
        <div className="op-escolha" role="dialog" aria-modal="true" aria-labelledby="op-perda-title">
          <button
            type="button"
            className="op-escolha__backdrop"
            aria-label="Fechar"
            onClick={() => {
              if (!busy) {
                setPerda(null);
                setMotivoPerda('');
              }
            }}
          />
          <div className="op-escolha__panel" style={{ maxWidth: 480 }}>
            <header className="op-escolha__head">
              <div className="op-escolha__head-main">
                <p className="op-escolha__tipo">Perda</p>
                <h2 id="op-perda-title">{perda.label}</h2>
                <p className="muted op-escolha__hint">
                  Exceção: volume já saído e danificado (não volta à prateleira). A perda come
                  primeiro Passa/refile; só depois reduz a produção alocada. Bloqueia «Desfazer
                  saída» até substituir.
                </p>
              </div>
              <button
                type="button"
                className="btn btn-secondary btn-sm"
                disabled={busy}
                onClick={() => {
                  setPerda(null);
                  setMotivoPerda('');
                }}
              >
                Fechar
              </button>
            </header>
            {err ? <div className="alert alert-error">{err}</div> : null}
            <div className="op-escolha__body">
              {perda.opcoes && perda.opcoes.length > 1 ? (
                <div className="form-group">
                  <label htmlFor="op-perda-lote">Volume</label>
                  <select
                    id="op-perda-lote"
                    disabled={busy}
                    value={String(perda.loteId)}
                    onChange={(e) => {
                      const id = Number(e.target.value);
                      const opt = perda.opcoes?.find((o) => o.loteId === id);
                      if (!opt) return;
                      const emMetros = opt.larguraMm > 0;
                      setPerda((prev) =>
                        prev
                          ? {
                              ...prev,
                              loteId: opt.loteId,
                              label: opt.label,
                              restaM2: opt.restaM2,
                              larguraMm: emMetros ? opt.larguraMm : 0,
                              baldes: opt.baldes ?? null,
                              qtdeInput: '',
                            }
                          : prev,
                      );
                    }}
                  >
                    {perda.opcoes.map((o) => (
                      <option key={o.loteId} value={o.loteId}>
                        {o.label}
                      </option>
                    ))}
                  </select>
                </div>
              ) : null}
              <p className="muted" style={{ marginTop: 0 }}>
                Informe só o danificado (não o volume inteiro). Teto = ainda fora.
                {perda.larguraMm > 0
                  ? ` Máx. ${formatQtdePick(
                      m2ParaMetros(perda.restaM2, perda.larguraMm) ?? perda.restaM2,
                      'm',
                    )} (${formatQtdePick(perda.restaM2, 'm²')}).`
                  : ` Máx. ${formatQtdePick(perda.restaM2, perda.unidade)}.`}
              </p>
              <div className="form-group">
                <label htmlFor="op-perda-qtde">
                  {perda.larguraMm > 0 ? 'Metros lineares da perda' : `Quantidade (${perda.unidade})`}
                </label>
                <input
                  id="op-perda-qtde"
                  inputMode="decimal"
                  value={perda.qtdeInput}
                  disabled={busy}
                  autoFocus
                  placeholder={
                    perda.larguraMm > 0
                      ? `Ex.: 50 (máx. ${formatDecimalBr(
                          String(m2ParaMetros(perda.restaM2, perda.larguraMm) ?? perda.restaM2),
                          1,
                          { stripTrailingZeros: true },
                        )})`
                      : undefined
                  }
                  onChange={(e) =>
                    setPerda((prev) => (prev ? { ...prev, qtdeInput: e.target.value } : prev))
                  }
                />
                {perda.larguraMm > 0 && parseQtdeDigitada(perda.qtdeInput) > 0 ? (
                  <p className="form-hint" style={{ marginBottom: 0 }}>
                    ≈{' '}
                    {formatQtdePick(
                      metrosParaM2(parseQtdeDigitada(perda.qtdeInput), perda.larguraMm) ?? 0,
                      'm²',
                    )}
                  </p>
                ) : null}
              </div>
              {(() => {
                const digitado = parseQtdeDigitada(perda.qtdeInput);
                if (digitado <= 0) return null;
                const qM2 =
                  perda.larguraMm > 0
                    ? (metrosParaM2(digitado, perda.larguraMm) ?? 0)
                    : digitado;
                if (qM2 <= 0) return null;
                if (!perda.baldes) {
                  return (
                    <p className="form-hint" style={{ marginTop: 0 }}>
                      Perda de {formatQtdePick(Math.min(qM2, perda.restaM2), 'm²')} neste volume.
                    </p>
                  );
                }
                const impacto = impactoPerdaPartida(perda.baldes, Math.min(qM2, perda.restaM2));
                const L = perda.larguraMm;
                const fmt = (m2: number) =>
                  L > 0
                    ? `${formatQtdePick(m2ParaMetros(m2, L) ?? m2, 'm')} · ${formatQtdePick(m2, 'm²')}`
                    : formatQtdePick(m2, perda.unidade);
                return (
                  <div
                    className={impacto.feriuProducao ? 'alert alert-warning' : 'form-hint'}
                    style={{ marginTop: 0 }}
                    role={impacto.feriuProducao ? 'status' : undefined}
                  >
                    <strong>Impacto na divisão</strong>
                    <ul style={{ margin: '0.35rem 0 0', paddingLeft: '1.1rem' }}>
                      {impacto.take.sobra > 1e-6 ? (
                        <li>Passa −{fmt(impacto.take.sobra)}</li>
                      ) : null}
                      {impacto.take.refile > 1e-6 ? (
                        <li>Refile −{fmt(impacto.take.refile)}</li>
                      ) : null}
                      {impacto.take.producao > 1e-6 ? (
                        <li>
                          Produção −{fmt(impacto.take.producao)}
                          {impacto.feriuProducao
                            ? ` → resta ${fmt(impacto.resto.producao)} alocado (abaixo do Precisa)`
                            : null}
                        </li>
                      ) : (
                        <li>Produção intacta ({fmt(impacto.resto.producao)})</li>
                      )}
                    </ul>
                  </div>
                );
              })()}
              <div className="form-group">
                <label htmlFor="op-perda-motivo">Motivo</label>
                <input
                  id="op-perda-motivo"
                  value={motivoPerda}
                  disabled={busy}
                  placeholder="Ex.: rasgou na mesa / umedeceu"
                  onChange={(e) => setMotivoPerda(e.target.value)}
                />
              </div>
            </div>
            <footer className="op-escolha__foot">
              <span />
              <div className="op-escolha__foot-actions">
                <button
                  type="button"
                  className="btn btn-primary"
                  disabled={
                    busy ||
                    motivoPerda.trim().length < 3 ||
                    parseQtdeDigitada(perda.qtdeInput) <= 0
                  }
                  onClick={() => void confirmarPerdaVolume()}
                >
                  Registrar perda
                </button>
              </div>
            </footer>
          </div>
        </div>
      ) : null}

      {overlayMaterialId != null
        ? (() => {
            const material = (materiais ?? []).find((m) => m.id === overlayMaterialId);
            if (!material) return null;
            const un = unidadeExibicao(material.unidade || material.retirada?.unidade);
            const pedidoN = qtdeLinhaPick(material);
            const pedidoQtde = unidadeContada(material.unidade)
              ? qtdeContadaExibida(pedidoN)
              : String(pedidoN || '');
            const emReposicao = reposicaoMaterialId === material.id;
            return (
              <SeparacaoVolumesOverlay
                titulo={opKitNome(material)}
                pedidoQtde={pedidoQtde}
                unidade={un}
                volumes={catalogoOverlay}
                marcas={marcasDoOverlay(material.id)}
                busy={busy || overlayBusy}
                modo="debita"
                mostrarProduto
                metragem={
                  insumoComMetragem(material) ? { material, op } : null
                }
                hint={
                  emReposicao
                    ? overlayBusy
                      ? 'Carregando o estoque. Marque o volume substituto.'
                      : 'Perda registrada. Marque o volume que substitui e confirme a baixa.'
                    : overlayBusy
                      ? 'Carregando o estoque. Marque um ou mais volumes. A confirmação da saída fica na ordem.'
                      : 'Marque um ou mais volumes. A confirmação da saída fica na ordem.'
                }
                confirmLabel={emReposicao ? 'Baixar substituto' : undefined}
                onConfirm={emReposicao ? () => void confirmarReposicao() : undefined}
                onLerQr={canWrite ? lerQrOverlay : undefined}
                onChangeMarcas={(next) => aplicarMarcas(material.id, next)}
                onClose={() => {
                  overlayTicket.current += 1;
                  setOverlayMaterialId(null);
                  setReposicaoMaterialId(null);
                }}
              />
            );
          })()
        : null}

      {devolverMaterialId != null
        ? (() => {
            const material = (materiais ?? []).find((m) => m.id === devolverMaterialId);
            if (!material) return null;
            return (
              <OpEscolhaOverlay
                op={op}
                material={material}
                porta="op"
                canWrite={canWrite}
                onClose={() => setDevolverMaterialId(null)}
                onOp={(data) => {
                  onOp(data);
                  setDevolverMaterialId(null);
                }}
              />
            );
          })()
        : null}
    </section>
  );
}

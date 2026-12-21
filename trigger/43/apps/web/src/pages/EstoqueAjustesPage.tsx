import { useCallback, useEffect, useMemo, useState, type FormEvent } from 'react';
import { Link } from 'react-router-dom';
import { FormHelp } from '../components/FormHelp';
import { PageHeader } from '../components/PageHeader';
import { EstoqueModuleNav } from '../components/EstoqueModuleNav';
import { EstoqueQrFilaPanel } from '../components/EstoqueQrFilaPanel';
import {
  IconAlertCircle,
  IconBan,
  IconCheck,
  IconDuplicate,
  IconEye,
  IconTag,
  IconTrash,
} from '../components/NavIcons';
import { ParceiroCombobox } from '../components/ParceiroCombobox';
import { ProdutoCombobox } from '../components/ProdutoCombobox';
import { SortableTh } from '../components/SortableTh';
import { StatusPill } from '../components/StatusPill';
import { useEstoqueQrFila } from '../hooks/useEstoqueQrFila';
import {
  ApiError,
  api,
  type EstoqueAjuste,
  type EstoqueAjusteMeta,
  type EstoqueEndereco,
  type EstoqueLote,
  type EstoqueSaldo,
  type Parceiro,
  type Produto,
} from '../lib/api';
import { useAuth } from '../lib/auth';
import { ajStatusLabel } from '../lib/comprasUi';
import {
  estoqueQrSomaQtde,
  estoqueQrStatusVolume,
  type EstoqueAjusteContagemEvidencia,
} from '../lib/estoqueQrFila';
import { ajuAlcadaLabel, ajuOrigemLabel } from '../lib/estoqueUi';
import {
  clampDecimalScale,
  DECIMAL_SCALE,
  formatCurrency,
  formatDate,
  formatDateTime,
  formatQty,
  hojeLocalYmd,
} from '../lib/format';
import { leituraUnidadeComercial } from '../lib/leituraUnidadeComercial';
import { areaM2Volume } from '../lib/nfeExactDimensoes';
import { formatApiFieldErrors } from '../lib/usuarios';
import {
  atribuirCodigosVolumeLinhas,
  proximoCodigoVolume,
  type ModoCodigoVolume,
} from '../lib/volumeCodigoSequencia';
import { useTableSort } from '../lib/useTableSort';
import { periodPatch, resolvePeriodFromUrl } from '../lib/listQuery';
import { useListSearchParams } from '../lib/useListScreen';

const AJUSTES_SORT = {
  aju: (a: EstoqueAjuste) => a.codigo,
  sku: (a: EstoqueAjuste) => a.produto?.codigo,
  sist: (a: EstoqueAjuste) => Number(a.qtde_sistema),
  cont: (a: EstoqueAjuste) => Number(a.qtde_contada),
  delta: (a: EstoqueAjuste) => Number(a.qtde_diferenca),
  valor: (a: EstoqueAjuste) => (a.valor_ajuste != null ? Number(a.valor_ajuste) : null),
  motivo: (a: EstoqueAjuste) => a.motivo_codigo,
  alcada: (a: EstoqueAjuste) => a.alcada,
  status: (a: EstoqueAjuste) => a.status,
};

/** Normaliza un. para comparar M2 (aceita M² / m²). */
function normUnidadeAjuste(u: string | null | undefined): string {
  return String(u ?? '')
    .trim()
    .toUpperCase()
    .replace('M²', 'M2');
}

/** Nome da unidade de estoque na tela de ajuste — sem sigla ambígua. */
function nomeUnidadeEstoque(norm: string): string {
  if (norm === 'M2') return 'm²';
  if (norm === 'M') return 'metro linear';
  if (norm === 'KG') return 'kg';
  if (norm === 'UN') return 'un';
  if (norm === 'RL') return 'rolo';
  return norm;
}

type VolumeLinha = {
  /** Auto = padrão AJU|VIR-SKU-n; Manual = nLote/etiqueta informada. */
  codigo_modo: ModoCodigoVolume;
  codigo: string;
  qtde: string;
  largura_mm: string;
  comprimento_m: string;
  /** Auto = hoje (local); Manual = data informada. */
  entrada_modo: ModoCodigoVolume;
  data_entrada: string;
  data_validade: string;
  /** Local da linha — herda o padrão do AJU até override. */
  endereco_id: number | '';
  /** Fornecedor opcional (atribuído) — herda o padrão até override. */
  fornecedor_id: number | '';
  /** Objeto para ParceiroCombobox (espelha fornecedor_id). */
  fornecedor: Parceiro | null;
};

function dataEntradaVolumeResolvida(v: VolumeLinha, hoje: string): string {
  if (v.entrada_modo === 'manual') return v.data_entrada.trim();
  return hoje;
}

type VolumeBaixaLinha = {
  lote_id: number;
  codigo: string;
  qtde_disponivel: string;
  qtde: string;
  largura_mm: string | null;
  comprimento_m: string | null;
  data_entrada: string;
  data_validade: string;
  endereco_id: number | null;
};

function volumeEmBranco(v: VolumeLinha): boolean {
  const semCodigoManual = v.codigo_modo === 'auto' || !v.codigo.trim();
  const semEntradaManual = v.entrada_modo === 'auto' || !v.data_entrada.trim();
  return (
    semCodigoManual &&
    semEntradaManual &&
    !v.qtde.trim() &&
    !v.largura_mm.trim() &&
    !v.comprimento_m.trim() &&
    !v.data_validade
  );
}

type ModoContagem = 'manual' | 'qr';
type ModoVolume = 'entrada' | 'baixa';

function emptyVolume(
  enderecoId: number | '' = '',
  fornecedorId: number | '' = '',
  fornecedor: Parceiro | null = null,
): VolumeLinha {
  return {
    codigo_modo: 'auto',
    codigo: '',
    qtde: '',
    largura_mm: '',
    comprimento_m: '',
    entrada_modo: 'auto',
    data_entrada: '',
    data_validade: '',
    endereco_id: enderecoId,
    fornecedor_id: fornecedorId,
    fornecedor: fornecedorId === '' ? null : fornecedor,
  };
}

function rotuloEndereco(
  id: number | null | undefined,
  enderecos: EstoqueEndereco[],
): string {
  if (id == null) return '—';
  const e = enderecos.find((x) => x.id === id);
  if (!e) return `#${id}`;
  return e.nome?.trim() ? `${e.codigo} — ${e.nome.trim()}` : e.codigo;
}

function rotuloFornecedor(
  id: number | null | undefined,
  embedded?: {
    id?: number;
    codigo?: string;
    razao_social?: string | null;
    nome_fantasia?: string | null;
  } | null,
  fallback?: {
    id: number;
    codigo: string;
    razao_social?: string | null;
    nome_fantasia?: string | null;
  } | null,
): string {
  if (id == null) return '—';
  const f =
    embedded && (embedded.id == null || embedded.id === id)
      ? embedded
      : fallback && fallback.id === id
        ? fallback
        : null;
  if (!f) return `#${id}`;
  return f.nome_fantasia?.trim() || f.razao_social?.trim() || f.codigo || `#${id}`;
}

function parseQty(v: string): number {
  const n = Number(String(v).replace(',', '.'));
  return Number.isFinite(n) ? n : 0;
}

function somaVolumes(vols: VolumeLinha[]): string {
  let s = 0;
  for (const v of vols) {
    const n = parseQty(v.qtde);
    if (n > 0) s += n;
  }
  return clampDecimalScale(String(s), DECIMAL_SCALE.qty) || '0.0000';
}

function somaBaixas(vols: VolumeBaixaLinha[]): string {
  let s = 0;
  for (const v of vols) {
    const n = parseQty(v.qtde);
    if (n > 0) s += n;
  }
  return clampDecimalScale(String(s), DECIMAL_SCALE.qty) || '0.0000';
}

function qtyAdd(a: string, b: string): string {
  return clampDecimalScale(String(parseQty(a) + parseQty(b)), DECIMAL_SCALE.qty) || '0.0000';
}

function qtySub(a: string, b: string): string {
  return clampDecimalScale(String(parseQty(a) - parseQty(b)), DECIMAL_SCALE.qty) || '0.0000';
}

function sameUser(a?: number | null, b?: number | null): boolean {
  return a != null && b != null && Number(a) === Number(b);
}

/** lote_payload com volumes novos → etiquetas Elgin após aprovar. */
function ajuPedeEtiquetasVolume(a: EstoqueAjuste): boolean {
  const payload = a.lote_payload;
  if (!payload || payload.length === 0) return false;
  return payload.some((v) => v.volume_novo !== false && !v.lote_id);
}

/** Contagem de bobinas alocadas (Writer) — não confundir com valor_ajuste (R$). */
function ajuVolumesAlocados(a: EstoqueAjuste): number {
  return a.lote_payload?.length ?? 0;
}

function ajuVolumesEvidencia(a: EstoqueAjuste): number {
  return a.contagem_evidencia?.volumes?.length ?? 0;
}

/** Linha secundária da lista: N volume(s) com sentido ou evidência QR. */
function ajuResumoVolumesLinha(a: EstoqueAjuste): string | null {
  const n = ajuVolumesAlocados(a);
  if (n > 0) {
    const sentido = Number(a.qtde_diferenca) < 0 ? 'baixa' : 'entrada';
    return `${n} volume(s) · ${sentido}`;
  }
  const e = ajuVolumesEvidencia(a);
  if (e > 0) return `${e} volume(s) · QR evidência`;
  return null;
}

type EcoComercialProps = {
  qtde: string;
  unidadeDaQtde?: string | null;
  unidadeComercial?: string | null;
  fatorConversao?: string | null;
  unidadeDoFator?: string | null;
  block?: boolean;
  /** No formulário: número comercial só no ? — a qtde de estoque permanece visível. */
  asHelp?: boolean;
};

function textoEcoComercial(input: {
  qtde: string;
  unidadeDaQtde?: string | null;
  unidadeComercial?: string | null;
  fatorConversao?: string | null;
  unidadeDoFator?: string | null;
}): string | null {
  const leitura = leituraUnidadeComercial({
    qtdeInterna: input.qtde,
    unidadeDaQtde: input.unidadeDaQtde,
    unidadeComercial: input.unidadeComercial,
    fatorConversao: input.fatorConversao,
    unidadeDoFator: input.unidadeDoFator,
  });
  if (leitura.kind === 'oculta') return null;
  if (leitura.kind === 'incompleta') {
    return `cadastro sem fator para ${leitura.unidadeNome}`;
  }
  return `equivale a ${formatQty(leitura.qtde)} ${leitura.unidadeNome}`;
}

/** Equivalente comercial — só leitura. A quantidade lançada continua na unidade de estoque. */
function EcoComercial({
  qtde,
  unidadeDaQtde,
  unidadeComercial,
  fatorConversao,
  unidadeDoFator,
  block = false,
  asHelp = false,
}: EcoComercialProps) {
  const texto = textoEcoComercial({
    qtde,
    unidadeDaQtde,
    unidadeComercial,
    fatorConversao,
    unidadeDoFator,
  });
  if (!texto) return null;
  if (asHelp) {
    return (
      <FormHelp label="Equivalente comercial">
        <p>{texto}</p>
        <p>Leitura da unidade comercial. O saldo oficial permanece na unidade de estoque.</p>
      </FormHelp>
    );
  }
  if (block) {
    return (
      <div
        className="muted"
        style={{
          fontSize: '0.75rem',
          fontWeight: 400,
          textTransform: 'none',
          letterSpacing: 'normal',
        }}
      >
        {texto}
      </div>
    );
  }
  return <span className="muted"> · {texto}</span>;
}

function AjudaSaldoContado({
  nomeSaldo,
  qtdeContada,
  qtdeSistema,
  deltaEntrada,
  deltaBaixa,
  modo,
  eco,
}: {
  nomeSaldo: string;
  qtdeContada: string;
  qtdeSistema: string;
  deltaEntrada: string | null;
  deltaBaixa: string | null;
  modo: 'entrada' | 'baixa' | 'qr' | 'manual';
  eco: Omit<EcoComercialProps, 'qtde' | 'block' | 'asHelp'>;
}) {
  const eqContada = textoEcoComercial({ qtde: qtdeContada, ...eco });
  const eqSistema = textoEcoComercial({ qtde: qtdeSistema, ...eco });
  const eqDeltaEntrada = deltaEntrada
    ? textoEcoComercial({ qtde: deltaEntrada, ...eco })
    : null;
  const eqDeltaBaixa = deltaBaixa ? textoEcoComercial({ qtde: deltaBaixa, ...eco }) : null;
  return (
    <FormHelp label="Sobre o saldo contado">
      <p>
        Quantidade na unidade de estoque
        {nomeSaldo ? ` (${nomeSaldo})` : ''}.
      </p>
      {modo === 'entrada' ? (
        <p>Calculada: saldo sistema + soma dos volumes de entrada.</p>
      ) : modo === 'baixa' ? (
        <p>Calculada: saldo sistema − soma das baixas.</p>
      ) : modo === 'qr' ? (
        <p>Preenchida pela soma dos volumes da fila QR.</p>
      ) : null}
      {eqContada ? <p>Quantidade contada {eqContada}.</p> : null}
      {eqSistema ? <p>Saldo sistema {eqSistema}.</p> : null}
      {deltaEntrada && eqDeltaEntrada ? (
        <p>
          Δ +{formatQty(deltaEntrada)} {eqDeltaEntrada}.
        </p>
      ) : null}
      {deltaBaixa && eqDeltaBaixa ? (
        <p>
          Δ −{formatQty(deltaBaixa)} {eqDeltaBaixa}.
        </p>
      ) : null}
      {eqContada || eqSistema || eqDeltaEntrada || eqDeltaBaixa ? (
        <p>Leitura da unidade comercial. O saldo oficial permanece na unidade de estoque.</p>
      ) : null}
    </FormHelp>
  );
}

function QtyAjuste({ qtde, ajuste }: { qtde: string; ajuste: EstoqueAjuste }) {
  return (
    <>
      <strong>
        {formatQty(qtde)} {ajuste.unidade}
      </strong>
      <EcoComercial
        block
        qtde={qtde}
        unidadeDaQtde={ajuste.unidade}
        unidadeComercial={ajuste.produto?.unidade_comercial}
        fatorConversao={ajuste.produto?.fator_conversao}
        unidadeDoFator={ajuste.produto?.unidade_interna}
      />
    </>
  );
}

/** Qtde física + L×C dos volumes — leitura/conferência; sem alterar saldo. */
function AjusteVolumesPainel({
  a,
  enderecos,
}: {
  a: EstoqueAjuste;
  enderecos: EstoqueEndereco[];
}) {
  const payload = a.lote_payload;
  const evidencia = a.contagem_evidencia;
  const temPayload = !!payload && payload.length > 0;
  const temEvidencia = !!evidencia?.volumes && evidencia.volumes.length > 0;
  if (!temPayload && !temEvidencia) return null;

  return (
    <>
      {temPayload && (
        <div style={{ marginBottom: '1rem' }}>
          <p className="muted" style={{ margin: '0 0 0.5rem' }}>
            Volumes ({payload!.length})
            {Number(a.qtde_diferenca) < 0 ? ' · baixa' : ' · entrada'}
          </p>
          <div className="table-wrap">
            <table className="data-table">
              <thead>
                <tr>
                  <th>Código</th>
                  <th>L × C</th>
                  <th>Local</th>
                  <th>Fornecedor</th>
                  <th>Qtde do volume</th>
                </tr>
              </thead>
              <tbody>
                {payload!.map((v, i) => (
                  <tr key={i}>
                    <td>{v.codigo ?? (v.lote_id ? `#${v.lote_id}` : '—')}</td>
                    <td className="muted">
                      {v.largura_mm || v.comprimento_m
                        ? `${v.largura_mm ?? '—'} mm × ${v.comprimento_m ?? '—'} m`
                        : '—'}
                    </td>
                    <td className="muted">
                      {rotuloEndereco(v.endereco_id ?? a.endereco_id ?? null, enderecos)}
                    </td>
                    <td className="muted">
                      {rotuloFornecedor(
                        v.fornecedor_id ?? a.fornecedor_id ?? null,
                        v.fornecedor,
                        a.fornecedor,
                      )}
                    </td>
                    <td className="num">
                      {formatQty(v.qtde)} {a.unidade}
                      <EcoComercial
                        block
                        qtde={v.qtde}
                        unidadeDaQtde={a.unidade}
                        unidadeComercial={a.produto?.unidade_comercial}
                        fatorConversao={a.produto?.fator_conversao}
                        unidadeDoFator={a.produto?.unidade_interna}
                      />
                    </td>
                  </tr>
                ))}
              </tbody>
            </table>
          </div>
        </div>
      )}

      {temEvidencia && (
        <div style={{ marginBottom: '1rem' }}>
          <p className="muted" style={{ margin: '0 0 0.5rem' }}>
            Contagem por QR — local <strong>{evidencia!.endereco.codigo}</strong> ·{' '}
            {evidencia!.volumes.length} volume(s) · soma{' '}
            {formatQty(evidencia!.qtde_soma)} {a.unidade}
            <EcoComercial
              qtde={evidencia!.qtde_soma}
              unidadeDaQtde={a.unidade}
              unidadeComercial={a.produto?.unidade_comercial}
              fatorConversao={a.produto?.fator_conversao}
              unidadeDoFator={a.produto?.unidade_interna}
            />
          </p>
          <div className="table-wrap">
            <table className="data-table">
              <thead>
                <tr>
                  <th>Volume</th>
                  <th>Qtde do volume</th>
                  <th>Status</th>
                  <th>Local no sistema</th>
                </tr>
              </thead>
              <tbody>
                {evidencia!.volumes.map((v) => (
                  <tr key={v.lote_id}>
                    <td>
                      <strong>{v.codigo}</strong>
                    </td>
                    <td className="num">
                      {formatQty(v.qtde)} {v.unidade ?? a.unidade}
                      <EcoComercial
                        block
                        qtde={v.qtde}
                        unidadeDaQtde={v.unidade ?? a.unidade}
                        unidadeComercial={a.produto?.unidade_comercial}
                        fatorConversao={a.produto?.fator_conversao}
                        unidadeDoFator={a.produto?.unidade_interna}
                      />
                    </td>
                    <td>
                      {v.status === 'LOCAL_ERRADO'
                        ? 'Local errado'
                        : v.status === 'ENCONTRADO'
                          ? 'No local'
                          : 'Sem local'}
                    </td>
                    <td className="muted">{v.endereco_atual ?? '—'}</td>
                  </tr>
                ))}
              </tbody>
            </table>
          </div>
          {evidencia!.volumes.some((v) => v.status === 'LOCAL_ERRADO') && (
            <p className="muted" style={{ margin: '0.5rem 0 0' }}>
              Local errado não se corrige aqui — use{' '}
              <Link to="/estoque/guardar">Guardar no local</Link>.
            </p>
          )}
        </div>
      )}
    </>
  );
}

export function EstoqueAjustesPage() {
  const { hasPermission, user } = useAuth();
  const canWrite = hasPermission('estoque.escrever');
  const canAprovar = hasPermission('estoque.aprovar');
  const canGestor = hasPermission('estoque.aprovar_gestor');
  const [ajustes, setAjustes] = useState<EstoqueAjuste[]>([]);
  const [meta, setMeta] = useState<EstoqueAjusteMeta | null>(null);
  const [loading, setLoading] = useState(true);
  const [error, setError] = useState<string | null>(null);
  const [msg, setMsg] = useState<string | null>(null);
  const [saving, setSaving] = useState(false);
  const { params, patch } = useListSearchParams();
  const statusRaw = params.get('status');
  const statusFiltro = statusRaw == null ? 'PENDENTE' : statusRaw === 'tudo' ? '' : statusRaw;
  const periodo = resolvePeriodFromUrl(params);
  const de = periodo.de;
  const ate = periodo.ate;
  const [deDraft, setDeDraft] = useState(de);
  const [ateDraft, setAteDraft] = useState(ate);
  const [statusDraft, setStatusDraft] = useState(statusFiltro);
  const { sorted, sorts, sortKey, sortDir, requestSort } = useTableSort(ajustes, AJUSTES_SORT, {
    initialKey: 'aju',
    initialDir: 'desc',
    syncUrl: true,
  });

  const [produto, setProduto] = useState<Produto | null>(null);
  const [motivo, setMotivo] = useState('A01');
  const [complemento, setComplemento] = useState('');
  const [qtdeContada, setQtdeContada] = useState('');
  const [qtdeSistema, setQtdeSistema] = useState('0.0000');
  const [checklist, setChecklist] = useState(false);
  const [observacao, setObservacao] = useState('');
  const [volumes, setVolumes] = useState<VolumeLinha[]>([emptyVolume()]);
  const [baixas, setBaixas] = useState<VolumeBaixaLinha[]>([]);
  /** Códigos já gravados ou em ajuste pendente deste SKU — a grade entra na hora de duplicar. */
  const [codigosOcupados, setCodigosOcupados] = useState<string[]>([]);
  const [modoContagem, setModoContagem] = useState<ModoContagem>('manual');
  const [modoVolume, setModoVolume] = useState<ModoVolume>('entrada');
  const [enderecos, setEnderecos] = useState<EstoqueEndereco[]>([]);
  const [enderecoId, setEnderecoId] = useState<number | ''>('');
  const [fornecedorId, setFornecedorId] = useState<number | ''>('');
  const [fornecedorSel, setFornecedorSel] = useState<Parceiro | null>(null);

  const [selectedId, setSelectedId] = useState<number | null>(null);
  const [causaAprovar, setCausaAprovar] = useState('');
  const [cienciaDir, setCienciaDir] = useState(false);
  const [cienciaCont, setCienciaCont] = useState(false);
  /** Após aprovar AJU com volumes novos — CTA para Elgin 50×40. */
  const [etiquetasMovimentoId, setEtiquetasMovimentoId] = useState<number | null>(null);

  const selectedProduto = produto;
  const produtoControlaLote = !!selectedProduto?.controla_lote;
  const isSaldoInicial = motivo === 'A03';
  const unidadeInternaNorm = normUnidadeAjuste(selectedProduto?.unidade_interna);
  const unidadeComercialNorm = normUnidadeAjuste(selectedProduto?.unidade_comercial);
  const mostraLxC =
    unidadeInternaNorm === 'M2' ||
    unidadeComercialNorm === 'M2' ||
    selectedProduto?.familia === 'MP';
  /** Saldo em m²: a quantidade é a área. Saldo em metro linear: a quantidade é o comprimento. */
  const saldoArea = unidadeInternaNorm === 'M2';
  const saldoLinear = unidadeInternaNorm === 'M';
  const qtdeDerivada = saldoArea || saldoLinear;
  const nomeSaldo = nomeUnidadeEstoque(unidadeInternaNorm);
  const ecoProduto = {
    unidadeDaQtde: selectedProduto?.unidade_interna,
    unidadeComercial: selectedProduto?.unidade_comercial,
    fatorConversao: selectedProduto?.fator_conversao,
    unidadeDoFator: selectedProduto?.unidade_interna,
  };
  const usaVolumesManual = produtoControlaLote && modoContagem === 'manual';
  const usaVolumesEntrada = usaVolumesManual && (isSaldoInicial || modoVolume === 'entrada');
  const usaVolumesBaixa = usaVolumesManual && !isSaldoInicial && modoVolume === 'baixa';
  const podeQr = !isSaldoInicial && (!produto || produtoControlaLote);
  const usaQr = podeQr && modoContagem === 'qr';
  const prefixoCodigoVolume = isSaldoInicial ? 'VIR' : 'AJU';
  const skuCodigoVolume = selectedProduto?.codigo?.trim() || 'SKU';
  const codigosVolumeResolvidos = useMemo(() => {
    if (!usaVolumesEntrada) return volumes.map((v) => v.codigo.trim());
    try {
      return atribuirCodigosVolumeLinhas(
        volumes,
        codigosOcupados,
        prefixoCodigoVolume,
        skuCodigoVolume,
      );
    } catch {
      return volumes.map((v) => v.codigo.trim());
    }
  }, [
    usaVolumesEntrada,
    volumes,
    codigosOcupados,
    prefixoCodigoVolume,
    skuCodigoVolume,
  ]);

  const carregarContextoProduto = useCallback(async (p: Produto | null) => {
    if (!p) {
      setQtdeSistema('0.0000');
      setBaixas([]);
      setCodigosOcupados([]);
      return;
    }
    try {
      const [saldosRes, lotesRes, pendentesRes] = await Promise.all([
        api.get<{ data: EstoqueSaldo[] }>(`/estoque/saldos?produto_id=${p.id}`),
        p.controla_lote
          ? api.get<{ data: EstoqueLote[] }>(`/estoque/lotes?produto_id=${p.id}`)
          : Promise.resolve({ data: [] as EstoqueLote[] }),
        p.controla_lote
          ? api.get<{ data: EstoqueAjuste[] }>('/estoque/ajustes?status=PENDENTE')
          : Promise.resolve({ data: [] as EstoqueAjuste[] }),
      ]);
      const saldo = saldosRes.data.find((s) => s.produto_id === p.id);
      const sistema = clampDecimalScale(String(saldo?.qtde ?? '0'), DECIMAL_SCALE.qty) || '0.0000';
      setQtdeSistema(sistema);
      const lotes = lotesRes.data ?? [];
      setBaixas(
        lotes
          .filter((l) => parseQty(String(l.qtde)) > 0)
          .map((l) => ({
            lote_id: l.id,
            codigo: l.codigo,
            qtde_disponivel: clampDecimalScale(String(l.qtde), DECIMAL_SCALE.qty) || '0.0000',
            qtde: '',
            largura_mm: l.largura_mm ?? null,
            comprimento_m: l.comprimento_m ?? null,
            data_entrada: l.data_entrada ?? '',
            data_validade: l.data_validade ?? '',
            endereco_id: l.endereco_id ?? l.endereco?.id ?? null,
          })),
      );
      const dePendentes = (pendentesRes.data ?? [])
        .filter((a) => a.produto_id === p.id)
        .flatMap((a) =>
          (a.lote_payload ?? [])
            .filter((v) => v.volume_novo !== false && !v.lote_id && v.codigo)
            .map((v) => v.codigo as string),
        );
      setCodigosOcupados([...lotes.map((l) => l.codigo), ...dePendentes]);
    } catch {
      setQtdeSistema('0.0000');
      setBaixas([]);
      setCodigosOcupados([]);
    }
  }, []);

  const inferirProdutoDoVolume = useCallback(
    async (vol: { produto: { id: number } | null }) => {
      if (!vol.produto?.id) return;
      try {
        const res = await api.get<{ data: Produto }>(`/produtos/${vol.produto.id}`);
        setProduto(res.data);
        void carregarContextoProduto(res.data);
        if (!res.data.controla_lote) {
          setModoContagem('manual');
          setError('Este SKU não controla volume — use contagem manual.');
        }
      } catch {
        /* produto já pode estar selecionado; falha silenciosa na inferência */
      }
    },
    [carregarContextoProduto],
  );

  const qr = useEstoqueQrFila({
    canWrite,
    produtoIdEsperado: usaQr ? produto?.id ?? null : null,
    onPrimeiroVolume: usaQr && !produto ? inferirProdutoDoVolume : undefined,
    focoInicial: false,
  });

  useEffect(() => {
    if (!usaQr) return;
    if (qr.fila.length === 0) {
      setQtdeContada('');
      return;
    }
    setQtdeContada(
      clampDecimalScale(estoqueQrSomaQtde(qr.fila), DECIMAL_SCALE.qty) || '0.0000',
    );
  }, [usaQr, qr.fila]);

  useEffect(() => {
    if (isSaldoInicial || (produto && !produto.controla_lote)) {
      if (modoContagem !== 'manual') setModoContagem('manual');
    }
    if (isSaldoInicial && modoVolume !== 'entrada') {
      setModoVolume('entrada');
    }
  }, [isSaldoInicial, produto, modoContagem, modoVolume]);

  useEffect(() => {
    if (!usaVolumesEntrada) return;
    setQtdeContada(qtyAdd(qtdeSistema, somaVolumes(volumes)));
  }, [usaVolumesEntrada, volumes, qtdeSistema]);

  useEffect(() => {
    if (!usaVolumesBaixa) return;
    setQtdeContada(qtySub(qtdeSistema, somaBaixas(baixas)));
  }, [usaVolumesBaixa, baixas, qtdeSistema]);

  const load = useCallback(async () => {
    setLoading(true);
    try {
      const qs = new URLSearchParams();
      if (statusFiltro) qs.set('status', statusFiltro);
      if (de) qs.set('de', de);
      if (ate) qs.set('ate', ate);
      const suffix = qs.toString() ? `?${qs.toString()}` : '';
      const [aj, ends] = await Promise.all([
        api.get<{ data: EstoqueAjuste[]; meta: EstoqueAjusteMeta }>(`/estoque/ajustes${suffix}`),
        api.get<{ data: EstoqueEndereco[] }>('/estoque/enderecos'),
      ]);
      setAjustes(aj.data);
      setMeta(aj.meta);
      setEnderecos((ends.data ?? []).filter((e) => e.ativo !== false));
    } catch (err) {
      setError(
        err instanceof ApiError
          ? formatApiFieldErrors(err.details, err.message)
          : 'Falha ao carregar ajustes.',
      );
    } finally {
      setLoading(false);
    }
  }, [statusFiltro, de, ate]);

  useEffect(() => {
    setDeDraft(de);
    setAteDraft(ate);
    setStatusDraft(statusFiltro);
  }, [de, ate, statusFiltro]);

  useEffect(() => {
    void load();
  }, [load]);

  useEffect(() => {
    if (selectedId == null) return;
    document.getElementById('aju-conferir')?.scrollIntoView({ behavior: 'smooth', block: 'start' });
  }, [selectedId]);

  const selected = ajustes.find((a) => a.id === selectedId) ?? null;

  const patchVolume = (idx: number, patch: Partial<VolumeLinha>) => {
    setVolumes((prev) =>
      prev.map((v, i) => {
        if (i !== idx) return v;
        const row = { ...v, ...patch };
        if (
          unidadeInternaNorm === 'M' &&
          patch.qtde !== undefined &&
          patch.comprimento_m === undefined &&
          String(patch.qtde).trim()
        ) {
          row.comprimento_m = patch.qtde;
        }
        if (unidadeInternaNorm === 'M' && row.comprimento_m.trim()) {
          row.qtde = row.comprimento_m.trim();
        }
        const mudouDim =
          patch.largura_mm !== undefined || patch.comprimento_m !== undefined;
        if (
          unidadeInternaNorm === 'M2' &&
          mudouDim &&
          row.largura_mm.trim() &&
          row.comprimento_m.trim()
        ) {
          const area = areaM2Volume(row.largura_mm, row.comprimento_m);
          if (Number(area) > 0) row.qtde = area;
        }
        return row;
      }),
    );
  };

  const hojeEntrada = hojeLocalYmd();

  const setCodigoModoVolume = (idx: number, modo: ModoCodigoVolume) => {
    setVolumes((prev) =>
      prev.map((v, i) => {
        if (i !== idx) return v;
        if (modo === 'auto') {
          return { ...v, codigo_modo: 'auto', codigo: '' };
        }
        const preview = codigosVolumeResolvidos[idx] ?? v.codigo;
        return { ...v, codigo_modo: 'manual', codigo: preview };
      }),
    );
  };

  const setEntradaModoVolume = (idx: number, modo: ModoCodigoVolume) => {
    setVolumes((prev) =>
      prev.map((v, i) => {
        if (i !== idx) return v;
        if (modo === 'auto') {
          return { ...v, entrada_modo: 'auto', data_entrada: '' };
        }
        const preview = dataEntradaVolumeResolvida(v, hojeEntrada);
        return { ...v, entrada_modo: 'manual', data_entrada: preview };
      }),
    );
  };

  const duplicarVolume = (idx: number) => {
    setError(null);
    setVolumes((prev) => {
      const src = prev[idx];
      if (!src) return prev;
      try {
        const next = [...prev];
        const resolvidos = atribuirCodigosVolumeLinhas(
          prev,
          codigosOcupados,
          prefixoCodigoVolume,
          skuCodigoVolume,
        );
        const base = resolvidos[idx] || '';
        if (src.codigo_modo === 'auto') {
          next.splice(idx + 1, 0, {
            ...src,
            codigo_modo: 'auto',
            codigo: '',
          });
          return next;
        }
        const ocupados = [
          ...codigosOcupados,
          ...resolvidos.filter(Boolean),
        ];
        const codigo = proximoCodigoVolume(base, ocupados);
        next.splice(idx + 1, 0, {
          ...src,
          codigo_modo: 'manual',
          codigo,
        });
        return next;
      } catch (err) {
        setError(err instanceof Error ? err.message : 'Não foi possível duplicar o volume.');
        return prev;
      }
    });
  };

  const duplicarLancado = (origem: VolumeBaixaLinha) => {
    setError(null);
    setVolumes((prev) => {
      try {
        const resolvidos = atribuirCodigosVolumeLinhas(
          prev,
          codigosOcupados,
          prefixoCodigoVolume,
          skuCodigoVolume,
        );
        const ocupados = [...codigosOcupados, ...resolvidos.filter(Boolean)];
        const linha: VolumeLinha = {
          codigo_modo: 'manual',
          codigo: proximoCodigoVolume(origem.codigo, ocupados),
          qtde: origem.qtde_disponivel,
          largura_mm: origem.largura_mm ?? '',
          comprimento_m: origem.comprimento_m ?? '',
          // Volume novo: entrada = hoje (auto). Copia L×C/qtde da origem, não a data histórica.
          entrada_modo: 'auto',
          data_entrada: '',
          data_validade: origem.data_validade,
          endereco_id: origem.endereco_id ?? enderecoId,
          fornecedor_id: fornecedorId,
          fornecedor: fornecedorSel,
        };
        if (prev.length === 1 && volumeEmBranco(prev[0])) return [linha];
        return [...prev, linha];
      } catch (err) {
        setError(err instanceof Error ? err.message : 'Não foi possível duplicar o volume.');
        return prev;
      }
    });
  };

  const patchBaixa = (loteId: number, qtde: string) => {
    setBaixas((prev) =>
      prev.map((b) => (b.lote_id === loteId ? { ...b, qtde } : b)),
    );
  };

  const openDetalhe = (a: EstoqueAjuste) => {
    setError(null);
    setMsg(null);
    setSelectedId(a.id);
    setCausaAprovar(a.causa_raiz ?? '');
    setCienciaDir(!!a.ciencia_diretoria);
    setCienciaCont(!!a.ciencia_contabilidade);
  };

  const closeDetalhe = () => {
    setSelectedId(null);
    setCausaAprovar('');
    setCienciaDir(false);
    setCienciaCont(false);
  };

  const buildContagemEvidencia = (): EstoqueAjusteContagemEvidencia | null => {
    if (!usaQr || !qr.endereco || qr.fila.length === 0) return null;
    const soma = clampDecimalScale(estoqueQrSomaQtde(qr.fila), DECIMAL_SCALE.qty) || '0.0000';
    return {
      modo: 'QR_VOLUME_LOCAL',
      endereco: { id: qr.endereco.id, codigo: qr.endereco.codigo },
      qtde_soma: soma,
      volumes: qr.fila.map((v) => ({
        lote_id: v.lote_id,
        codigo: v.codigo,
        qtde: clampDecimalScale(String(v.qtde).replace(',', '.'), DECIMAL_SCALE.qty) || '0.0000',
        unidade: v.unidade,
        status: estoqueQrStatusVolume(v, qr.endereco),
        endereco_atual: v.endereco?.codigo ?? null,
      })),
    };
  };

  const submit = async (e: FormEvent) => {
    e.preventDefault();
    if (!canWrite || !produto) return;
    setError(null);
    setMsg(null);

    if (usaQr) {
      if (qr.fila.length === 0) {
        setError('Inclua ao menos 1 volume na fila QR.');
        return;
      }
      if (!qr.endereco) {
        setError('Confirme o local (QR END:…) antes de solicitar o ajuste.');
        return;
      }
    } else if (!enderecoId) {
      setError('Informe o local de estoque do ajuste.');
      return;
    }

    if (usaVolumesEntrada) {
      const linhas = volumes
        .map((v, idx) => ({ v, idx }))
        .filter(({ v }) => parseQty(v.qtde) > 0);
      if (linhas.length === 0) {
        setError('Inclua ao menos 1 volume com quantidade (padrão do recebimento).');
        return;
      }
      for (const { v, idx } of linhas) {
        if (!v.endereco_id && !enderecoId) {
          const rotulo =
            (codigosVolumeResolvidos[idx] ?? v.codigo).trim() || 'novo';
          setError(
            `Volume ${rotulo} sem local — informe o local padrão ou o da linha.`,
          );
          return;
        }
      }
    }

    if (usaVolumesBaixa) {
      const linhas = baixas.filter((v) => parseQty(v.qtde) > 0);
      if (linhas.length === 0) {
        setError('Informe a quantidade a baixar em ao menos 1 volume.');
        return;
      }
      for (const v of linhas) {
        if (parseQty(v.qtde) > parseQty(v.qtde_disponivel)) {
          setError(`Volume ${v.codigo}: baixa maior que o disponível.`);
          return;
        }
        if (!v.endereco_id && !enderecoId) {
          setError(`Volume ${v.codigo} sem local — informe o local do ajuste ou use Guardar.`);
          return;
        }
      }
    }

    setSaving(true);
    try {
      const qtde = usaVolumesEntrada
        ? qtyAdd(qtdeSistema, somaVolumes(volumes))
        : usaVolumesBaixa
          ? qtySub(qtdeSistema, somaBaixas(baixas))
          : usaQr
            ? clampDecimalScale(estoqueQrSomaQtde(qr.fila), DECIMAL_SCALE.qty) || '0.0000'
            : qtdeContada;

      const localId = usaQr && qr.endereco ? qr.endereco.id : Number(enderecoId);
      const fornId = fornecedorId === '' ? null : Number(fornecedorId);

      const payload: Record<string, unknown> = {
        produto_id: Number(produto!.id),
        motivo_codigo: motivo,
        motivo_complemento: complemento || null,
        qtde_contada: qtde,
        checklist_confirmado: checklist,
        observacao: observacao || null,
        origem: 'CONTAGEM_AVULSA',
        endereco_id: localId,
        fornecedor_id: fornId,
      };

      if (usaVolumesEntrada) {
        const linhasEnvio = volumes.filter((v) => parseQty(v.qtde) > 0);
        const codigosEnvio = atribuirCodigosVolumeLinhas(
          linhasEnvio,
          codigosOcupados,
          prefixoCodigoVolume,
          skuCodigoVolume,
        );
        const hojeEnvio = hojeLocalYmd();
        payload.lote_payload = linhasEnvio.map((v, idx) => {
          const resolvido = (codigosEnvio[idx] ?? v.codigo).trim();
          const entrada = dataEntradaVolumeResolvida(v, hojeEnvio);
          return {
            // Auto: envia o preview do padrão; API reconfirma com lock.
            // Manual vazio: API gera canônico (fallback seguro).
            codigo: resolvido || undefined,
            qtde: clampDecimalScale(v.qtde.replace(',', '.'), DECIMAL_SCALE.qty),
            largura_mm: v.largura_mm.trim() || undefined,
            comprimento_m: v.comprimento_m.trim() || undefined,
            // Auto: hoje local; vazio → API também usa hoje.
            data_entrada: entrada || undefined,
            data_validade: v.data_validade || undefined,
            endereco_id: v.endereco_id || localId,
            fornecedor_id: v.fornecedor_id || fornId || undefined,
          };
        });
      } else if (usaVolumesBaixa) {
        payload.lote_payload = baixas
          .filter((v) => parseQty(v.qtde) > 0)
          .map((v) => ({
            lote_id: v.lote_id,
            qtde: clampDecimalScale(v.qtde.replace(',', '.'), DECIMAL_SCALE.qty),
            endereco_id: v.endereco_id || localId,
          }));
      } else if (usaQr) {
        const evidencia = buildContagemEvidencia();
        if (evidencia) {
          payload.contagem_evidencia = evidencia;
        }
      }

      await api.post('/estoque/ajustes', payload);
      setProduto(null);
      setQtdeContada('');
      setQtdeSistema('0.0000');
      setComplemento('');
      setObservacao('');
      setVolumes([emptyVolume('', '')]);
      setBaixas([]);
      setCodigosOcupados([]);
      setModoVolume('entrada');
      setChecklist(false);
      setEnderecoId('');
      setFornecedorId('');
      setFornecedorSel(null);
      qr.limparTudo();
      setMsg('Solicitação de ajuste registrada.');
      await load();
    } catch (err) {
      setError(
        err instanceof ApiError
          ? formatApiFieldErrors(err.details, err.message)
          : 'Falha ao solicitar ajuste.',
      );
    } finally {
      setSaving(false);
    }
  };

  const aprovar = async (e: FormEvent) => {
    e.preventDefault();
    if (!selected) return;
    setError(null);
    setMsg(null);
    setEtiquetasMovimentoId(null);
    setSaving(true);
    const pedirEtiquetas = ajuPedeEtiquetasVolume(selected);
    try {
      const res = await api.post<{
        data: {
          ajuste: EstoqueAjuste;
          movimento?: { id: number; codigo: string; tipo: string } | null;
        };
      }>(`/estoque/ajustes/${selected.id}/aprovar`, {
        causa_raiz: causaAprovar || selected.causa_raiz || null,
        ciencia_diretoria: cienciaDir,
        ciencia_contabilidade: cienciaCont,
      });
      const movId = res.data.movimento?.id ?? res.data.ajuste?.movimento_id ?? null;
      setMsg(`${selected.codigo} aprovado.`);
      if (pedirEtiquetas && movId) {
        setEtiquetasMovimentoId(movId);
      }
      closeDetalhe();
      await load();
    } catch (err) {
      setError(
        err instanceof ApiError ? formatApiFieldErrors(err.details, err.message) : 'Falha ao aprovar.',
      );
    } finally {
      setSaving(false);
    }
  };

  const rejeitar = async () => {
    if (!selected) return;
    setError(null);
    setMsg(null);
    setSaving(true);
    try {
      await api.post(`/estoque/ajustes/${selected.id}/rejeitar`, {
        observacao: 'Rejeitado na conferência',
      });
      setMsg(`${selected.codigo} rejeitado.`);
      closeDetalhe();
      await load();
    } catch (err) {
      setError(
        err instanceof ApiError
          ? formatApiFieldErrors(err.details, err.message)
          : 'Falha ao rejeitar.',
      );
    } finally {
      setSaving(false);
    }
  };

  const cancelar = async (id: number) => {
    if (
      !window.confirm(
        'Cancelar esta solicitação de ajuste? O registro permanece no histórico como CANCELADO.',
      )
    ) {
      return;
    }
    setError(null);
    setMsg(null);
    try {
      await api.post(`/estoque/ajustes/${id}/cancelar`);
      if (selectedId === id) closeDetalhe();
      await load();
    } catch (err) {
      setError(
        err instanceof ApiError
          ? formatApiFieldErrors(err.details, err.message)
          : 'Falha ao cancelar.',
      );
    }
  };

  const motivoFiscal = ['A04', 'A06', 'A09'].includes(motivo);
  const solicitanteSouEu = sameUser(user?.id, selected?.solicitado_por?.id);
  const podeAprovarSelecionado =
    !!selected &&
    selected.status === 'PENDENTE' &&
    canAprovar &&
    !solicitanteSouEu &&
    ((selected.alcada ?? 'LIDER') === 'LIDER' || canGestor);

  return (
    <div className="estoque-ajustes-page">
      <PageHeader
        title="Ajustes de estoque"
        description="AJU pendente → outro usuário com alçada aprova → saldo só no MOV. Inventário cíclico em Inventários."
      />

      <EstoqueModuleNav />

      {msg && (
        <div className="alert alert-success" style={{ display: 'grid', gap: '0.65rem' }}>
          <div>{msg}</div>
          {etiquetasMovimentoId != null && (
            <div className="btn-row" style={{ margin: 0 }}>
              <Link
                className="btn btn-primary btn-sm"
                to={`/estoque/lotes/etiquetas?movimento_id=${etiquetasMovimentoId}`}
              >
                Imprimir etiquetas dos volumes
              </Link>
              <Link className="btn btn-secondary btn-sm" to="/estoque/guardar">
                Guardar no local
              </Link>
            </div>
          )}
        </div>
      )}
      {error && <div className="alert alert-error">{error}</div>}

      {canWrite && !selected && (
        <form
          onSubmit={submit}
          className="card estoque-ajustes-form"
          style={{ marginBottom: '0.75rem' }}
        >
          <div className="card-body">
            <div className="form-section">
              <h3>Nova contagem avulsa</h3>
              <p className="muted">
                Divergência pontual. SKU com volume: bobinas como no receber (entrada) ou baixa por
                volume; QR só como evidência.
              </p>

              {podeQr && (
                <div style={{ marginBottom: '0.75rem' }}>
                  <div className="tabs" role="tablist" aria-label="Modo de contagem">
                    <button
                      type="button"
                      role="tab"
                      className={`tab${modoContagem === 'manual' ? ' active' : ''}`}
                      aria-selected={modoContagem === 'manual'}
                      onClick={() => {
                        setModoContagem('manual');
                        qr.limparTudo();
                        setError(null);
                      }}
                    >
                      Por volumes
                    </button>
                    <button
                      type="button"
                      role="tab"
                      className={`tab${modoContagem === 'qr' ? ' active' : ''}`}
                      aria-selected={modoContagem === 'qr'}
                      onClick={() => {
                        setModoContagem('qr');
                        setError(null);
                      }}
                    >
                      Por QR (evidência)
                    </button>
                  </div>
                  <p className="catalogo-tab-hint">
                    Local errado → Guardar. AJU só altera saldo na aprovação.
                  </p>
                </div>
              )}

              <div className="form-grid">
                <ProdutoCombobox
                  className="span-full"
                  label="Produto"
                  value={produto}
                  onChange={(p) => {
                    setProduto(p);
                    setVolumes([emptyVolume(enderecoId, fornecedorId, fornecedorSel)]);
                    if (!p) {
                      setQtdeContada('');
                      setQtdeSistema('0.0000');
                      setBaixas([]);
                      setCodigosOcupados([]);
                    } else {
                      void carregarContextoProduto(p);
                      if (!p.controla_lote) {
                        setModoContagem('manual');
                        qr.limparTudo();
                      } else if (!isSaldoInicial) {
                        setModoContagem('manual');
                      }
                    }
                  }}
                  familias={['MP', 'EMB', 'REV']}
                  required
                  showSummary
                  placeholder="Buscar por código, descrição, NCM ou grupo…"
                  emptyMessage="Nenhum MP/EMB/REV encontrado. Ajuste o termo ou cadastre o SKU."
                />
                <div className="form-group">
                  <label>Motivo</label>
                  <select
                    value={motivo}
                    onChange={(e) => {
                      setMotivo(e.target.value);
                      setVolumes([emptyVolume(enderecoId, fornecedorId, fornecedorSel)]);
                      if (e.target.value === 'A03') {
                        setModoVolume('entrada');
                        qr.limparTudo();
                      }
                    }}
                  >
                    {(meta?.motivos ?? []).map((m) => (
                      <option key={m.codigo} value={m.codigo}>
                        {m.codigo} — {m.nome}
                      </option>
                    ))}
                  </select>
                </div>
                {produtoControlaLote && !usaQr && !isSaldoInicial && (
                  <div className="form-group">
                    <label>Movimento dos volumes</label>
                    <select
                      value={modoVolume}
                      onChange={(e) => setModoVolume(e.target.value as ModoVolume)}
                    >
                      <option value="entrada">Entrada (registrar bobinas)</option>
                      <option value="baixa">Baixa (debitar volumes existentes)</option>
                    </select>
                  </div>
                )}
                {!usaQr && (
                  <div className="form-group">
                    <div className="form-group__label-row">
                      <label htmlFor="aju_local">Local padrão</label>
                      <FormHelp label="Sobre o local padrão">
                        <p>Aplica-se aos volumes abaixo; cada linha pode ter local próprio.</p>
                      </FormHelp>
                    </div>
                    <select
                      id="aju_local"
                      required
                      value={enderecoId === '' ? '' : String(enderecoId)}
                      onChange={(e) => {
                        const next: number | '' = e.target.value
                          ? Number(e.target.value)
                          : '';
                        setVolumes((prev) =>
                          prev.map((v) =>
                            v.endereco_id === '' || v.endereco_id === enderecoId
                              ? { ...v, endereco_id: next }
                              : v,
                          ),
                        );
                        setEnderecoId(next);
                      }}
                    >
                      <option value="">Selecione o local…</option>
                      {enderecos.map((e) => (
                        <option key={e.id} value={e.id}>
                          {e.codigo}
                          {e.nome?.trim() ? ` — ${e.nome.trim()}` : ''}
                        </option>
                      ))}
                    </select>
                    {enderecos.length === 0 && (
                      <p className="muted" style={{ margin: '0.35rem 0 0', fontSize: '0.85rem' }}>
                        Nenhum local ativo.{' '}
                        <Link to="/estoque/mapa">Cadastre locais no mapa</Link> ou{' '}
                        <Link to="/estoque/guardar">Guardar</Link>.
                      </p>
                    )}
                  </div>
                )}
                {!usaQr && (usaVolumesEntrada || !produtoControlaLote) && (
                  <ParceiroCombobox
                    className="aju-form-fornecedor"
                    label="Fornecedor (opcional)"
                    papel="fornecedor"
                    value={fornecedorSel}
                    disabled={!canWrite || saving}
                    showSummary={false}
                    placeholder="Buscar fornecedor…"
                    emptyMessage="Nenhum fornecedor. Cadastre em Parceiros com classificação Fornecedor."
                    help="Atribuição operacional (sem NF). Na entrada por OC o fornecedor já vem documentado. Limpe para deixar sem fornecedor."
                    onChange={(p) => {
                      const next: number | '' = p ? p.id : '';
                      setVolumes((prev) =>
                        prev.map((v) =>
                          v.fornecedor_id === '' || v.fornecedor_id === fornecedorId
                            ? { ...v, fornecedor_id: next, fornecedor: p }
                            : v,
                        ),
                      );
                      setFornecedorId(next);
                      setFornecedorSel(p);
                    }}
                  />
                )}
                <div className="form-group">
                  <div className="form-group__label-row">
                    <label>
                      Saldo contado
                      {nomeSaldo ? ` (${nomeSaldo})` : ''}
                    </label>
                    <AjudaSaldoContado
                      nomeSaldo={nomeSaldo}
                      qtdeContada={qtdeContada}
                      qtdeSistema={qtdeSistema}
                      deltaEntrada={usaVolumesEntrada ? somaVolumes(volumes) : null}
                      deltaBaixa={usaVolumesBaixa ? somaBaixas(baixas) : null}
                      modo={
                        usaVolumesEntrada
                          ? 'entrada'
                          : usaVolumesBaixa
                            ? 'baixa'
                            : usaQr
                              ? 'qr'
                              : 'manual'
                      }
                      eco={ecoProduto}
                    />
                  </div>
                  <input
                    required
                    inputMode="decimal"
                    value={qtdeContada}
                    onChange={(e) => setQtdeContada(e.target.value)}
                    placeholder="0.0000"
                    readOnly={usaVolumesEntrada || usaVolumesBaixa || usaQr}
                    title={
                      usaVolumesEntrada
                        ? 'sistema + soma dos volumes de entrada'
                        : usaVolumesBaixa
                          ? 'sistema − soma das baixas'
                          : usaQr
                            ? 'Preenchida pela soma dos volumes da fila QR'
                            : undefined
                    }
                  />
                  {produto && (
                    <p className="muted" style={{ margin: '0.35rem 0 0', fontSize: '0.85rem' }}>
                      Saldo sistema: {formatQty(qtdeSistema)}{' '}
                      {nomeSaldo || selectedProduto?.unidade_interna || ''}
                      {usaVolumesEntrada && (
                        <>
                          {' · Δ +'}
                          {formatQty(somaVolumes(volumes))}
                        </>
                      )}
                      {usaVolumesBaixa && (
                        <>
                          {' · Δ −'}
                          {formatQty(somaBaixas(baixas))}
                        </>
                      )}
                    </p>
                  )}
                </div>

                {usaQr && (
                  <div className="form-group span-full">
                    <EstoqueQrFilaPanel
                      qr={qr}
                      idPrefix="aju_qr"
                      embedded
                      avisarLocalErrado
                      hint="Leitor USB / paste + Enter. Monte a fila no local e solicite o AJU abaixo — a leitura não grava saldo."
                    />
                    {qr.fila.length > 0 && (
                      <p className="muted" style={{ margin: '0.5rem 0 0' }}>
                        Soma da fila: {formatQty(estoqueQrSomaQtde(qr.fila))}{' '}
                        {nomeSaldo || selectedProduto?.unidade_interna || qr.fila[0]?.unidade || ''}
                        <EcoComercial qtde={estoqueQrSomaQtde(qr.fila)} {...ecoProduto} />
                        {qr.endereco ? ` · local ${qr.endereco.codigo}` : ' · confirme o local'}
                      </p>
                    )}
                  </div>
                )}

                {usaVolumesEntrada && (
                  <div className="form-group span-full">
                    <div className="oc-volumes-panel oc-volumes-panel--compact">
                      <div className="oc-volumes-panel__bar">
                        <strong>
                          {isSaldoInicial ? 'Volumes de abertura' : 'Volumes a registrar'}
                        </strong>
                        <FormHelp label="Como registrar volumes">
                          <p>
                            {saldoArea
                              ? 'Uma bobina por linha. Informe a largura e o comprimento. A quantidade do saldo é a área em m² — 210 mm × 1.000 m = 210 m².'
                              : saldoLinear
                                ? 'Uma bobina por linha. O saldo é metro linear: a quantidade é o comprimento do rolo. A largura não entra na conta.'
                                : 'Uma bobina por linha. A quantidade é na unidade de estoque do produto.'}
                          </p>
                          <p>
                            Código / nLote: Automático no padrão {prefixoCodigoVolume}-
                            {skuCodigoVolume}-n (seguro do sistema); Manual só se já houver etiqueta
                            ou nLote.
                          </p>
                          <p>Entrada: Automático = hoje; Manual se a data real for outra.</p>
                          <p>Duplicar copia a bobina e avança a sequência.</p>
                        </FormHelp>
                      </div>
                      {baixas.length > 0 && (
                        <div className="oc-volumes-scroll" style={{ marginTop: '0.45rem' }}>
                          <p className="muted" style={{ margin: '0 0 0.35rem' }}>
                            Volumes já lançados. Duplicar acrescenta uma bobina nova; a origem não é debitada.
                          </p>
                          <table className="oc-volumes-table">
                            <thead>
                              <tr>
                                <th className="col-lote">Código / nLote</th>
                                {(mostraLxC || saldoLinear) && <th className="col-dim">L × C</th>}
                                <th className="col-num">Qtde</th>
                                <th className="col-acoes" />
                              </tr>
                            </thead>
                            <tbody>
                              {baixas.map((b) => (
                                <tr key={b.lote_id}>
                                  <td className="col-lote">{b.codigo}</td>
                                  {(mostraLxC || saldoLinear) && (
                                    <td className="col-dim muted">
                                      {b.largura_mm || b.comprimento_m
                                        ? `${b.largura_mm ?? '—'} mm × ${b.comprimento_m ?? '—'} m`
                                        : '—'}
                                    </td>
                                  )}
                                  <td className="col-num">
                                    {formatQty(b.qtde_disponivel)}
                                    {nomeSaldo ? ` ${nomeSaldo}` : ''}
                                  </td>
                                  <td className="col-acoes">
                                    <button
                                      type="button"
                                      className="btn-icon"
                                      onClick={() => duplicarLancado(b)}
                                      title="Copia esta bobina e gera o próximo Código / nLote"
                                      aria-label={`Duplicar volume ${b.codigo}`}
                                    >
                                      <IconDuplicate />
                                    </button>
                                  </td>
                                </tr>
                              ))}
                            </tbody>
                          </table>
                        </div>
                      )}
                      <div className="oc-volumes-scroll">
                        <table className="oc-volumes-table aju-volumes-entrada">
                          <thead>
                            <tr>
                              <th className="col-idx">#</th>
                              <th className="col-lote" title="Código / nLote">
                                Cód. nLote
                              </th>
                              {mostraLxC && (
                                <th className="col-dim" title="Largura (mm)">
                                  Larg. mm
                                </th>
                              )}
                              {(mostraLxC || saldoLinear) && (
                                <th
                                  className={saldoLinear ? 'col-num' : 'col-dim'}
                                  title="Comprimento (m)"
                                >
                                  Comp. m
                                </th>
                              )}
                              {!saldoLinear && (
                                <th className="col-num">
                                  {saldoArea
                                    ? 'Área (m²)'
                                    : nomeSaldo
                                      ? `Qtde (${nomeSaldo})`
                                      : 'Qtde do volume'}
                                </th>
                              )}
                              <th className="col-date" title="Data de entrada do volume">
                                <span className="aju-vol-th-entrada">
                                  <span
                                    className="aju-vol-campo__modo aju-vol-th-entrada__sizer"
                                    aria-hidden="true"
                                  >
                                    <span>Auto</span>
                                    <span>Man</span>
                                  </span>
                                  <span>Entrada</span>
                                </span>
                              </th>
                              {selectedProduto?.controla_validade && (
                                <th className="col-date">Validade</th>
                              )}
                              <th className="col-local">Local</th>
                              <th className="col-forn">Fornecedor</th>
                              <th className="col-acoes" />
                            </tr>
                          </thead>
                          <tbody>
                            {volumes.map((v, idx) => (
                              <tr key={idx}>
                                <td className="col-idx">{idx + 1}</td>
                                <td className="col-lote">
                                  <div className="aju-vol-campo aju-vol-campo--row">
                                    <div
                                      className="aju-vol-campo__modo"
                                      role="group"
                                      aria-label={`Modo do Código / nLote do volume ${idx + 1}`}
                                    >
                                      <button
                                        type="button"
                                        className={
                                          v.codigo_modo === 'auto' ? 'active' : undefined
                                        }
                                        aria-pressed={v.codigo_modo === 'auto'}
                                        title="Automático — padrão AJU|VIR-SKU-n"
                                        onClick={() => setCodigoModoVolume(idx, 'auto')}
                                      >
                                        Auto
                                      </button>
                                      <button
                                        type="button"
                                        className={
                                          v.codigo_modo === 'manual' ? 'active' : undefined
                                        }
                                        aria-pressed={v.codigo_modo === 'manual'}
                                        title="Manual — nLote ou etiqueta"
                                        onClick={() => setCodigoModoVolume(idx, 'manual')}
                                      >
                                        Man
                                      </button>
                                    </div>
                                    {v.codigo_modo === 'auto' ? (
                                      <input
                                        readOnly
                                        value={codigosVolumeResolvidos[idx] ?? ''}
                                        title="Padrão seguro do sistema — a API confirma na gravação"
                                        aria-label={`Código automático do volume ${idx + 1}`}
                                      />
                                    ) : (
                                      <input
                                        value={v.codigo}
                                        onChange={(e) =>
                                          patchVolume(idx, { codigo: e.target.value })
                                        }
                                        placeholder="nLote ou etiqueta"
                                        aria-label={`Código manual do volume ${idx + 1}`}
                                      />
                                    )}
                                  </div>
                                </td>
                                {mostraLxC && (
                                  <td className="col-dim">
                                    <input
                                      inputMode="decimal"
                                      value={v.largura_mm}
                                      onChange={(e) =>
                                        patchVolume(idx, { largura_mm: e.target.value })
                                      }
                                      placeholder="210"
                                      aria-label={`Largura do volume ${idx + 1} em mm`}
                                    />
                                  </td>
                                )}
                                {(mostraLxC || saldoLinear) && (
                                  <td className={saldoLinear ? 'col-num' : 'col-dim'}>
                                    <div className="aju-vol-qtde">
                                      <input
                                        required={saldoLinear}
                                        inputMode="decimal"
                                        value={v.comprimento_m}
                                        onChange={(e) =>
                                          patchVolume(idx, { comprimento_m: e.target.value })
                                        }
                                        placeholder="1000"
                                        title={
                                          saldoLinear
                                            ? 'Comprimento do rolo — quantidade do saldo em metro linear'
                                            : undefined
                                        }
                                        aria-label={
                                          saldoLinear
                                            ? `Comprimento (metro linear) do volume ${idx + 1}`
                                            : `Comprimento do volume ${idx + 1} em m`
                                        }
                                      />
                                      {saldoLinear && (
                                        <EcoComercial asHelp qtde={v.qtde} {...ecoProduto} />
                                      )}
                                    </div>
                                  </td>
                                )}
                                {!saldoLinear && (
                                  <td className="col-num">
                                    <div className="aju-vol-qtde">
                                      <input
                                        required
                                        inputMode="decimal"
                                        readOnly={qtdeDerivada}
                                        value={v.qtde}
                                        onChange={(e) =>
                                          patchVolume(idx, { qtde: e.target.value })
                                        }
                                        placeholder={qtdeDerivada ? 'calculado' : '0.0000'}
                                        title={
                                          saldoArea
                                            ? 'Área em m², calculada pela largura e pelo comprimento'
                                            : 'Quantidade na unidade de estoque do produto'
                                        }
                                        aria-label={
                                          saldoArea
                                            ? `Área em m² do volume ${idx + 1}`
                                            : `Quantidade do volume ${idx + 1}`
                                        }
                                      />
                                      <EcoComercial asHelp qtde={v.qtde} {...ecoProduto} />
                                    </div>
                                  </td>
                                )}
                                <td className="col-date">
                                  <div className="aju-vol-campo aju-vol-campo--row">
                                    <div
                                      className="aju-vol-campo__modo"
                                      role="group"
                                      aria-label={`Modo da data de entrada do volume ${idx + 1}`}
                                    >
                                      <button
                                        type="button"
                                        className={
                                          v.entrada_modo === 'auto' ? 'active' : undefined
                                        }
                                        aria-pressed={v.entrada_modo === 'auto'}
                                        title="Automático — data de hoje"
                                        onClick={() => setEntradaModoVolume(idx, 'auto')}
                                      >
                                        Auto
                                      </button>
                                      <button
                                        type="button"
                                        className={
                                          v.entrada_modo === 'manual' ? 'active' : undefined
                                        }
                                        aria-pressed={v.entrada_modo === 'manual'}
                                        title="Manual — informar outra data"
                                        onClick={() => setEntradaModoVolume(idx, 'manual')}
                                      >
                                        Man
                                      </button>
                                    </div>
                                    {v.entrada_modo === 'auto' ? (
                                      <input
                                        type="date"
                                        readOnly
                                        value={hojeEntrada}
                                        title="Data de hoje — a API confirma na gravação se vier vazia"
                                        aria-label={`Entrada automática do volume ${idx + 1}`}
                                      />
                                    ) : (
                                      <input
                                        type="date"
                                        value={v.data_entrada}
                                        onChange={(e) =>
                                          patchVolume(idx, { data_entrada: e.target.value })
                                        }
                                        aria-label={`Entrada manual do volume ${idx + 1}`}
                                      />
                                    )}
                                  </div>
                                </td>
                                {selectedProduto?.controla_validade && (
                                  <td className="col-date">
                                    <input
                                      type="date"
                                      value={v.data_validade}
                                      onChange={(e) =>
                                        patchVolume(idx, { data_validade: e.target.value })
                                      }
                                    />
                                  </td>
                                )}
                                <td className="col-local">
                                  <select
                                    required
                                    value={v.endereco_id === '' ? '' : String(v.endereco_id)}
                                    onChange={(e) =>
                                      patchVolume(idx, {
                                        endereco_id: e.target.value
                                          ? Number(e.target.value)
                                          : '',
                                      })
                                    }
                                    title={
                                      v.endereco_id === ''
                                        ? 'Local do volume'
                                        : rotuloEndereco(v.endereco_id, enderecos)
                                    }
                                    aria-label={`Local do volume ${idx + 1}`}
                                  >
                                    <option value="">Local…</option>
                                    {enderecos.map((e) => (
                                      <option
                                        key={e.id}
                                        value={e.id}
                                        title={rotuloEndereco(e.id, enderecos)}
                                      >
                                        {e.codigo}
                                      </option>
                                    ))}
                                  </select>
                                </td>
                                <td className="col-forn">
                                  <ParceiroCombobox
                                    className="aju-vol-fornecedor"
                                    label={`Fornecedor volume ${idx + 1}`}
                                    papel="fornecedor"
                                    value={v.fornecedor}
                                    disabled={!canWrite || saving}
                                    showSummary={false}
                                    placeholder="Fornecedor…"
                                    emptyMessage="Nenhum fornecedor encontrado."
                                    onChange={(p) =>
                                      patchVolume(idx, {
                                        fornecedor_id: p ? p.id : '',
                                        fornecedor: p,
                                      })
                                    }
                                  />
                                </td>
                                <td className="col-acoes">
                                  <button
                                    type="button"
                                    className="btn-icon"
                                    onClick={() => duplicarVolume(idx)}
                                    title="Copia esta bobina e gera o próximo Código / nLote"
                                    aria-label={`Duplicar volume ${idx + 1}`}
                                  >
                                    <IconDuplicate />
                                  </button>
                                  {volumes.length > 1 && (
                                    <button
                                      type="button"
                                      className="btn-icon"
                                      onClick={() =>
                                        setVolumes((prev) => prev.filter((_, i) => i !== idx))
                                      }
                                      title="Remover esta bobina"
                                      aria-label={`Remover volume ${idx + 1}`}
                                    >
                                      <IconTrash />
                                    </button>
                                  )}
                                </td>
                              </tr>
                            ))}
                          </tbody>
                        </table>
                      </div>
                      <div className="form-actions" style={{ marginTop: '0.45rem' }}>
                        <button
                          type="button"
                          className="btn btn-secondary btn-sm"
                          onClick={() =>
                            setVolumes((prev) => [
                              ...prev,
                              emptyVolume(enderecoId, fornecedorId, fornecedorSel),
                            ])
                          }
                        >
                          + Volume
                        </button>
                        <span className="muted" style={{ marginLeft: '0.75rem' }}>
                          Soma do saldo: {formatQty(somaVolumes(volumes))}
                          {nomeSaldo ? ` ${nomeSaldo}` : ''}
                          <EcoComercial qtde={somaVolumes(volumes)} {...ecoProduto} />
                        </span>
                      </div>
                    </div>
                  </div>
                )}

                {usaVolumesBaixa && (
                  <div className="form-group span-full">
                    <div className="oc-volumes-panel oc-volumes-panel--compact">
                      <div className="oc-volumes-panel__bar">
                        <strong>Volumes a baixar</strong>
                        <span className="muted">
                          Informe quanto debitar em cada bobina
                        {nomeSaldo ? `, em ${nomeSaldo}` : ''}
                        </span>
                      </div>
                      {baixas.length === 0 ? (
                        <p className="muted" style={{ margin: '0.75rem 0 0' }}>
                          Nenhum volume com saldo neste SKU. Use entrada de volumes ou receba a NF.
                        </p>
                      ) : (
                        <div className="oc-volumes-scroll">
                          <table className="oc-volumes-table">
                            <thead>
                              <tr>
                                <th className="col-lote">Volume</th>
                                {mostraLxC && <th className="col-dim">Dimensão</th>}
                                <th className="col-local">Local</th>
                                <th className="col-num">
                                  Disponível{nomeSaldo ? ` (${nomeSaldo})` : ''}
                                </th>
                                <th className="col-num">
                                  Baixar{nomeSaldo ? ` (${nomeSaldo})` : ''}
                                </th>
                              </tr>
                            </thead>
                            <tbody>
                              {baixas.map((b) => (
                                <tr key={b.lote_id}>
                                  <td className="col-lote">{b.codigo}</td>
                                  {mostraLxC && (
                                    <td className="col-dim">
                                      {b.largura_mm || b.comprimento_m
                                        ? `${b.largura_mm ?? '—'} × ${b.comprimento_m ?? '—'}`
                                        : '—'}
                                    </td>
                                  )}
                                  <td className="col-local muted">
                                    {rotuloEndereco(b.endereco_id, enderecos)}
                                  </td>
                                  <td className="col-num">
                                    {formatQty(b.qtde_disponivel)}
                                    <EcoComercial block qtde={b.qtde_disponivel} {...ecoProduto} />
                                  </td>
                                  <td className="col-num">
                                    <input
                                      inputMode="decimal"
                                      value={b.qtde}
                                      onChange={(e) => patchBaixa(b.lote_id, e.target.value)}
                                      placeholder="0.0000"
                                    />
                                    <EcoComercial block qtde={b.qtde} {...ecoProduto} />
                                  </td>
                                </tr>
                              ))}
                            </tbody>
                          </table>
                        </div>
                      )}
                      <p className="muted" style={{ margin: '0.45rem 0 0' }}>
                        Soma das baixas: {formatQty(somaBaixas(baixas))}
                        {nomeSaldo ? ` ${nomeSaldo}` : ''}
                        <EcoComercial qtde={somaBaixas(baixas)} {...ecoProduto} />
                      </p>
                    </div>
                  </div>
                )}

                <div className="form-group">
                  <label>Complemento / evidência</label>
                  <input
                    value={complemento}
                    onChange={(e) => setComplemento(e.target.value)}
                  />
                </div>
                <div className="form-group span-2">
                  <label>Observação</label>
                  <input
                    value={observacao}
                    onChange={(e) => setObservacao(e.target.value)}
                  />
                </div>
                <div className="form-group span-full">
                  <label className="checkbox-item" style={{ maxWidth: '40rem' }}>
                    <input
                      type="checkbox"
                      checked={checklist}
                      onChange={(e) => setChecklist(e.target.checked)}
                      required
                    />
                    <span>
                      Confirmei o checklist (NF pendente, OP, sobra, endereço, unidade) — ajuste é
                      último recurso.
                    </span>
                  </label>
                </div>
              </div>
              {motivoFiscal && (
                <div className="alert alert-warning" style={{ marginTop: '1rem' }}>
                  Pode exigir NF-e de baixa (CFOP 5.927) — validar com a contabilidade. O ERP não
                  emite a nota pelo ajuste.
                </div>
              )}
              <div className="form-actions">
                <button type="submit" className="btn btn-primary" disabled={saving || !checklist}>
                  {saving ? 'Salvando…' : 'Solicitar AJU'}
                </button>
              </div>
            </div>
          </div>
        </form>
      )}

      {selected && selected.status === 'PENDENTE' && canAprovar && (
        <form
          id="aju-conferir"
          onSubmit={(e) => void aprovar(e)}
          style={{ marginBottom: '0.75rem' }}
        >
          <div className="card">
            <div className="card-body">
              <div className="form-section">
                <h3>Conferir {selected.codigo}</h3>
                <div className="detail-meta" style={{ marginBottom: '0.75rem' }}>
                  <div>
                    <span>Produto</span>
                    <strong>{selected.produto?.codigo}</strong>
                  </div>
                  <div>
                    <span>Sistema</span>
                    <QtyAjuste qtde={selected.qtde_sistema} ajuste={selected} />
                  </div>
                  <div>
                    <span>Contado</span>
                    <QtyAjuste qtde={selected.qtde_contada} ajuste={selected} />
                  </div>
                  <div>
                    <span>Diferença</span>
                    <QtyAjuste qtde={selected.qtde_diferenca} ajuste={selected} />
                  </div>
                  <div>
                    <span>Valor (R$)</span>
                    <strong>
                      {selected.valor_ajuste != null
                        ? formatCurrency(selected.valor_ajuste)
                        : '—'}
                    </strong>
                  </div>
                  <div>
                    <span>Alçada</span>
                    <strong>{ajuAlcadaLabel(selected.alcada)}</strong>
                  </div>
                  <div>
                    <span>Origem</span>
                    <strong>{ajuOrigemLabel(selected.origem)}</strong>
                  </div>
                  <div>
                    <span>Local</span>
                    <strong>
                      {selected.endereco?.codigo ??
                        selected.contagem_evidencia?.endereco?.codigo ??
                        '—'}
                    </strong>
                  </div>
                  <div>
                    <span>Solicitado por</span>
                    <strong>{selected.solicitado_por?.name ?? '—'}</strong>
                  </div>
                </div>
                <p className="muted" style={{ marginTop: 0, marginBottom: '0.75rem' }}>
                  {selected.produto?.descricao_fiscal}
                  {selected.motivo_codigo
                    ? ` · ${selected.motivo_codigo} ${selected.motivo_nome ?? ''}`
                    : ''}
                </p>

                <AjusteVolumesPainel a={selected} enderecos={enderecos} />

                {solicitanteSouEu && (
                  <div className="alert alert-warning" style={{ marginBottom: '0.75rem' }}>
                    Quem solicitou o ajuste não pode aprová-lo (segregação de funções). Entre com
                    outro usuário que tenha alçada de estoque.
                  </div>
                )}

                {(selected.divergencia_relevante || selected.alcada === 'DIRECAO') && (
                  <div className="form-grid" style={{ marginBottom: '0.75rem' }}>
                    <div className="form-group span-2">
                      <label>Causa raiz</label>
                      <input
                        value={causaAprovar}
                        onChange={(e) => setCausaAprovar(e.target.value)}
                        placeholder="Obrigatória em divergência relevante / alçada direção"
                        required={
                          !!selected.divergencia_relevante || selected.alcada === 'DIRECAO'
                        }
                      />
                    </div>
                  </div>
                )}

                {selected.alcada === 'DIRECAO' && canGestor && (
                  <div className="form-grid" style={{ marginBottom: '0.75rem' }}>
                    <div className="form-group">
                      <label className="checkbox-item">
                        <input
                          type="checkbox"
                          checked={cienciaDir}
                          onChange={(e) => setCienciaDir(e.target.checked)}
                          required
                        />
                        <span>Ciência diretoria</span>
                      </label>
                    </div>
                    <div className="form-group">
                      <label className="checkbox-item">
                        <input
                          type="checkbox"
                          checked={cienciaCont}
                          onChange={(e) => setCienciaCont(e.target.checked)}
                          required
                        />
                        <span>Ciência contabilidade</span>
                      </label>
                    </div>
                  </div>
                )}

                {(selected.alcada ?? 'LIDER') !== 'LIDER' && !canGestor && (
                  <div className="alert alert-warning" style={{ marginBottom: '0.75rem' }}>
                    Esta solicitação exige alçada de gestor.
                  </div>
                )}

                <div className="form-actions">
                  {podeAprovarSelecionado && (
                    <button type="submit" className="btn btn-primary" disabled={saving}>
                      {saving ? 'Aprovando…' : 'Aprovar e lançar movimento'}
                    </button>
                  )}
                  {podeAprovarSelecionado && (
                    <button
                      type="button"
                      className="btn btn-secondary"
                      disabled={saving}
                      onClick={() => void rejeitar()}
                    >
                      Rejeitar
                    </button>
                  )}
                  <button type="button" className="btn btn-secondary" onClick={closeDetalhe}>
                    Fechar
                  </button>
                </div>
              </div>
            </div>
          </div>
        </form>
      )}

      {selected && (selected.status !== 'PENDENTE' || !canAprovar) && (
        <div className="card" style={{ marginBottom: '0.75rem' }}>
          <div className="card-body">
            <div className="form-section">
              <h3>
                {selected.codigo}
                {selected.status === 'PENDENTE'
                  ? ' · pendente'
                  : ` · ${ajStatusLabel(selected.status)}`}
              </h3>
              <div className="detail-meta" style={{ marginBottom: '0.75rem' }}>
                <div>
                  <span>Produto</span>
                  <strong>{selected.produto?.codigo}</strong>
                </div>
                <div>
                  <span>Sistema</span>
                  <QtyAjuste qtde={selected.qtde_sistema} ajuste={selected} />
                </div>
                <div>
                  <span>Contado</span>
                  <QtyAjuste qtde={selected.qtde_contada} ajuste={selected} />
                </div>
                <div>
                  <span>Diferença</span>
                  <QtyAjuste qtde={selected.qtde_diferenca} ajuste={selected} />
                </div>
                <div>
                  <span>Valor (R$)</span>
                  <strong>
                    {selected.valor_ajuste != null
                      ? formatCurrency(selected.valor_ajuste)
                      : '—'}
                  </strong>
                </div>
                <div>
                  <span>Alçada</span>
                  <strong>{ajuAlcadaLabel(selected.alcada)}</strong>
                </div>
                <div>
                  <span>Origem</span>
                  <strong>{ajuOrigemLabel(selected.origem)}</strong>
                </div>
                <div>
                  <span>Solicitado por</span>
                  <strong>{selected.solicitado_por?.name ?? '—'}</strong>
                </div>
                {selected.aprovado_por && (
                  <div>
                    <span>Conferido por</span>
                    <strong>{selected.aprovado_por.name}</strong>
                  </div>
                )}
                {selected.movimento && (
                  <div>
                    <span>Movimento</span>
                    <strong>{selected.movimento.codigo}</strong>
                  </div>
                )}
              </div>
              <p className="muted" style={{ marginTop: 0, marginBottom: '0.75rem' }}>
                {selected.produto?.descricao_fiscal}
                {selected.motivo_codigo
                  ? ` · ${selected.motivo_codigo} ${selected.motivo_nome ?? ''}`
                  : ''}
              </p>

              <AjusteVolumesPainel a={selected} enderecos={enderecos} />

              <div className="form-actions">
                <button type="button" className="btn btn-secondary" onClick={closeDetalhe}>
                  Fechar
                </button>
              </div>
            </div>
          </div>
        </div>
      )}

      <div className="card" style={{ marginBottom: '0.75rem' }}>
        <div className="card-body">
          <div className="estoque-ajustes-toolbar">
            <div className="form-group">
              <label>Situação</label>
              <select value={statusDraft} onChange={(e) => setStatusDraft(e.target.value)}>
                <option value="PENDENTE">Pendentes (fila)</option>
                <option value="">Todas</option>
                <option value="APROVADO">Aprovados</option>
                <option value="REJEITADO">Rejeitados</option>
                <option value="CANCELADO">Cancelados</option>
              </select>
            </div>
            <div className="form-group">
              <label>De</label>
              <input type="date" value={deDraft} onChange={(e) => setDeDraft(e.target.value)} />
            </div>
            <div className="form-group">
              <label>Até</label>
              <input type="date" value={ateDraft} onChange={(e) => setAteDraft(e.target.value)} />
            </div>
            <div className="form-group">
              <button
                type="button"
                className="btn btn-secondary"
                onClick={() =>
                  patch({
                    status:
                      statusDraft === 'PENDENTE' ? null : statusDraft === '' ? 'tudo' : statusDraft,
                    ...periodPatch({ de: deDraft, ate: ateDraft }),
                  })
                }
              >
                Filtrar
              </button>
            </div>
          </div>

          <div className="table-wrap table-wrap--freeze" style={{ margin: 0 }}>
            {loading ? (
              <div className="loading">Carregando…</div>
            ) : sorted.length === 0 ? (
              <div className="empty-state">
                {statusFiltro === 'PENDENTE'
                  ? 'Nenhum ajuste pendente de aprovação.'
                  : 'Nenhum ajuste neste filtro.'}
              </div>
            ) : (
              <table className="data-table estoque-ajustes-table">
                <thead>
                  <tr>
                    <SortableTh column="aju" sorts={sorts} sortKey={sortKey} sortDir={sortDir} onSort={requestSort}>
                      AJU
                    </SortableTh>
                    <SortableTh column="sku" sorts={sorts} sortKey={sortKey} sortDir={sortDir} onSort={requestSort}>
                      SKU
                    </SortableTh>
                    <SortableTh
                      column="sist"
                      sorts={sorts}
                      sortKey={sortKey}
                      sortDir={sortDir}
                      onSort={requestSort}
                      className="num"
                    >
                      Sist.
                    </SortableTh>
                    <SortableTh
                      column="cont"
                      sorts={sorts}
                      sortKey={sortKey}
                      sortDir={sortDir}
                      onSort={requestSort}
                      className="num"
                    >
                      Cont.
                    </SortableTh>
                    <SortableTh
                      column="delta"
                      sorts={sorts}
                      sortKey={sortKey}
                      sortDir={sortDir}
                      onSort={requestSort}
                      className="num"
                    >
                      Δ
                    </SortableTh>
                    <SortableTh
                      column="valor"
                      sorts={sorts}
                      sortKey={sortKey}
                      sortDir={sortDir}
                      onSort={requestSort}
                      className="num"
                    >
                      R$
                    </SortableTh>
                    <SortableTh
                      column="motivo"
                      sorts={sorts}
                      sortKey={sortKey}
                      sortDir={sortDir}
                      onSort={requestSort}
                    >
                      Motivo
                    </SortableTh>
                    <SortableTh
                      column="alcada"
                      sorts={sorts}
                      sortKey={sortKey}
                      sortDir={sortDir}
                      onSort={requestSort}
                    >
                      Alçada
                    </SortableTh>
                    <SortableTh
                      column="status"
                      sorts={sorts}
                      sortKey={sortKey}
                      sortDir={sortDir}
                      onSort={requestSort}
                    >
                      Status
                    </SortableTh>
                    <th className="acoes" />
                  </tr>
                </thead>
                <tbody>
                  {sorted.map((a) => {
                    const resumoVolumes = ajuResumoVolumesLinha(a);
                    const aguardandoAlcada =
                      a.status === 'PENDENTE' &&
                      !canAprovar &&
                      (sameUser(user?.id, a.solicitado_por?.id)
                        ? 'Você solicitou — outro usuário com alçada aprova'
                        : 'Aguardando quem tem alçada de estoque');
                    const statusTitle = [
                      a.solicitado_por?.name,
                      formatDateTime(a.created_at),
                      a.movimento?.codigo,
                    ]
                      .filter(Boolean)
                      .join(' · ');

                    return (
                      <tr
                        key={a.id}
                        className={selectedId === a.id ? 'is-selected' : undefined}
                      >
                        <td>
                          {a.codigo}
                          <div className="muted">{ajuOrigemLabel(a.origem)}</div>
                        </td>
                        <td className="estoque-ajustes-sku">
                          <strong>{a.produto?.codigo}</strong>
                          {a.produto?.descricao_fiscal ? (
                            <div
                              className="muted estoque-ajustes-sku-desc"
                              title={a.produto.descricao_fiscal}
                            >
                              {a.produto.descricao_fiscal}
                            </div>
                          ) : null}
                        </td>
                        <td className="num">
                          {formatQty(a.qtde_sistema)}
                          <span className="muted"> {a.unidade}</span>
                        </td>
                        <td className="num">{formatQty(a.qtde_contada)}</td>
                        <td className="num">
                          {formatQty(a.qtde_diferenca)}
                          {resumoVolumes && <div className="muted">{resumoVolumes}</div>}
                        </td>
                        <td className="num">
                          {a.valor_ajuste != null ? formatCurrency(a.valor_ajuste) : '—'}
                        </td>
                        <td title={a.motivo_nome ?? undefined}>
                          {a.motivo_codigo ?? '—'}
                          {a.aviso_fiscal ? (
                            <div className="muted" title={a.aviso_fiscal}>
                              Fiscal
                            </div>
                          ) : null}
                        </td>
                        <td>
                          {ajuAlcadaLabel(a.alcada)}
                          {a.divergencia_relevante ? (
                            <div className="muted">Relevante</div>
                          ) : null}
                        </td>
                        <td title={statusTitle || undefined}>
                          <StatusPill status={ajStatusLabel(a.status)} />
                          <div className="muted">{formatDate(a.created_at)}</div>
                        </td>
                        <td className="acoes">
                          <div className="table-actions">
                            {a.status === 'APROVADO' &&
                              a.movimento_id != null &&
                              ajuPedeEtiquetasVolume(a) && (
                                <Link
                                  className="btn-icon"
                                  to={`/estoque/lotes/etiquetas?movimento_id=${a.movimento_id}`}
                                  title="Etiquetas dos volumes"
                                  aria-label={`Etiquetas de ${a.codigo}`}
                                >
                                  <IconTag />
                                </Link>
                              )}
                            {a.status === 'PENDENTE' &&
                              canWrite &&
                              (sameUser(user?.id, a.solicitado_por?.id) || canAprovar) && (
                                <button
                                  type="button"
                                  className="btn-icon"
                                  title="Cancelar solicitação"
                                  aria-label={`Cancelar ${a.codigo}`}
                                  onClick={() => void cancelar(a.id)}
                                >
                                  <IconBan />
                                </button>
                              )}
                            {a.status === 'PENDENTE' && canAprovar && (
                              <button
                                type="button"
                                className="btn-icon"
                                title="Conferir e aprovar"
                                aria-label={`Conferir ${a.codigo}`}
                                onClick={() => openDetalhe(a)}
                              >
                                <IconCheck />
                              </button>
                            )}
                            {(a.status !== 'PENDENTE' || !canAprovar) && (
                              <button
                                type="button"
                                className="btn-icon"
                                title="Ver detalhe"
                                aria-label={`Ver ${a.codigo}`}
                                onClick={() => openDetalhe(a)}
                              >
                                <IconEye />
                              </button>
                            )}
                            {aguardandoAlcada ? (
                              <span
                                className="btn-icon"
                                title={aguardandoAlcada}
                                aria-label={aguardandoAlcada}
                                style={{ cursor: 'default', pointerEvents: 'auto' }}
                              >
                                <IconAlertCircle />
                              </span>
                            ) : null}
                          </div>
                        </td>
                      </tr>
                    );
                  })}
                </tbody>
              </table>
            )}
          </div>
        </div>
      </div>
    </div>
  );
}

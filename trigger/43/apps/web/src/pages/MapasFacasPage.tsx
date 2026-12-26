import { useCallback, useEffect, useMemo, useRef, useState, type FormEvent } from 'react';
import { ClienteMapaCombobox } from '../components/ClienteMapaCombobox';
import { FornecedorMapaCombobox } from '../components/FornecedorMapaCombobox';
import { MapasFacasAmolacaoPanel } from '../components/MapasFacasAmolacaoPanel';
import { PageHeader } from '../components/PageHeader';
import { RegistroMetaStrip } from '../components/RegistroMetaStrip';
import { SortableTh } from '../components/SortableTh';
import { StatusPill } from '../components/StatusPill';
import {
  formatoKind,
  formatoLabel,
} from '../components/FacaShapeIcon';
import {
  FacaSilhuetaReal,
  facaSilhuetaFromRecord,
} from '../components/FacaSilhuetaReal';
import { FacaApresentacao } from '../components/FacaApresentacao';
import { FacaSilhuetaPosicaoDock } from '../components/FacaSilhuetaPosicaoDock';
import { ContornoSvgInput } from '../components/ContornoSvgInput';
import { ApiError, api, type UsuarioRef } from '../lib/api';
import { useAuth } from '../lib/auth';
import {
  buildMapaFacasFichaPath,
  composeMedidaIdentidade,
  facaDimensoesExibicao,
  FORMATOS_CANONICOS,
  formatoUsaDiametro,
  mergeVocabulario,
} from '../lib/facasMapa';
import {
  facaPosicaoLabel,
  isFacaPosicao,
  type FacaPosicaoCodigo,
} from '../lib/facaPosicao';
import { onAbrirFichaClick } from '../lib/fichaNav';
import { readQuery } from '../lib/listQuery';
import { useListSearchParams } from '../lib/useListScreen';
import { useTableSort } from '../lib/useTableSort';

type FacaMapa = {
  id: number;
  medida: string;
  formato: string;
  faca?: string | null;
  puxada?: number | null;
  z?: number | null;
  repeticao?: number | null;
  maquina_catalogo?: string | null;
  maquina_origem?: string | null;
  largura_faca?: number | null;
  diametro_cm?: number | null;
  n_facas?: number | null;
  cilindro?: string | null;
  colunas_mapa?: string | null;
  posicao?: string | null;
  contorno_svg?: string | null;
  conjugada?: string | null;
  fornecedor?: string | null;
  valor_pago?: number | null;
  nf_numero?: string | null;
  cliente_nota?: string | null;
  obs?: string | null;
  completa: boolean;
  label?: string | null;
  ativo: boolean;
  em_amolacao?: boolean;
  situacao_faca?: string | null;
  amolacao_id?: number | null;
  amolacao_codigo?: string | null;
  tamanho_raw?: string | null;
  tamanho_tipo?: string | null;
  criado_por?: UsuarioRef | null;
  atualizado_por?: UsuarioRef | null;
  created_at?: string | null;
  updated_at?: string | null;
};

type FacasListResponse = {
  total: number;
  items: FacaMapa[];
  formatos: string[];
  maquinas?: string[];
  meta?: Record<string, string>;
};

type Resumo = {
  total: number;
  ativas: number;
  inativas: number;
  completas: number;
  incompletas: number;
  em_amolacao?: number;
  fonte: string;
};

const FACA_SORT = {
  formato: (f: FacaMapa) => formatoLabel(f.formato),
  medida: (f: FacaMapa) => f.medida,
  largura: (f: FacaMapa) => facaDimensoesExibicao(f).larguraSort,
  n_facas: (f: FacaMapa) => (f.n_facas != null ? Number(f.n_facas) : null),
  maquina: (f: FacaMapa) => f.maquina_catalogo,
  z: (f: FacaMapa) => (f.z != null ? Number(f.z) : null),
  rep: (f: FacaMapa) => (f.repeticao != null ? Number(f.repeticao) : null),
  puxada: (f: FacaMapa) => (f.puxada != null ? Number(f.puxada) : null),
  cliente: (f: FacaMapa) => f.cliente_nota,
  nf: (f: FacaMapa) => f.nf_numero,
};

function fmtNum(v: unknown, d = 2): string {
  if (v == null || v === '') return '—';
  const n = Number(v);
  if (Number.isNaN(n)) return String(v);
  return n.toLocaleString('pt-BR', { maximumFractionDigits: d });
}

function fmtMoney(v: unknown): string {
  if (v == null || v === '') return '—';
  const n = Number(v);
  if (Number.isNaN(n)) return '—';
  return n.toLocaleString('pt-BR', { style: 'currency', currency: 'BRL' });
}

function fieldErrors(err: unknown): string {
  if (err instanceof ApiError && err.details) {
    return Object.entries(err.details)
      .flatMap(([k, msgs]) => msgs.map((m) => `${k}: ${m}`))
      .join(' ');
  }
  return err instanceof Error ? err.message : 'Falha na operação.';
}

function numOrNull(v: string): number | null {
  const t = v.trim().replace(',', '.');
  if (!t) return null;
  const n = Number(t);
  return Number.isFinite(n) ? n : NaN;
}

type NovaForm = {
  formato: string;
  maquina_catalogo: string;
  puxada: string;
  z: string;
  repeticao: string;
  largura_faca: string;
  /** Tamanho linear (cm) ou diâmetro quando formato REDONDA. */
  tamanho: string;
  n_facas: string;
  cilindro: string;
  colunas_mapa: string;
  posicao: string;
  contorno_svg: string;
  conjugada: string;
  fornecedor: string;
  valor_pago: string;
  nf_numero: string;
  cliente_nota: string;
  obs: string;
};

const EMPTY_NOVA: NovaForm = {
  formato: 'RETA',
  maquina_catalogo: '',
  puxada: '',
  z: '',
  repeticao: '',
  largura_faca: '',
  tamanho: '',
  n_facas: '',
  cilindro: '',
  colunas_mapa: '',
  posicao: '',
  contorno_svg: '',
  conjugada: '',
  fornecedor: '',
  valor_pago: '',
  nf_numero: '',
  cliente_nota: '',
  obs: '',
};

export function MapasFacasPage() {
  const { hasPermission } = useAuth();
  const canWrite = hasPermission('orcamento.escrever');
  const { params, patch } = useListSearchParams();

  const [resumo, setResumo] = useState<Resumo | null>(null);
  const [items, setItems] = useState<FacaMapa[]>([]);
  const [total, setTotal] = useState(0);
  const [formatos, setFormatos] = useState<string[]>([]);
  const [maquinas, setMaquinas] = useState<string[]>([]);
  const [loading, setLoading] = useState(true);
  const [saving, setSaving] = useState(false);
  const [error, setError] = useState('');
  const [message, setMessage] = useState('');

  const q = readQuery(params, 'q');
  const formato = readQuery(params, 'formato');
  const maquina = readQuery(params, 'maquina');
  const soCompletas = params.get('completas') === '1';
  const incluirInativas = params.get('inativas') === '1';
  const soAmolacao = params.get('amolacao') === '1';

  const [selected, setSelected] = useState<FacaMapa | null>(null);
  const [showNova, setShowNova] = useState(false);
  const [nova, setNova] = useState<NovaForm>(EMPTY_NOVA);
  const novaNFacasManual = useRef(false);
  const sugestaoNFacasReq = useRef(0);
  const [novaErro, setNovaErro] = useState('');
  const [editMeta, setEditMeta] = useState({
    maquina_catalogo: '',
    n_facas: '',
    cilindro: '',
    colunas_mapa: '',
    posicao: '',
    contorno_svg: '',
    conjugada: '',
    fornecedor: '',
    valor_pago: '',
    nf_numero: '',
    cliente_nota: '',
    obs: '',
  });

  const { sorted, sorts, sortKey, sortDir, requestSort } = useTableSort(items, FACA_SORT, {
    initialSorts: [
      { key: 'maquina', dir: 'asc' },
      { key: 'n_facas', dir: 'asc' },
    ],
    syncUrl: true,
  });

  const formatosLista = mergeVocabulario(FORMATOS_CANONICOS, formatos);
  const maquinasLista = maquinas;

  useEffect(() => {
    if (!selected) return;
    setEditMeta({
      maquina_catalogo: selected.maquina_catalogo ?? '',
      n_facas: selected.n_facas != null ? String(selected.n_facas) : '',
      cilindro: selected.cilindro ?? '',
      colunas_mapa: selected.colunas_mapa ?? '',
      posicao: selected.posicao?.trim() || '',
      contorno_svg: selected.contorno_svg ?? '',
      conjugada: selected.conjugada ?? '',
      fornecedor: selected.fornecedor ?? '',
      valor_pago: selected.valor_pago != null ? String(selected.valor_pago) : '',
      nf_numero: selected.nf_numero ?? '',
      cliente_nota: selected.cliente_nota ?? '',
      obs: selected.obs ?? '',
    });
  }, [selected]);

  const carregarSugestaoNFacas = useCallback(async (maquina: string) => {
    const m = maquina.trim();
    if (!m || novaNFacasManual.current) return;
    const reqId = ++sugestaoNFacasReq.current;
    try {
      const qs = new URLSearchParams({ maquina_catalogo: m });
      const res = await api.get<{ data: { sugerido: number } }>(`/facas/sugestao-n-facas?${qs}`);
      if (reqId !== sugestaoNFacasReq.current || novaNFacasManual.current) return;
      setNova((p) =>
        p.maquina_catalogo.trim() === m ? { ...p, n_facas: String(res.data.sugerido) } : p,
      );
    } catch {
      // Sugestão opcional — o usuário pode preencher manualmente.
    }
  }, []);

  useEffect(() => {
    if (!showNova) return;
    const m = nova.maquina_catalogo.trim();
    if (!m || novaNFacasManual.current) return;
    const delay = maquinasLista.length > 0 ? 0 : 350;
    const t = window.setTimeout(() => {
      void carregarSugestaoNFacas(m);
    }, delay);
    return () => window.clearTimeout(t);
  }, [showNova, nova.maquina_catalogo, maquinasLista.length, carregarSugestaoNFacas]);

  const onMaquinaNovaChange = (maquina: string) => {
    setNova((p) => ({ ...p, maquina_catalogo: maquina }));
  };

  const fecharDetalhe = useCallback(() => {
    if (saving) return;
    setSelected(null);
  }, [saving]);

  const abrirNovaFaca = () => {
    if (saving) return;
    const maquinaInicial = maquina || maquinasLista[0] || '';
    novaNFacasManual.current = false;
    sugestaoNFacasReq.current += 1;
    setSelected(null);
    setNova({
      ...EMPTY_NOVA,
      maquina_catalogo: maquinaInicial,
      formato: formatosLista[0] ?? 'RETA',
    });
    setNovaErro('');
    setShowNova(true);
  };

  const fecharNovaFaca = () => {
    if (saving) return;
    novaNFacasManual.current = false;
    sugestaoNFacasReq.current += 1;
    setNovaErro('');
    setShowNova(false);
  };

  useEffect(() => {
    if (!selected || showNova) return;
    const onKey = (e: KeyboardEvent) => {
      if (e.key !== 'Escape') return;
      e.preventDefault();
      fecharDetalhe();
    };
    window.addEventListener('keydown', onKey);
    return () => window.removeEventListener('keydown', onKey);
  }, [selected, showNova, fecharDetalhe]);

  const load = useCallback(async () => {
    setLoading(true);
    setError('');
    try {
      const qs = new URLSearchParams();
      if (q.trim()) qs.set('q', q.trim());
      if (formato) qs.set('formato', formato);
      if (maquina) qs.set('maquina', maquina);
      if (soCompletas) qs.set('so_completas', '1');
      if (incluirInativas) qs.set('incluir_inativas', '1');
      if (soAmolacao) qs.set('so_amolacao', '1');
      qs.set('limit', '400');

      const [list, sum] = await Promise.all([
        api.get<FacasListResponse>(`/facas?${qs}`),
        api.get<{ data: Resumo }>('/facas/resumo'),
      ]);
      setItems(list.items);
      setTotal(list.total);
      if (list.formatos?.length) setFormatos(list.formatos);
      if (list.maquinas?.length) setMaquinas(list.maquinas);
      setResumo(sum.data);
      setSelected((prev) => {
        if (!prev) return null;
        const next = list.items.find((i) => i.id === prev.id);
        return next ?? prev;
      });
    } catch (e) {
      setError(e instanceof Error ? e.message : 'Falha ao carregar mapa de facas');
    } finally {
      setLoading(false);
    }
  }, [q, formato, maquina, soCompletas, incluirInativas, soAmolacao]);

  useEffect(() => {
    const t = window.setTimeout(() => {
      void load();
    }, q ? 220 : 0);
    return () => window.clearTimeout(t);
  }, [load, q]);

  const handleSeed = async () => {
    if (!canWrite) return;
    setSaving(true);
    setError('');
    setMessage('');
    try {
      await api.post('/facas/seed', { force: false });
      setMessage('Itens ausentes importados do mapa oficial (existentes preservados).');
      await load();
    } catch (e) {
      setError(fieldErrors(e));
    } finally {
      setSaving(false);
    }
  };

  const fichaPath = useMemo(
    () =>
      buildMapaFacasFichaPath({
        q,
        formato,
        maquina,
        soCompletas,
        incluirInativas,
      }),
    [q, formato, maquina, soCompletas, incluirInativas],
  );

  const handleAlinharFornecedores = async () => {
    if (!canWrite) return;
    setSaving(true);
    setError('');
    setMessage('');
    try {
      const res = await api.post<{
        data: {
          atualizados: number;
          ja_alinhados: number;
          sem_match: { rotulo: string; facas: number }[];
          ambiguos: { rotulo: string; facas: number }[];
          mapa: { de: string; para: string; facas: number; parceiro: string }[];
          materializado?: boolean;
          materializados?: number;
        };
      }>('/facas/alinhar-fornecedores');
      const d = res.data;
      const linhas = d.mapa.map((m) => `${m.de} → ${m.para} (${m.facas})`);
      const pendentes = d.sem_match.map((s) => `${s.rotulo} (${s.facas})`);
      const partes = [
        d.materializado && d.materializados
          ? `mapa da empresa materializado (${d.materializados} facas)`
          : '',
        `${d.atualizados} faca(s) atualizada(s)`,
        d.ja_alinhados ? `${d.ja_alinhados} já alinhada(s)` : '',
        linhas.length ? `mapeamento: ${linhas.join('; ')}` : '',
        pendentes.length ? `sem PAR correspondente: ${pendentes.join(', ')}` : '',
      ].filter(Boolean);
      setMessage(partes.join(' · ') || 'Nada a alinhar.');
      await load();
    } catch (e) {
      setError(fieldErrors(e));
    } finally {
      setSaving(false);
    }
  };

  const toggleAtivo = async (faca: FacaMapa) => {
    if (!canWrite) return;
    const next = !faca.ativo;
    const verb = next ? 'reativar' : 'inativar';
    if (!window.confirm(`${verb === 'inativar' ? 'Inativar' : 'Reativar'} a faca #${faca.id} (${faca.medida})?`)) {
      return;
    }
    setSaving(true);
    setError('');
    setMessage('');
    try {
      const res = await api.patch<{ data: FacaMapa }>(`/facas/${faca.id}/ativo`, { ativo: next });
      setMessage(next ? `Faca #${faca.id} reativada.` : `Faca #${faca.id} inativada.`);
      setSelected(res.data);
      await load();
    } catch (e) {
      setError(fieldErrors(e));
    } finally {
      setSaving(false);
    }
  };

  const saveMetadados = async () => {
    if (!canWrite || !selected) return;
    const nFacas = editMeta.n_facas.trim() === '' ? null : Number(editMeta.n_facas);
    if (nFacas != null && Number.isNaN(nFacas)) {
      setError('Nº de facas inválido.');
      return;
    }
    const valorPago = editMeta.valor_pago.trim() === '' ? null : numOrNull(editMeta.valor_pago);
    if (valorPago != null && Number.isNaN(valorPago)) {
      setError('Valor pago inválido.');
      return;
    }
    if (valorPago != null && valorPago < 0) {
      setError('Valor pago não pode ser negativo.');
      return;
    }
    setSaving(true);
    setError('');
    setMessage('');
    try {
      const res = await api.patch<{ data: FacaMapa }>(`/facas/${selected.id}`, {
        maquina_catalogo: editMeta.maquina_catalogo || selected.maquina_catalogo,
        n_facas: nFacas,
        cilindro: editMeta.cilindro.trim() || null,
        colunas_mapa: editMeta.colunas_mapa.trim() || null,
        posicao: editMeta.posicao || null,
        contorno_svg: editMeta.contorno_svg.trim() || null,
        conjugada: editMeta.conjugada.trim() || null,
        fornecedor: editMeta.fornecedor.trim() || null,
        valor_pago: valorPago,
        nf_numero: editMeta.nf_numero.trim() || null,
        cliente_nota: editMeta.cliente_nota.trim() || null,
        obs: editMeta.obs.trim() || null,
      });
      setMessage(`Faca #${selected.id}: dados operacionais atualizados.`);
      setSelected(res.data);
      await load();
    } catch (e) {
      setError(fieldErrors(e));
    } finally {
      setSaving(false);
    }
  };

  const previewNova = useMemo(() => {
    const isDiam = formatoUsaDiametro(nova.formato);
    const puxada = numOrNull(nova.puxada);
    const z = numOrNull(nova.z);
    const tamanho = numOrNull(nova.tamanho);
    const larguraInformada = numOrNull(nova.largura_faca);
    const largura = isDiam
      ? (Number.isNaN(larguraInformada as number) ? tamanho : larguraInformada)
      : larguraInformada;
    const diametro = isDiam ? tamanho : null;
    const medida = composeMedidaIdentidade({
      larguraCm: Number.isNaN(largura as number) ? null : largura,
      tamanhoCm: Number.isNaN(tamanho as number) ? null : tamanho,
      isDiametro: isDiam,
    });
    return {
      medida: medida || '—',
      formato: nova.formato,
      faca: nova.formato,
      puxada: Number.isNaN(puxada as number) ? null : puxada,
      z: Number.isNaN(z as number) ? null : z,
      largura_faca: Number.isNaN(largura as number) ? null : largura,
      diametro_cm: Number.isNaN(diametro as number) ? null : diametro,
      tamanho_raw:
        Number.isNaN(tamanho as number) || tamanho == null ? null : String(tamanho),
      tamanho_tipo: isDiam ? 'diametro' : 'altura',
      colunas_mapa: nova.colunas_mapa.trim() || null,
      posicao: nova.posicao || null,
      contorno_svg: nova.contorno_svg.trim() || null,
      maquina_catalogo: nova.maquina_catalogo,
      completa: puxada != null && !Number.isNaN(puxada) && z != null && !Number.isNaN(z),
    } as FacaMapa;
  }, [nova]);

  const submitNova = async (e: FormEvent) => {
    e.preventDefault();
    if (!canWrite) {
      setNovaErro('Sem permissão para cadastrar facas no mapa.');
      return;
    }
    setNovaErro('');

    const maquinaCatalogo = nova.maquina_catalogo.trim();
    if (!maquinaCatalogo) {
      setNovaErro('Selecione a máquina (grupo ORC).');
      return;
    }
    const formato = nova.formato.trim();
    if (!formato) {
      setNovaErro('Informe o formato.');
      return;
    }
    const isDiam = formatoUsaDiametro(formato);
    const puxada = numOrNull(nova.puxada);
    const z = numOrNull(nova.z);
    const repeticao = numOrNull(nova.repeticao);
    const tamanho = numOrNull(nova.tamanho);
    const larguraInformada = numOrNull(nova.largura_faca);
    const largura = isDiam
      ? (Number.isNaN(larguraInformada as number) ? tamanho : larguraInformada)
      : larguraInformada;
    const diametro = isDiam ? tamanho : null;
    const nFacas = nova.n_facas.trim() === '' ? null : Number(nova.n_facas);
    const valorPago = nova.valor_pago.trim() === '' ? null : numOrNull(nova.valor_pago);

    if (tamanho == null || Number.isNaN(tamanho) || !(tamanho > 0)) {
      setNovaErro(isDiam ? 'Informe o diâmetro (cm).' : 'Informe o tamanho (cm).');
      return;
    }
    if (!isDiam && (largura == null || Number.isNaN(largura) || !(largura > 0))) {
      setNovaErro('Informe a largura (cm).');
      return;
    }

    const medida = composeMedidaIdentidade({
      larguraCm: Number.isNaN(largura as number) ? null : largura,
      tamanhoCm: tamanho,
      isDiametro: isDiam,
    });
    if (!medida) {
      setNovaErro('Não foi possível montar a identidade da faca. Revise largura e tamanho.');
      return;
    }

    for (const [label, val] of [
      ['Puxada', puxada],
      ['Z', z],
      ['Repetição', repeticao],
      ['Largura', largura],
      [isDiam ? 'Diâmetro' : 'Tamanho', tamanho],
      ['Valor pago', valorPago],
    ] as const) {
      if (val != null && Number.isNaN(val)) {
        setNovaErro(`${label} inválida.`);
        return;
      }
    }
    if (nFacas != null && (Number.isNaN(nFacas) || nFacas < 0)) {
      setNovaErro('Nº de facas inválido.');
      return;
    }
    if (valorPago != null && valorPago < 0) {
      setNovaErro('Valor pago não pode ser negativo.');
      return;
    }

    setSaving(true);
    setError('');
    setMessage('');
    try {
      const res = await api.post<{ data: FacaMapa }>('/facas', {
        medida,
        formato,
        maquina_catalogo: maquinaCatalogo,
        puxada,
        z,
        repeticao,
        largura_faca: Number.isNaN(largura as number) ? null : largura,
        diametro_cm: Number.isNaN(diametro as number) ? null : diametro,
        tamanho_raw: String(tamanho),
        tamanho_tipo: isDiam ? 'diametro' : 'altura',
        n_facas: nFacas,
        cilindro: nova.cilindro.trim() || null,
        colunas_mapa: nova.colunas_mapa.trim() || null,
        posicao: isFacaPosicao(nova.posicao) ? nova.posicao : null,
        contorno_svg: nova.contorno_svg.trim() || null,
        conjugada: nova.conjugada.trim() || null,
        fornecedor: nova.fornecedor.trim() || null,
        valor_pago: valorPago,
        nf_numero: nova.nf_numero.trim() || null,
        cliente_nota: nova.cliente_nota.trim() || null,
        obs: nova.obs.trim() || null,
      });
      setMessage(`Faca #${res.data.id} (${res.data.medida}) cadastrada no mapa.`);
      setShowNova(false);
      setNova(EMPTY_NOVA);
      novaNFacasManual.current = false;
      setSelected(res.data);
      await load();
    } catch (e) {
      setNovaErro(fieldErrors(e));
    } finally {
      setSaving(false);
    }
  };

  const selectedDim = selected ? facaDimensoesExibicao(selected) : null;

  return (
    <>
      <PageHeader
        variant="list"
        title="Mapa de facas"
        description="Catálogo da EMP para o ORC — geometria não se edita; corrija medida com nova faca."
        actions={
          <div className="btn-row">
            <a
              className="btn btn-secondary"
              href={fichaPath}
              onClick={(e) => onAbrirFichaClick(e, fichaPath)}
              title="Abre a ficha A4 agrupada por máquina e ordenada pelo N FACA, com o recorte atual dos filtros."
            >
              Imprimir ficha
            </a>
            {canWrite ? (
              <>
                <button
                  type="button"
                  className="btn btn-secondary"
                  disabled={saving}
                  onClick={() => void handleSeed()}
                >
                  Importar oficiais
                </button>
                <button
                  type="button"
                  className="btn btn-secondary"
                  disabled={saving}
                  title="Atualiza o texto legado (PERFIL, MLC…) com o nome do fornecedor cadastrado em Parceiros. Não cria cadastro e não altera geometria."
                  onClick={() => void handleAlinharFornecedores()}
                >
                  Alinhar fornecedores
                </button>
                <button
                  type="button"
                  className="btn btn-primary"
                  disabled={saving}
                  onClick={abrirNovaFaca}
                >
                  Nova faca
                </button>
              </>
            ) : null}
          </div>
        }
      />

      {error ? <div className="alert alert-error">{error}</div> : null}
      {message ? <div className="alert alert-success">{message}</div> : null}

      <div className="mapa-facas-chrome">
        {resumo ? (
          <section className="mapa-facas-resumo" aria-label="Resumo do mapa">
            <div className="mapa-facas-metric">
              <span>Ativas</span>
              <strong>{resumo.ativas}</strong>
            </div>
            <div className="mapa-facas-metric">
              <span>Completas</span>
              <strong>{resumo.completas}</strong>
            </div>
            <div className="mapa-facas-metric">
              <span>Incompletas</span>
              <strong>{resumo.incompletas}</strong>
            </div>
            <div className="mapa-facas-metric">
              <span>Inativas</span>
              <strong>{resumo.inativas}</strong>
            </div>
            <div className="mapa-facas-metric">
              <span>Em amolação</span>
              <strong>{resumo.em_amolacao ?? 0}</strong>
            </div>
          </section>
        ) : null}

        <div className="mapa-facas-filters" role="search" aria-label="Filtros do mapa">
          <input
            className="mapa-facas-search"
            value={q}
            onChange={(e) => patch({ q: e.target.value || null })}
            placeholder="Buscar medida, largura, cliente, obs., fornecedor, NF…"
            aria-label="Buscar facas"
          />
          <select
            className="mapa-facas-select"
            value={formato}
            onChange={(e) => patch({ formato: e.target.value || null })}
            aria-label="Formato"
          >
            <option value="">Formato · todos</option>
            {formatosLista.map((f) => (
              <option key={f} value={f}>
                {f}
              </option>
            ))}
          </select>
          <select
            className="mapa-facas-select"
            value={maquina}
            onChange={(e) => patch({ maquina: e.target.value || null })}
            aria-label="Máquina"
          >
            <option value="">Máquina · todas</option>
            {maquinasLista.map((m) => (
              <option key={m} value={m}>
                {m}
              </option>
            ))}
          </select>
          <label className={`mapa-facas-toggle${soCompletas ? ' is-on' : ''}`}>
            <input
              type="checkbox"
              checked={soCompletas}
              onChange={(e) => patch({ completas: e.target.checked ? '1' : null })}
            />
            Só completas
          </label>
          <label className={`mapa-facas-toggle${incluirInativas ? ' is-on' : ''}`}>
            <input
              type="checkbox"
              checked={incluirInativas}
              onChange={(e) => patch({ inativas: e.target.checked ? '1' : null })}
            />
            Incluir inativas
          </label>
          <label className={`mapa-facas-toggle${soAmolacao ? ' is-on' : ''}`}>
            <input
              type="checkbox"
              checked={soAmolacao}
              onChange={(e) => patch({ amolacao: e.target.checked ? '1' : null })}
            />
            Em amolação
          </label>
          <p className="mapa-facas-count">
            {loading
              ? 'Carregando…'
              : `${total} faca${total === 1 ? '' : 's'} · ${items.length} na tela`}
            {!loading ? (
              <span
                className="mapa-facas-sort-hint"
                title="Clique no cabeçalho ordena por uma coluna. Shift+clique soma o próximo critério (desempate)."
              >
                {sorts.length > 1
                  ? ` · ${sorts.length} critérios`
                  : ' · Shift+clique soma'}
              </span>
            ) : null}
          </p>
        </div>
      </div>

      <div className="mapa-facas-layout">
        <div className="card mapa-facas-list-card">
          <div className="card-body" style={{ padding: 0 }}>
            {loading && items.length === 0 ? (
              <p className="loading" style={{ padding: '1.5rem' }}>
                Carregando…
              </p>
            ) : (
              <div className="table-wrap table-wrap--freeze">
                <table className="data-table mapa-facas-table">
                  <thead>
                    <tr>
                      <SortableTh column="formato" sorts={sorts} sortKey={sortKey} sortDir={sortDir} onSort={requestSort}>
                        Formato
                      </SortableTh>
                      <th className="mapa-facas-th-silhueta" scope="col">
                        Silhueta
                      </th>
                      <SortableTh column="medida" sorts={sorts} sortKey={sortKey} sortDir={sortDir} onSort={requestSort}>
                        Medida
                      </SortableTh>
                      <SortableTh
                        column="largura"
                        className="num"
                        sorts={sorts}
                        sortKey={sortKey}
                        sortDir={sortDir}
                        onSort={requestSort}
                        label="Largura"
                      >
                        Largura
                      </SortableTh>
                      <SortableTh
                        column="puxada"
                        className="num"
                        sorts={sorts}
                        sortKey={sortKey}
                        sortDir={sortDir}
                        onSort={requestSort}
                      >
                        Puxada
                      </SortableTh>
                      <SortableTh column="maquina" sorts={sorts} sortKey={sortKey} sortDir={sortDir} onSort={requestSort}>
                        Máquina
                      </SortableTh>
                      <SortableTh
                        column="rep"
                        className="num"
                        sorts={sorts}
                        sortKey={sortKey}
                        sortDir={sortDir}
                        onSort={requestSort}
                        label="Repetição"
                      >
                        Repetição
                      </SortableTh>
                      <SortableTh
                        column="n_facas"
                        className="num"
                        sorts={sorts}
                        sortKey={sortKey}
                        sortDir={sortDir}
                        onSort={requestSort}
                        label="N FACA"
                      >
                        N FACA
                      </SortableTh>
                      <SortableTh
                        column="z"
                        className="num"
                        sorts={sorts}
                        sortKey={sortKey}
                        sortDir={sortDir}
                        onSort={requestSort}
                        label="Z"
                      >
                        Z
                      </SortableTh>
                      <SortableTh column="nf" sorts={sorts} sortKey={sortKey} sortDir={sortDir} onSort={requestSort}>
                        Nº NF
                      </SortableTh>
                      <SortableTh column="cliente" sorts={sorts} sortKey={sortKey} sortDir={sortDir} onSort={requestSort}>
                        Cliente
                      </SortableTh>
                    </tr>
                  </thead>
                  <tbody>
                    {!loading && items.length === 0 ? (
                      <tr>
                        <td colSpan={11} className="mapa-facas-empty-cell">
                          Nenhuma faca com estes filtros.
                        </td>
                      </tr>
                    ) : (
                      sorted.map((f) => {
                        const active = selected?.id === f.id;
                        const dim = facaDimensoesExibicao(f);
                        const isDiam = dim.isDiametro;
                        const statusHint = [
                          f.ativo ? null : 'inativa',
                          f.completa ? null : 'incompleta',
                        ]
                          .filter(Boolean)
                          .join(' · ');
                        return (
                          <tr
                            key={f.id}
                            className={`clickable${active ? ' is-selected' : ''}${f.ativo ? '' : ' is-inactive'}${f.completa ? '' : ' is-incomplete'}`}
                            tabIndex={0}
                            aria-selected={active}
                            title={statusHint || undefined}
                            onClick={() => setSelected(f)}
                            onKeyDown={(e) => {
                              if (e.key === 'Enter' || e.key === ' ') {
                                e.preventDefault();
                                setSelected(f);
                              }
                            }}
                          >
                            <td>
                              <div className="mapa-facas-row-formato">
                                <span>{formatoLabel(f.formato)}</span>
                              </div>
                            </td>
                            <td className="mapa-facas-silhueta-cell">
                              <FacaApresentacao
                                className="mapa-facas-list-visual"
                                posicao={f.posicao}
                                size="compact"
                                arrowWeight="fine"
                                title={
                                  isFacaPosicao(f.posicao)
                                    ? facaPosicaoLabel(f.posicao) ?? undefined
                                    : undefined
                                }
                              >
                                <FacaSilhuetaReal
                                  {...facaSilhuetaFromRecord(f)}
                                  size={44}
                                  variant="compact"
                                />
                              </FacaApresentacao>
                            </td>
                            <td className="medida">
                              <div className="mapa-facas-medida-cell">
                                {isDiam ? (
                                  <span className="badge-diam">{f.medida}</span>
                                ) : (
                                  <strong>{f.medida}</strong>
                                )}
                                {!f.completa ? (
                                  <span className="mapa-facas-incomplete-tag">incompleta</span>
                                ) : null}
                                {f.em_amolacao ? (
                                  <span className="mapa-facas-amolacao-tag">em amolação</span>
                                ) : null}
                              </div>
                            </td>
                            <td className="num mapa-facas-dim-cell">
                              <strong>{dim.largura}</strong>
                            </td>
                            <td className="num">
                              {f.puxada != null ? (
                                fmtNum(f.puxada, 2)
                              ) : (
                                <em className="warn-txt">manual</em>
                              )}
                            </td>
                            <td className="maquina">{f.maquina_catalogo || '—'}</td>
                            <td className="num">{fmtNum(f.repeticao, 2)}</td>
                            <td className="num">{f.n_facas != null ? fmtNum(f.n_facas, 0) : '—'}</td>
                            <td className="num">{fmtNum(f.z, 1)}</td>
                            <td className="mapa-facas-nf" title={f.nf_numero || undefined}>
                              {f.nf_numero || '—'}
                            </td>
                            <td className="cliente" title={f.cliente_nota || undefined}>
                              {f.cliente_nota || '—'}
                            </td>
                          </tr>
                        );
                      })
                    )}
                  </tbody>
                </table>
              </div>
            )}
          </div>
        </div>

      </div>

      {selected && !showNova ? (
        <div
          className="faca-modal"
          role="dialog"
          aria-modal="true"
          aria-labelledby="mapa-detalhe-title"
        >
          <button
            type="button"
            className="faca-modal-backdrop"
            aria-label="Fechar"
            onClick={fecharDetalhe}
          />
          <div className="faca-modal-panel mapa-facas-detail-panel">
            <div className="faca-modal-head">
              <div>
                <div className="mapa-facas-detail-kicker">#{selected.id}</div>
                <h2 id="mapa-detalhe-title">{selected.medida}</h2>
                <p className="faca-modal-sub">{selected.label || formatoLabel(selected.formato)}</p>
                <div className="mapa-facas-detail-pills">
                  <StatusPill status={selected.ativo ? 'ATIVA' : 'INATIVA'} />
                  <StatusPill status={selected.completa ? 'COMPLETA' : 'INCOMPLETA'} />
                </div>
              </div>
              <button
                type="button"
                className="btn btn-ghost btn-sm"
                disabled={saving}
                onClick={fecharDetalhe}
              >
                Fechar
              </button>
            </div>

            <div className="mapa-facas-detail-body">
              {error ? <div className="alert alert-error">{error}</div> : null}
              {message ? <div className="alert alert-success">{message}</div> : null}

              <div className="mapa-facas-detail-head">
                {canWrite ? (
                  <FacaSilhuetaPosicaoDock
                    className="mapa-facas-detail-leading"
                    id={`faca-posicao-edit-${selected.id}`}
                    value={
                      isFacaPosicao(editMeta.posicao)
                        ? (editMeta.posicao as FacaPosicaoCodigo)
                        : ''
                    }
                    onChange={(posicao) => setEditMeta((p) => ({ ...p, posicao }))}
                    disabled={saving}
                    hint="Sobreposta à silhueta."
                    visual={
                      <FacaApresentacao
                        className={`mapa-facas-detail-visual${selected.completa ? '' : ' is-incomplete'}`}
                        title={formatoLabel(selected.formato)}
                        posicao={editMeta.posicao}
                        size="featured"
                      >
                        <FacaSilhuetaReal
                          {...facaSilhuetaFromRecord({
                            ...selected,
                            contorno_svg: editMeta.contorno_svg,
                            colunas_mapa: editMeta.colunas_mapa,
                          })}
                          size={72}
                          variant="featured"
                        />
                      </FacaApresentacao>
                    }
                  />
                ) : (
                  <FacaApresentacao
                    className={`mapa-facas-detail-visual${selected.completa ? '' : ' is-incomplete'}`}
                    title={formatoLabel(selected.formato)}
                    posicao={selected.posicao}
                    size="featured"
                  >
                    <FacaSilhuetaReal
                      {...facaSilhuetaFromRecord(selected)}
                      size={72}
                      variant="featured"
                    />
                  </FacaApresentacao>
                )}
              </div>

              <dl className="mapa-facas-dl" aria-label="Geometria">
                <div>
                  <dt>Formato</dt>
                  <dd>{formatoLabel(selected.formato)}</dd>
                </div>
                <div>
                  <dt>Largura</dt>
                  <dd>
                    {!selectedDim || selectedDim.largura === '—'
                      ? '—'
                      : `${selectedDim.largura} cm`}
                  </dd>
                </div>
                <div>
                  <dt>Puxada</dt>
                  <dd>{fmtNum(selected.puxada, 4)}</dd>
                </div>
                <div>
                  <dt>Z</dt>
                  <dd>{fmtNum(selected.z, 2)}</dd>
                </div>
                <div>
                  <dt>Repetição</dt>
                  <dd>{fmtNum(selected.repeticao, 4)}</dd>
                </div>
              </dl>

              <RegistroMetaStrip registro={selected} />

              <MapasFacasAmolacaoPanel
                faca={selected}
                canWrite={canWrite && selected.ativo}
                onChanged={() => void load()}
              />

              {canWrite ? (
                <form
                  className="mapa-facas-meta-form"
                  onSubmit={(e) => {
                    e.preventDefault();
                    void saveMetadados();
                  }}
                >
                  <p className="hint" style={{ margin: '0 0 0.75rem' }}>
                    Dados operacionais desta empresa — não altera a geometria.
                  </p>
                  <div className="form-grid">
                    <label className="form-group">
                      <span>Grupo ORC (máquina)</span>
                      {maquinasLista.length > 0 ? (
                        <select
                          value={editMeta.maquina_catalogo}
                          onChange={(e) =>
                            setEditMeta((p) => ({ ...p, maquina_catalogo: e.target.value }))
                          }
                        >
                          {editMeta.maquina_catalogo &&
                          !maquinasLista.includes(editMeta.maquina_catalogo) ? (
                            <option value={editMeta.maquina_catalogo}>
                              {editMeta.maquina_catalogo}
                            </option>
                          ) : null}
                          {maquinasLista.map((m) => (
                            <option key={m} value={m}>
                              {m}
                            </option>
                          ))}
                        </select>
                      ) : (
                        <input
                          value={editMeta.maquina_catalogo}
                          onChange={(e) =>
                            setEditMeta((p) => ({ ...p, maquina_catalogo: e.target.value }))
                          }
                        />
                      )}
                    </label>
                    <label className="form-group">
                      <span>N FACA</span>
                      <input
                        value={editMeta.n_facas}
                        onChange={(e) => setEditMeta((p) => ({ ...p, n_facas: e.target.value }))}
                        inputMode="numeric"
                      />
                    </label>
                    <label className="form-group">
                      <span>Cilindro</span>
                      <input
                        value={editMeta.cilindro}
                        onChange={(e) => setEditMeta((p) => ({ ...p, cilindro: e.target.value }))}
                      />
                    </label>
                    <label className="form-group">
                      <span>Colunas</span>
                      <input
                        value={editMeta.colunas_mapa}
                        onChange={(e) => setEditMeta((p) => ({ ...p, colunas_mapa: e.target.value }))}
                        placeholder="1, 2, 3…"
                      />
                    </label>
                    <label className="form-group span-full">
                      <span>Contorno SVG (desenhada)</span>
                      <ContornoSvgInput
                        value={editMeta.contorno_svg}
                        onChange={(contorno_svg) => setEditMeta((p) => ({ ...p, contorno_svg }))}
                        disabled={!canWrite}
                        preview={{
                          formato: selected.formato,
                          medida: selected.medida,
                          colunasMapa: editMeta.colunas_mapa,
                        }}
                      />
                    </label>
                    <FornecedorMapaCombobox
                      className="span-full"
                      value={editMeta.fornecedor}
                      onChange={(fornecedor) => setEditMeta((p) => ({ ...p, fornecedor }))}
                      disabled={!canWrite}
                    />
                    <label className="form-group">
                      <span>Valor pago (R$)</span>
                      <input
                        value={editMeta.valor_pago}
                        onChange={(e) => setEditMeta((p) => ({ ...p, valor_pago: e.target.value }))}
                        inputMode="decimal"
                        placeholder="ex.: 1250,00"
                      />
                    </label>
                    <label className="form-group">
                      <span>Nº NF</span>
                      <input
                        value={editMeta.nf_numero}
                        onChange={(e) => setEditMeta((p) => ({ ...p, nf_numero: e.target.value }))}
                        maxLength={40}
                        placeholder="ex.: 123456"
                        autoComplete="off"
                      />
                    </label>
                    <label className="form-group span-full">
                      <span>Conjugada</span>
                      <input
                        value={editMeta.conjugada}
                        onChange={(e) => setEditMeta((p) => ({ ...p, conjugada: e.target.value }))}
                      />
                    </label>
                    <ClienteMapaCombobox
                      className="span-full"
                      value={editMeta.cliente_nota}
                      onChange={(cliente_nota) => setEditMeta((p) => ({ ...p, cliente_nota }))}
                      disabled={!canWrite}
                    />
                    <label className="form-group span-full">
                      <span>Obs.</span>
                      <input
                        value={editMeta.obs}
                        onChange={(e) => setEditMeta((p) => ({ ...p, obs: e.target.value }))}
                        maxLength={500}
                        placeholder="Observação operacional da faca…"
                      />
                    </label>
                  </div>
                  <div className="btn-row mapa-facas-detail-actions">
                    <button type="submit" className="btn btn-primary" disabled={saving}>
                      {saving ? 'Salvando…' : 'Salvar ajuste'}
                    </button>
                    <button
                      type="button"
                      className={selected.ativo ? 'btn btn-secondary' : 'btn btn-primary'}
                      disabled={saving}
                      onClick={() => void toggleAtivo(selected)}
                    >
                      {selected.ativo ? 'Inativar' : 'Reativar'}
                    </button>
                  </div>
                </form>
              ) : (
                <dl className="mapa-facas-dl" aria-label="Dados operacionais">
                  <div>
                    <dt>Máquina</dt>
                    <dd>{selected.maquina_catalogo || '—'}</dd>
                  </div>
                  <div>
                    <dt>N FACA</dt>
                    <dd>{selected.n_facas ?? '—'}</dd>
                  </div>
                  <div>
                    <dt>Cilindro</dt>
                    <dd>{selected.cilindro || '—'}</dd>
                  </div>
                  <div>
                    <dt>Colunas</dt>
                    <dd>{selected.colunas_mapa || '—'}</dd>
                  </div>
                  <div>
                    <dt>Posição</dt>
                    <dd>
                      {isFacaPosicao(selected.posicao)
                        ? facaPosicaoLabel(selected.posicao)
                        : '—'}
                    </dd>
                  </div>
                  <div>
                    <dt>Fornecedor</dt>
                    <dd title={selected.fornecedor || undefined}>{selected.fornecedor || '—'}</dd>
                  </div>
                  <div>
                    <dt>Valor pago</dt>
                    <dd>{fmtMoney(selected.valor_pago)}</dd>
                  </div>
                  <div>
                    <dt>Nº NF</dt>
                    <dd title={selected.nf_numero || undefined}>{selected.nf_numero || '—'}</dd>
                  </div>
                  <div>
                    <dt>Conjugada</dt>
                    <dd title={selected.conjugada || undefined}>{selected.conjugada || '—'}</dd>
                  </div>
                  <div>
                    <dt>Cliente</dt>
                    <dd title={selected.cliente_nota || undefined}>{selected.cliente_nota || '—'}</dd>
                  </div>
                  <div className="full">
                    <dt>Obs.</dt>
                    <dd title={selected.obs || undefined}>{selected.obs || '—'}</dd>
                  </div>
                </dl>
              )}
            </div>
          </div>
        </div>
      ) : null}

      {showNova ? (
        <div className="faca-modal" role="dialog" aria-modal="true" aria-labelledby="mapa-nova-title">
          <button
            type="button"
            className="faca-modal-backdrop"
            aria-label="Fechar"
            onClick={fecharNovaFaca}
          />
          <div className="faca-modal-panel mapa-facas-nova-panel">
            <div className="faca-modal-head">
              <div>
                <h2 id="mapa-nova-title">Cadastrar faca no mapa</h2>
                <p className="faca-modal-sub">
                  Após aprovação de FACA NOVA no ORC, registre aqui a geometria definitiva.
                </p>
              </div>
              <button
                type="button"
                className="btn btn-ghost btn-sm"
                disabled={saving}
                onClick={fecharNovaFaca}
              >
                Fechar
              </button>
            </div>

            <form className="mapa-facas-nova" onSubmit={(e) => void submitNova(e)}>
              <div className="mapa-facas-nova-preview-row">
                <FacaSilhuetaPosicaoDock
                  className="mapa-facas-nova-preview"
                  id="mapa-nova-posicao"
                  value={
                    isFacaPosicao(nova.posicao) ? (nova.posicao as FacaPosicaoCodigo) : ''
                  }
                  onChange={(posicao) => setNova((p) => ({ ...p, posicao }))}
                  disabled={saving}
                  hint="Sobreposta à silhueta no mapa e no ORC."
                  visual={
                    <FacaApresentacao
                      className="mapa-facas-nova-visual"
                      posicao={nova.posicao}
                      size="featured"
                    >
                      <FacaSilhuetaReal
                        {...facaSilhuetaFromRecord(previewNova)}
                        size={72}
                        variant="featured"
                      />
                    </FacaApresentacao>
                  }
                />
                <div className="mapa-facas-nova-copy" aria-hidden>
                  <strong>{previewNova.medida}</strong>
                  <span>
                    {formatoKind(previewNova.formato)} · {previewNova.maquina_catalogo}
                  </span>
                  <span className="hint">
                    Identidade: {previewNova.medida}
                    {previewNova.completa
                      ? ' · completa (puxada + Z)'
                      : ' · incompleta — ORC pedirá puxada/Z manuais'}
                  </span>
                </div>
              </div>

              <div className="form-grid">
                <label className="form-group">
                  <span>Formato *</span>
                  <select
                    value={nova.formato}
                    onChange={(e) => setNova((p) => ({ ...p, formato: e.target.value }))}
                    required
                  >
                    {nova.formato && !formatosLista.includes(nova.formato) ? (
                      <option value={nova.formato}>{nova.formato}</option>
                    ) : null}
                    {formatosLista.map((f) => (
                      <option key={f} value={f}>
                        {f}
                      </option>
                    ))}
                  </select>
                </label>
                {!formatoUsaDiametro(nova.formato) ? (
                  <label className="form-group">
                    <span>Largura (cm) *</span>
                    <input
                      value={nova.largura_faca}
                      onChange={(e) => setNova((p) => ({ ...p, largura_faca: e.target.value }))}
                      inputMode="decimal"
                      placeholder="ex.: 8,0"
                      required
                    />
                  </label>
                ) : null}
                <label className="form-group">
                  <span>
                    {formatoUsaDiametro(nova.formato) ? 'Diâmetro (cm) *' : 'Tamanho (cm) *'}
                  </span>
                  <input
                    value={nova.tamanho}
                    onChange={(e) => setNova((p) => ({ ...p, tamanho: e.target.value }))}
                    inputMode="decimal"
                    placeholder={formatoUsaDiametro(nova.formato) ? 'ex.: 5' : 'ex.: 12,4'}
                    required
                  />
                </label>
                <label className="form-group">
                  <span>Máquina *</span>
                  {maquinasLista.length > 0 ? (
                    <select
                      value={nova.maquina_catalogo}
                      onChange={(e) => onMaquinaNovaChange(e.target.value)}
                      required
                    >
                      <option value="" disabled>
                        Selecione o grupo ORC
                      </option>
                      {maquinasLista.map((m) => (
                        <option key={m} value={m}>
                          {m}
                        </option>
                      ))}
                    </select>
                  ) : (
                    <input
                      value={nova.maquina_catalogo}
                      onChange={(e) => onMaquinaNovaChange(e.target.value.toUpperCase())}
                      placeholder="Código do grupo hora-máquina"
                      required
                    />
                  )}
                </label>
                <label className="form-group">
                  <span>Puxada (cm)</span>
                  <input
                    value={nova.puxada}
                    onChange={(e) => setNova((p) => ({ ...p, puxada: e.target.value }))}
                    inputMode="decimal"
                  />
                </label>
                <label className="form-group">
                  <span>Z</span>
                  <input
                    value={nova.z}
                    onChange={(e) => setNova((p) => ({ ...p, z: e.target.value }))}
                    inputMode="decimal"
                  />
                </label>
                <label className="form-group">
                  <span>Repetição</span>
                  <input
                    value={nova.repeticao}
                    onChange={(e) => setNova((p) => ({ ...p, repeticao: e.target.value }))}
                    inputMode="decimal"
                  />
                </label>
                <label className="form-group">
                  <span>N FACA</span>
                  <input
                    value={nova.n_facas}
                    onChange={(e) => {
                      novaNFacasManual.current = true;
                      setNova((p) => ({ ...p, n_facas: e.target.value }));
                    }}
                    inputMode="numeric"
                  />
                  <span className="hint">Sugerido automaticamente (último N da máquina + 1). Editável.</span>
                </label>
                <label className="form-group">
                  <span>Cilindro</span>
                  <input
                    value={nova.cilindro}
                    onChange={(e) => setNova((p) => ({ ...p, cilindro: e.target.value }))}
                  />
                </label>
                <label className="form-group">
                  <span>Colunas mapa</span>
                  <input
                    value={nova.colunas_mapa}
                    onChange={(e) => setNova((p) => ({ ...p, colunas_mapa: e.target.value }))}
                    placeholder="1, 2, 3…"
                  />
                </label>
                <label className="form-group span-full">
                  <span>Contorno SVG (desenhada)</span>
                  <ContornoSvgInput
                    value={nova.contorno_svg}
                    onChange={(contorno_svg) => setNova((p) => ({ ...p, contorno_svg }))}
                    disabled={saving}
                    previewSize={64}
                    preview={{
                      formato: nova.formato,
                      medida: previewNova.medida,
                      colunasMapa: nova.colunas_mapa,
                      larguraCm: previewNova.largura_faca,
                      puxadaCm: nova.puxada || null,
                      diametroCm: previewNova.diametro_cm,
                    }}
                  />
                </label>
                <FornecedorMapaCombobox
                  value={nova.fornecedor}
                  onChange={(fornecedor) => setNova((p) => ({ ...p, fornecedor }))}
                />
                <label className="form-group">
                  <span>Valor pago (R$)</span>
                  <input
                    value={nova.valor_pago}
                    onChange={(e) => setNova((p) => ({ ...p, valor_pago: e.target.value }))}
                    inputMode="decimal"
                    placeholder="ex.: 1250,00"
                  />
                </label>
                <label className="form-group">
                  <span>Nº NF</span>
                  <input
                    value={nova.nf_numero}
                    onChange={(e) => setNova((p) => ({ ...p, nf_numero: e.target.value }))}
                    maxLength={40}
                    placeholder="ex.: 123456"
                    autoComplete="off"
                  />
                </label>
                <label className="form-group span-full">
                  <span>Conjugada</span>
                  <input
                    value={nova.conjugada}
                    onChange={(e) => setNova((p) => ({ ...p, conjugada: e.target.value }))}
                  />
                </label>
                <ClienteMapaCombobox
                  className="span-full"
                  value={nova.cliente_nota}
                  onChange={(cliente_nota) => setNova((p) => ({ ...p, cliente_nota }))}
                />
                <label className="form-group span-full">
                  <span>Obs.</span>
                  <input
                    value={nova.obs}
                    onChange={(e) => setNova((p) => ({ ...p, obs: e.target.value }))}
                    maxLength={500}
                    placeholder="Observação operacional da faca…"
                  />
                </label>
              </div>

              {novaErro ? <div className="alert alert-error">{novaErro}</div> : null}

              <div className="btn-row mapa-facas-nova-actions">
                <button type="button" className="btn btn-secondary" disabled={saving} onClick={fecharNovaFaca}>
                  Cancelar
                </button>
                <button type="submit" className="btn btn-primary" disabled={saving}>
                  {saving ? 'Salvando…' : 'Cadastrar no mapa'}
                </button>
              </div>
            </form>
          </div>
        </div>
      ) : null}
    </>
  );
}

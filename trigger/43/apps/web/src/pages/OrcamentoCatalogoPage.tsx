import { useCallback, useEffect, useMemo, useState, type FormEvent } from 'react';
import { Link } from 'react-router-dom';
import { FormHelp } from '../components/FormHelp';
import { PageHeader } from '../components/PageHeader';
import { SortableTh } from '../components/SortableTh';
import { StatusPill } from '../components/StatusPill';
import { ApiError, api, fiscalConsulta, type AtivacaoData, type OrcCatalogoResumo, type ProdutoGrupo } from '../lib/api';
import { useAuth } from '../lib/auth';
import { bemStatusLabel } from '../lib/patrimonio';
import { useSearchTab } from '../lib/useSearchTab';
import { useTableSort } from '../lib/useTableSort';

type TabId =
  | 'papeis'
  | 'acabamentos'
  | 'trocas'
  | 'maquinas'
  | 'matriz'
  | 'parametros'
  | 'tinta'
  | 'perdas'
  | 'embalagem';

const CATALOGO_TAB_IDS: readonly TabId[] = [
  'papeis',
  'acabamentos',
  'trocas',
  'maquinas',
  'matriz',
  'parametros',
  'tinta',
  'perdas',
  'embalagem',
];

function parseCatalogoTab(raw: string | null): TabId {
  return raw && (CATALOGO_TAB_IDS as readonly string[]).includes(raw) ? (raw as TabId) : 'papeis';
}

function catalogoTabSlug(tab: TabId): string | null {
  return tab === 'papeis' ? null : tab;
}

type PapelRow = {
  id: number;
  produto_id?: number | null;
  codigo?: string | null;
  descricao?: string;
  nome: string;
  grupo?: { id: number; codigo: string; nome: string } | null;
  preco_m2: number | null;
  ativo: boolean;
  ordem: number;
};

type AcabamentoRow = {
  id: number;
  produto_id?: number | null;
  codigo?: string | null;
  descricao?: string;
  nome: string;
  grupo?: { id: number; codigo: string; nome: string } | null;
  preco_m2: number | null;
  preco_cola_m2?: number | null;
  perda_m2: number;
  ativo: boolean;
  ordem: number;
  eh_cold?: boolean;
  eh_rebobinacao?: boolean;
};

type TipoTrocaRow = {
  id: number;
  tipo: string;
  tempo_h: number;
  tempo_min: number;
  ativo: boolean;
  ordem: number;
};

type MaquinaRow = {
  id: number;
  nome: string;
  ativo: boolean;
  ordem: number;
  tarifas: Record<string, number>;
  bens_vinculados?: Array<{
    id: number;
    codigo: string;
    descricao: string;
    status: string;
  }>;
};

type ParametroRow = {
  id: number;
  chave: string;
  valor: number;
  rotulo: string;
  unidade: string | null;
  ativo: boolean;
  ordem: number;
  grupo?: string;
};


type EstruturaRow = {
  id?: number;
  chave: string;
  payload: Record<string, unknown> | null;
  fonte?: string;
  updated_at?: string | null;
};

type TintaMatrizPayload = {
  thresholds: number[];
  rates: Record<string, number[]>;
};

type PerdaTrocaPayload = Record<string, number>;

const TABS: Array<{ id: TabId; label: string; hint: string }> = [
  { id: 'papeis', label: 'Papel', hint: 'R$/m² de cada papel e filme ativo (MP-PAP, MP-FLM). Sem preço, o orçamento não calcula esse SKU.' },
  { id: 'acabamentos', label: 'Acabamento', hint: 'R$/m² de cada laminação e cold (MP-LAM, MP-CLD). Verniz soma o coeficiente. Cold vazio usa o preço pronto.' },
  {
    id: 'trocas',
    label: 'Tipo troca produto',
    hint: 'Tempo de parada entre modelos',
  },
  {
    id: 'maquinas',
    label: 'Hora-máquina',
    hint: 'Tarifas R$/h · a máquina física cadastra-se no Patrimônio',
  },
  {
    id: 'parametros',
    label: 'Parâmetros do motor',
    hint: 'Setup, limite bobina e teto comercial — alimentam R1–R20',
  },
  {
    id: 'tinta',
    label: 'Tinta (rv8)',
    hint: 'Matriz TINTA (2): faixa MTS × cores 1–8 / 4.1 → R$/m² — motor v4',
  },
  {
    id: 'perdas',
    label: 'Perdas',
    hint: 'Acerto (ml rv8) no motor v4 · escalares legados só fallback',
  },
  {
    id: 'embalagem',
    label: 'Embalagem',
    hint: 'Preço da caixa e do tubete',
  },
  {
    id: 'matriz',
    label: 'Matriz (clichê)',
    hint: 'R$/cm² vigente · só no 1º pedido',
  },
];

const TAB_SEM_NOVO: TabId[] = ['papeis', 'acabamentos', 'matriz', 'maquinas', 'parametros', 'tinta', 'perdas', 'embalagem'];

const GRUPO_POR_TAB: Partial<Record<TabId, string[]>> = {
  parametros: ['motor'],
  perdas: ['perdas'],
  embalagem: ['embalagem'],
};

const CORES_TROCA_PRODUTO = ['0', '1', '2', '3', '4', '4V', '5', '6', '7', '8'];

/** Colunas canônicas rv8 (Excel 4.1 ≡ UI 4V no motor). */
const CORES_TINTA_MATRIZ = ['1', '2', '3', '4', '4.1', '5', '6', '7', '8'];

const CORES_PADRAO = ['0', '1', '2', '3', '4', '4V', '5', '6', '7', '8'];

/** Ordem estável: canônicas primeiro; extras do payload preservados (exceto alias 4V). */
function colunasTintaMatriz(rates: Record<string, number[]>): string[] {
  const extras = Object.keys(rates).filter((c) => c !== '4V' && !CORES_TINTA_MATRIZ.includes(c));
  return [...CORES_TINTA_MATRIZ, ...extras.sort()];
}

function fieldErrors(err: unknown): string {
  if (err instanceof ApiError && err.details) {
    return Object.entries(err.details)
      .flatMap(([k, msgs]) => msgs.map((m) => `${k}: ${m}`))
      .join(' ');
  }
  return err instanceof Error ? err.message : 'Erro ao salvar.';
}

function num(v: string): number {
  const n = Number(String(v).replace(',', '.'));
  return Number.isFinite(n) ? n : NaN;
}

export function OrcamentoCatalogoPage() {
  const { hasPermission } = useAuth();
  const canSeePatrimonio = hasPermission('patrimonio.ler');
  const canWritePatrimonio = hasPermission('patrimonio.escrever');
  const [tab, setTab] = useSearchTab(parseCatalogoTab, catalogoTabSlug);
  const [resumo, setResumo] = useState<OrcCatalogoResumo | null>(null);
  const [papeis, setPapeis] = useState<PapelRow[]>([]);
  const [acabamentos, setAcabamentos] = useState<AcabamentoRow[]>([]);
  const [coeficientes, setCoeficientes] = useState<AcabamentoRow[]>([]);
  const [trocas, setTrocas] = useState<TipoTrocaRow[]>([]);
  const [maquinas, setMaquinas] = useState<MaquinaRow[]>([]);
  const [parametros, setParametros] = useState<ParametroRow[]>([]);
  const [estruturas, setEstruturas] = useState<EstruturaRow[]>([]);
  const [loading, setLoading] = useState(true);
  const [saving, setSaving] = useState(false);
  const [error, setError] = useState('');
  const [message, setMessage] = useState('');
  const [showNew, setShowNew] = useState(false);
  const [ativacao, setAtivacao] = useState<AtivacaoData | null>(null);
  const [gruposMp, setGruposMp] = useState<ProdutoGrupo[]>([]);

  const load = useCallback(async () => {
    setLoading(true);
    setError('');
    try {
      const [r, p, a, t, m, params, est, at, grupos] = await Promise.all([
        api.get<{ data: OrcCatalogoResumo }>('/orcamento-catalogo/resumo'),
        api.get<{ data: PapelRow[] }>('/orcamento-catalogo/papeis'),
        api.get<{ data: { filmes: AcabamentoRow[]; coeficientes: AcabamentoRow[] } }>('/orcamento-catalogo/acabamentos'),
        api.get<{ data: TipoTrocaRow[] }>('/orcamento-catalogo/tipos-troca'),
        api.get<{ data: MaquinaRow[] }>('/orcamento-catalogo/maquinas'),
        api.get<{ data: ParametroRow[] }>('/orcamento-catalogo/parametros'),
        api.get<{ data: EstruturaRow[] }>('/orcamento-catalogo/estruturas'),
        api.get<{ data: AtivacaoData }>('/ativacao').catch(() => null),
        fiscalConsulta.produtoGrupos('MP').catch(() => ({ data: [] as ProdutoGrupo[] })),
      ]);
      setResumo(r.data);
      setPapeis(p.data);
      setAcabamentos(a.data.filmes ?? []);
      setCoeficientes(a.data.coeficientes ?? []);
      setGruposMp(grupos.data ?? []);
      setTrocas(t.data);
      setMaquinas(m.data);
      setParametros(params.data);
      setEstruturas(est.data);
      setAtivacao(at?.data ?? null);
    } catch (e) {
      setError(e instanceof Error ? e.message : 'Falha ao carregar catálogo');
    } finally {
      setLoading(false);
    }
  }, []);

  useEffect(() => {
    void load();
  }, [load]);

  const handleSeed = async () => {
    setSaving(true);
    setError('');
    setMessage('');
    try {
      await api.post('/orcamento-catalogo/seed', { force: false });
      setMessage('Itens ausentes completados com o modelo inicial (valores existentes preservados).');
      await load();
    } catch (e) {
      setError(fieldErrors(e));
    } finally {
      setSaving(false);
    }
  };

  const tabMeta = TABS.find((t) => t.id === tab)!;

  return (
    <>
      <PageHeader
        title="Catálogo do orçamento"
        description={
          <span className="page-header-desc__with-help">
            Preços e parâmetros do motor.
            <FormHelp label="Sobre o catálogo do orçamento">
              <p>
                Preços, perdas e parâmetros do motor desta empresa. Orçamentos já salvos
                mantêm o snapshot da época.
              </p>
            </FormHelp>
          </span>
        }
        actions={
          <div className="btn-row">
            <Link to="/orcamentos/como-calcula" className="btn btn-secondary">
              Como calcula
            </Link>
            <button
              type="button"
              className="btn btn-secondary"
              disabled={saving || loading}
              onClick={() => void handleSeed()}
            >
              Completar itens ausentes
            </button>
            {TAB_SEM_NOVO.includes(tab) ? null : (
              <button
                type="button"
                className="btn btn-primary"
                disabled={loading}
                onClick={() => setShowNew(true)}
              >
                Novo item
              </button>
            )}
            {tab === 'maquinas' && canWritePatrimonio ? (
              <Link to="/patrimonio/novo" className="btn btn-primary">
                Cadastrar máquina no patrimônio
              </Link>
            ) : null}
          </div>
        }
      />

      {message ? <div className="alert alert-success">{message}</div> : null}
      {error ? <div className="alert alert-error">{error}</div> : null}

      {ativacao?.origem === 'self_service' &&
      ativacao.passos.some((p) => p.id === 'catalogo' && !p.feito) ? (
        <div className="alert alert-warning ativacao-catalogo" role="status">
          <div>
            <strong>Modelo inicial desta empresa.</strong>
            <p>
              Papel, hora-máquina e facas já estão no catálogo para você orçar. Confira os preços —
              eles são desta empresa, não de outra conta.
            </p>
          </div>
          <button
            type="button"
            className="btn btn-primary"
            disabled={saving}
            onClick={() => {
              setSaving(true);
              setError('');
              void api
                .post<{ data: AtivacaoData }>('/ativacao/catalogo/conferir')
                .then((res) => {
                  setAtivacao(res.data);
                  setMessage('Catálogo conferido. Os próximos orçamentos usam estes preços.');
                })
                .catch((e) => setError(fieldErrors(e)))
                .finally(() => setSaving(false));
            }}
          >
            Estes são os meus preços
          </button>
        </div>
      ) : null}

      {resumo ? (
        <div className="card catalogo-resumo" style={{ marginBottom: '1rem' }}>
          <div className="card-body catalogo-resumo-grid">
            <div>
              <span>Preços</span>
              <strong>
                {resumo.fonte === 'database' ? 'Desta empresa' : 'Modelo inicial'}
              </strong>
            </div>
            <div>
              <span>Papéis</span>
              <strong>{resumo.papeis}</strong>
            </div>
            <div>
              <span>Acabamentos</span>
              <strong>{resumo.acabamentos}</strong>
            </div>
            <div>
              <span>Tipos troca</span>
              <strong>{resumo.tipos_troca}</strong>
            </div>
            <div>
              <span>Máquinas</span>
              <strong>{resumo.maquinas}</strong>
            </div>
            <div>
              <span>Matriz (R$/cm²)</span>
              <strong>
                {resumo.matriz_cm2 != null
                  ? Number(resumo.matriz_cm2).toLocaleString('pt-BR', {
                      minimumFractionDigits: 2,
                      maximumFractionDigits: 6,
                    })
                  : '—'}
              </strong>
            </div>
          </div>
          <p className="catalogo-nota">{resumo.nota}</p>
        </div>
      ) : null}

      <div className="tabs tabs-catalogo" role="tablist">
        {TABS.map((t) => (
          <button
            key={t.id}
            type="button"
            role="tab"
            className={`tab${tab === t.id ? ' active' : ''}`}
            aria-selected={tab === t.id}
            onClick={() => {
              setTab(t.id);
              setShowNew(false);
              setMessage('');
            }}
          >
            {t.label}
          </button>
        ))}
      </div>

      <div className="form-group__label-row" style={{ margin: '0.75rem 0' }}>
        <strong>{tabMeta.label}</strong>
        <FormHelp label={`Sobre ${tabMeta.label}`}>
          <p>{tabMeta.hint}</p>
        </FormHelp>
      </div>

      {loading ? (
        <p className="loading">Carregando…</p>
      ) : (
        <>
          {showNew && !TAB_SEM_NOVO.includes(tab) ? (
            <NewItemForm
              tab={tab as Exclude<TabId, 'matriz' | 'maquinas' | 'parametros' | 'perdas' | 'embalagem'>}
              gruposMp={gruposMp}
              onCancel={() => setShowNew(false)}
              onSaved={async (msg) => {
                setShowNew(false);
                setMessage(msg);
                await load();
              }}
              onError={setError}
            />
          ) : null}

          {tab === 'papeis' ? (
            <PapeisTable
              rows={papeis}
              onSaved={async (msg) => {
                setMessage(msg);
                await load();
              }}
              onError={setError}
            />
          ) : null}
          {tab === 'acabamentos' ? (
            <AcabamentosTable
              rows={acabamentos}
              coeficientes={coeficientes}
              onSaved={async (msg) => {
                setMessage(msg);
                await load();
              }}
              onError={setError}
            />
          ) : null}
          {tab === 'trocas' ? (
            <TrocasTable
              rows={trocas}
              onSaved={async (msg) => {
                setMessage(msg);
                await load();
              }}
              onError={setError}
            />
          ) : null}
          {tab === 'maquinas' ? (
            <MaquinasTable
              rows={maquinas}
              canSeePatrimonio={canSeePatrimonio}
              canWritePatrimonio={canWritePatrimonio}
              onSaved={async (msg) => {
                setMessage(msg);
                await load();
              }}
              onError={setError}
            />
          ) : null}
          {tab === 'parametros' || tab === 'perdas' || tab === 'embalagem' ? (
            <>
              {tab === 'perdas' ? (
                <>
                  <p className="catalogo-nota" style={{ margin: '0 0 0.75rem' }}>
                    Motor v4 (R6): acerto = (larg/100)×ml(cores)×colunas a partir da tabela oficial
                    PERDA DE ACERTO OK (`perda_papel_acerto_ml` no JSON). Os escalares abaixo
                    (perda_papel_0… / perda_acerto_m_*) são legado/fallback — não alteram o preço
                    enquanto a matriz de tinta estiver ativa.
                  </p>
                  <PerdaTrocaProdutoPanel
                    estruturas={estruturas}
                    onSaved={async (msg) => {
                      setMessage(msg);
                      await load();
                    }}
                    onError={setError}
                  />
                </>
              ) : null}
              <ParametrosGrupoPanel
                rows={parametros}
                grupos={GRUPO_POR_TAB[tab] ?? []}
                titulo={tabMeta.label}
                onSaved={async (msg) => {
                  setMessage(msg);
                  await load();
                }}
                onError={setError}
              />
            </>
          ) : null}
          {tab === 'tinta' ? (
            <TintaMatrizPanel
              estruturas={estruturas}
              onSaved={async (msg) => {
                setMessage(msg);
                await load();
              }}
              onError={setError}
            />
          ) : null}
          {tab === 'matriz' ? (
            <MatrizParametrosPanel
              rows={parametros}
              resumo={resumo}
              onSaved={async (msg) => {
                setMessage(msg);
                await load();
              }}
              onError={setError}
            />
          ) : null}
        </>
      )}
    </>
  );
}

const PAPEL_SORT = {
  codigo: (row: PapelRow) => row.codigo ?? '',
  nome: (row: PapelRow) => row.descricao || row.nome,
  preco_m2: (row: PapelRow) => (row.preco_m2 == null ? -1 : Number(row.preco_m2)),
  status: (row: PapelRow) => (row.ativo ? 'ATIVO' : 'INATIVO'),
};

function ParametrosGrupoPanel({
  rows,
  grupos,
  titulo,
  onSaved,
  onError,
}: {
  rows: ParametroRow[];
  grupos: string[];
  titulo: string;
  onSaved: (msg: string) => Promise<void>;
  onError: (msg: string) => void;
}) {
  const filtered = useMemo(
    () =>
      rows
        .filter((r) => r.grupo && grupos.includes(r.grupo))
        .slice()
        .sort((a, b) => a.ordem - b.ordem || a.chave.localeCompare(b.chave)),
    [rows, grupos],
  );
  const [drafts, setDrafts] = useState<Record<string, string>>({});
  const [savingKey, setSavingKey] = useState<string | null>(null);

  useEffect(() => {
    const next: Record<string, string> = {};
    for (const r of filtered) {
      next[r.chave] = String(r.valor);
    }
    setDrafts(next);
  }, [filtered]);

  const save = async (row: ParametroRow) => {
    const n = num(drafts[row.chave] ?? '');
    if (!Number.isFinite(n) || n < 0) {
      onError(`Informe um valor válido para ${row.rotulo} (≥ 0).`);
      return;
    }
    setSavingKey(row.chave);
    onError('');
    try {
      await api.put(`/orcamento-catalogo/parametros/${row.chave}`, { valor: n });
      await onSaved(`${row.rotulo} atualizado.`);
    } catch (e) {
      onError(fieldErrors(e));
    } finally {
      setSavingKey(null);
    }
  };

  const toggleAtivo = async (row: ParametroRow) => {
    setSavingKey(row.chave);
    onError('');
    try {
      await api.put(`/orcamento-catalogo/parametros/${row.chave}`, { ativo: !row.ativo });
      await onSaved(
        row.ativo
          ? `${row.rotulo} inativado — orçamentos usam o modelo padrão até reativar.`
          : `${row.rotulo} reativado.`,
      );
    } catch (e) {
      onError(fieldErrors(e));
    } finally {
      setSavingKey(null);
    }
  };

  if (filtered.length === 0) {
    return (
      <div className="card">
        <div className="card-body">
          <div className="empty-state">
            Nenhum parâmetro de {titulo.toLowerCase()} ainda. Use “Completar itens ausentes”.
          </div>
        </div>
      </div>
    );
  }

  return (
    <div className="card">
      <div className="card-body" style={{ display: 'grid', gap: '1rem' }}>
        <p className="catalogo-nota" style={{ margin: 0 }}>
          Estes valores alimentam o motor R1–R20 desta empresa. Inativar volta ao modelo inicial.
          Orçamentos já salvos mantêm o snapshot da época. A álgebra permanece fixa — só os
          coeficientes mudam.
        </p>
        <div className="table-wrap">
          <table className="data-table">
            <thead>
              <tr>
                <th>Parâmetro</th>
                <th>Valor</th>
                <th>Unidade</th>
                <th>Status</th>
                <th />
              </tr>
            </thead>
            <tbody>
              {filtered.map((row) => {
                const dirty =
                  Number((drafts[row.chave] ?? '').replace(',', '.')) !== Number(row.valor);
                const busy = savingKey === row.chave;
                return (
                  <tr key={row.chave}>
                    <td>
                      <strong>{row.rotulo}</strong>
                      <div className="field-note">{row.chave}</div>
                    </td>
                    <td>
                      <input
                        type="number"
                        min={0}
                        step="any"
                        value={drafts[row.chave] ?? ''}
                        disabled={busy || !row.ativo}
                        onChange={(e) =>
                          setDrafts((prev) => ({ ...prev, [row.chave]: e.target.value }))
                        }
                        style={{ maxWidth: '8rem' }}
                      />
                    </td>
                    <td>{row.unidade ?? '—'}</td>
                    <td>
                      <StatusPill status={row.ativo ? 'ATIVO' : 'INATIVO'} />
                    </td>
                    <td>
                      <div className="btn-row">
                        <button
                          type="button"
                          className="btn btn-primary btn-sm"
                          disabled={busy || !dirty || !row.ativo}
                          onClick={() => void save(row)}
                        >
                          {busy ? '…' : 'Salvar'}
                        </button>
                        <button
                          type="button"
                          className="btn btn-secondary btn-sm"
                          disabled={busy}
                          onClick={() => void toggleAtivo(row)}
                        >
                          {row.ativo ? 'Inativar' : 'Reativar'}
                        </button>
                      </div>
                    </td>
                  </tr>
                );
              })}
            </tbody>
          </table>
        </div>
      </div>
    </div>
  );
}

function estruturaPayload<T>(estruturas: EstruturaRow[], chave: string): T | null {
  const row = estruturas.find((e) => e.chave === chave);
  if (!row?.payload || typeof row.payload !== 'object') {
    return null;
  }
  return row.payload as T;
}

function TintaMatrizPanel({
  estruturas,
  onSaved,
  onError,
}: {
  estruturas: EstruturaRow[];
  onSaved: (msg: string) => Promise<void>;
  onError: (msg: string) => void;
}) {
  const source = estruturaPayload<TintaMatrizPayload>(estruturas, 'tinta_matriz');
  const [thresholds, setThresholds] = useState<number[]>(source?.thresholds ?? []);
  const [rates, setRates] = useState<Record<string, number[]>>(source?.rates ?? {});
  const [saving, setSaving] = useState(false);

  useEffect(() => {
    const s = estruturaPayload<TintaMatrizPayload>(estruturas, 'tinta_matriz');
    if (s) {
      setThresholds(s.thresholds);
      setRates(s.rates);
    }
  }, [estruturas]);

  const updateRate = (col: string, idx: number, raw: string) => {
    const n = num(raw);
    if (!Number.isFinite(n) || n < 0) {
      return;
    }
    setRates((prev) => {
      const colRates = [...(prev[col] ?? thresholds.map(() => 0))];
      colRates[idx] = n;
      return { ...prev, [col]: colRates };
    });
  };

  const cols = colunasTintaMatriz(rates);

  const save = async () => {
    setSaving(true);
    onError('');
    try {
      // Preserva colunas extras já no payload; garante canônicas rv8.
      const payload: TintaMatrizPayload = {
        thresholds,
        rates: Object.fromEntries(
          cols.map((col) => [col, rates[col] ?? thresholds.map(() => 0)]),
        ),
      };
      await api.put('/orcamento-catalogo/estruturas/tinta_matriz', { payload });
      await onSaved('Matriz de tinta (rv8) atualizada.');
    } catch (e) {
      onError(fieldErrors(e));
    } finally {
      setSaving(false);
    }
  };

  if (thresholds.length === 0) {
    return (
      <div className="card">
        <div className="card-body empty-state">
          Matriz TINTA (2) ausente — use “Completar itens ausentes” ou sincronize o catálogo rv8.
        </div>
      </div>
    );
  }

  return (
    <div className="card" style={{ marginBottom: '1rem' }}>
      <div className="card-body" style={{ display: 'grid', gap: '1rem' }}>
        <p className="catalogo-nota" style={{ margin: 0 }}>
          Planilha oficial rv8 · aba TINTA (2). Motor v4: R$/m² por faixa MTS × coluna de cores
          (1–8 e 4.1; na UI de orçamento, 4V = 4.1). Salvar não remove colunas extras já gravadas.
        </p>
        <div className="table-wrap">
          <table className="data-table">
            <thead>
              <tr>
                <th>Faixa MTS (até m²)</th>
                {cols.map((c) => (
                  <th key={c}>{c === '4.1' ? '4.1 (4V)' : `${c} cor(es)`}</th>
                ))}
              </tr>
            </thead>
            <tbody>
              {thresholds.map((t, idx) => (
                <tr key={`${t}-${idx}`}>
                  <td>{t}</td>
                  {cols.map((col) => (
                    <td key={col}>
                      <input
                        type="number"
                        min={0}
                        step="0.0001"
                        value={rates[col]?.[idx] ?? ''}
                        disabled={saving}
                        onChange={(e) => updateRate(col, idx, e.target.value)}
                        style={{ maxWidth: '5.5rem' }}
                      />
                    </td>
                  ))}
                </tr>
              ))}
            </tbody>
          </table>
        </div>
        <div className="btn-row">
          <button type="button" className="btn btn-primary btn-sm" disabled={saving} onClick={() => void save()}>
            {saving ? 'Salvando…' : 'Salvar matriz de tinta'}
          </button>
        </div>
      </div>
    </div>
  );
}

function PerdaTrocaProdutoPanel({
  estruturas,
  onSaved,
  onError,
}: {
  estruturas: EstruturaRow[];
  onSaved: (msg: string) => Promise<void>;
  onError: (msg: string) => void;
}) {
  const [drafts, setDrafts] = useState<Record<string, string>>({});
  const [saving, setSaving] = useState(false);

  useEffect(() => {
    const src = estruturaPayload<PerdaTrocaPayload>(estruturas, 'perda_troca_m2_fator') ?? {};
    const next: Record<string, string> = {};
    for (const c of CORES_TROCA_PRODUTO) {
      next[c] = src[c] != null ? String(src[c]) : '0';
    }
    setDrafts(next);
  }, [estruturas]);

  const save = async () => {
    const payload: PerdaTrocaPayload = {};
    for (const c of CORES_TROCA_PRODUTO) {
      const n = num(drafts[c] ?? '');
      if (!Number.isFinite(n) || n < 0) {
        onError(`Fator inválido para ${c} cores.`);
        return;
      }
      payload[c] = n;
    }
    setSaving(true);
    onError('');
    try {
      await api.put('/orcamento-catalogo/estruturas/perda_troca_m2_fator', { payload });
      await onSaved('Fatores de troca produto (legado) gravados — sem efeito no motor v4.');
    } catch (e) {
      onError(fieldErrors(e));
    } finally {
      setSaving(false);
    }
  };

  return (
    <div className="card" style={{ marginBottom: '1rem' }}>
      <div className="card-body" style={{ display: 'grid', gap: '1rem' }}>
        <h3 style={{ margin: 0, fontSize: '1rem', color: 'var(--navy)' }}>Troca produto (legado)</h3>
        <p className="catalogo-nota" style={{ margin: 0 }}>
          Motor v4 (R5b): perda = (larg/100)×colunas×7×(modelos−1) — constante estrutural, não
          esta tabela. Os fatores abaixo ficam no catálogo só para auditoria/legado; não alteram
          o preço no motor atual.
        </p>
        <div className="table-wrap">
          <table className="data-table">
            <thead>
              <tr>
                <th>Cores</th>
                <th>Fator m²</th>
              </tr>
            </thead>
            <tbody>
              {CORES_TROCA_PRODUTO.map((c) => (
                <tr key={c}>
                  <td>{c}</td>
                  <td>
                    <input
                      type="number"
                      min={0}
                      step="0.0001"
                      value={drafts[c] ?? ''}
                      disabled={saving}
                      onChange={(e) => setDrafts((prev) => ({ ...prev, [c]: e.target.value }))}
                      style={{ maxWidth: '8rem' }}
                    />
                  </td>
                </tr>
              ))}
            </tbody>
          </table>
        </div>
        <div className="btn-row">
          <button type="button" className="btn btn-primary btn-sm" disabled={saving} onClick={() => void save()}>
            {saving ? 'Salvando…' : 'Salvar troca produto'}
          </button>
        </div>
      </div>
    </div>
  );
}


function MatrizParametrosPanel({
  rows,
  resumo,
  onSaved,
  onError,
}: {
  rows: ParametroRow[];
  resumo: OrcCatalogoResumo | null;
  onSaved: (msg: string) => Promise<void>;
  onError: (msg: string) => void;
}) {
  const matriz = rows.find((r) => r.chave === 'matriz_cm2') ?? null;
  const [valor, setValor] = useState(
    matriz != null ? String(matriz.valor) : resumo?.matriz_cm2 != null ? String(resumo.matriz_cm2) : '0.28',
  );
  const [saving, setSaving] = useState(false);

  useEffect(() => {
    if (matriz) {
      setValor(String(matriz.valor));
    } else if (resumo?.matriz_cm2 != null) {
      setValor(String(resumo.matriz_cm2));
    }
  }, [matriz, resumo?.matriz_cm2]);

  const dirty = matriz != null && Number(valor.replace(',', '.')) !== Number(matriz.valor);

  const save = async () => {
    if (!matriz) {
      onError('Tarifa de matriz ainda não criada. Use “Completar itens ausentes”.');
      return;
    }
    const n = num(valor);
    if (!Number.isFinite(n) || n < 0) {
      onError('Informe um R$/cm² válido (≥ 0).');
      return;
    }
    setSaving(true);
    onError('');
    try {
      await api.put(`/orcamento-catalogo/parametros/${matriz.chave}`, { valor: n });
      await onSaved(`Matriz atualizada para R$ ${n.toLocaleString('pt-BR', { minimumFractionDigits: 2, maximumFractionDigits: 6 })}/cm².`);
    } catch (e) {
      onError(fieldErrors(e));
    } finally {
      setSaving(false);
    }
  };

  return (
    <div className="card">
      <div className="card-body" style={{ display: 'grid', gap: '1rem', maxWidth: '32rem' }}>
        <p className="catalogo-nota" style={{ margin: 0 }}>
          Fórmula: ((Z × 3,175 ÷ 10) + 4) × (largura × colunas + 4) × cores × R$/cm², depois
          arredonda para cima em R$ 1. Cobrado só no 1º pedido (chave ainda não paga).
        </p>
        {!matriz ? (
          <div className="empty-state">
            Nenhuma tarifa de matriz ainda. Use “Completar itens ausentes”.
          </div>
        ) : (
          <>
            <div className="form-group">
              <label>
                {matriz.rotulo} ({matriz.unidade ?? 'R$/cm²'}) *
              </label>
              <input
                type="number"
                min={0}
                step="0.01"
                value={valor}
                onChange={(e) => setValor(e.target.value)}
                disabled={saving || !matriz.ativo}
              />
              <span className="field-note">
                {resumo?.matriz_cm2_fonte === 'database'
                  ? 'Tarifa desta empresa'
                  : 'Modelo inicial — edite e salve para gravar nesta empresa'}
                {!matriz.ativo ? ' · inativa (orçamentos usam o modelo padrão)' : ''}
              </span>
            </div>
            <div className="btn-row">
              <button
                type="button"
                className="btn btn-primary"
                disabled={saving || !dirty || !matriz.ativo}
                onClick={() => void save()}
              >
                {saving ? 'Salvando…' : 'Salvar tarifa'}
              </button>
              <button
                type="button"
                className="btn btn-secondary"
                disabled={saving}
                onClick={() => {
                  void (async () => {
                    setSaving(true);
                    onError('');
                    try {
                      await api.put(`/orcamento-catalogo/parametros/${matriz.chave}`, {
                        ativo: !matriz.ativo,
                      });
                      await onSaved(
                        matriz.ativo
                          ? 'Matriz inativada — orçamentos voltam ao modelo padrão até reativar.'
                          : 'Matriz reativada no catálogo.',
                      );
                    } catch (e) {
                      onError(fieldErrors(e));
                    } finally {
                      setSaving(false);
                    }
                  })();
                }}
              >
                {matriz.ativo ? 'Inativar' : 'Reativar'}
              </button>
            </div>
          </>
        )}
      </div>
    </div>
  );
}

function rotuloGrupoMp(g: ProdutoGrupo): string {
  return `${g.codigo} — ${g.nome}`;
}

function GrupoMpSelect({
  value,
  grupos,
  disabled,
  onChange,
}: {
  value: number | null;
  grupos: ProdutoGrupo[];
  disabled?: boolean;
  onChange: (grupoId: number | null) => void;
}) {
  return (
    <>
      <select
        value={value ?? ''}
        disabled={disabled}
        aria-label="Grupo de matéria-prima"
        onChange={(e) => onChange(e.target.value ? Number(e.target.value) : null)}
      >
        <option value="">Sem grupo</option>
        {grupos.map((g) => (
          <option key={g.id} value={g.id}>
            {rotuloGrupoMp(g)}
          </option>
        ))}
      </select>
      {value == null ? (
        <span className="field-note" style={{ display: 'block' }}>
          Sem grupo, a ordem não escolhe bobina.
        </span>
      ) : null}
    </>
  );
}

function PapeisTable({
  rows,
  onSaved,
  onError,
}: {
  rows: PapelRow[];
  onSaved: (msg: string) => Promise<void>;
  onError: (msg: string) => void;
}) {
  const { sorted, sorts, sortKey, sortDir, requestSort } = useTableSort(rows, PAPEL_SORT);

  return (
    <div className="card">
      <div className="table-wrap">
        {rows.length === 0 ? (
          <div className="empty-state">Nenhum papel ou filme ativo (MP-PAP, MP-FLM) nesta empresa.</div>
        ) : (
          <table className="data-table">
            <thead>
              <tr>
                <SortableTh column="codigo" sorts={sorts} sortKey={sortKey} sortDir={sortDir} onSort={requestSort}>
                  Código
                </SortableTh>
                <SortableTh column="nome" sorts={sorts} sortKey={sortKey} sortDir={sortDir} onSort={requestSort}>
                  Descrição
                </SortableTh>
                <th>Grupo</th>
                <SortableTh column="preco_m2" sorts={sorts} sortKey={sortKey} sortDir={sortDir} onSort={requestSort}>
                  R$/m²
                </SortableTh>
                <SortableTh column="status" sorts={sorts} sortKey={sortKey} sortDir={sortDir} onSort={requestSort}>
                  Status
                </SortableTh>
                <th />
              </tr>
            </thead>
            <tbody>
              {sorted.map((row) => (
                <PapelEditRow key={row.id} row={row} onSaved={onSaved} onError={onError} />
              ))}
            </tbody>
          </table>
        )}
      </div>
    </div>
  );
}

function PapelEditRow({
  row,
  onSaved,
  onError,
}: {
  row: PapelRow;
  onSaved: (msg: string) => Promise<void>;
  onError: (msg: string) => void;
}) {
  const [preco, setPreco] = useState(row.preco_m2 == null ? '' : String(row.preco_m2));
  const [saving, setSaving] = useState(false);
  useEffect(() => setPreco(row.preco_m2 == null ? '' : String(row.preco_m2)), [row.preco_m2]);
  const informado = preco.trim() === '' ? null : num(preco);
  const dirty = informado !== row.preco_m2 && !(Number.isNaN(informado) && preco.trim() !== '');

  const save = async () => {
    setSaving(true);
    onError('');
    try {
      await api.put(`/orcamento-catalogo/papeis/${row.id}`, {
        preco_m2: preco.trim() === '' ? null : num(preco),
      });
      await onSaved(`Papel “${row.codigo ?? row.nome}” atualizado.`);
    } catch (e) {
      onError(fieldErrors(e));
    } finally {
      setSaving(false);
    }
  };

  return (
    <tr className={row.ativo ? undefined : 'row-inactive'}>
      <td>
        <strong>{row.codigo}</strong>
      </td>
      <td>{row.descricao || row.nome}</td>
      <td>{row.grupo ? `${row.grupo.codigo}` : '—'}</td>
      <td>
        <input
          type="number"
          step="0.0001"
          min="0"
          className="input-compact"
          value={preco}
          placeholder="Sem preço"
          disabled={saving}
          onChange={(e) => setPreco(e.target.value)}
        />
      </td>
      <td>
        <StatusPill status={row.preco_m2 == null ? 'SEM PREÇO' : row.ativo ? 'ATIVO' : 'INATIVO'} />
      </td>
      <td>
        <button
          type="button"
          className="btn btn-primary btn-sm"
          disabled={saving || !dirty || (preco.trim() !== '' && Number.isNaN(num(preco)))}
          onClick={() => void save()}
        >
          Salvar
        </button>
      </td>
    </tr>
  );
}

const ACABAMENTO_SORT = {
  codigo: (row: AcabamentoRow) => row.codigo ?? '',
  nome: (row: AcabamentoRow) => row.descricao || row.nome,
  preco_m2: (row: AcabamentoRow) => (row.preco_m2 == null ? -1 : Number(row.preco_m2)),
  perda_m2: (row: AcabamentoRow) => Number(row.perda_m2),
  status: (row: AcabamentoRow) => (row.ativo ? 'ATIVO' : 'INATIVO'),
};

function AcabamentosTable({
  rows,
  coeficientes,
  onSaved,
  onError,
}: {
  rows: AcabamentoRow[];
  coeficientes: AcabamentoRow[];
  onSaved: (msg: string) => Promise<void>;
  onError: (msg: string) => void;
}) {
  const { sorted, sorts, sortKey, sortDir, requestSort } = useTableSort(rows, ACABAMENTO_SORT);

  return (
    <>
      <div className="card">
        <div className="table-wrap">
          {rows.length === 0 ? (
            <div className="empty-state">Nenhuma laminação ou cold ativo (MP-LAM, MP-CLD) nesta empresa.</div>
          ) : (
            <table className="data-table">
              <thead>
                <tr>
                  <SortableTh column="codigo" sorts={sorts} sortKey={sortKey} sortDir={sortDir} onSort={requestSort}>
                    Código
                  </SortableTh>
                  <SortableTh column="nome" sorts={sorts} sortKey={sortKey} sortDir={sortDir} onSort={requestSort}>
                    Descrição
                  </SortableTh>
                  <th>Grupo</th>
                  <SortableTh column="preco_m2" sorts={sorts} sortKey={sortKey} sortDir={sortDir} onSort={requestSort}>
                    R$/m²
                  </SortableTh>
                  <th>Com cola</th>
                  <SortableTh column="perda_m2" sorts={sorts} sortKey={sortKey} sortDir={sortDir} onSort={requestSort}>
                    Perda m²
                  </SortableTh>
                  <th />
                </tr>
              </thead>
              <tbody>
                {sorted.map((row) => (
                  <AcabamentoEditRow key={row.id} row={row} modo="filme" onSaved={onSaved} onError={onError} />
                ))}
              </tbody>
            </table>
          )}
        </div>
      </div>
      {coeficientes.length > 0 ? (
        <div className="card">
          <div className="table-wrap">
            <p className="field-note">
              Coeficientes do motor. Verniz soma na laminação. Cold sem preço próprio usa o preço pronto. Rebobinação não aparece no orçamento.
            </p>
            <table className="data-table">
              <thead>
                <tr>
                  <th>Coeficiente</th>
                  <th>R$/m²</th>
                  <th>Perda m²</th>
                  <th />
                </tr>
              </thead>
              <tbody>
                {coeficientes.map((row) => (
                  <AcabamentoEditRow key={row.id} row={row} modo="coeficiente" onSaved={onSaved} onError={onError} />
                ))}
              </tbody>
            </table>
          </div>
        </div>
      ) : null}
    </>
  );
}

function AcabamentoEditRow({
  row,
  modo,
  onSaved,
  onError,
}: {
  row: AcabamentoRow;
  modo: 'filme' | 'coeficiente';
  onSaved: (msg: string) => Promise<void>;
  onError: (msg: string) => void;
}) {
  const [preco, setPreco] = useState(row.preco_m2 == null ? '' : String(row.preco_m2));
  const [cola, setCola] = useState(row.preco_cola_m2 == null ? '' : String(row.preco_cola_m2));
  const [perda, setPerda] = useState(String(row.perda_m2));
  const [saving, setSaving] = useState(false);
  useEffect(() => {
    setPreco(row.preco_m2 == null ? '' : String(row.preco_m2));
    setCola(row.preco_cola_m2 == null ? '' : String(row.preco_cola_m2));
    setPerda(String(row.perda_m2));
  }, [row.preco_m2, row.preco_cola_m2, row.perda_m2]);

  const precoValor = preco.trim() === '' ? null : num(preco);
  const colaValor = cola.trim() === '' ? null : num(cola);
  const dirty =
    precoValor !== row.preco_m2 ||
    (modo === 'filme' && row.eh_cold && colaValor !== (row.preco_cola_m2 ?? null)) ||
    num(perda) !== row.perda_m2;

  const save = async (patch?: { ativo: boolean }) => {
    setSaving(true);
    onError('');
    try {
      await api.put(`/orcamento-catalogo/acabamentos/${row.id}`, patch ?? {
        preco_m2: preco.trim() === '' ? null : num(preco),
        preco_cola_m2: row.eh_cold ? (cola.trim() === '' ? null : num(cola)) : null,
        perda_m2: num(perda),
      });
      await onSaved(`Acabamento “${row.codigo || row.nome}” atualizado.`);
    } catch (e) {
      onError(fieldErrors(e));
    } finally {
      setSaving(false);
    }
  };

  return (
    <tr className={row.ativo ? undefined : 'row-inactive'}>
      {modo === 'filme' ? (
        <>
          <td>
            <strong>{row.codigo}</strong>
          </td>
          <td>{row.descricao || row.nome}</td>
          <td>{row.grupo?.codigo ?? '—'}</td>
        </>
      ) : (
        <td>
          <strong>{row.nome}</strong>
          {row.eh_rebobinacao ? (
            <span className="field-note" style={{ display: 'block' }}>
              Uso interno de rebobinação — não aparece no orçamento
            </span>
          ) : null}
        </td>
      )}
      <td>
        <input
          type="number"
          step="0.0001"
          min="0"
          className="input-compact"
          value={preco}
          placeholder={row.eh_cold ? 'Preço pronto' : 'Sem preço'}
          disabled={saving}
          onChange={(e) => setPreco(e.target.value)}
        />
      </td>
      {modo === 'filme' ? (
        <td>
          {row.eh_cold ? (
            <input
              type="number"
              step="0.0001"
              min="0"
              className="input-compact"
              value={cola}
              placeholder="Preço pronto"
              disabled={saving}
              onChange={(e) => setCola(e.target.value)}
            />
          ) : (
            '—'
          )}
        </td>
      ) : null}
      <td>
        <input
          type="number"
          step="0.0001"
          min="0"
          className="input-compact"
          value={perda}
          disabled={saving}
          onChange={(e) => setPerda(e.target.value)}
        />
      </td>
      <td>
        <div className="btn-row">
          <button
            type="button"
            className="btn btn-primary btn-sm"
            disabled={
              saving ||
              !dirty ||
              (preco.trim() !== '' && Number.isNaN(num(preco))) ||
              (row.eh_cold && cola.trim() !== '' && Number.isNaN(num(cola))) ||
              Number.isNaN(num(perda))
            }
            onClick={() => void save()}
          >
            Salvar
          </button>
          {modo === 'coeficiente' ? (
            <button
              type="button"
              className="btn btn-secondary btn-sm"
              disabled={saving}
              onClick={() => void save({ ativo: !row.ativo })}
            >
              {row.ativo ? 'Inativar' : 'Reativar'}
            </button>
          ) : null}
        </div>
      </td>
    </tr>
  );
}

const TROCA_SORT = {
  tipo: (row: TipoTrocaRow) => row.tipo,
  tempo_min: (row: TipoTrocaRow) => Number(row.tempo_min),
  tempo_h: (row: TipoTrocaRow) => Number(row.tempo_h),
  status: (row: TipoTrocaRow) => (row.ativo ? 'ATIVO' : 'INATIVO'),
};

function TrocasTable({
  rows,
  onSaved,
  onError,
}: {
  rows: TipoTrocaRow[];
  onSaved: (msg: string) => Promise<void>;
  onError: (msg: string) => void;
}) {
  const { sorted, sorts, sortKey, sortDir, requestSort } = useTableSort(rows, TROCA_SORT);

  return (
    <div className="card">
      <div className="card-body" style={{ paddingBottom: 0 }}>
        <p className="catalogo-nota" style={{ margin: 0 }}>
          Tempo de parada alimenta a guia/OP. Em <strong>PRETO INTEIRO</strong> o valor
          comercial da troca no ORC é estrutural: (modelos − 1) × (cromia ÷ 4) — mesma
          geometria da matriz; não edita aqui.
        </p>
      </div>
      <div className="table-wrap">
        {rows.length === 0 ? (
          <div className="empty-state">Nenhum tipo de troca cadastrado.</div>
        ) : (
          <table className="data-table">
            <thead>
              <tr>
                <SortableTh column="tipo" sorts={sorts} sortKey={sortKey} sortDir={sortDir} onSort={requestSort}>
                  Tipo
                </SortableTh>
                <SortableTh column="tempo_min" sorts={sorts} sortKey={sortKey} sortDir={sortDir} onSort={requestSort}>
                  Minutos
                </SortableTh>
                <SortableTh column="tempo_h" sorts={sorts} sortKey={sortKey} sortDir={sortDir} onSort={requestSort}>
                  Horas
                </SortableTh>
                <SortableTh column="status" sorts={sorts} sortKey={sortKey} sortDir={sortDir} onSort={requestSort}>
                  Status
                </SortableTh>
                <th />
              </tr>
            </thead>
            <tbody>
              {sorted.map((row) => (
                <TrocaEditRow key={row.id} row={row} onSaved={onSaved} onError={onError} />
              ))}
            </tbody>
          </table>
        )}
      </div>
    </div>
  );
}

function TrocaEditRow({
  row,
  onSaved,
  onError,
}: {
  row: TipoTrocaRow;
  onSaved: (msg: string) => Promise<void>;
  onError: (msg: string) => void;
}) {
  const [min, setMin] = useState(String(row.tempo_min));
  const [saving, setSaving] = useState(false);
  useEffect(() => setMin(String(row.tempo_min)), [row.tempo_min]);

  const save = async (patch: Partial<{ tempo_min: number; ativo: boolean }>) => {
    setSaving(true);
    onError('');
    try {
      await api.put(`/orcamento-catalogo/tipos-troca/${row.id}`, patch);
      await onSaved(`Tipo troca “${row.tipo}” atualizado.`);
    } catch (e) {
      onError(fieldErrors(e));
    } finally {
      setSaving(false);
    }
  };

  return (
    <tr className={row.ativo ? undefined : 'row-inactive'}>
      <td>
        <strong>{row.tipo}</strong>
      </td>
      <td>
        <input
          type="number"
          step="0.01"
          min="0"
          className="input-compact"
          value={min}
          disabled={saving}
          onChange={(e) => setMin(e.target.value)}
        />
      </td>
      <td>
        <span className="mono-soft">{row.tempo_h.toFixed(4)} h</span>
      </td>
      <td>
        <StatusPill status={row.ativo ? 'ATIVO' : 'INATIVO'} />
      </td>
      <td>
        <div className="btn-row">
          <button
            type="button"
            className="btn btn-primary btn-sm"
            disabled={saving || num(min) === row.tempo_min || Number.isNaN(num(min))}
            onClick={() => void save({ tempo_min: num(min) })}
          >
            Salvar
          </button>
          <button
            type="button"
            className="btn btn-secondary btn-sm"
            disabled={saving}
            onClick={() => void save({ ativo: !row.ativo })}
          >
            {row.ativo ? 'Inativar' : 'Reativar'}
          </button>
        </div>
      </td>
    </tr>
  );
}

const MAQUINA_SORT_BASE = {
  nome: (row: MaquinaRow) => row.nome,
  patrimonio: (row: MaquinaRow) => (row.bens_vinculados ?? []).length,
  status: (row: MaquinaRow) => (row.ativo ? 'ATIVO' : 'INATIVO'),
};

function MaquinasTable({
  rows,
  canSeePatrimonio,
  canWritePatrimonio,
  onSaved,
  onError,
}: {
  rows: MaquinaRow[];
  canSeePatrimonio: boolean;
  canWritePatrimonio: boolean;
  onSaved: (msg: string) => Promise<void>;
  onError: (msg: string) => void;
}) {
  const coresCols = useMemo(() => {
    const set = new Set<string>(CORES_PADRAO);
    for (const m of rows) {
      Object.keys(m.tarifas).forEach((c) => set.add(c));
    }
    return Array.from(set).sort((a, b) => {
      const ia = CORES_PADRAO.indexOf(a);
      const ib = CORES_PADRAO.indexOf(b);
      if (ia >= 0 && ib >= 0) return ia - ib;
      if (ia >= 0) return -1;
      if (ib >= 0) return 1;
      return a.localeCompare(b, 'pt-BR', { numeric: true });
    });
  }, [rows]);

  const sortGetters = useMemo(() => {
    const g: Record<string, (row: MaquinaRow) => string | number | null> = { ...MAQUINA_SORT_BASE };
    for (const c of coresCols) {
      g[`tarifa_${c}`] = (row) =>
        row.tarifas[c] != null ? Number(row.tarifas[c]) : null;
    }
    return g;
  }, [coresCols]);

  const { sorted, sorts, sortKey, sortDir, requestSort } = useTableSort(rows, sortGetters);

  return (
    <div className="card">
      <div className="card-body" style={{ paddingBottom: 0 }}>
        <p style={{ margin: '0 0 0.75rem', fontSize: '0.9rem', color: 'var(--text-muted)' }}>
          Cada linha é um <strong>grupo de tarifa</strong> (R$/h), não um ativo. A máquina física
          cadastra-se em{' '}
          {canSeePatrimonio ? <Link to="/patrimonio">Patrimônio</Link> : 'Patrimônio'}. Duas
          impressoras da mesma classe compartilham o grupo.{' '}
          {canWritePatrimonio ? (
            <Link to="/patrimonio/novo">Cadastrar bem</Link>
          ) : (
            'Quem gera o grupo novo é o cadastro do bem.'
          )}
        </p>
      </div>
      <div className="table-wrap table-wrap-scroll">
        {rows.length === 0 ? (
          <div className="empty-state">
            Nenhum grupo de hora-máquina. Cadastre a máquina no patrimônio ou use “Completar itens
            ausentes”.
          </div>
        ) : (
          <table className="data-table data-table-tarifas">
            <thead>
              <tr>
                <SortableTh column="nome" sorts={sorts} sortKey={sortKey} sortDir={sortDir} onSort={requestSort}>
                  Grupo
                </SortableTh>
                {coresCols.map((c) => (
                  <SortableTh
                    key={c}
                    column={`tarifa_${c}`}
                    sorts={sorts} sortKey={sortKey}
                    sortDir={sortDir}
                    onSort={requestSort}
                    label={`Tarifa ${c} cores`}
                  >
                    <span title={`Cores ${c}`}>{c}c</span>
                  </SortableTh>
                ))}
                <SortableTh column="patrimonio" sorts={sorts} sortKey={sortKey} sortDir={sortDir} onSort={requestSort}>
                  Patrimônio
                </SortableTh>
                <SortableTh column="status" sorts={sorts} sortKey={sortKey} sortDir={sortDir} onSort={requestSort}>
                  Status
                </SortableTh>
                <th />
              </tr>
            </thead>
            <tbody>
              {sorted.map((row) => (
                <MaquinaEditRow
                  key={row.id}
                  row={row}
                  coresCols={coresCols}
                  canSeePatrimonio={canSeePatrimonio}
                  canWritePatrimonio={canWritePatrimonio}
                  onSaved={onSaved}
                  onError={onError}
                />
              ))}
            </tbody>
          </table>
        )}
      </div>
    </div>
  );
}

function MaquinaEditRow({
  row,
  coresCols,
  canSeePatrimonio,
  canWritePatrimonio,
  onSaved,
  onError,
}: {
  row: MaquinaRow;
  coresCols: string[];
  canSeePatrimonio: boolean;
  canWritePatrimonio: boolean;
  onSaved: (msg: string) => Promise<void>;
  onError: (msg: string) => void;
}) {
  const [tarifas, setTarifas] = useState<Record<string, string>>(() => {
    const o: Record<string, string> = {};
    for (const c of coresCols) {
      o[c] = row.tarifas[c] != null ? String(row.tarifas[c]) : '';
    }
    return o;
  });
  const [saving, setSaving] = useState(false);

  useEffect(() => {
    const o: Record<string, string> = {};
    for (const c of coresCols) {
      o[c] = row.tarifas[c] != null ? String(row.tarifas[c]) : '';
    }
    setTarifas(o);
  }, [row, coresCols]);

  const buildTarifas = (): Record<string, number> | null => {
    const out: Record<string, number> = {};
    for (const [c, v] of Object.entries(tarifas)) {
      if (v.trim() === '') continue;
      const n = num(v);
      if (Number.isNaN(n)) return null;
      out[c] = n;
    }
    return out;
  };

  const dirty = useMemo(() => {
    const built = buildTarifas();
    if (!built) return false;
    const keys = new Set([...Object.keys(built), ...Object.keys(row.tarifas)]);
    for (const k of keys) {
      if ((built[k] ?? null) !== (row.tarifas[k] ?? null)) return true;
    }
    return false;
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [tarifas, row.tarifas]);

  const save = async (patch: { tarifas?: Record<string, number>; ativo?: boolean }) => {
    setSaving(true);
    onError('');
    try {
      await api.put(`/orcamento-catalogo/maquinas/${row.id}`, patch);
      await onSaved(`Grupo “${row.nome}” atualizado.`);
    } catch (e) {
      onError(fieldErrors(e));
    } finally {
      setSaving(false);
    }
  };

  const bens = row.bens_vinculados ?? [];

  return (
    <tr className={row.ativo ? undefined : 'row-inactive'}>
      <td>
        <strong>{row.nome}</strong>
      </td>
      {coresCols.map((c) => (
        <td key={c}>
          <input
            type="number"
            step="0.01"
            min="0"
            className="input-compact input-tarifa"
            value={tarifas[c] ?? ''}
            disabled={saving}
            placeholder="—"
            onChange={(e) => setTarifas((prev) => ({ ...prev, [c]: e.target.value }))}
          />
        </td>
      ))}
      <td>
        {bens.length === 0 ? (
          canWritePatrimonio ? (
            <Link to="/patrimonio/novo" style={{ fontSize: '0.85rem', whiteSpace: 'nowrap' }}>
              Cadastrar bem
            </Link>
          ) : (
            <span style={{ color: 'var(--text-muted)', fontSize: '0.85rem' }}>sem bem</span>
          )
        ) : (
          <div style={{ display: 'flex', flexDirection: 'column', gap: '0.2rem' }}>
            {bens.map((b) =>
              canSeePatrimonio ? (
                <Link
                  key={b.id}
                  to={`/patrimonio/${b.id}`}
                  title={`${b.descricao} · ${bemStatusLabel(b.status)}`}
                  style={{ fontSize: '0.85rem', whiteSpace: 'nowrap' }}
                >
                  {b.codigo}
                </Link>
              ) : (
                <span
                  key={b.id}
                  title={`${b.descricao} · ${bemStatusLabel(b.status)}`}
                  style={{ fontSize: '0.85rem' }}
                >
                  {b.codigo}
                </span>
              ),
            )}
          </div>
        )}
      </td>
      <td>
        <StatusPill status={row.ativo ? 'ATIVO' : 'INATIVO'} />
      </td>
      <td>
        <div className="btn-row">
          <button
            type="button"
            className="btn btn-primary btn-sm"
            disabled={saving || !dirty || buildTarifas() === null}
            onClick={() => {
              const t = buildTarifas();
              if (t) void save({ tarifas: t });
            }}
          >
            {saving ? '…' : 'Salvar'}
          </button>
          <button
            type="button"
            className="btn btn-secondary btn-sm"
            disabled={saving}
            onClick={() => void save({ ativo: !row.ativo })}
          >
            {row.ativo ? 'Inativar' : 'Reativar'}
          </button>
        </div>
      </td>
    </tr>
  );
}

function NewItemForm({
  tab,
  gruposMp,
  onCancel,
  onSaved,
  onError,
}: {
  tab: Exclude<TabId, 'matriz' | 'maquinas' | 'parametros' | 'perdas' | 'embalagem'>;
  gruposMp: ProdutoGrupo[];
  onCancel: () => void;
  onSaved: (msg: string) => Promise<void>;
  onError: (msg: string) => void;
}) {
  const [nome, setNome] = useState('');
  const [grupoId, setGrupoId] = useState<number | null>(null);
  const [preco, setPreco] = useState('');
  const [perda, setPerda] = useState('0');
  const [tempoMin, setTempoMin] = useState('0');
  const [saving, setSaving] = useState(false);

  const title =
    tab === 'papeis'
      ? 'Novo papel'
      : tab === 'acabamentos'
        ? 'Novo acabamento'
        : tab === 'trocas'
          ? 'Novo tipo de troca'
          : 'Novo item';

  const handleSubmit = async (e: FormEvent) => {
    e.preventDefault();
    setSaving(true);
    onError('');
    try {
      if (tab === 'papeis') {
        await api.post('/orcamento-catalogo/papeis', {
          nome: nome.trim(),
          grupo_id: grupoId,
          preco_m2: num(preco),
        });
        await onSaved(`Papel “${nome.trim()}” criado.`);
      } else if (tab === 'acabamentos') {
        await api.post('/orcamento-catalogo/acabamentos', {
          nome: nome.trim(),
          grupo_id: grupoId,
          preco_m2: num(preco),
          perda_m2: num(perda),
        });
        await onSaved(`Acabamento “${nome.trim()}” criado.`);
      } else if (tab === 'trocas') {
        await api.post('/orcamento-catalogo/tipos-troca', {
          tipo: nome.trim(),
          tempo_min: num(tempoMin),
        });
        await onSaved(`Tipo troca “${nome.trim()}” criado.`);
      }
    } catch (err) {
      onError(fieldErrors(err));
    } finally {
      setSaving(false);
    }
  };

  return (
    <div className="card" style={{ marginBottom: '1rem' }}>
      <div className="card-body">
        <h2 style={{ fontSize: '1.05rem', marginTop: 0, color: 'var(--navy)' }}>{title}</h2>
        <form onSubmit={(e) => void handleSubmit(e)}>
          <div className="form-grid">
            <div className="form-group span-2">
              <label>{tab === 'trocas' ? 'Tipo *' : 'Nome *'}</label>
              <input
                value={nome}
                required
                minLength={2}
                onChange={(e) => setNome(e.target.value)}
                placeholder="ex: BOPP BRILHO"
              />
            </div>
            {tab === 'papeis' || tab === 'acabamentos' ? (
              <div className="form-group span-2">
                <label>Grupo de matéria-prima</label>
                <GrupoMpSelect value={grupoId} grupos={gruposMp} disabled={saving} onChange={setGrupoId} />
              </div>
            ) : null}
            {tab === 'papeis' || tab === 'acabamentos' ? (
              <div className="form-group">
                <label>R$/m² *</label>
                <input
                  type="number"
                  step="0.0001"
                  min="0"
                  required
                  value={preco}
                  onChange={(e) => setPreco(e.target.value)}
                />
              </div>
            ) : null}
            {tab === 'acabamentos' ? (
              <div className="form-group">
                <label>Perda m²</label>
                <input
                  type="number"
                  step="0.0001"
                  min="0"
                  value={perda}
                  onChange={(e) => setPerda(e.target.value)}
                />
              </div>
            ) : null}
            {tab === 'trocas' ? (
              <div className="form-group">
                <label>Tempo (minutos) *</label>
                <input
                  type="number"
                  step="0.01"
                  min="0"
                  required
                  value={tempoMin}
                  onChange={(e) => setTempoMin(e.target.value)}
                />
              </div>
            ) : null}
          </div>
          <div className="btn-row" style={{ marginTop: '1rem' }}>
            <button type="submit" className="btn btn-primary" disabled={saving}>
              {saving ? 'Salvando…' : 'Criar'}
            </button>
            <button type="button" className="btn btn-secondary" disabled={saving} onClick={onCancel}>
              Cancelar
            </button>
          </div>
        </form>
      </div>
    </div>
  );
}

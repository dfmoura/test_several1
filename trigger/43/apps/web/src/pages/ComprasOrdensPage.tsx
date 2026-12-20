import { useCallback, useEffect, useState, type FormEvent } from 'react';
import { Link, useNavigate } from 'react-router-dom';
import { PageHeader } from '../components/PageHeader';
import { SortableTh } from '../components/SortableTh';
import { StatusPill } from '../components/StatusPill';
import { api, type OrdemCompra } from '../lib/api';
import { useAuth } from '../lib/auth';
import { OC_LISTA_STATUSES, ocStatusLabel } from '../lib/comprasUi';
import { formatCurrency, formatDate } from '../lib/format';
import { PeriodoFiltro } from '../components/PeriodoFiltro';
import { appendPeriodo, hasPeriodo, type PeriodoRange } from '../lib/periodo';
import { periodPatch, readDateQuery, readQuery, resolvePeriodFromUrl } from '../lib/listQuery';
import { useDraftFromApplied, useListSearchParams } from '../lib/useListScreen';
import { useTableSort } from '../lib/useTableSort';

type StatusTab = '' | (typeof OC_LISTA_STATUSES)[number];

const STATUS_TABS: { id: StatusTab; label: string }[] = [
  { id: '', label: 'Todos' },
  ...OC_LISTA_STATUSES.map((id) => ({ id, label: ocStatusLabel(id) })),
];

function parseStatusTab(raw: string | null): StatusTab {
  if (!raw) return '';
  return (OC_LISTA_STATUSES as readonly string[]).includes(raw) ? (raw as StatusTab) : '';
}

const SORT = {
  codigo: (o: OrdemCompra) => o.codigo,
  fornecedor: (o: OrdemCompra) => o.fornecedor?.razao_social,
  status: (o: OrdemCompra) => o.status,
  total: (o: OrdemCompra) => Number(o.valor_total),
  previsao: (o: OrdemCompra) => o.previsao_entrega,
};

function emptyMessage(status: StatusTab, q: string, de: string, ate: string): string {
  const qTrim = q.trim();
  if (status && !qTrim) {
    return `Nenhuma ordem de compra com status ${ocStatusLabel(status)}${hasPeriodo(de, ate) ? ' neste período' : ''}.`;
  }
  if (status || qTrim) {
    return 'Nenhuma ordem de compra encontrada com estes filtros.';
  }
  if (hasPeriodo(de, ate)) {
    return 'Nenhuma ordem de compra neste período.';
  }
  return 'Nenhuma ordem de compra.';
}

export function ComprasOrdensPage() {
  const { hasPermission } = useAuth();
  const navigate = useNavigate();
  const { params, patch } = useListSearchParams();
  const [ordens, setOrdens] = useState<OrdemCompra[]>([]);
  const status = parseStatusTab(params.get('status'));
  const qApplied = readQuery(params, 'q');
  const periodo = resolvePeriodFromUrl(params);
  const de = periodo.de;
  const ate = periodo.ate;
  const [q, setQ] = useDraftFromApplied(qApplied);
  const [deDraft, setDeDraft] = useState(de);
  const [ateDraft, setAteDraft] = useState(ate);
  const [loading, setLoading] = useState(true);
  const [erro, setErro] = useState<string | null>(null);
  const { sorted, sorts, sortKey, sortDir, requestSort } = useTableSort(ordens, SORT, { syncUrl: true });

  useEffect(() => {
    setDeDraft(de);
    setAteDraft(ate);
  }, [de, ate]);

  const load = useCallback(async (search?: string, st?: string, deVal?: string, ateVal?: string) => {
    setLoading(true);
    setErro(null);
    try {
      const params = new URLSearchParams();
      const qTrim = search?.trim();
      if (qTrim) params.set('q', qTrim);
      if (st) params.set('status', st);
      appendPeriodo(params, deVal, ateVal);
      const qs = params.toString();
      const res = await api.get<{ data: OrdemCompra[] }>(
        `/ordens-compra${qs ? `?${qs}` : ''}`,
      );
      setOrdens(res.data);
    } catch (e) {
      setErro(e instanceof Error ? e.message : 'Falha ao carregar ordens de compra.');
    } finally {
      setLoading(false);
    }
  }, []);

  useEffect(() => {
    const raw = params.get('status');
    if (raw && !parseStatusTab(raw)) {
      patch({ status: null });
      return;
    }
    if (params.get('de') && !readDateQuery(params, 'de')) {
      patch({ de: null });
      return;
    }
    if (params.get('ate') && !readDateQuery(params, 'ate')) {
      patch({ ate: null });
      return;
    }
    void load(qApplied, status || undefined, de, ate);
  }, [params, patch, load, qApplied, status, de, ate]);

  const setStatus = (next: StatusTab) => {
    if (next === status) return;
    patch({ status: next || null });
  };

  const handleSearch = (e: FormEvent) => {
    e.preventDefault();
    patch({ q: q.trim() || null });
  };

  const applyPeriodo = (next: PeriodoRange) => {
    setDeDraft(next.de);
    setAteDraft(next.ate);
    patch(periodPatch(next));
  };

  return (
    <>
      <PageHeader
        variant="list"
        title="Ordens de compra"
        description="Rascunho → envio → NF × conferência. Sem OC enviada não entra saldo."
        actions={
          hasPermission('compras.escrever') ? (
            <Link to="/compras/ordens/nova" className="btn btn-primary">
              Nova OC
            </Link>
          ) : undefined
        }
      />

      {erro ? <p className="form-error">{erro}</p> : null}

      <div className="list-chrome">
        <div className="tabs tabs-ordens-compra list-chrome__tabs" role="tablist" aria-label="Status da ordem de compra">
          {STATUS_TABS.map((t) => (
            <button
              key={t.id || 'todos'}
              type="button"
              role="tab"
              className={`tab${status === t.id ? ' active' : ''}`}
              aria-selected={status === t.id}
              onClick={() => setStatus(t.id)}
            >
              {t.label}
            </button>
          ))}
        </div>
        <form onSubmit={handleSearch} className="list-chrome__filters">
          <div className="form-group" style={{ flex: 1, minWidth: 200 }}>
            <label htmlFor="ordens-compra-busca">Buscar</label>
            <input
              id="ordens-compra-busca"
              value={q}
              onChange={(e) => setQ(e.target.value)}
              placeholder="Código, fornecedor…"
            />
          </div>
          <PeriodoFiltro
            idPrefix="ordens-compra"
            de={deDraft}
            ate={ateDraft}
            onChange={(next) => {
              setDeDraft(next.de);
              setAteDraft(next.ate);
            }}
            onApply={applyPeriodo}
          />
          <button type="submit" className="btn btn-secondary">
            Buscar
          </button>
        </form>
      </div>

      <div className="card">
        <div className="table-wrap table-wrap--freeze">
          {loading ? (
            <div className="loading">Carregando…</div>
          ) : sorted.length === 0 ? (
            <div className="empty-state">{emptyMessage(status, q, de, ate)}</div>
          ) : (
            <table className="data-table">
              <thead>
                <tr>
                  <SortableTh column="codigo" sorts={sorts} sortKey={sortKey} sortDir={sortDir} onSort={requestSort}>
                    Código
                  </SortableTh>
                  <SortableTh column="fornecedor" sorts={sorts} sortKey={sortKey} sortDir={sortDir} onSort={requestSort}>
                    Fornecedor
                  </SortableTh>
                  <SortableTh column="status" sorts={sorts} sortKey={sortKey} sortDir={sortDir} onSort={requestSort}>
                    Status
                  </SortableTh>
                  <SortableTh column="total" sorts={sorts} sortKey={sortKey} sortDir={sortDir} onSort={requestSort}>
                    Total
                  </SortableTh>
                  <SortableTh column="previsao" sorts={sorts} sortKey={sortKey} sortDir={sortDir} onSort={requestSort}>
                    Previsão
                  </SortableTh>
                </tr>
              </thead>
              <tbody>
                {sorted.map((o) => (
                  <tr
                    key={o.id}
                    className="clickable"
                    onClick={() => navigate(`/compras/ordens/${o.id}`)}
                  >
                    <td>
                      <strong>{o.codigo}</strong>
                      {o.urgente && (
                        <span className="muted" style={{ marginLeft: '0.5rem' }}>
                          urgente
                        </span>
                      )}
                      {o.origem === 'DIRETA' && (
                        <span className="muted" style={{ marginLeft: '0.35rem' }}>
                          · direta
                        </span>
                      )}
                    </td>
                    <td>{o.fornecedor?.nome_fantasia || o.fornecedor?.razao_social || '—'}</td>
                    <td>
                      <StatusPill status={ocStatusLabel(o.status)} />
                    </td>
                    <td>{formatCurrency(o.valor_total)}</td>
                    <td>{formatDate(o.previsao_entrega)}</td>
                  </tr>
                ))}
              </tbody>
            </table>
          )}
        </div>
      </div>
    </>
  );
}

import { useCallback, useEffect, useState, type FormEvent, type KeyboardEvent } from 'react';
import { Link, useNavigate } from 'react-router-dom';
import { FormHelp } from '../components/FormHelp';
import { PageHeader } from '../components/PageHeader';
import { SortableTh } from '../components/SortableTh';
import { StatusPill } from '../components/StatusPill';
import { api, type OrdemProducao } from '../lib/api';
import { formatDate, formatDecimalBr } from '../lib/format';
import { PeriodoFiltro } from '../components/PeriodoFiltro';
import { appendPeriodo, hasPeriodo, type PeriodoRange } from '../lib/periodo';
import { periodPatch, readDateQuery, readQuery, resolvePeriodFromUrl } from '../lib/listQuery';
import { OP_LISTA_STATUSES, opStatusLabel } from '../lib/producaoUi';
import { useDraftFromApplied, useListSearchParams } from '../lib/useListScreen';
import { useTableSort } from '../lib/useTableSort';

type StatusTab = '' | (typeof OP_LISTA_STATUSES)[number];

const STATUS_TABS: { id: StatusTab; label: string }[] = [
  { id: '', label: 'Todos' },
  ...OP_LISTA_STATUSES.map((id) => ({ id, label: opStatusLabel(id) })),
];

function parseStatusTab(raw: string | null): StatusTab {
  if (!raw) return '';
  return (OP_LISTA_STATUSES as readonly string[]).includes(raw) ? (raw as StatusTab) : '';
}

const SORT = {
  codigo: (o: OrdemProducao) => o.codigo,
  pedido: (o: OrdemProducao) => o.pedido?.codigo,
  item: (o: OrdemProducao) => o.pedido_item?.descricao,
  maquina: (o: OrdemProducao) => o.pedido_item?.maquina,
  qtde: (o: OrdemProducao) => Number(o.qtde_planejada),
  status: (o: OrdemProducao) => o.status,
  criada: (o: OrdemProducao) => o.created_at,
};

function activateRow(e: KeyboardEvent, go: () => void) {
  if (e.key === 'Enter' || e.key === ' ') {
    e.preventDefault();
    go();
  }
}

function emptyMessage(status: StatusTab, q: string, de: string, ate: string): string {
  const qTrim = q.trim();
  if (status && !qTrim) {
    return `Nenhuma ordem de produção com status ${opStatusLabel(status)}${hasPeriodo(de, ate) ? ' neste período' : ''}.`;
  }
  if (status || qTrim) {
    return 'Nenhuma OP encontrada com estes filtros.';
  }
  if (hasPeriodo(de, ate)) {
    return 'Nenhuma OP neste período.';
  }
  return 'Nenhuma OP. Abra a partir de um pedido liberado.';
}

export function OrdensProducaoPage() {
  const navigate = useNavigate();
  const { params, patch } = useListSearchParams();
  const [ops, setOps] = useState<OrdemProducao[]>([]);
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
  const { sorted, sorts, sortKey, sortDir, requestSort } = useTableSort(ops, SORT, { syncUrl: true });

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
      const res = await api.get<{ data: OrdemProducao[] }>(
        `/ordens-producao${qs ? `?${qs}` : ''}`,
      );
      setOps(res.data);
    } catch (e) {
      setErro(e instanceof Error ? e.message : 'Falha ao carregar ordens de produção.');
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
        title="Ordens de produção"
        description={
          <span className="page-header-desc__with-help">
            Lista do que pegar.
            <FormHelp label="Sobre ordens de produção">
              <p>Local, quantidade e material a reservar ou apontar nesta empresa.</p>
            </FormHelp>
          </span>
        }
      />

      {erro ? <p className="form-error">{erro}</p> : null}

      <div className="list-chrome">
        <div className="tabs tabs-ordens-producao list-chrome__tabs" role="tablist" aria-label="Status da ordem de produção">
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
            <label htmlFor="ordens-producao-busca">Buscar</label>
            <input
              id="ordens-producao-busca"
              value={q}
              onChange={(e) => setQ(e.target.value)}
              placeholder="OP, PED…"
            />
          </div>
          <PeriodoFiltro
            idPrefix="ordens-producao"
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
        {!loading && ops.length > 0 ? (
          <div className="card-body" style={{ paddingBottom: 0 }}>
            <span className="form-hint">{ops.length} ordem(ns) nesta EMP</span>
          </div>
        ) : null}
        <div className="table-wrap table-wrap--freeze">
          {loading ? (
            <div className="loading">Carregando…</div>
          ) : sorted.length === 0 ? (
            <div className="empty-state">{emptyMessage(status, q, de, ate)}</div>
          ) : (
            <table className="data-table ordens-producao-table">
              <thead>
                <tr>
                  <SortableTh column="codigo" sorts={sorts} sortKey={sortKey} sortDir={sortDir} onSort={requestSort}>
                    OP
                  </SortableTh>
                  <SortableTh column="pedido" sorts={sorts} sortKey={sortKey} sortDir={sortDir} onSort={requestSort}>
                    Pedido
                  </SortableTh>
                  <SortableTh column="item" sorts={sorts} sortKey={sortKey} sortDir={sortDir} onSort={requestSort}>
                    Etiqueta
                  </SortableTh>
                  <SortableTh column="maquina" sorts={sorts} sortKey={sortKey} sortDir={sortDir} onSort={requestSort}>
                    Máquina
                  </SortableTh>
                  <SortableTh column="qtde" sorts={sorts} sortKey={sortKey} sortDir={sortDir} onSort={requestSort}>
                    Quantidade
                  </SortableTh>
                  <SortableTh column="status" sorts={sorts} sortKey={sortKey} sortDir={sortDir} onSort={requestSort}>
                    Status
                  </SortableTh>
                  <SortableTh column="criada" sorts={sorts} sortKey={sortKey} sortDir={sortDir} onSort={requestSort}>
                    Criada
                  </SortableTh>
                </tr>
              </thead>
              <tbody>
                {sorted.map((o) => {
                  const go = () => navigate(`/ordens-producao/${o.id}`);
                  const maquina = o.pedido_item?.maquina?.trim() || null;
                  return (
                    <tr
                      key={o.id}
                      className="clickable"
                      tabIndex={0}
                      role="link"
                      onClick={go}
                      onKeyDown={(e) => activateRow(e, go)}
                    >
                      <td>
                        <strong>{o.codigo}</strong>
                      </td>
                      <td
                        onClick={(e) => e.stopPropagation()}
                        onKeyDown={(e) => e.stopPropagation()}
                      >
                        {o.pedido ? (
                          <Link to={`/pedidos/${o.pedido.id}`}>{o.pedido.codigo}</Link>
                        ) : (
                          '—'
                        )}
                      </td>
                      <td>{o.pedido_item?.descricao ?? '—'}</td>
                      <td className="op-lista-maquina" title={maquina ?? undefined}>
                        {maquina ?? '—'}
                      </td>
                      <td>{formatDecimalBr(Number(o.qtde_planejada), 0)}</td>
                      <td>
                        <StatusPill status={opStatusLabel(o.status)} />
                      </td>
                      <td>{formatDate(o.created_at)}</td>
                    </tr>
                  );
                })}
              </tbody>
            </table>
          )}
        </div>
      </div>
    </>
  );
}

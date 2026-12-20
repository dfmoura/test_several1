import { useCallback, useEffect, useState, type FormEvent, type KeyboardEvent } from 'react';
import { Link, useNavigate } from 'react-router-dom';
import { FormHelp } from '../components/FormHelp';
import { PageHeader } from '../components/PageHeader';
import { SortableTh } from '../components/SortableTh';
import { StatusPill } from '../components/StatusPill';
import { api, type Pedido } from '../lib/api';
import { formatDate } from '../lib/format';
import { PeriodoFiltro } from '../components/PeriodoFiltro';
import { appendPeriodo, hasPeriodo, type PeriodoRange } from '../lib/periodo';
import { periodPatch, readDateQuery, readQuery, resolvePeriodFromUrl } from '../lib/listQuery';
import { prazoEntregaCompleto } from '../lib/prazoEntrega';
import { PED_LISTA_STATUSES, pedStatusLabel } from '../lib/producaoUi';
import { useDraftFromApplied, useListSearchParams } from '../lib/useListScreen';
import { useTableSort } from '../lib/useTableSort';

type StatusTab = '' | (typeof PED_LISTA_STATUSES)[number];

const STATUS_TABS: { id: StatusTab; label: string }[] = [
  { id: '', label: 'Todos' },
  ...PED_LISTA_STATUSES.map((id) => ({ id, label: pedStatusLabel(id) })),
];

function parseStatusTab(raw: string | null): StatusTab {
  if (!raw) return '';
  return (PED_LISTA_STATUSES as readonly string[]).includes(raw) ? (raw as StatusTab) : '';
}

const SORT = {
  codigo: (p: Pedido) => p.codigo,
  parceiro: (p: Pedido) => p.parceiro?.razao_social,
  contato: (p: Pedido) => p.contato_cliente?.nome,
  orcamento: (p: Pedido) => p.orcamento?.codigo,
  status: (p: Pedido) => p.status,
  prazo: (p: Pedido) => p.prazo_entrega_dias,
  criado: (p: Pedido) => p.created_at,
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
    return `Nenhum pedido com status ${pedStatusLabel(status)}${hasPeriodo(de, ate) ? ' neste período' : ''}.`;
  }
  if (status || qTrim) {
    return 'Nenhum pedido encontrado com estes filtros.';
  }
  if (hasPeriodo(de, ate)) {
    return 'Nenhum pedido neste período.';
  }
  return 'Nenhum pedido. Aprove um orçamento com liberação financeira.';
}

export function PedidosPage() {
  const navigate = useNavigate();
  const { params, patch } = useListSearchParams();
  const [pedidos, setPedidos] = useState<Pedido[]>([]);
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
  const { sorted, sorts, sortKey, sortDir, requestSort } = useTableSort(pedidos, SORT, { syncUrl: true });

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
      const res = await api.get<{ data: Pedido[] }>(`/pedidos${qs ? `?${qs}` : ''}`);
      setPedidos(res.data);
    } catch (e) {
      setErro(e instanceof Error ? e.message : 'Falha ao carregar pedidos.');
    } finally {
      setLoading(false);
    }
  }, []);

  useEffect(() => {
    if (params.get('status') === 'CANCELADO' || (params.get('status') && !parseStatusTab(params.get('status')))) {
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
        title="Pedidos"
        description={
          <span className="page-header-desc__with-help">
            ORC → OP → FAT → ENT.
            <FormHelp label="Sobre pedidos">
              <p>
                Do ORC liberado à ordem de produção, faturamento e expedição. O pedido trava
                quantidade, preços e condições comerciais na liberação.
              </p>
            </FormHelp>
          </span>
        }
      />

      {erro ? <p className="form-error">{erro}</p> : null}

      <div className="list-chrome">
        <div className="tabs tabs-pedidos list-chrome__tabs" role="tablist" aria-label="Status do pedido">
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
            <label htmlFor="pedidos-busca">Buscar</label>
            <input
              id="pedidos-busca"
              value={q}
              onChange={(e) => setQ(e.target.value)}
              placeholder="PED, ORC, OC do cliente, cliente, contato…"
            />
          </div>
          <PeriodoFiltro
            idPrefix="pedidos"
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
        {!loading && pedidos.length > 0 ? (
          <div className="card-body" style={{ paddingBottom: 0 }}>
            <span className="form-hint">{pedidos.length} pedido(s) nesta EMP</span>
          </div>
        ) : null}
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
                  <SortableTh
                    column="parceiro"
                    sorts={sorts} sortKey={sortKey}
                    sortDir={sortDir}
                    onSort={requestSort}
                  >
                    Cliente
                  </SortableTh>
                  <SortableTh column="contato" sorts={sorts} sortKey={sortKey} sortDir={sortDir} onSort={requestSort}>
                    Contato
                  </SortableTh>
                  <SortableTh
                    column="orcamento"
                    sorts={sorts} sortKey={sortKey}
                    sortDir={sortDir}
                    onSort={requestSort}
                  >
                    ORC
                  </SortableTh>
                  <SortableTh column="status" sorts={sorts} sortKey={sortKey} sortDir={sortDir} onSort={requestSort}>
                    Status
                  </SortableTh>
                  <SortableTh column="prazo" sorts={sorts} sortKey={sortKey} sortDir={sortDir} onSort={requestSort}>
                    Prazo
                  </SortableTh>
                  <SortableTh column="criado" sorts={sorts} sortKey={sortKey} sortDir={sortDir} onSort={requestSort}>
                    Criado
                  </SortableTh>
                </tr>
              </thead>
              <tbody>
                {sorted.map((p) => {
                  const go = () => navigate(`/pedidos/${p.id}`);
                  return (
                    <tr
                      key={p.id}
                      className="clickable"
                      tabIndex={0}
                      role="link"
                      onClick={go}
                      onKeyDown={(e) => activateRow(e, go)}
                    >
                      <td>
                        <strong>{p.codigo}</strong>
                        {p.pedido_cliente ? (
                          <div className="muted" style={{ fontSize: '0.8em' }}>
                            OC cli.: {p.pedido_cliente}
                          </div>
                        ) : null}
                      </td>
                      <td>
                        {p.parceiro?.razao_social ?? '—'}
                        {p.vendedor ? (
                          <div className="muted" style={{ fontSize: '0.8em' }}>
                            {p.vendedor.codigo}
                          </div>
                        ) : null}
                      </td>
                      <td>
                        {p.contato_cliente?.nome ?? '—'}
                        {p.contato_cliente?.funcao ? (
                          <div className="muted" style={{ fontSize: '0.8em' }}>
                            {p.contato_cliente.funcao}
                          </div>
                        ) : null}
                      </td>
                      <td
                        onClick={(e) => e.stopPropagation()}
                        onKeyDown={(e) => e.stopPropagation()}
                      >
                        {p.orcamento?.id ? (
                          <Link to={`/orcamentos/${p.orcamento.id}`}>{p.orcamento.codigo}</Link>
                        ) : (
                          (p.orcamento?.codigo ?? '—')
                        )}
                      </td>
                      <td>
                        <StatusPill status={pedStatusLabel(p.status)} />
                      </td>
                      <td>{p.prazo_entrega_dias != null ? prazoEntregaCompleto(p) : '—'}</td>
                      <td>{formatDate(p.created_at)}</td>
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

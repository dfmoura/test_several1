import { useCallback, useEffect, useState, type FormEvent } from 'react';
import { Link, useNavigate } from 'react-router-dom';
import { IconDuplicate, IconEye, IconPencil } from '../components/NavIcons';
import { FormHelp } from '../components/FormHelp';
import { PageHeader } from '../components/PageHeader';
import { PeriodoFiltro } from '../components/PeriodoFiltro';
import { SortableTh } from '../components/SortableTh';
import { StatusPill } from '../components/StatusPill';
import { api, ApiError, type Orcamento } from '../lib/api';
import { useAuth } from '../lib/auth';
import { formatDateTime } from '../lib/format';
import {
  isOrcEditavel,
  ORC_LISTA_STATUSES,
  statusOrcPill,
  type OrcListaStatus,
} from '../lib/orcamentoForm';
import { tipoOperacaoFromSnap, tipoOperacaoLabel } from '../lib/operacoesSaida';
import { appendPeriodo, hasPeriodo, type PeriodoRange } from '../lib/periodo';
import { periodPatch, readDateQuery, readQuery, resolvePeriodFromUrl } from '../lib/listQuery';
import { useDraftFromApplied, useListSearchParams } from '../lib/useListScreen';
import { useTableSort } from '../lib/useTableSort';

const SORT = {
  codigo: (o: Orcamento) => o.codigo,
  parceiro: (o: Orcamento) => o.cliente_nome,
  contato: (o: Orcamento) => o.contato_cliente?.nome,
  status: (o: Orcamento) => o.status,
  atualizado: (o: Orcamento) => o.updated_at,
};

type StatusTab = '' | OrcListaStatus;

const STATUS_TABS: { id: StatusTab; label: string }[] = [
  { id: '', label: 'Todos' },
  ...ORC_LISTA_STATUSES.map((id) => ({ id, label: statusOrcPill(id) })),
];

function parseStatusTab(raw: string | null): StatusTab {
  if (!raw) return '';
  return (ORC_LISTA_STATUSES as readonly string[]).includes(raw) ? (raw as OrcListaStatus) : '';
}

function emptyMessage(status: StatusTab, q: string, de: string, ate: string): string {
  const qTrim = q.trim();
  if (status && !qTrim) {
    return `Nenhum orçamento com status ${statusOrcPill(status)}${hasPeriodo(de, ate) ? ' neste período' : ''}.`;
  }
  if (status || qTrim) {
    return 'Nenhum orçamento encontrado com estes filtros.';
  }
  if (hasPeriodo(de, ate)) {
    return 'Nenhum orçamento neste período.';
  }
  return 'Nenhum orçamento nesta empresa. O livro começa vazio.';
}

export function OrcamentosPage() {
  const { hasPermission } = useAuth();
  const navigate = useNavigate();
  const { params, patch } = useListSearchParams();
  const canWrite = hasPermission('orcamento.escrever');
  const [lista, setLista] = useState<Orcamento[]>([]);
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
  const [duplicandoId, setDuplicandoId] = useState<number | null>(null);
  const { sorted, sorts, sortKey, sortDir, requestSort } = useTableSort(lista, SORT, { syncUrl: true });

  useEffect(() => {
    setDeDraft(de);
    setAteDraft(ate);
  }, [de, ate]);

  const load = useCallback(async (search?: string, statusFilter?: string, deVal?: string, ateVal?: string) => {
    setLoading(true);
    setErro(null);
    try {
      const apiParams = new URLSearchParams();
      const qTrim = search?.trim();
      if (qTrim) apiParams.set('q', qTrim);
      if (statusFilter) apiParams.set('status', statusFilter);
      appendPeriodo(apiParams, deVal, ateVal);
      const qs = apiParams.toString();
      const res = await api.get<{ data: Orcamento[] }>(`/orcamentos${qs ? `?${qs}` : ''}`);
      setLista(res.data);
    } catch (e) {
      setErro(e instanceof Error ? e.message : 'Falha ao carregar orçamentos');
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

  const duplicar = async (o: Orcamento) => {
    if (!canWrite || o.status !== 'APROVADO' || duplicandoId != null) return;
    setDuplicandoId(o.id);
    setErro(null);
    try {
      const res = await api.post<{ data: Orcamento & { copiado_de?: { codigo: string } } }>(
        `/orcamentos/${o.id}/duplicar`,
      );
      navigate(`/orcamentos/${res.data.id}/editar`, {
        state: { copiadoDe: res.data.copiado_de?.codigo ?? o.codigo },
      });
    } catch (e) {
      const first = e instanceof ApiError ? Object.values(e.details ?? {})[0]?.[0] : null;
      setErro(first || (e instanceof Error ? e.message : 'Falha ao duplicar orçamento'));
      setDuplicandoId(null);
    }
  };

  return (
    <>
      <PageHeader
        variant="list"
        title="Orçamentos"
        description={
          <span className="page-header-desc__with-help">
            Propostas comerciais.
            <FormHelp label="Sobre orçamentos">
              <p>
                Preparar, calcular, enviar o link de aprovação e acompanhar o status do
                cliente.
              </p>
            </FormHelp>
          </span>
        }
        actions={
          <div className="btn-row">
            {canWrite ? (
              <Link to="/orcamentos/novo" className="btn btn-primary">
                Novo orçamento
              </Link>
            ) : null}
            <Link to="/orcamentos/como-calcula" className="btn btn-secondary">
              Como calcula
            </Link>
          </div>
        }
      />

      {erro ? <p className="form-error">{erro}</p> : null}

      <div className="list-chrome">
        <div className="tabs tabs-orcamentos list-chrome__tabs" role="tablist" aria-label="Status do orçamento">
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
            <label htmlFor="orcamentos-busca">Buscar</label>
            <input
              id="orcamentos-busca"
              value={q}
              onChange={(e) => setQ(e.target.value)}
              placeholder="Código, cliente ou contato"
            />
          </div>
          <PeriodoFiltro
            idPrefix="orcamentos"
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
        {!loading && lista.length > 0 ? (
          <div className="card-body" style={{ paddingBottom: 0 }}>
            <span className="form-hint">
              {lista.length} orçamento(s) nesta empresa
            </span>
          </div>
        ) : null}
        <div className="card-body" style={{ padding: 0 }}>
          {loading ? (
            <p className="loading" style={{ padding: '1.5rem' }}>
              Carregando…
            </p>
          ) : lista.length === 0 ? (
            <div className="empty-state empty-state--cta">
              <p>{emptyMessage(status, q, de, ate)}</p>
              {canWrite && !status && !q.trim() ? (
                <Link to="/orcamentos/novo" className="btn btn-primary">
                  Novo orçamento
                </Link>
              ) : null}
            </div>
          ) : (
            <div className="table-wrap">
              <table className="data-table orcamentos-table">
                <thead>
                  <tr>
                    <SortableTh column="codigo" sorts={sorts} sortKey={sortKey} sortDir={sortDir} onSort={requestSort}>
                      Código
                    </SortableTh>
                    <SortableTh column="parceiro" sorts={sorts} sortKey={sortKey} sortDir={sortDir} onSort={requestSort}>
                      Parceiro
                    </SortableTh>
                    <SortableTh column="contato" sorts={sorts} sortKey={sortKey} sortDir={sortDir} onSort={requestSort}>
                      Contato
                    </SortableTh>
                    <SortableTh column="status" sorts={sorts} sortKey={sortKey} sortDir={sortDir} onSort={requestSort}>
                      Status
                    </SortableTh>
                    <SortableTh column="atualizado" sorts={sorts} sortKey={sortKey} sortDir={sortDir} onSort={requestSort}>
                      Atualizado
                    </SortableTh>
                    <th className="acoes">Ações</th>
                  </tr>
                </thead>
                <tbody>
                  {sorted.map((o) => {
                    const editavel = isOrcEditavel(o.status) && o.editavel;
                    return (
                      <tr
                        key={o.id}
                        className="clickable"
                        tabIndex={0}
                        role="link"
                        onClick={() => navigate(`/orcamentos/${o.id}`)}
                        onKeyDown={(e) => {
                          if (e.key === 'Enter' || e.key === ' ') {
                            e.preventDefault();
                            navigate(`/orcamentos/${o.id}`);
                          }
                        }}
                      >
                        <td className="codigo">
                          <strong>{o.codigo}</strong>
                          <div className="muted" style={{ fontSize: '0.8em' }}>
                            {tipoOperacaoLabel(o.tipo_operacao ?? tipoOperacaoFromSnap(o.input_snapshot))}
                          </div>
                        </td>
                        <td className="parceiro" title={o.cliente_nome}>
                          {o.cliente_nome}
                          {o.vendedor ? (
                            <div className="muted" style={{ fontSize: '0.8em' }}>
                              {o.vendedor.codigo}
                            </div>
                          ) : null}
                        </td>
                        <td className="contato" title={o.contato_cliente?.nome ?? undefined}>
                          {o.contato_cliente?.nome ?? '—'}
                          {o.contato_cliente?.funcao ? (
                            <div className="muted" style={{ fontSize: '0.8em' }}>
                              {o.contato_cliente.funcao}
                            </div>
                          ) : null}
                        </td>
                        <td className="status">
                          <StatusPill status={statusOrcPill(o.status, o.financeiro_status)} />
                        </td>
                        <td>{formatDateTime(o.updated_at)}</td>
                        <td
                          className="acoes"
                          onClick={(e) => e.stopPropagation()}
                          onKeyDown={(e) => e.stopPropagation()}
                        >
                          <div className="table-actions">
                            <Link
                              to={`/orcamentos/${o.id}`}
                              className="btn-icon"
                              title="Ver orçamento"
                              aria-label={`Ver orçamento ${o.codigo}`}
                            >
                              <IconEye />
                            </Link>
                            {canWrite && editavel ? (
                              <Link
                                to={`/orcamentos/${o.id}/editar`}
                                className="btn-icon"
                                title="Editar orçamento"
                                aria-label={`Editar orçamento ${o.codigo}`}
                              >
                                <IconPencil />
                              </Link>
                            ) : null}
                            {canWrite && o.status === 'APROVADO' ? (
                              <button
                                type="button"
                                className="btn-icon"
                                title="Novo orçamento em preparação, com as mesmas características. O aprovado permanece."
                                aria-label={`Duplicar orçamento ${o.codigo}`}
                                disabled={duplicandoId === o.id}
                                onClick={() => void duplicar(o)}
                              >
                                <IconDuplicate />
                              </button>
                            ) : null}
                          </div>
                        </td>
                      </tr>
                    );
                  })}
                </tbody>
              </table>
            </div>
          )}
        </div>
      </div>
    </>
  );
}

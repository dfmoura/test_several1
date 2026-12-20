import { useEffect, useState, type FormEvent, type KeyboardEvent } from 'react';
import { Link, useNavigate } from 'react-router-dom';
import { FormHelp } from '../components/FormHelp';
import { ListHomeLink } from '../components/ListHomeLink';
import { PageHeader } from '../components/PageHeader';
import { SortableTh } from '../components/SortableTh';
import { StatusPill } from '../components/StatusPill';
import { api, type Faturamento } from '../lib/api';
import { formatCurrency, formatDate } from '../lib/format';
import { nfStatusLabel } from '../lib/fiscalUi';
import { hrefFaturamento } from '../lib/cobrancaUi';
import { PeriodoFiltro } from '../components/PeriodoFiltro';
import { appendPeriodo, hasPeriodo, type PeriodoRange } from '../lib/periodo';
import { periodPatch, readDateQuery, readQuery, resolvePeriodFromUrl } from '../lib/listQuery';
import { useDraftFromApplied, useListSearchParams } from '../lib/useListScreen';
import { useTableSort } from '../lib/useTableSort';

const SORT = {
  codigo: (f: Faturamento) => f.codigo,
  status: (f: Faturamento) => f.status,
  pedido: (f: Faturamento) => f.pedido?.codigo,
  parceiro: (f: Faturamento) => f.parceiro?.razao_social,
  bruto: (f: Faturamento) => Number(f.valor_bruto),
  sinal: (f: Faturamento) => Number(f.valor_adiantamento),
  saldo: (f: Faturamento) => Number(f.valor_a_cobrar),
  nf: (f: Faturamento) => f.nf_status,
  criado: (f: Faturamento) => f.created_at,
};

function activateRow(e: KeyboardEvent, go: () => void) {
  if (e.key === 'Enter' || e.key === ' ') {
    e.preventDefault();
    go();
  }
}

function nfLabel(status: string, simulada?: boolean): string {
  return nfStatusLabel(status, simulada);
}

function fatStatusLabel(status: string): string {
  if (status === 'CONFIRMADO') return 'Confirmado';
  if (status === 'ESTORNADO') return 'Estornado';
  return status.replace(/_/g, ' ');
}

export function FaturamentosPage() {
  const navigate = useNavigate();
  const { params, patch } = useListSearchParams();
  const [rows, setRows] = useState<Faturamento[]>([]);
  const qApplied = readQuery(params, 'q');
  const periodo = resolvePeriodFromUrl(params);
  const de = periodo.de;
  const ate = periodo.ate;
  const [q, setQ] = useDraftFromApplied(qApplied);
  const [deDraft, setDeDraft] = useState(de);
  const [ateDraft, setAteDraft] = useState(ate);
  const [loading, setLoading] = useState(true);
  const [erro, setErro] = useState<string | null>(null);
  const { sorted, sorts, sortKey, sortDir, requestSort } = useTableSort(rows, SORT, { syncUrl: true });

  useEffect(() => {
    setDeDraft(de);
    setAteDraft(ate);
  }, [de, ate]);

  const load = async (search?: string, deVal?: string, ateVal?: string) => {
    setLoading(true);
    setErro(null);
    try {
      const apiParams = new URLSearchParams();
      if (search) apiParams.set('q', search);
      appendPeriodo(apiParams, deVal, ateVal);
      const qs = apiParams.toString();
      const res = await api.get<{ data: Faturamento[] }>(`/faturamentos${qs ? `?${qs}` : ''}`);
      setRows(res.data);
    } catch (e) {
      setErro(e instanceof Error ? e.message : 'Falha ao carregar faturamentos.');
    } finally {
      setLoading(false);
    }
  };

  useEffect(() => {
    if (params.get('de') && !readDateQuery(params, 'de')) {
      patch({ de: null });
      return;
    }
    if (params.get('ate') && !readDateQuery(params, 'ate')) {
      patch({ ate: null });
      return;
    }
    void load(qApplied, de, ate);
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [qApplied, de, ate, params, patch]);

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
        title="Faturamentos"
        description={
          <span className="page-header-desc__with-help">
            FAT, cobranças e NF.
            <FormHelp label="Sobre faturamentos">
              <p>
                FAT, cobranças e NF do pedido produzido — expedição depois. A cobrança do saldo
                nasce no faturar; a nota segue o certificado A1 da empresa.
              </p>
            </FormHelp>
          </span>
        }
        actions={
          <>
            <ListHomeLink className="btn btn-secondary" to="/pedidos">
              Pedidos
            </ListHomeLink>
            <ListHomeLink className="btn btn-secondary" to="/expedicao">
              Expedição
            </ListHomeLink>
          </>
        }
      />

      {erro ? <p className="form-error">{erro}</p> : null}

      <div className="list-chrome">
        <form onSubmit={handleSearch} className="list-chrome__filters">
          <div className="form-group" style={{ flex: 1, minWidth: 200 }}>
            <label>Buscar</label>
            <input value={q} onChange={(e) => setQ(e.target.value)} placeholder="FAT, PED, cliente…" />
          </div>
          <PeriodoFiltro
            idPrefix="faturamentos"
            de={deDraft}
            ate={ateDraft}
            onChange={(next) => {
              setDeDraft(next.de);
              setAteDraft(next.ate);
            }}
            onApply={applyPeriodo}
          />
          <button type="submit" className="btn btn-secondary">
            Filtrar
          </button>
        </form>
      </div>

      <div className="card">
        <div className="table-wrap table-wrap--freeze">
          {loading ? (
            <div className="loading">Carregando…</div>
          ) : sorted.length === 0 ? (
            <div className="empty-state">
              {q.trim()
                ? 'Nenhum faturamento encontrado com estes filtros.'
                : hasPeriodo(de, ate)
                  ? 'Nenhum faturamento neste período.'
                  : 'Nenhum faturamento nesta EMP. Pedidos com status Produzido faturam na ficha do pedido.'}
            </div>
          ) : (
            <table className="data-table">
              <thead>
                <tr>
                  <SortableTh column="codigo" sorts={sorts} sortKey={sortKey} sortDir={sortDir} onSort={requestSort}>
                    Código
                  </SortableTh>
                  <SortableTh column="status" sorts={sorts} sortKey={sortKey} sortDir={sortDir} onSort={requestSort}>
                    Documento
                  </SortableTh>
                  <SortableTh column="pedido" sorts={sorts} sortKey={sortKey} sortDir={sortDir} onSort={requestSort}>
                    Pedido
                  </SortableTh>
                  <SortableTh
                    column="parceiro"
                    sorts={sorts} sortKey={sortKey}
                    sortDir={sortDir}
                    onSort={requestSort}
                  >
                    Cliente
                  </SortableTh>
                  <SortableTh column="bruto" sorts={sorts} sortKey={sortKey} sortDir={sortDir} onSort={requestSort}>
                    Valor
                  </SortableTh>
                  <SortableTh column="sinal" sorts={sorts} sortKey={sortKey} sortDir={sortDir} onSort={requestSort}>
                    Sinal
                  </SortableTh>
                  <SortableTh column="saldo" sorts={sorts} sortKey={sortKey} sortDir={sortDir} onSort={requestSort}>
                    A cobrar
                  </SortableTh>
                  <SortableTh column="nf" sorts={sorts} sortKey={sortKey} sortDir={sortDir} onSort={requestSort}>
                    NF-e
                  </SortableTh>
                  <SortableTh column="criado" sorts={sorts} sortKey={sortKey} sortDir={sortDir} onSort={requestSort}>
                    Em
                  </SortableTh>
                </tr>
              </thead>
              <tbody>
                {sorted.map((f) => {
                  const go = () => navigate(hrefFaturamento(f.id));
                  return (
                    <tr
                      key={f.id}
                      className="clickable"
                      tabIndex={0}
                      role="link"
                      onClick={go}
                      onKeyDown={(e) => activateRow(e, go)}
                    >
                      <td>
                        <strong>{f.codigo}</strong>
                      </td>
                      <td>
                        <StatusPill status={fatStatusLabel(f.status)} />
                      </td>
                      <td
                        onClick={(e) => e.stopPropagation()}
                        onKeyDown={(e) => e.stopPropagation()}
                      >
                        {f.pedido?.id ? (
                          <Link to={`/pedidos/${f.pedido.id}`}>{f.pedido.codigo}</Link>
                        ) : (
                          (f.pedido?.codigo ?? '—')
                        )}
                      </td>
                      <td>{f.parceiro?.razao_social ?? '—'}</td>
                      <td>{formatCurrency(f.valor_bruto)}</td>
                      <td>{formatCurrency(f.valor_adiantamento)}</td>
                      <td>{formatCurrency(f.valor_a_cobrar)}</td>
                      <td>
                        <StatusPill status={nfLabel(f.nf_status, f.nf_simulada)} />
                      </td>
                      <td>{formatDate(f.created_at)}</td>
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

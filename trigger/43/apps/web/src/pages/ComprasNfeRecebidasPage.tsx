import { useEffect, useState, type FormEvent, type KeyboardEvent } from 'react';
import { Link, useLocation, useNavigate } from 'react-router-dom';
import { ListHomeLink } from '../components/ListHomeLink';
import { PageHeader } from '../components/PageHeader';
import { SortableTh } from '../components/SortableTh';
import { api, type NfeEntradaLista } from '../lib/api';
import { formatCnpjCpf, formatCurrency, formatDate } from '../lib/format';
import { buildReturnState } from '../lib/navReturn';
import { appendPeriodo, currentMonthRange, hasPeriodo } from '../lib/periodo';
import { periodPatch, readQuery, resolvePeriodFromUrl } from '../lib/listQuery';
import { useDraftFromApplied, useListSearchParams } from '../lib/useListScreen';
import { useTableSort } from '../lib/useTableSort';

const SORT = {
  emissao: (n: NfeEntradaLista) => n.data_emissao,
  numero: (n: NfeEntradaLista) => n.numero,
  emitente: (n: NfeEntradaLista) => n.emit_nome,
  valor: (n: NfeEntradaLista) => Number(n.valor_nf ?? 0),
  oc: (n: NfeEntradaLista) => n.ordem_compra?.codigo,
};

function activateRow(e: KeyboardEvent, go: () => void) {
  if (e.key === 'Enter' || e.key === ' ') {
    e.preventDefault();
    go();
  }
}

export function ComprasNfeRecebidasPage() {
  const navigate = useNavigate();
  const location = useLocation();
  const { params, patch } = useListSearchParams();
  const mesAtual = currentMonthRange();
  const nfeReturn = buildReturnState(
    `${location.pathname}${location.search}`,
    'Voltar às NF-e vinculadas',
  );
  const [rows, setRows] = useState<NfeEntradaLista[]>([]);
  const qApplied = readQuery(params, 'q');
  const periodo = resolvePeriodFromUrl(params, mesAtual);
  const de = periodo.de;
  const ate = periodo.ate;
  const [q, setQ] = useDraftFromApplied(qApplied);
  const [deDraft, setDeDraft] = useState(de);
  const [ateDraft, setAteDraft] = useState(ate);
  const [loading, setLoading] = useState(true);
  const [erro, setErro] = useState<string | null>(null);
  const { sorted, sorts, sortKey, sortDir, requestSort } = useTableSort(rows, SORT, { syncUrl: true });

  const load = async (search?: string, deVal?: string, ateVal?: string) => {
    setLoading(true);
    setErro(null);
    try {
      const params = new URLSearchParams();
      if (search) params.set('q', search);
      appendPeriodo(params, deVal, ateVal);
      const qs = params.toString();
      const res = await api.get<{ data: NfeEntradaLista[] }>(
        `/nfe-entradas${qs ? `?${qs}` : ''}`,
      );
      setRows(res.data);
    } catch (e) {
      setErro(e instanceof Error ? e.message : 'Falha ao carregar NF-e vinculadas.');
    } finally {
      setLoading(false);
    }
  };

  useEffect(() => {
    setDeDraft(de);
    setAteDraft(ate);
  }, [de, ate]);

  useEffect(() => {
    void load(qApplied, de, ate);
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [qApplied, de, ate]);

  const handleSearch = (e: FormEvent) => {
    e.preventDefault();
    patch({ q: q.trim() || null, ...periodPatch({ de: deDraft, ate: ateDraft }, true) });
  };

  return (
    <>
      <PageHeader
        variant="list"
        title="NF-e vinculadas"
        description="Espelho das notas já vinculadas à OC — não é a caixa do fisco."
        actions={
          <>
            <ListHomeLink
              to="/compras/nfe-destinadas"
              className="btn btn-secondary"
              title="Caixa — notas carregadas do fisco, ainda sem vínculo ou em andamento"
            >
              Caixa de NF-e
            </ListHomeLink>
            <ListHomeLink to="/compras/ordens" className="btn btn-secondary">
              Ordens de compra
            </ListHomeLink>
          </>
        }
      />

      {erro ? <p className="form-error">{erro}</p> : null}

      <div className="list-chrome">
        <form onSubmit={handleSearch} className="list-chrome__filters">
          <div className="form-group" style={{ flex: 1, minWidth: 200 }}>
            <label>Buscar</label>
            <input
              value={q}
              onChange={(e) => setQ(e.target.value)}
              placeholder="Número, chave, emitente, OC…"
            />
          </div>
          <div className="form-group">
            <label htmlFor="nfe-vinculadas-de">De</label>
            <input id="nfe-vinculadas-de" type="date" value={deDraft} onChange={(e) => setDeDraft(e.target.value)} />
          </div>
          <div className="form-group">
            <label htmlFor="nfe-vinculadas-ate">Até</label>
            <input id="nfe-vinculadas-ate" type="date" value={ateDraft} onChange={(e) => setAteDraft(e.target.value)} />
          </div>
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
              {hasPeriodo(de, ate) || qApplied
                ? 'Nenhuma NF-e vinculada neste período.'
                : 'Nenhuma NF-e vinculada.'}{' '}
              O espelho nasce quando a <ListHomeLink to="/compras/ordens">ordem de compra</ListHomeLink> é
              recebida com XML. Notas carregadas do fisco ainda sem vínculo ficam na{' '}
              <ListHomeLink to="/compras/nfe-destinadas">Caixa de NF-e</ListHomeLink>.
            </div>
          ) : (
            <table className="data-table">
              <thead>
                <tr>
                  <SortableTh
                    column="emissao"
                    sorts={sorts}
                    sortKey={sortKey}
                    sortDir={sortDir}
                    onSort={requestSort}
                  >
                    Emissão
                  </SortableTh>
                  <SortableTh
                    column="numero"
                    sorts={sorts}
                    sortKey={sortKey}
                    sortDir={sortDir}
                    onSort={requestSort}
                  >
                    NF
                  </SortableTh>
                  <SortableTh
                    column="emitente"
                    sorts={sorts}
                    sortKey={sortKey}
                    sortDir={sortDir}
                    onSort={requestSort}
                  >
                    Emitente
                  </SortableTh>
                  <SortableTh
                    column="valor"
                    sorts={sorts}
                    sortKey={sortKey}
                    sortDir={sortDir}
                    onSort={requestSort}
                  >
                    vNF
                  </SortableTh>
                  <SortableTh
                    column="oc"
                    sorts={sorts}
                    sortKey={sortKey}
                    sortDir={sortDir}
                    onSort={requestSort}
                  >
                    OC
                  </SortableTh>
                  <th>XML</th>
                  <th>Chave</th>
                </tr>
              </thead>
              <tbody>
                {sorted.map((n) => {
                  const go = () => navigate(`/compras/nfe-recebidas/${n.id}`);
                  return (
                    <tr
                      key={n.id}
                      className="clickable"
                      tabIndex={0}
                      role="link"
                      onClick={go}
                      onKeyDown={(e) => activateRow(e, go)}
                    >
                      <td>{formatDate(n.data_emissao)}</td>
                      <td>
                        <strong>
                          {n.numero ?? '—'}
                          {n.serie ? ` / ${n.serie}` : ''}
                        </strong>
                      </td>
                      <td>
                        <div>{n.emit_nome ?? '—'}</div>
                        <div className="muted" style={{ fontSize: '0.85rem' }}>
                          {n.emit_cnpj ? formatCnpjCpf(n.emit_cnpj) : '—'}
                        </div>
                      </td>
                      <td>{formatCurrency(n.valor_nf)}</td>
                      <td
                        onClick={(e) => e.stopPropagation()}
                        onKeyDown={(e) => e.stopPropagation()}
                      >
                        {n.ordem_compra?.id ? (
                          <Link
                            to={`/compras/ordens/${n.ordem_compra.id}`}
                            state={nfeReturn}
                          >
                            {n.ordem_compra.codigo}
                          </Link>
                        ) : (
                          '—'
                        )}
                      </td>
                      <td>{n.xml_armazenado ? 'Sim' : '—'}</td>
                      <td
                        style={{
                          fontFamily: 'ui-monospace, monospace',
                          fontSize: '0.75rem',
                          maxWidth: 140,
                          overflow: 'hidden',
                          textOverflow: 'ellipsis',
                        }}
                        title={n.chave}
                      >
                        {n.chave}
                      </td>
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

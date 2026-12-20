import { useCallback, useEffect, useMemo, useRef, useState } from 'react';
import { PageHeader } from '../components/PageHeader';
import { SortableTh } from '../components/SortableTh';
import { StatusPill } from '../components/StatusPill';
import { api, type BacklogItem } from '../lib/api';
import { useAuth } from '../lib/auth';
import { formatDateTime } from '../lib/format';
import { readQuery } from '../lib/listQuery';
import { useDraftFromApplied, useListSearchParams } from '../lib/useListScreen';
import { useTableSort } from '../lib/useTableSort';

type SituacaoFiltro = 'abertos' | 'concluidos' | 'todos';

const SORT = {
  codigo: (r: BacklogItem) => r.codigo,
  tarefa: (r: BacklogItem) => r.tarefa,
  lancada: (r: BacklogItem) => r.lancado_em,
  concluida: (r: BacklogItem) => r.concluido_em,
  observacao: (r: BacklogItem) => r.observacao_conclusao,
  situacao: (r: BacklogItem) => r.situacao,
};

export function BacklogPage() {
  const { hasGrantedPermission, refresh } = useAuth();
  const canWrite = hasGrantedPermission('backlog.escrever');
  const { params, patch } = useListSearchParams();

  const [rows, setRows] = useState<BacklogItem[]>([]);
  const qApplied = readQuery(params, 'q');
  const situacaoRaw = readQuery(params, 'situacao');
  const situacao: SituacaoFiltro =
    situacaoRaw === 'concluidos' || situacaoRaw === 'todos' ? situacaoRaw : 'abertos';
  const [q, setQ] = useDraftFromApplied(qApplied);
  const [situacaoDraft, setSituacaoDraft] = useState<SituacaoFiltro>(situacao);
  const [loading, setLoading] = useState(true);
  const [error, setError] = useState<string | null>(null);
  const [editingId, setEditingId] = useState<number | null>(null);
  const [draftTarefa, setDraftTarefa] = useState('');
  const [concludingId, setConcludingId] = useState<number | null>(null);
  const [draftObservacao, setDraftObservacao] = useState('');
  const [savingId, setSavingId] = useState<number | null>(null);
  const [novaTarefa, setNovaTarefa] = useState('');
  const [creating, setCreating] = useState(false);
  const { sorted, sorts, sortKey, sortDir, requestSort } = useTableSort(rows, SORT, {
    initialKey: 'lancada',
    initialDir: 'desc',
    syncUrl: true,
  });

  const load = useCallback(async () => {
    setLoading(true);
    setError(null);
    try {
      const apiParams = new URLSearchParams();
      if (qApplied) apiParams.set('q', qApplied);
      if (situacao !== 'todos') apiParams.set('situacao', situacao);

      const qs = apiParams.toString();
      const res = await api.get<{ data: BacklogItem[] }>(`/backlog${qs ? `?${qs}` : ''}`);
      setRows(res.data);
    } catch (e) {
      setError(e instanceof Error ? e.message : 'Falha ao carregar backlog.');
      setRows([]);
    } finally {
      setLoading(false);
    }
  }, [qApplied, situacao]);

  useEffect(() => {
    setSituacaoDraft(situacao);
  }, [situacao]);

  const filtrosProntos = useRef(false);

  useEffect(() => {
    let cancelled = false;
    void (async () => {
      await refresh();
      if (!cancelled) {
        filtrosProntos.current = true;
        await load();
      }
    })();
    return () => {
      cancelled = true;
    };
    // Montagem: sincroniza /me antes da 1ª leitura (RBAC pode ter mudado no servidor).
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, []);

  useEffect(() => {
    if (!filtrosProntos.current) return;
    void load();
  }, [load]);

  const handleSearch = (e: React.FormEvent) => {
    e.preventDefault();
    setEditingId(null);
    setConcludingId(null);
    patch({
      q: q.trim() || null,
      situacao: situacaoDraft === 'abertos' ? null : situacaoDraft,
    });
  };

  const stats = useMemo(() => {
    return {
      total: rows.length,
      abertos: rows.filter((r) => r.situacao === 'ABERTO').length,
      concluidos: rows.filter((r) => r.situacao === 'CONCLUIDO').length,
    };
  }, [rows]);

  const createRow = async (e: React.FormEvent) => {
    e.preventDefault();
    const tarefa = novaTarefa.trim();
    if (!tarefa) return;
    setCreating(true);
    setError(null);
    try {
      await api.post<{ data: BacklogItem }>('/backlog', { tarefa });
      setNovaTarefa('');
      await load();
    } catch (err) {
      setError(err instanceof Error ? err.message : 'Falha ao lançar tarefa.');
    } finally {
      setCreating(false);
    }
  };

  const saveTarefa = async (id: number) => {
    const tarefa = draftTarefa.trim();
    if (!tarefa) return;
    setSavingId(id);
    setError(null);
    try {
      await api.put<{ data: BacklogItem }>(`/backlog/${id}`, { tarefa });
      setEditingId(null);
      await load();
    } catch (e) {
      setError(e instanceof Error ? e.message : 'Falha ao salvar.');
    } finally {
      setSavingId(null);
    }
  };

  const confirmarConclusao = async (id: number) => {
    setSavingId(id);
    setError(null);
    try {
      const observacao = draftObservacao.trim();
      await api.post<{ data: BacklogItem }>(`/backlog/${id}/concluir`, {
        observacao_conclusao: observacao || null,
      });
      setConcludingId(null);
      setDraftObservacao('');
      setEditingId(null);
      await load();
    } catch (e) {
      setError(e instanceof Error ? e.message : 'Falha ao concluir.');
    } finally {
      setSavingId(null);
    }
  };

  const reabrir = async (id: number) => {
    setSavingId(id);
    setError(null);
    try {
      await api.post<{ data: BacklogItem }>(`/backlog/${id}/reabrir`);
      await load();
    } catch (e) {
      setError(e instanceof Error ? e.message : 'Falha ao reabrir.');
    } finally {
      setSavingId(null);
    }
  };

  const excluir = async (id: number) => {
    if (!window.confirm('Excluir este item do backlog?')) return;
    setSavingId(id);
    setError(null);
    try {
      await api.delete<{ ok: boolean }>(`/backlog/${id}`);
      setEditingId(null);
      setConcludingId(null);
      await load();
    } catch (e) {
      setError(e instanceof Error ? e.message : 'Falha ao excluir.');
    } finally {
      setSavingId(null);
    }
  };

  return (
    <>
      <PageHeader
        title="Backlog"
        description={
          canWrite
            ? 'Tarefas desta empresa (BLG-). Lançamento e conclusão com data automática; na conclusão, registre uma observação opcional.'
            : 'Tarefas desta empresa (BLG-). Consulta da situação e do histórico — lançamento e alterações restritos.'
        }
      />

      <div className="card" style={{ marginBottom: '1rem' }}>
        <div className="card-body">
          <form
            onSubmit={handleSearch}
            style={{ display: 'flex', gap: '0.75rem', flexWrap: 'wrap', alignItems: 'flex-end' }}
          >
            <div className="form-group" style={{ flex: 1, minWidth: 200 }}>
              <label>Buscar</label>
              <input
                value={q}
                onChange={(e) => setQ(e.target.value)}
                placeholder="Código BLG, tarefa ou observação"
              />
            </div>
            <div className="form-group" style={{ minWidth: 160 }}>
              <label>Situação</label>
              <select
                value={situacaoDraft}
                onChange={(e) => setSituacaoDraft(e.target.value as SituacaoFiltro)}
              >
                <option value="abertos">Abertos</option>
                <option value="concluidos">Concluídos</option>
                <option value="todos">Todos</option>
              </select>
            </div>
            <button type="submit" className="btn btn-primary" disabled={loading}>
              Filtrar
            </button>
          </form>
          <p className="nat-stats muted">
            {loading
              ? 'Carregando…'
              : `${stats.total} item(ns) · ${stats.abertos} aberto(s) · ${stats.concluidos} concluído(s)`}
          </p>
          {error ? <p className="form-error">{error}</p> : null}
        </div>
      </div>

      {canWrite ? (
        <div className="card" style={{ marginBottom: '1rem' }}>
          <div className="card-body">
            <form
              onSubmit={(e) => void createRow(e)}
              style={{ display: 'flex', gap: '0.75rem', flexWrap: 'wrap', alignItems: 'flex-end' }}
            >
              <div className="form-group" style={{ flex: 1, minWidth: 260 }}>
                <label>Nova tarefa</label>
                <input
                  value={novaTarefa}
                  onChange={(e) => setNovaTarefa(e.target.value)}
                  placeholder="O que precisa ser feito"
                  disabled={creating}
                  maxLength={500}
                />
              </div>
              <button
                type="submit"
                className="btn btn-primary"
                disabled={creating || !novaTarefa.trim()}
              >
                {creating ? 'Lançando…' : 'Lançar'}
              </button>
            </form>
          </div>
        </div>
      ) : null}

      <div className="card">
        <div className="card-body" style={{ padding: 0 }}>
          <div className="table-wrap">
            <table className="data-table nat-table">
              <thead>
                <tr>
                  <SortableTh column="codigo" sorts={sorts} sortKey={sortKey} sortDir={sortDir} onSort={requestSort}>
                    Código
                  </SortableTh>
                  <SortableTh column="tarefa" sorts={sorts} sortKey={sortKey} sortDir={sortDir} onSort={requestSort}>
                    Tarefa
                  </SortableTh>
                  <SortableTh column="lancada" sorts={sorts} sortKey={sortKey} sortDir={sortDir} onSort={requestSort}>
                    Lançada em
                  </SortableTh>
                  <SortableTh
                    column="concluida"
                    sorts={sorts}
                    sortKey={sortKey}
                    sortDir={sortDir}
                    onSort={requestSort}
                  >
                    Concluída em
                  </SortableTh>
                  <SortableTh
                    column="observacao"
                    sorts={sorts}
                    sortKey={sortKey}
                    sortDir={sortDir}
                    onSort={requestSort}
                  >
                    Observação da conclusão
                  </SortableTh>
                  <SortableTh
                    column="situacao"
                    sorts={sorts}
                    sortKey={sortKey}
                    sortDir={sortDir}
                    onSort={requestSort}
                  >
                    Situação
                  </SortableTh>
                  {canWrite ? <th style={{ width: '14rem' }}>Ações</th> : null}
                </tr>
              </thead>
              <tbody>
                {!loading && sorted.length === 0 ? (
                  <tr>
                    <td colSpan={canWrite ? 7 : 6} className="muted" style={{ padding: '1.25rem' }}>
                      Nenhuma tarefa neste filtro.
                      {canWrite ? ' Lance a primeira acima.' : null}
                    </td>
                  </tr>
                ) : (
                  sorted.map((row) => {
                    const isEditing = editingId === row.id;
                    const isConcluding = concludingId === row.id;
                    const saving = savingId === row.id;
                    const aberto = row.situacao === 'ABERTO';
                    return (
                      <tr key={row.id} className={!aberto ? 'nat-row--inactive' : undefined}>
                        <td>
                          <code className="nat-code">{row.codigo}</code>
                        </td>
                        <td>
                          {isEditing ? (
                            <input
                              value={draftTarefa}
                              onChange={(e) => setDraftTarefa(e.target.value)}
                              disabled={saving}
                              aria-label="Tarefa"
                              maxLength={500}
                            />
                          ) : (
                            row.tarefa
                          )}
                        </td>
                        <td>{formatDateTime(row.lancado_em)}</td>
                        <td>{row.concluido_em ? formatDateTime(row.concluido_em) : '—'}</td>
                        <td>
                          {isConcluding ? (
                            <textarea
                              value={draftObservacao}
                              onChange={(e) => setDraftObservacao(e.target.value)}
                              disabled={saving}
                              aria-label="Observação da conclusão"
                              placeholder="Como ficou / o que foi feito (opcional)"
                              maxLength={500}
                              rows={2}
                              style={{ width: '100%', minWidth: 180, resize: 'vertical' }}
                            />
                          ) : row.observacao_conclusao ? (
                            row.observacao_conclusao
                          ) : (
                            <span className="muted">—</span>
                          )}
                        </td>
                        <td>
                          <StatusPill status={aberto ? 'ABERTO' : 'CONCLUIDO'} />
                        </td>
                        {canWrite ? (
                          <td>
                            <div style={{ display: 'flex', gap: '0.35rem', flexWrap: 'wrap' }}>
                              {isEditing ? (
                                <>
                                  <button
                                    type="button"
                                    className="btn btn-primary btn-sm"
                                    disabled={saving || !draftTarefa.trim()}
                                    onClick={() => void saveTarefa(row.id)}
                                  >
                                    Salvar
                                  </button>
                                  <button
                                    type="button"
                                    className="btn btn-secondary btn-sm"
                                    disabled={saving}
                                    onClick={() => setEditingId(null)}
                                  >
                                    Cancelar
                                  </button>
                                </>
                              ) : isConcluding ? (
                                <>
                                  <button
                                    type="button"
                                    className="btn btn-primary btn-sm"
                                    disabled={saving}
                                    onClick={() => void confirmarConclusao(row.id)}
                                  >
                                    Confirmar
                                  </button>
                                  <button
                                    type="button"
                                    className="btn btn-secondary btn-sm"
                                    disabled={saving}
                                    onClick={() => {
                                      setConcludingId(null);
                                      setDraftObservacao('');
                                    }}
                                  >
                                    Cancelar
                                  </button>
                                </>
                              ) : (
                                <>
                                  {aberto ? (
                                    <>
                                      <button
                                        type="button"
                                        className="btn btn-primary btn-sm"
                                        disabled={saving}
                                        onClick={() => {
                                          setEditingId(null);
                                          setConcludingId(row.id);
                                          setDraftObservacao('');
                                        }}
                                      >
                                        Concluir
                                      </button>
                                      <button
                                        type="button"
                                        className="btn btn-secondary btn-sm"
                                        disabled={saving}
                                        onClick={() => {
                                          setConcludingId(null);
                                          setEditingId(row.id);
                                          setDraftTarefa(row.tarefa);
                                        }}
                                      >
                                        Editar
                                      </button>
                                    </>
                                  ) : (
                                    <button
                                      type="button"
                                      className="btn btn-secondary btn-sm"
                                      disabled={saving}
                                      onClick={() => void reabrir(row.id)}
                                    >
                                      Reabrir
                                    </button>
                                  )}
                                  <button
                                    type="button"
                                    className="btn btn-secondary btn-sm"
                                    disabled={saving}
                                    onClick={() => void excluir(row.id)}
                                  >
                                    Excluir
                                  </button>
                                </>
                              )}
                            </div>
                          </td>
                        ) : null}
                      </tr>
                    );
                  })
                )}
              </tbody>
            </table>
          </div>
        </div>
      </div>
    </>
  );
}

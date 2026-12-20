import { useCallback, useEffect, useMemo, useState } from 'react';
import { PageHeader } from '../components/PageHeader';
import { SortableTh } from '../components/SortableTh';
import { StatusPill } from '../components/StatusPill';
import { api, type NaturezaGerencial } from '../lib/api';
import { useAuth } from '../lib/auth';
import { readQuery } from '../lib/listQuery';
import { useDraftFromApplied, useListSearchParams } from '../lib/useListScreen';
import { useTableSort } from '../lib/useTableSort';

const GRUPO_LABELS: Record<number, string> = {
  1: 'Receitas',
  2: 'Custos operacionais',
  3: 'Despesas operacionais',
  4: 'Investimentos / patrimônio',
  5: 'Movimentações não-resultado',
};

type EditDraft = { nome: string; descricao: string };

/** Ordena só as raízes — filhos permanecem sob o pai (hierarquia NAT). */
const SORT = {
  codigo: (n: NaturezaGerencial) => n.codigo_exibicao || n.codigo,
  nome: (n: NaturezaGerencial) => n.nome,
  tipo: (n: NaturezaGerencial) => (n.aceita_lancamento ? 1 : 0),
  situacao: (n: NaturezaGerencial) => (n.ativo ? 0 : 1),
};

function flatten(nodes: NaturezaGerencial[]): NaturezaGerencial[] {
  const out: NaturezaGerencial[] = [];
  const walk = (list: NaturezaGerencial[]) => {
    for (const n of list) {
      out.push(n);
      if (n.children?.length) walk(n.children);
    }
  };
  walk(nodes);
  return out;
}

function NaturezaRow({
  node,
  depth,
  canWrite,
  editingId,
  draft,
  savingId,
  onStartEdit,
  onCancelEdit,
  onDraftChange,
  onSave,
  onToggleAtivo,
}: {
  node: NaturezaGerencial;
  depth: number;
  canWrite: boolean;
  editingId: number | null;
  draft: EditDraft;
  savingId: number | null;
  onStartEdit: (n: NaturezaGerencial) => void;
  onCancelEdit: () => void;
  onDraftChange: (d: EditDraft) => void;
  onSave: (n: NaturezaGerencial) => void;
  onToggleAtivo: (n: NaturezaGerencial) => void;
}) {
  const isEditing = editingId === node.id;
  const saving = savingId === node.id;
  const pad = 0.75 + depth * 1.1;

  return (
    <>
      <tr className={!node.ativo ? 'nat-row--inactive' : undefined}>
        <td style={{ paddingLeft: `${pad}rem` }}>
          <div className="nat-code-cell">
            <code className="nat-code">{node.codigo_exibicao}</code>
            <span className="nat-code-raw">{node.codigo}</span>
          </div>
        </td>
        <td>
          {isEditing ? (
            <div className="nat-edit-fields">
              <input
                value={draft.nome}
                onChange={(e) => onDraftChange({ ...draft, nome: e.target.value })}
                disabled={saving}
                aria-label="Nome"
              />
              <input
                value={draft.descricao}
                onChange={(e) => onDraftChange({ ...draft, descricao: e.target.value })}
                disabled={saving}
                placeholder="Descrição (opcional)"
                aria-label="Descrição"
              />
            </div>
          ) : (
            <div>
              <div className="nat-nome">{node.nome}</div>
              {node.descricao ? <div className="nat-desc">{node.descricao}</div> : null}
            </div>
          )}
        </td>
        <td>
          <span className="nat-tipo-badge">
            {node.aceita_lancamento ? 'Folha' : 'Agrupador'}
          </span>
        </td>
        <td>
          <StatusPill status={node.ativo ? 'ATIVO' : 'INATIVO'} />
        </td>
        <td className="nat-actions">
          {canWrite ? (
            isEditing ? (
              <>
                <button
                  type="button"
                  className="btn btn-primary btn-sm"
                  disabled={saving || !draft.nome.trim()}
                  onClick={() => onSave(node)}
                >
                  Salvar
                </button>
                <button
                  type="button"
                  className="btn btn-secondary btn-sm"
                  disabled={saving}
                  onClick={onCancelEdit}
                >
                  Cancelar
                </button>
              </>
            ) : (
              <>
                <button
                  type="button"
                  className="btn btn-secondary btn-sm"
                  onClick={() => onStartEdit(node)}
                >
                  Editar
                </button>
                <button
                  type="button"
                  className="btn btn-secondary btn-sm"
                  disabled={saving}
                  onClick={() => onToggleAtivo(node)}
                >
                  {node.ativo ? 'Inativar' : 'Reativar'}
                </button>
              </>
            )
          ) : (
            <span className="muted">—</span>
          )}
        </td>
      </tr>
      {(node.children ?? []).map((child) => (
        <NaturezaRow
          key={child.id}
          node={child}
          depth={depth + 1}
          canWrite={canWrite}
          editingId={editingId}
          draft={draft}
          savingId={savingId}
          onStartEdit={onStartEdit}
          onCancelEdit={onCancelEdit}
          onDraftChange={onDraftChange}
          onSave={onSave}
          onToggleAtivo={onToggleAtivo}
        />
      ))}
    </>
  );
}

export function NaturezasGerenciaisPage() {
  const { hasPermission } = useAuth();
  const canWrite = hasPermission('natureza_gerencial.escrever');
  const { params, patch } = useListSearchParams();

  const [tree, setTree] = useState<NaturezaGerencial[]>([]);
  const [gruposMeta, setGruposMeta] = useState<Record<string, string>>({});
  const grupo = readQuery(params, 'grupo');
  const qApplied = readQuery(params, 'q');
  const somenteAtivos = params.get('ativos') === '1';
  const [q, setQ] = useDraftFromApplied(qApplied);
  const [grupoDraft, setGrupoDraft] = useState(grupo);
  const [ativosDraft, setAtivosDraft] = useState(somenteAtivos);
  const [loading, setLoading] = useState(true);
  const [error, setError] = useState<string | null>(null);
  const [editingId, setEditingId] = useState<number | null>(null);
  const [draft, setDraft] = useState<EditDraft>({ nome: '', descricao: '' });
  const [savingId, setSavingId] = useState<number | null>(null);
  const { sorted, sorts, sortKey, sortDir, requestSort } = useTableSort(tree, SORT, { syncUrl: true });

  const load = useCallback(async () => {
    setLoading(true);
    setError(null);
    try {
      const apiParams = new URLSearchParams();
      apiParams.set('formato', 'arvore');
      if (grupo) apiParams.set('grupo', grupo);
      if (qApplied) apiParams.set('q', qApplied);
      if (somenteAtivos) apiParams.set('ativos', '1');

      const res = await api.get<{
        data: NaturezaGerencial[];
        meta: { grupos: Record<string, string> };
      }>(`/naturezas-gerenciais?${apiParams.toString()}`);

      setTree(res.data);
      setGruposMeta(res.meta?.grupos ?? {});
    } catch (e) {
      setError(e instanceof Error ? e.message : 'Falha ao carregar naturezas gerenciais.');
      setTree([]);
    } finally {
      setLoading(false);
    }
  }, [grupo, qApplied, somenteAtivos]);

  useEffect(() => {
    setGrupoDraft(grupo);
    setAtivosDraft(somenteAtivos);
  }, [grupo, somenteAtivos]);

  useEffect(() => {
    void load();
  }, [load]);

  const handleSearch = (e: React.FormEvent) => {
    e.preventDefault();
    setEditingId(null);
    patch({
      q: q.trim() || null,
      grupo: grupoDraft || null,
      ativos: ativosDraft ? '1' : null,
    });
  };

  const stats = useMemo(() => {
    const all = flatten(tree);
    return {
      total: all.length,
      folhas: all.filter((n) => n.aceita_lancamento).length,
      inativas: all.filter((n) => !n.ativo).length,
    };
  }, [tree]);

  const patchNode = async (id: number, body: Partial<NaturezaGerencial>) => {
    setSavingId(id);
    setError(null);
    try {
      await api.patch<{ data: NaturezaGerencial }>(`/naturezas-gerenciais/${id}`, body);
      setEditingId(null);
      await load();
    } catch (e) {
      setError(e instanceof Error ? e.message : 'Falha ao salvar.');
    } finally {
      setSavingId(null);
    }
  };

  const grupoOptions = Object.keys(gruposMeta).length
    ? Object.entries(gruposMeta)
    : Object.entries(GRUPO_LABELS).map(([k, v]) => [k, v] as [string, string]);

  return (
    <>
      <PageHeader
        variant="list"
        title="Naturezas gerenciais"
        description="Classificação interna (NAT-) — não é plano de contas."
      />

      <div className="list-chrome">
        <form onSubmit={handleSearch} className="list-chrome__filters">
          <div className="form-group" style={{ flex: 1, minWidth: 200 }}>
            <label>Buscar</label>
            <input
              value={q}
              onChange={(e) => setQ(e.target.value)}
              placeholder="Código NAT, código ou nome"
            />
          </div>
          <div className="form-group" style={{ minWidth: 200 }}>
            <label>Grupo</label>
            <select value={grupoDraft} onChange={(e) => setGrupoDraft(e.target.value)}>
              <option value="">Todos (1–5)</option>
              {grupoOptions.map(([id, label]) => (
                <option key={id} value={id}>
                  {id}. {label}
                </option>
              ))}
            </select>
          </div>
          <div className="form-group" style={{ minWidth: 140 }}>
            <label>&nbsp;</label>
            <label className="nat-check">
              <input
                type="checkbox"
                checked={ativosDraft}
                onChange={(e) => setAtivosDraft(e.target.checked)}
              />
              Só ativas
            </label>
          </div>
          <button type="submit" className="btn btn-primary" disabled={loading}>
            Filtrar
          </button>
        </form>
        <p className="list-chrome__hint">
          {loading
            ? 'Carregando…'
            : `${stats.total} itens · ${stats.folhas} folhas (aceitam lançamento) · ${stats.inativas} inativas`}
        </p>
        {error ? <p className="form-error">{error}</p> : null}
      </div>

      <div className="card">
        <div className="card-body" style={{ padding: 0 }}>
          <div className="table-wrap">
            <table className="data-table nat-table">
              <thead>
                <tr>
                  <SortableTh column="codigo" sorts={sorts} sortKey={sortKey} sortDir={sortDir} onSort={requestSort}>
                    Código
                  </SortableTh>
                  <SortableTh column="nome" sorts={sorts} sortKey={sortKey} sortDir={sortDir} onSort={requestSort}>
                    Nome
                  </SortableTh>
                  <SortableTh column="tipo" sorts={sorts} sortKey={sortKey} sortDir={sortDir} onSort={requestSort}>
                    Tipo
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
                  <th style={{ width: '12rem' }}>Ações</th>
                </tr>
              </thead>
              <tbody>
                {!loading && sorted.length === 0 ? (
                  <tr>
                    <td colSpan={5} className="muted" style={{ padding: '1.25rem' }}>
                      Nenhuma natureza encontrada.
                    </td>
                  </tr>
                ) : (
                  sorted.map((node) => (
                    <NaturezaRow
                      key={node.id}
                      node={node}
                      depth={0}
                      canWrite={canWrite}
                      editingId={editingId}
                      draft={draft}
                      savingId={savingId}
                      onStartEdit={(n) => {
                        setEditingId(n.id);
                        setDraft({ nome: n.nome, descricao: n.descricao ?? '' });
                      }}
                      onCancelEdit={() => setEditingId(null)}
                      onDraftChange={setDraft}
                      onSave={(n) =>
                        void patchNode(n.id, {
                          nome: draft.nome.trim(),
                          descricao: draft.descricao.trim() || null,
                        })
                      }
                      onToggleAtivo={(n) => void patchNode(n.id, { ativo: !n.ativo })}
                    />
                  ))
                )}
              </tbody>
            </table>
          </div>
        </div>
      </div>
    </>
  );
}

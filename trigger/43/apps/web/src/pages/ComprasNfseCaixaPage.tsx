import { useEffect, useMemo, useRef, useState, type FormEvent } from 'react';
import { Link, useLocation } from 'react-router-dom';
import {
  NfsePrestadorCadastroCard,
  NfsePrestadorMark,
  prestadorLabel,
  prestadorTitle,
  type NfsePrestador,
} from '../components/NfsePrestadorCadastroCard';
import { ListHomeLink } from '../components/ListHomeLink';
import { PageHeader } from '../components/PageHeader';
import { SortableTh } from '../components/SortableTh';
import { api } from '../lib/api';
import { useAuth } from '../lib/auth';
import { formatCnpjCpf, formatCurrency, formatDate } from '../lib/format';
import { periodPatch, readQuery, resolvePeriodFromUrl } from '../lib/listQuery';
import { buildReturnState } from '../lib/navReturn';
import { appendPeriodo, currentMonthRange } from '../lib/periodo';
import { useDraftFromApplied, useListSearchParams } from '../lib/useListScreen';
import { useTableSort } from '../lib/useTableSort';

type Nota = {
  id: number;
  numero: string | null;
  data_emissao: string | null;
  emit_nome: string | null;
  emit_cnpj: string | null;
  valor_total: string | null;
  situacao: string;
  chave: string | null;
  tem_xml?: boolean;
  prestador?: NfsePrestador;
};

type Sync = {
  sync_status: string;
  sync_mensagem: string | null;
  ultimo_nsu: string;
  pode_sincronizar: boolean;
};

const SORT = {
  emissao: (n: Nota) => n.data_emissao,
  numero: (n: Nota) => n.numero,
  prestador: (n: Nota) => n.emit_nome,
  valor: (n: Nota) => Number(n.valor_total ?? 0),
  cadastro: (n: Nota) => n.prestador?.status ?? '',
};

export function ComprasNfseCaixaPage() {
  const { hasPermission } = useAuth();
  const location = useLocation();
  const { params, patch } = useListSearchParams();
  const podeParceiro = hasPermission('parceiro.escrever');
  const mesAtual = currentMonthRange();
  const caixaReturn = buildReturnState(
    `${location.pathname}${location.search}`,
    'Voltar à caixa',
  );
  const [rows, setRows] = useState<Nota[]>([]);
  const qApplied = readQuery(params, 'q');
  const cadastro = readQuery(params, 'cadastro');
  const periodo = resolvePeriodFromUrl(params, mesAtual);
  const de = periodo.de;
  const ate = periodo.ate;
  const [q, setQ] = useDraftFromApplied(qApplied);
  const [deDraft, setDeDraft] = useState(de);
  const [ateDraft, setAteDraft] = useState(ate);
  const [sync, setSync] = useState<Sync | null>(null);
  const [loading, setLoading] = useState(true);
  const [erro, setErro] = useState<string | null>(null);
  const [sincronizando, setSincronizando] = useState(false);
  const [cadastroNota, setCadastroNota] = useState<Nota | null>(null);
  const pollRef = useRef<number | null>(null);

  const load = async (search?: string, deVal?: string, ateVal?: string) => {
    setLoading(true);
    setErro(null);
    try {
      const apiParams = new URLSearchParams();
      apiParams.set('situacao', 'NA_CAIXA');
      if (search) apiParams.set('q', search);
      appendPeriodo(apiParams, deVal, ateVal);
      const [lista, estado] = await Promise.all([
        api.get<{ data: Nota[] }>(`/nfse-tomadas?${apiParams.toString()}`),
        api.get<{ data: Sync }>('/nfse-sync'),
      ]);
      setRows(lista.data);
      setSync(estado.data);
    } catch (e) {
      setErro(e instanceof Error ? e.message : 'Não foi possível carregar a caixa de NFS-e.');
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
    return () => {
      if (pollRef.current != null) window.clearInterval(pollRef.current);
    };
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [qApplied, de, ate]);

  useEffect(() => {
    if (sync?.sync_status !== 'RUNNING') {
      if (pollRef.current != null) {
        window.clearInterval(pollRef.current);
        pollRef.current = null;
      }
      setSincronizando(false);
      return;
    }
    if (pollRef.current != null) return;
    pollRef.current = window.setInterval(() => {
      void load(qApplied, de, ate);
    }, 2500);
  }, [sync?.sync_status, qApplied, de, ate]);

  const handleSearch = (ev: FormEvent) => {
    ev.preventDefault();
    patch({
      q: q.trim() || null,
      cadastro: cadastro || null,
      ...periodPatch({ de: deDraft, ate: ateDraft }, true),
    });
  };

  const atualizar = async () => {
    setSincronizando(true);
    setErro(null);
    try {
      await api.post('/nfse-sync', {});
      await load(qApplied, de, ate);
    } catch (e) {
      setErro(e instanceof Error ? e.message : 'Não foi possível atualizar a caixa.');
    } finally {
      setSincronizando(false);
    }
  };

  const filtradas = useMemo(
    () => (cadastro ? rows.filter((n) => n.prestador?.status === cadastro) : rows),
    [rows, cadastro],
  );
  const { sorted, sorts, sortKey, sortDir, requestSort } = useTableSort(filtradas, SORT, {
    initialKey: 'emissao',
    initialDir: 'desc',
    syncUrl: true,
  });

  const abrirCadastro = (nota: Nota) => {
    const info = nota.prestador;
    if (!info || !podeParceiro || !info.pode_cadastrar) return;
    setCadastroNota(nota);
  };

  return (
    <>
      <PageHeader
        variant="list"
        title="Caixa de NFS-e"
        description="Serviços tomados — conferência gera contas a pagar. Sem estoque."
        actions={
          <>
            <button
              type="button"
              className="btn btn-secondary"
              onClick={() => void atualizar()}
              disabled={sincronizando || sync?.pode_sincronizar === false}
            >
              {sincronizando ? 'Atualizando…' : 'Atualizar do fisco'}
            </button>
            <ListHomeLink to="/compras/nfse-vinculadas" className="btn btn-secondary">
              NFS-e vinculadas
            </ListHomeLink>
          </>
        }
      />

      {erro ? <p className="form-error">{erro}</p> : null}

      <div className="list-chrome">
        {sync?.sync_mensagem ? <p className="list-chrome__hint">{sync.sync_mensagem}</p> : null}
        <form onSubmit={handleSearch} className="nfe-destinadas-filters list-chrome__filters">
          <input
            className="nfe-destinadas-search"
            value={q}
            onChange={(e) => setQ(e.target.value)}
            placeholder="Número, prestador, CNPJ, chave…"
            aria-label="Buscar"
          />
          <label className="nfe-destinadas-date">
            <span>De</span>
            <input type="date" value={deDraft} onChange={(e) => setDeDraft(e.target.value)} />
          </label>
          <label className="nfe-destinadas-date">
            <span>Até</span>
            <input type="date" value={ateDraft} onChange={(e) => setAteDraft(e.target.value)} />
          </label>
          <select
            className="nfe-destinadas-select nfe-destinadas-select--situacao"
            value={cadastro}
            onChange={(e) => patch({ cadastro: e.target.value || null })}
            aria-label="Cadastro do prestador"
          >
            <option value="">Todos os prestadores</option>
            <option value="nao_cadastrado">Não cadastrado</option>
            <option value="sem_papel">Sem papel fornecedor</option>
            <option value="cadastrado">Cadastrado</option>
          </select>
          <button type="submit" className="btn btn-secondary">
            Filtrar
          </button>
        </form>
      </div>

      {cadastroNota ? (
        <NfsePrestadorCadastroCard
          notaId={cadastroNota.id}
          numero={cadastroNota.numero}
          emitNome={cadastroNota.emit_nome}
          onClose={() => setCadastroNota(null)}
          onCommitted={() => {
            setCadastroNota(null);
            void load(qApplied, de, ate);
          }}
        />
      ) : null}

      <div className="card">
        <div className="table-wrap table-wrap--freeze">
          {loading ? (
            <div className="loading">Carregando…</div>
          ) : sorted.length === 0 ? (
            <div className="empty-state">
              {rows.length > 0 ? (
                <>Nenhuma NFS-e com este cadastro de prestador neste resultado.</>
              ) : qApplied ? (
                <>Nenhuma NFS-e neste filtro.</>
              ) : de || ate ? (
                <>
                  Nenhuma NFS-e neste período. Ajuste De/Até e clique em Filtrar.
                </>
              ) : (
                <>
                  Nenhuma NFS-e aguardando conferência. Atualizar do fisco consulta o ADN de produção com o
                  certificado A1. O pagamento só nasce quando você confirma a nota.
                </>
              )}
            </div>
          ) : (
            <table className="data-table">
              <thead>
                <tr>
                  <SortableTh column="emissao" sorts={sorts} sortKey={sortKey} sortDir={sortDir} onSort={requestSort}>
                    Emissão
                  </SortableTh>
                  <SortableTh column="numero" sorts={sorts} sortKey={sortKey} sortDir={sortDir} onSort={requestSort}>
                    Número
                  </SortableTh>
                  <SortableTh column="prestador" sorts={sorts} sortKey={sortKey} sortDir={sortDir} onSort={requestSort}>
                    Prestador
                  </SortableTh>
                  <SortableTh
                    column="cadastro"
                    label="Cadastro do prestador"
                    sorts={sorts}
                    sortKey={sortKey}
                    sortDir={sortDir}
                    onSort={requestSort}
                  >
                    <span title="Prestador cadastrado como fornecedor?">Prest.</span>
                  </SortableTh>
                  <SortableTh
                    column="valor"
                    className="num"
                    sorts={sorts}
                    sortKey={sortKey}
                    sortDir={sortDir}
                    onSort={requestSort}
                  >
                    Valor
                  </SortableTh>
                  <th></th>
                </tr>
              </thead>
              <tbody>
                {sorted.map((n) => {
                  const info = n.prestador;
                  const title = prestadorTitle(info, podeParceiro, Boolean(n.tem_xml));
                  const label = prestadorLabel(info?.status);
                  const clicavel =
                    info?.status === 'cadastrado' ||
                    (podeParceiro && info?.pode_cadastrar && (info.status === 'nao_cadastrado' || info.status === 'sem_papel'));

                  return (
                    <tr key={n.id}>
                      <td className="nfse-nowrap">{n.data_emissao ? formatDate(n.data_emissao) : '—'}</td>
                      <td className="nfse-nowrap">{n.numero || '—'}</td>
                      <td className="nfse-prestador">
                        <div>{n.emit_nome || '—'}</div>
                        {n.emit_cnpj ? <div className="muted nfse-prestador-doc">{formatCnpjCpf(n.emit_cnpj)}</div> : null}
                      </td>
                      <td className="dfe-cadastro-cell">
                        {info?.status === 'cadastrado' && info.parceiro_id ? (
                          <Link
                            to={`/parceiros/${info.parceiro_id}`}
                            title={title}
                            className="dfe-cadastro-link"
                            state={caixaReturn}
                          >
                            <NfsePrestadorMark prestador={info} title={title} ariaLabel={label} />
                          </Link>
                        ) : clicavel ? (
                          <button
                            type="button"
                            className="dfe-cadastro-btn"
                            title={title}
                            aria-label={label}
                            onClick={() => abrirCadastro(n)}
                          >
                            <NfsePrestadorMark prestador={info} title={title} ariaLabel={label} />
                          </button>
                        ) : (
                          <NfsePrestadorMark prestador={info} title={title} ariaLabel={label} />
                        )}
                      </td>
                      <td className="num">{n.valor_total ? formatCurrency(Number(n.valor_total)) : '—'}</td>
                      <td>
                        <Link to={`/compras/nfse-tomadas/${n.id}`} state={caixaReturn}>
                          Conferir
                        </Link>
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

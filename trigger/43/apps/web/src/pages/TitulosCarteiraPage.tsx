import { useCallback, useEffect, useMemo, useState, type KeyboardEvent } from 'react';
import { useSearchParams } from 'react-router-dom';
import { IconFiltro, IconFinanceiro, IconPlus } from '../components/NavIcons';
import { PageHeader } from '../components/PageHeader';
import { SortableTh } from '../components/SortableTh';
import { StatusPill } from '../components/StatusPill';
import { TituloAvulsoOverlay, type TituloAvulsoPayload } from '../components/TituloAvulsoOverlay';
import { TituloFichaOverlay, type TituloBaixaPayload } from '../components/TituloFichaOverlay';
import {
  ApiError,
  api,
  type EmpresaContaFinanceira,
  type NaturezaGerencial,
  type Parceiro,
  type Titulo,
  type TituloCarteiraMeta,
} from '../lib/api';
import { useAuth } from '../lib/auth';
import { titStatusLabel } from '../lib/comprasUi';
import { titFaixaLabel, titOrigemLabel, TIT_FORMAS } from '../lib/financeiroUi';
import { formatCurrency, formatDate } from '../lib/format';
import { useTableSort } from '../lib/useTableSort';

const SORT = {
  codigo: (t: Titulo) => t.codigo,
  parceiro: (t: Titulo) => t.parceiro?.razao_social,
  origem: (t: Titulo) => t.origem,
  documento: (t: Titulo) => t.documento,
  natureza: (t: Titulo) => t.natureza?.codigo,
  vencimento: (t: Titulo) => t.vencimento,
  valor: (t: Titulo) => Number(t.valor),
  saldo: (t: Titulo) => Number(t.saldo),
  status: (t: Titulo) => t.status,
};

function activateRow(e: KeyboardEvent, go: () => void) {
  if (e.key === 'Enter' || e.key === ' ') {
    e.preventDefault();
    go();
  }
}

function parceiroNome(t: Titulo): string {
  return t.parceiro?.nome_fantasia || t.parceiro?.razao_social || '—';
}

type Props = {
  tipo: 'RECEBER' | 'PAGAR';
};

const EMPTY_META: TituloCarteiraMeta = {
  tipo: 'PAGAR',
  statuses: [],
  formas: TIT_FORMAS,
  faixas: [],
  aging: [],
  aberto: { count: 0, saldo: '0.00' },
  previsao: {
    receber_saldo: '0.00',
    pagar_saldo: '0.00',
    liquido: '0.00',
    legenda: '',
  },
};

export function TitulosCarteiraPage({ tipo }: Props) {
  const receber = tipo === 'RECEBER';
  const { hasPermission, empresaId } = useAuth();
  const canWrite = hasPermission('financeiro.escrever');
  const [searchParams, setSearchParams] = useSearchParams();

  const situacao = (searchParams.get('situacao') ?? 'aberto').toLowerCase();
  const faixa = searchParams.get('faixa') ?? '';
  const qParam = searchParams.get('q') ?? '';
  const tituloParam = searchParams.get('titulo') ?? '';

  const [q, setQ] = useState(qParam);
  const [titulos, setTitulos] = useState<Titulo[]>([]);
  const [meta, setMeta] = useState<TituloCarteiraMeta>(EMPTY_META);
  const [contas, setContas] = useState<EmpresaContaFinanceira[]>([]);
  const [parceiros, setParceiros] = useState<Parceiro[]>([]);
  const [naturezas, setNaturezas] = useState<NaturezaGerencial[]>([]);
  const [loading, setLoading] = useState(true);
  const [selected, setSelected] = useState<Titulo | null>(null);
  const [baixando, setBaixando] = useState(false);
  const [novo, setNovo] = useState(false);
  const [error, setError] = useState<string | null>(null);
  const [overlayErro, setOverlayErro] = useState<string | null>(null);
  const [avulsoErro, setAvulsoErro] = useState<string | null>(null);
  const [msg, setMsg] = useState<string | null>(null);

  const [contaId, setContaId] = useState('');
  const [busy, setBusy] = useState(false);

  const { sorted, sorts, sortKey, sortDir, requestSort } = useTableSort(titulos, SORT, { syncUrl: true });

  const setFiltro = useCallback(
    (patch: Record<string, string | null>) => {
      const next = new URLSearchParams(searchParams);
      for (const [k, v] of Object.entries(patch)) {
        if (v === null || v === '') next.delete(k);
        else next.set(k, v);
      }
      setSearchParams(next, { replace: true });
    },
    [searchParams, setSearchParams],
  );

  const load = async () => {
    setLoading(true);
    try {
      const params = new URLSearchParams();
      params.set('tipo', tipo);
      if (situacao && situacao !== 'todos') params.set('situacao', situacao);
      if (faixa) params.set('faixa', faixa);
      if (qParam) params.set('q', qParam);
      const res = await api.get<{ data: Titulo[]; meta: TituloCarteiraMeta }>(
        `/titulos?${params.toString()}`,
      );
      setTitulos(res.data);
      setMeta(res.meta ?? EMPTY_META);
    } finally {
      setLoading(false);
    }
  };

  useEffect(() => {
    setQ(qParam);
    void load();
  }, [tipo, situacao, faixa, qParam]);

  useEffect(() => {
    if (!empresaId) return;
    void api
      .get<{ data: { contas_financeiras?: EmpresaContaFinanceira[] } }>(`/empresas/${empresaId}`)
      .then((emp) => {
        const list = (emp.data.contas_financeiras ?? []).filter((c) => c.ativa !== false);
        setContas(list);
        const principal = list.find((c) => c.principal) ?? list[0];
        if (principal) setContaId(String(principal.id));
      })
      .catch(() => setContas([]));
  }, [empresaId]);

  useEffect(() => {
    if (!canWrite) return;
    void Promise.all([
      api.get<{ data: Parceiro[] }>('/parceiros'),
      api.get<{ data: NaturezaGerencial[] }>('/consulta/naturezas-gerenciais'),
    ])
      .then(([p, n]) => {
        setParceiros(p.data);
        setNaturezas(n.data);
      })
      .catch(() => {
        setParceiros([]);
        setNaturezas([]);
      });
  }, [canWrite, empresaId]);

  useEffect(() => {
    if (!tituloParam) return;
    const found = titulos.find((t) => String(t.id) === tituloParam);
    if (found) setSelected(found);
  }, [tituloParam, titulos]);

  const naturezasAvulso = useMemo(() => {
    return naturezas.filter((n) => {
      if (receber) return n.grupo === 1 || n.grupo === 5;
      return n.grupo === 2 || n.grupo === 3 || n.grupo === 4 || n.grupo === 5;
    });
  }, [naturezas, receber]);

  const openFicha = (t: Titulo, iniciarBaixa = false) => {
    setSelected(t);
    setBaixando(iniciarBaixa && (t.status === 'ABERTO' || t.status === 'PARCIAL'));
    setError(null);
    setOverlayErro(null);
    setMsg(null);
    setNovo(false);
    setFiltro({ titulo: String(t.id) });
  };

  const closeFicha = useCallback(() => {
    setSelected(null);
    setBaixando(false);
    setOverlayErro(null);
    setFiltro({ titulo: null });
  }, [setFiltro]);

  const baixar = async (payload: TituloBaixaPayload) => {
    if (!selected) return;
    setOverlayErro(null);
    setMsg(null);
    setBusy(true);
    try {
      await api.post(`/titulos/${selected.id}/baixar`, payload);
      setMsg(`Baixa registrada em ${selected.codigo}.`);
      closeFicha();
      await load();
    } catch (err) {
      setOverlayErro(err instanceof ApiError ? err.message : 'Falha na baixa.');
    } finally {
      setBusy(false);
    }
  };

  const criarAvulso = async (payload: TituloAvulsoPayload) => {
    setAvulsoErro(null);
    setMsg(null);
    setBusy(true);
    try {
      const res = await api.post<{ data: Titulo }>('/titulos', {
        tipo,
        ...payload,
      });
      setMsg(`Lançamento ${res.data.codigo} criado.`);
      setNovo(false);
      await load();
      openFicha(res.data);
    } catch (err) {
      setAvulsoErro(err instanceof ApiError ? err.message : 'Não foi possível criar o lançamento.');
    } finally {
      setBusy(false);
    }
  };

  const cancelarAvulso = async (motivo: string) => {
    if (!selected) return;
    setOverlayErro(null);
    setBusy(true);
    try {
      await api.post(`/titulos/${selected.id}/cancelar`, { motivo });
      setMsg(`${selected.codigo} cancelado.`);
      closeFicha();
      await load();
    } catch (err) {
      setOverlayErro(err instanceof ApiError ? err.message : 'Não foi possível cancelar.');
    } finally {
      setBusy(false);
    }
  };

  const title = receber ? 'Contas a receber' : 'Contas a pagar';
  const description = receber
    ? 'Carteira a receber — aging operacional. Não é DRE.'
    : 'Carteira a pagar — compra, comissão e avulso. Não é DRE.';

  const liquidoNeg = Number(meta.previsao.liquido) < 0;

  return (
    <>
      <PageHeader variant="list" title={title} description={description} />

      {qParam ? (
        <p className="form-hint">Filtrado por «{qParam}».</p>
      ) : null}

      {msg && <div className="alert alert-success">{msg}</div>}
      {error && <div className="alert alert-error">{error}</div>}

      <div className="list-chrome list-chrome--fin">
        <section className="fin-previsao fin-previsao--dense" aria-label="Previsão operacional">
          <div>
            <span className="fin-previsao-label">A receber</span>
            <strong>{formatCurrency(meta.previsao.receber_saldo)}</strong>
          </div>
          <div>
            <span className="fin-previsao-label">A pagar</span>
            <strong>{formatCurrency(meta.previsao.pagar_saldo)}</strong>
          </div>
          <div className={liquidoNeg ? 'is-neg' : undefined}>
            <span className="fin-previsao-label">Líquido operacional</span>
            <strong>{formatCurrency(meta.previsao.liquido)}</strong>
          </div>
        </section>

        <div className="fin-aging-grid fin-aging-grid--dense" role="group" aria-label="Aging">
          <button
            type="button"
            className={`fin-aging${!faixa ? ' is-active' : ''}`}
            onClick={() => setFiltro({ faixa: null })}
          >
            <span>Em aberto</span>
            <strong>{formatCurrency(meta.aberto.saldo)}</strong>
            <em>{meta.aberto.count} título{meta.aberto.count === 1 ? '' : 's'}</em>
          </button>
          {meta.aging.map((fx) => {
            const alerta = fx.id !== 'A_VENCER' && fx.count > 0 && fx.id !== 'VENCE_HOJE';
            const hoje = fx.id === 'VENCE_HOJE' && fx.count > 0;
            return (
              <button
                key={fx.id}
                type="button"
                className={`fin-aging${faixa === fx.id ? ' is-active' : ''}${alerta ? ' is-alerta' : ''}${hoje ? ' is-hoje' : ''}`}
                onClick={() => setFiltro({ faixa: faixa === fx.id ? null : fx.id, situacao: 'aberto' })}
              >
                <span>{fx.label}</span>
                <strong>{formatCurrency(fx.saldo)}</strong>
                <em>{fx.count} título{fx.count === 1 ? '' : 's'}</em>
              </button>
            );
          })}
        </div>

        <form
          onSubmit={(e) => {
            e.preventDefault();
            setFiltro({ q: q.trim() || null });
          }}
          className="list-chrome__filters"
        >
          <div className="form-group" style={{ flex: 2, minWidth: 180 }}>
            <label>Buscar</label>
            <input
              value={q}
              onChange={(e) => setQ(e.target.value)}
              placeholder={receber ? 'TIT, cliente, PED, FAT, natureza…' : 'TIT, fornecedor, OC, documento…'}
            />
          </div>
          <div className="form-group" style={{ minWidth: 120 }}>
            <label>Situação</label>
            <select
              value={situacao === 'todos' ? 'todos' : 'aberto'}
              onChange={(e) => setFiltro({ situacao: e.target.value })}
            >
              <option value="aberto">Em aberto</option>
              <option value="todos">Todas</option>
            </select>
          </div>
          <button type="submit" className="btn btn-secondary">
            <IconFiltro />
            Filtrar
          </button>
          {canWrite ? (
            <button
              type="button"
              className="btn btn-primary"
              onClick={() => {
                closeFicha();
                setNovo(true);
                setAvulsoErro(null);
                setError(null);
                setMsg(null);
              }}
            >
              <IconPlus />
              Lançamento pontual
            </button>
          ) : null}
        </form>
      </div>

      <div className="card">
        <div className="table-wrap table-wrap--freeze">
          {loading ? (
            <div className="loading">Carregando…</div>
          ) : sorted.length === 0 ? (
            <div className="empty-state">
              {receber ? 'Nenhum título a receber neste filtro.' : 'Nenhum título a pagar neste filtro.'}
            </div>
          ) : (
            <table className="data-table">
              <thead>
                <tr>
                  <SortableTh column="codigo" sorts={sorts} sortKey={sortKey} sortDir={sortDir} onSort={requestSort}>
                    Código
                  </SortableTh>
                  <SortableTh
                    column="parceiro"
                    sorts={sorts}
                    sortKey={sortKey}
                    sortDir={sortDir}
                    onSort={requestSort}
                  >
                    {receber ? 'Cliente' : 'Parceiro'}
                  </SortableTh>
                  <SortableTh
                    column="origem"
                    sorts={sorts}
                    sortKey={sortKey}
                    sortDir={sortDir}
                    onSort={requestSort}
                  >
                    Origem
                  </SortableTh>
                  <SortableTh
                    column="documento"
                    sorts={sorts}
                    sortKey={sortKey}
                    sortDir={sortDir}
                    onSort={requestSort}
                  >
                    Documento
                  </SortableTh>
                  <SortableTh
                    column="natureza"
                    sorts={sorts}
                    sortKey={sortKey}
                    sortDir={sortDir}
                    onSort={requestSort}
                  >
                    Natureza
                  </SortableTh>
                  <SortableTh
                    column="vencimento"
                    sorts={sorts}
                    sortKey={sortKey}
                    sortDir={sortDir}
                    onSort={requestSort}
                  >
                    Vencimento
                  </SortableTh>
                  <SortableTh column="saldo" sorts={sorts} sortKey={sortKey} sortDir={sortDir} onSort={requestSort}>
                    Saldo
                  </SortableTh>
                  <SortableTh column="status" sorts={sorts} sortKey={sortKey} sortDir={sortDir} onSort={requestSort}>
                    Status
                  </SortableTh>
                  <th className="acoes" aria-label="Ações" />
                </tr>
              </thead>
              <tbody>
                {sorted.map((t) => {
                  const go = () => openFicha(t);
                  return (
                    <tr
                      key={t.id}
                      className={`clickable${t.vencido ? ' is-vencido' : ''}${selected?.id === t.id ? ' is-selected' : ''}`}
                      onClick={go}
                      onKeyDown={(e) => activateRow(e, go)}
                      tabIndex={0}
                    >
                      <td>{t.codigo}</td>
                      <td>{parceiroNome(t)}</td>
                      <td>{titOrigemLabel(t.origem)}</td>
                      <td>
                        {t.documento || '—'}
                        {t.n_dup ? <div className="muted">dup {t.n_dup}</div> : null}
                      </td>
                      <td>
                        {t.natureza ? (
                          <>
                            {t.natureza.codigo_exibicao}
                            <div className="muted">{t.natureza.nome}</div>
                          </>
                        ) : (
                          '—'
                        )}
                      </td>
                      <td>
                        {formatDate(t.vencimento)}
                        {t.vencido ? (
                          <div className="muted">
                            {t.dias_atraso} dia{t.dias_atraso === 1 ? '' : 's'} · {titFaixaLabel(t.faixa_aging)}
                          </div>
                        ) : t.faixa_aging === 'VENCE_HOJE' ? (
                          <div className="muted">Hoje</div>
                        ) : null}
                      </td>
                      <td>{formatCurrency(t.saldo)}</td>
                      <td>
                        <StatusPill status={titStatusLabel(t.status)} />
                        {t.vencido ? <StatusPill status="Vencido" /> : null}
                      </td>
                      <td className="acoes" onClick={(e) => e.stopPropagation()}>
                        {canWrite && (t.status === 'ABERTO' || t.status === 'PARCIAL') ? (
                          <div className="table-actions">
                            <button
                              type="button"
                              className="btn-icon"
                              title={receber ? 'Baixar' : 'Pagar'}
                              aria-label={`${receber ? 'Baixar' : 'Pagar'} ${t.codigo}`}
                              onClick={() => openFicha(t, true)}
                            >
                              <IconFinanceiro />
                            </button>
                          </div>
                        ) : null}
                      </td>
                    </tr>
                  );
                })}
              </tbody>
            </table>
          )}
        </div>
      </div>

      {selected ? (
        <TituloFichaOverlay
          titulo={selected}
          receber={receber}
          canWrite={canWrite}
          contas={contas}
          contaId={contaId}
          onContaId={setContaId}
          baixando={baixando}
          onBaixando={setBaixando}
          busy={busy}
          erro={overlayErro}
          onClose={closeFicha}
          onBaixar={baixar}
          onCancelar={cancelarAvulso}
        />
      ) : null}

      {novo && canWrite ? (
        <TituloAvulsoOverlay
          receber={receber}
          parceiros={parceiros}
          naturezas={naturezasAvulso}
          busy={busy}
          erro={avulsoErro}
          onClose={() => setNovo(false)}
          onCriar={criarAvulso}
        />
      ) : null}
    </>
  );
}

import { useCallback, useEffect, useMemo, useState } from 'react';
import { Link, useSearchParams } from 'react-router-dom';
import { EstoqueConsolidadoPanel } from '../components/EstoqueConsolidadoPanel';
import { EstoqueModuleNav } from '../components/EstoqueModuleNav';
import { EstoquePosicaoPanel } from '../components/EstoquePosicaoPanel';
import { ListHomeLink } from '../components/ListHomeLink';
import { PageHeader } from '../components/PageHeader';
import { api, type EstoqueLote, type EstoqueSaldo } from '../lib/api';
import {
  familiasNaPosicao,
  itensPosicao,
  linhasConsolidado,
  linhaTemStatus,
  somaValorPosicao,
} from '../lib/estoqueUi';
import { familiaLabel } from '../lib/format';
import { useAuth } from '../lib/auth';
import { readQuery } from '../lib/listQuery';

type VistaSaldo = 'analitico' | 'consolidado';

function loteComSaldo(lote: EstoqueLote): boolean {
  return Number(lote.qtde) > 0;
}

function vistaFromParams(params: URLSearchParams): VistaSaldo {
  return params.get('vista') === 'consolidado' ? 'consolidado' : 'analitico';
}

export function EstoquePage() {
  const [searchParams, setSearchParams] = useSearchParams();
  const { hasPermission } = useAuth();
  const [saldos, setSaldos] = useState<EstoqueSaldo[]>([]);
  const q = readQuery(searchParams, 'q');
  const validadeFiltro = readQuery(searchParams, 'validade');
  const familia = searchParams.get('familia') ?? '';
  const [loading, setLoading] = useState(true);
  const vista = vistaFromParams(searchParams);

  useEffect(() => {
    const vistaParam = searchParams.get('vista');
    const vistaInvalida = vistaParam != null && vistaParam !== 'consolidado';
    if (!searchParams.has('tab') && !searchParams.has('grupo') && !vistaInvalida) return;
    setSearchParams(
      (prev) => {
        const p = new URLSearchParams(prev);
        p.delete('tab');
        p.delete('grupo');
        if (p.get('vista') && p.get('vista') !== 'consolidado') p.delete('vista');
        return p;
      },
      { replace: true },
    );
  }, [searchParams, setSearchParams]);

  const setVista = useCallback(
    (next: VistaSaldo) => {
      setSearchParams(
        (prev) => {
          const p = new URLSearchParams(prev);
          p.delete('tab');
          p.delete('grupo');
          if (next === 'consolidado') p.set('vista', 'consolidado');
          else p.delete('vista');
          return p;
        },
        { replace: true },
      );
    },
    [setSearchParams],
  );

  const patchEstoque = useCallback(
    (patch: Record<string, string>) => {
      setSearchParams(
        (prev) => {
          const p = new URLSearchParams(prev);
          p.delete('tab');
          p.delete('grupo');
          for (const [key, value] of Object.entries(patch)) {
            if (value) p.set(key, value);
            else p.delete(key);
          }
          return p;
        },
        { replace: true },
      );
    },
    [setSearchParams],
  );

  const setFamiliaUrl = useCallback(
    (fam: string) => {
      patchEstoque({ familia: fam });
    },
    [patchEstoque],
  );

  const volumesAtivos = useMemo(
    () => saldos.flatMap((s) => (s.lotes ?? []).filter(loteComSaldo)),
    [saldos],
  );

  const alertas = useMemo(() => {
    const vencidos = volumesAtivos.filter((l) => l.status === 'VENCIDO').length;
    const aVencer = volumesAtivos.filter((l) => l.status === 'A_VENCER').length;
    return { vencidos, aVencer };
  }, [volumesAtivos]);

  const posicaoItens = useMemo(
    () => itensPosicao(saldos, q, familia),
    [saldos, q, familia],
  );

  const posicaoVisivel = useMemo(() => {
    if (!validadeFiltro) return posicaoItens;
    return posicaoItens
      .map((item) => ({
        ...item,
        formatos: item.formatos.filter((fmt) =>
          linhaTemStatus(item.saldo, fmt, validadeFiltro),
        ),
      }))
      .filter((item) => item.formatos.length > 0);
  }, [posicaoItens, validadeFiltro]);

  const consolidadoVisivel = useMemo(
    () => (vista === 'consolidado' ? linhasConsolidado(saldos, q, familia) : []),
    [vista, saldos, q, familia],
  );

  const familiasFiltro = useMemo(() => familiasNaPosicao(saldos), [saldos]);

  const volumesSemLocal = useMemo(
    () => volumesAtivos.filter((l) => l.endereco_id == null).length,
    [volumesAtivos],
  );

  const recarregar = useCallback(async (silencioso = false) => {
    if (!silencioso) setLoading(true);
    try {
      const s = await api.get<{ data: EstoqueSaldo[] }>('/estoque/saldos');
      setSaldos(s.data);
    } finally {
      setLoading(false);
    }
  }, []);

  useEffect(() => {
    void recarregar();
  }, [recarregar]);

  const alternarValidade = (status: 'VENCIDO' | 'A_VENCER') => {
    if (vista !== 'analitico' || validadeFiltro !== status) {
      patchEstoque({ validade: status });
      setVista('analitico');
      return;
    }
    patchEstoque({ validade: '' });
  };

  const filtroAtivo = Boolean(q || familia || (vista === 'analitico' && validadeFiltro));
  const listaVazia = vista === 'consolidado' ? consolidadoVisivel.length === 0 : posicaoVisivel.length === 0;

  return (
    <div className="estoque-posicao-page">
      <PageHeader
        variant="list"
        title="Estoque"
        description="Saldo por item e por volume — local = código do mapa."
      />

      <EstoqueModuleNav />

      <div className="list-chrome">
        <p className="estoque-ops-line list-chrome__hint muted">
          Entrada na{' '}
          <ListHomeLink to="/compras/ordens">ordem de compra</ListHomeLink>
          {' · '}
          <ListHomeLink to="/estoque/guardar">Guardar</ListHomeLink>
          {' · '}
          <ListHomeLink to="/estoque/retiradas">A buscar</ListHomeLink>
          {' · '}
          <ListHomeLink to="/estoque/mapa">Mapa dos locais</ListHomeLink>
          {' · '}
          <Link to="/estoque/lotes/etiquetas">Reimprimir volumes</Link>
          {' · '}
          <Link to="/estoque/enderecos/etiquetas">Etiquetas dos locais</Link>
        </p>

        {!loading && (
          <div className="list-chrome__metrics" aria-label="Resumo da posição">
            <div className="list-chrome__metric">
              <span>SKUs</span>
              <strong>{saldos.length}</strong>
            </div>
            <div className="list-chrome__metric">
              <span>Valor</span>
              <strong>{somaValorPosicao(saldos)}</strong>
            </div>
            <div className="list-chrome__metric">
              <span>Volumes</span>
              <strong>{volumesAtivos.length}</strong>
            </div>
          </div>
        )}

        {(alertas.vencidos > 0 || alertas.aVencer > 0) && (
          <div
            className={`alert alert--compact ${alertas.vencidos > 0 ? 'alert-error' : 'alert-warning'}`}
            style={{ marginBottom: 0 }}
          >
            {alertas.vencidos > 0 && (
              <button
                type="button"
                className="linkish"
                aria-pressed={vista === 'analitico' && validadeFiltro === 'VENCIDO'}
                onClick={() => alternarValidade('VENCIDO')}
              >
                {alertas.vencidos} vencido(s)
              </button>
            )}
            {alertas.vencidos > 0 && alertas.aVencer > 0 ? <span> · </span> : null}
            {alertas.aVencer > 0 && (
              <button
                type="button"
                className="linkish"
                aria-pressed={vista === 'analitico' && validadeFiltro === 'A_VENCER'}
                onClick={() => alternarValidade('A_VENCER')}
              >
                {alertas.aVencer} a vencer
              </button>
            )}
          </div>
        )}

        {!loading && volumesSemLocal > 0 && (
          <div className="alert alert-warning alert--compact" style={{ marginBottom: 0 }}>
            {volumesSemLocal} volume(s) com saldo ainda sem local —{' '}
            <ListHomeLink to="/estoque/guardar">Guardar no local</ListHomeLink>
            {' · '}
            <Link to="/estoque/lotes/etiquetas?sem_endereco=1">Etiquetas</Link>
          </div>
        )}

        <div className="tabs estoque-vista-nav list-chrome__tabs" role="tablist" aria-label="Leitura do saldo">
          <button
            type="button"
            role="tab"
            className={`tab${vista === 'analitico' ? ' active' : ''}`}
            aria-selected={vista === 'analitico'}
            onClick={() => setVista('analitico')}
          >
            Analítico
          </button>
          <button
            type="button"
            role="tab"
            className={`tab${vista === 'consolidado' ? ' active' : ''}`}
            aria-selected={vista === 'consolidado'}
            onClick={() => setVista('consolidado')}
          >
            Consolidado
          </button>
        </div>

        <div className="list-chrome__filters">
          <div className="form-group" style={{ flex: 2, minWidth: 180 }}>
            <label>Buscar</label>
            <input
              value={q}
              onChange={(e) => patchEstoque({ q: e.target.value })}
              placeholder={
                vista === 'consolidado'
                  ? 'Produto, quantidade, dimensão…'
                  : 'Produto, dimensão, local…'
              }
            />
          </div>
          <div className="form-group" style={{ minWidth: 140 }}>
            <label>Família</label>
            <select value={familia} onChange={(e) => setFamiliaUrl(e.target.value)}>
              <option value="">Todas</option>
              {familiasFiltro.map((f) => (
                <option key={f} value={f}>
                  {f} — {familiaLabel(f)}
                </option>
              ))}
            </select>
          </div>
          {vista === 'analitico' && (
            <div className="form-group" style={{ minWidth: 140 }}>
              <label>Validade</label>
              <select value={validadeFiltro} onChange={(e) => patchEstoque({ validade: e.target.value })}>
                <option value="">Todas</option>
                <option value="VENCIDO">Vencidos</option>
                <option value="A_VENCER">A vencer</option>
                <option value="OK">No prazo</option>
                <option value="SEM_VALIDADE">Sem validade</option>
              </select>
            </div>
          )}
        </div>
      </div>

      <div className="card">
        {loading ? (
          <div className="loading">Carregando…</div>
        ) : listaVazia ? (
          <div className="empty-state">
            {filtroAtivo
              ? 'Nenhum item nesta posição com o filtro atual.'
              : 'Sem saldo. Receba uma OC para gerar a primeira entrada.'}
          </div>
        ) : vista === 'consolidado' ? (
          <EstoqueConsolidadoPanel saldos={saldos} q={q} familia={familia} />
        ) : (
          <EstoquePosicaoPanel
            itens={posicaoVisivel}
            podeRastreio={hasPermission('producao.ler') || hasPermission('estoque.ler')}
            situacao={validadeFiltro}
          />
        )}
      </div>
    </div>
  );
}

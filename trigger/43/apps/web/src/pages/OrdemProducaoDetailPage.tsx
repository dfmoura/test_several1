import { useEffect, useMemo, useState } from 'react';
import { Link, useNavigate, useParams } from 'react-router-dom';
import { FormHelp } from '../components/FormHelp';
import { OpFecharOrdem } from '../components/OpFecharOrdem';
import { OpInsumosReservados } from '../components/OpInsumosReservados';
import { PaEmbalagemPanel } from '../components/PaEmbalagemPanel';
import { PedidoItemFichaCabecalho } from '../components/PedidoFichaSheet';
import { StatusPill } from '../components/StatusPill';
import { RastreioInsumosPanel } from '../components/RastreioInsumosPanel';
import { VoltarLink } from '../components/VoltarLink';
import { api, type OrdemProducao, type Pedido } from '../lib/api';
import { useAuth } from '../lib/auth';
import { onAbrirFichaClick } from '../lib/fichaNav';
import { formatDecimalBr } from '../lib/format';
import { opStatusLabel } from '../lib/producaoUi';

export function OrdemProducaoDetailPage() {
  const { id } = useParams();
  const navigate = useNavigate();
  const { hasPermission } = useAuth();
  const [op, setOp] = useState<OrdemProducao | null>(null);
  const [pedido, setPedido] = useState<Pedido | null>(null);
  const [loading, setLoading] = useState(true);
  const [err, setErr] = useState<string | null>(null);
  const [msg, setMsg] = useState<string | null>(null);
  const [busy, setBusy] = useState(false);
  const [devolverAberto, setDevolverAberto] = useState(false);
  const [motivoDevolver, setMotivoDevolver] = useState('');

  const load = async () => {
    setLoading(true);
    setErr(null);
    try {
      const res = await api.get<{ data: OrdemProducao }>(`/ordens-producao/${id}`);
      setOp(res.data);
      if (res.data.pedido?.id) {
        try {
          const ped = await api.get<{ data: Pedido }>(`/pedidos/${res.data.pedido.id}`);
          setPedido(ped.data);
        } catch {
          setPedido(null);
        }
      } else {
        setPedido(null);
      }
    } catch (e) {
      setErr(e instanceof Error ? e.message : 'Falha ao carregar a ordem.');
    } finally {
      setLoading(false);
    }
  };

  useEffect(() => {
    void load();
  }, [id]);

  const aberta = useMemo(
    () => op && ['ABERTA', 'EM_ANDAMENTO'].includes(op.status),
    [op],
  );

  const devolverAoPedido = async () => {
    if (!op) return;
    setBusy(true);
    setErr(null);
    setMsg(null);
    try {
      const res = await api.post<{ data: OrdemProducao }>(
        `/ordens-producao/${op.id}/devolver-ao-pedido`,
        { motivo: motivoDevolver.trim() },
      );
      setOp(res.data);
      setDevolverAberto(false);
      if (res.data.pedido?.id) {
        navigate(`/pedidos/${res.data.pedido.id}`);
        return;
      }
      setMsg('Ordem devolvida ao pedido.');
    } catch (e) {
      setErr(e instanceof Error ? e.message : 'Não foi possível devolver ao pedido.');
    } finally {
      setBusy(false);
    }
  };

  const itemPedido =
    pedido?.itens.find((i) => i.id === op?.pedido_item?.id) ?? null;
  const necessidade = itemPedido?.necessidade ?? 'PRODUCAO';
  const tipoKicker =
    necessidade === 'REVENDA' ? 'Revenda' : necessidade === 'SERVICO' ? 'Serviço' : 'Etiqueta';
  const temFichaEstruturada = Boolean(pedido && itemPedido);
  // Etiqueta: a ficha abaixo já traz medida/papel/cores/acabamento/Q — o blob do PED é ruído.
  // Revenda/Serviço: a descrição continua sendo a identidade do item.
  const tituloItem =
    temFichaEstruturada && tipoKicker === 'Etiqueta'
      ? null
      : (op?.pedido_item?.descricao ?? itemPedido?.descricao ?? '').trim() ||
        (tipoKicker === 'Etiqueta' ? 'Etiqueta sob medida' : tipoKicker);

  return (
    <>
      <div className="pick-toolbar">
        <VoltarLink fallback="/ordens-producao" className="btn btn-secondary btn-sm" />
        {op ? <span className="pick-toolbar__ref">{op.codigo}</span> : null}
        {op?.pedido ? (
          <Link to={`/pedidos/${op.pedido.id}`} className="pick-toolbar__ref">
            {op.pedido.codigo}
          </Link>
        ) : null}
        {op ? (
          <>
            <a
              href={`/ordens-producao/${op.id}/ficha`}
              className="btn btn-secondary btn-sm"
              onClick={(e) => onAbrirFichaClick(e, `/ordens-producao/${op.id}/ficha`)}
            >
              Imprimir lista
            </a>
            <a
              href={`/ordens-producao/${op.id}/ficha-chao`}
              className="btn btn-secondary btn-sm"
              onClick={(e) =>
                onAbrirFichaClick(e, `/ordens-producao/${op.id}/ficha-chao`)
              }
            >
              Ficha da OP
            </a>
          </>
        ) : null}
      </div>

      {err && <div className="alert alert-error">{err}</div>}
      {msg && <div className="alert alert-success">{msg}</div>}

      {loading || !op ? (
        loading ? (
          <div className="loading">Carregando…</div>
        ) : (
          <div className="empty-state">Ordem não encontrada.</div>
        )
      ) : (
        <>
          <div className="op-item-detalhe">
            <header
              className={`op-item-titulo${pedido && itemPedido ? ' op-item-titulo--liga' : ''}`}
            >
              <div className="op-item-titulo__texto">
                <p className="op-item-titulo__kicker">{tipoKicker}</p>
                {tituloItem ? <h2>{tituloItem}</h2> : null}
              </div>
              <StatusPill status={opStatusLabel(op.status)} />
            </header>
            {pedido && itemPedido ? (
              <PedidoItemFichaCabecalho pedido={pedido} item={itemPedido} />
            ) : null}
          </div>

          <OpInsumosReservados
            op={op}
            podeEstoque={hasPermission('estoque.ler')}
            canWrite={hasPermission('estoque.escrever')}
            podeProducao={hasPermission('producao.escrever')}
            onOp={setOp}
          />

          <OpFecharOrdem op={op} canWrite={hasPermission('producao.escrever')} />

          {op.status === 'CONCLUIDA' ? (
            <div className="card" style={{ marginBottom: '1rem' }}>
              <div className="card-body">
                <div className="form-section">
                  <div className="form-group__label-row">
                    <h3 style={{ margin: 0 }}>Resultado</h3>
                    <FormHelp label="Sobre o resultado da ordem">
                      <p>
                        {op.pedido_misto
                          ? 'Etiquetas boas no pedido. O passo seguinte é conferir os rolos. As caixas do envio se fecham no pedido.'
                          : 'Etiquetas boas no pedido. Rolos e caixas são o passo seguinte.'}
                      </p>
                    </FormHelp>
                  </div>
                </div>
                <div className="detail-meta" style={{ marginBottom: '1rem' }}>
                  <div>
                    <span>Etiquetas boas</span>
                    <strong>
                      {op.qtde_boa != null ? formatDecimalBr(Number(op.qtde_boa), 0) : '—'}
                    </strong>
                  </div>
                  <div>
                    <span>Refugo</span>
                    <strong>{formatDecimalBr(Number(op.qtde_refugo || 0), 0)}</strong>
                  </div>
                </div>
                {op.resultado_modelos && op.resultado_modelos.length > 0 ? (
                  <div className="table-wrap">
                    <table className="data-table">
                      <thead>
                        <tr>
                          <th>Modelo</th>
                          <th className="num">Planejado</th>
                          <th className="num">Boas</th>
                          <th className="num">Refugo</th>
                        </tr>
                      </thead>
                      <tbody>
                        {op.resultado_modelos.map((ln) => (
                          <tr key={`${ln.ordem}-${ln.nome}`}>
                            <td>{ln.nome}</td>
                            <td className="num">
                              {formatDecimalBr(Number(ln.qtde_planejada || 0), 0)}
                            </td>
                            <td className="num">
                              {formatDecimalBr(Number(ln.qtde_boa || 0), 0)}
                            </td>
                            <td className="num">
                              {formatDecimalBr(Number(ln.qtde_refugo || 0), 0)}
                            </td>
                          </tr>
                        ))}
                      </tbody>
                    </table>
                  </div>
                ) : null}
              </div>
            </div>
          ) : null}

          {op.status === 'CONCLUIDA' ? (
            <PaEmbalagemPanel
              op={op}
              canWrite={hasPermission('producao.escrever')}
              onChanged={() => void load()}
              pedidoMisto={op.pedido_misto === true}
              pedidoId={pedido?.id ?? op.pedido?.id ?? null}
            />
          ) : null}

          {aberta && hasPermission('producao.escrever') && op.pode_devolver_ao_pedido ? (
            <details className="card" style={{ marginBottom: '1rem' }}>
              <summary className="op-mais-summary">Devolver ao pedido</summary>
              <div className="card-body" style={{ paddingTop: 0 }}>
                <p className="muted" style={{ margin: '0 0 0.75rem' }}>
                  Ainda não saiu material. Encerrar devolve o item ao pedido — o código desta
                  ordem permanece e outra pode ser aberta.
                </p>
                {!devolverAberto ? (
                  <button
                    type="button"
                    className="btn btn-secondary"
                    disabled={busy}
                    onClick={() => setDevolverAberto(true)}
                  >
                    Devolver ao pedido
                  </button>
                ) : (
                  <div>
                    <div className="form-group" style={{ maxWidth: 480 }}>
                      <label>Motivo</label>
                      <input
                        value={motivoDevolver}
                        onChange={(e) => setMotivoDevolver(e.target.value)}
                        placeholder="Ex.: aberta por engano"
                        autoFocus
                      />
                    </div>
                    <div className="btn-row" style={{ marginTop: '0.75rem' }}>
                      <button
                        type="button"
                        className="btn btn-primary"
                        disabled={busy || motivoDevolver.trim().length < 3}
                        onClick={() => void devolverAoPedido()}
                      >
                        Confirmar
                      </button>
                      <button
                        type="button"
                        className="btn btn-secondary"
                        disabled={busy}
                        onClick={() => {
                          setDevolverAberto(false);
                          setMotivoDevolver('');
                        }}
                      >
                        Desistir
                      </button>
                    </div>
                  </div>
                )}
              </div>
            </details>
          ) : null}

          {op.rastreio && (op.rastreio.resumo?.insumos_com_saida ?? 0) > 0 ? (
            <details className="card" style={{ marginBottom: '1rem' }}>
              <summary className="op-mais-summary">Origem do material</summary>
              <div className="card-body" style={{ paddingTop: 0 }}>
                <RastreioInsumosPanel
                  rastreio={op.rastreio}
                  printHref={`/ordens-producao/${op.id}/rastreio`}
                />
              </div>
            </details>
          ) : null}
        </>
      )}
    </>
  );
}

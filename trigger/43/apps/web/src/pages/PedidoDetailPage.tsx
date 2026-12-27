import { useEffect, useState } from 'react';
import { Link, useNavigate, useParams } from 'react-router-dom';
import { VoltarLink } from '../components/VoltarLink';
import { FormHelp } from '../components/FormHelp';
import { PageHeader } from '../components/PageHeader';
import { StatusPill } from '../components/StatusPill';
import { DocumentoFiscalPreviaCard } from '../components/DocumentoFiscalPrevia';
import { FiscalPendenciasBlock } from '../components/FiscalPendenciasBlock';
import { IconCheck } from '../components/NavIcons';
import { NumericInput } from '../components/NumericInput';
import { ParceiroCombobox } from '../components/ParceiroCombobox';
import {
  identidadeParteComercial,
  metaLinhasParteComercial,
} from '../components/OrcPubParteComercial';
import { api, type FaturamentoPreview, type Parceiro, type Pedido } from '../lib/api';
import { ExpedicaoPedidoPanel } from '../components/ExpedicaoPedidoPanel';
import { ComissaoPedidoPanel } from '../components/ComissaoPedidoPanel';
import { PedidoItensContrato } from '../components/PedidoItensContrato';
import { PedidoCaixasPanel } from '../components/PedidoCaixasPanel';
import { PedidoCaixasConteudoEditor } from '../components/PedidoCaixasConteudoEditor';
import { useAuth } from '../lib/auth';
import { onAbrirFichaClick } from '../lib/fichaNav';
import { formatCurrency, formatDate, formatDecimalBr, formatUnitPrice } from '../lib/format';
import {
  condicaoPagamentoDoPedido,
  formaPagamentoDoPedido,
  formatEnderecoParceiro,
  descontoDoPedido,
  freteTextoDoPedido,
} from '../lib/pedidoConfirmacao';
import { descontoAplicadoNoTotal } from '../lib/orcamentoForm';
import {
  PED_TOTAL_BASE_NOTA,
  PED_TOTAL_LABEL,
  PED_TOTAL_PROPOSTA_HINT,
} from '../lib/pedidoTotaisUi';
import { prazoEntregaCompleto } from '../lib/prazoEntrega';
import { nfStatusLabel, textoPesoNfe } from '../lib/fiscalUi';
import { hrefFaturamento } from '../lib/cobrancaUi';
import { buildReturnState } from '../lib/navReturn';
import { pedStatusLabel } from '../lib/producaoUi';

const MOD_FRETE_CIF = '0';
const MOD_FRETE_FOB = '1';
const NFE_QTDE_ETIQUETA = 'ETIQUETA';

export function PedidoDetailPage() {
  const { id } = useParams();
  const navigate = useNavigate();
  const { hasPermission } = useAuth();
  const [pedido, setPedido] = useState<Pedido | null>(null);
  const [preview, setPreview] = useState<FaturamentoPreview | null>(null);
  const [loading, setLoading] = useState(true);
  const [busy, setBusy] = useState(false);
  const [err, setErr] = useState<string | null>(null);
  const [msg, setMsg] = useState<string | null>(null);
  const [estornarAberto, setEstornarAberto] = useState(false);
  const [motivoEstorno, setMotivoEstorno] = useState('');
  const [modFrete, setModFrete] = useState(MOD_FRETE_CIF);
  const [transportador, setTransportador] = useState<Parceiro | null>(null);
  const [nfeQtdeModo, setNfeQtdeModo] = useState(NFE_QTDE_ETIQUETA);
  const [pedidoClienteEdit, setPedidoClienteEdit] = useState('');
  const [descontoEdit, setDescontoEdit] = useState(0);
  const [motivoDesconto, setMotivoDesconto] = useState('');

  const load = async () => {
    setLoading(true);
    setErr(null);
    try {
      const res = await api.get<{ data: Pedido }>(`/pedidos/${id}`);
      setPedido(res.data);
      setPedidoClienteEdit(res.data.pedido_cliente ?? '');
      setDescontoEdit(descontoDoPedido(res.data));
      if (
        res.data.status === 'PRODUZIDO' ||
        res.data.status === 'FATURADO' ||
        res.data.status === 'EM_ENTREGA' ||
        res.data.status === 'ENTREGUE' ||
        res.data.status === 'ENCERRADO'
      ) {
        try {
          const prev = await api.get<{ data: FaturamentoPreview }>(
            `/pedidos/${res.data.id}/faturamento-preview`,
          );
          setPreview(prev.data);
          if (prev.data.transporte?.mod_frete) {
            setModFrete(prev.data.transporte.mod_frete);
          }
          if (prev.data.transporte?.transportador) {
            setTransportador(prev.data.transporte.transportador as Parceiro);
          } else {
            setTransportador(null);
          }
          setNfeQtdeModo(prev.data.nfe_qtde_modo_sugerido ?? NFE_QTDE_ETIQUETA);
        } catch {
          setPreview(null);
        }
      } else {
        setPreview(null);
      }
    } catch (e) {
      setErr(e instanceof Error ? e.message : 'Falha ao carregar pedido.');
    } finally {
      setLoading(false);
    }
  };

  useEffect(() => {
    setEstornarAberto(false);
    setMotivoEstorno('');
    void load();
  }, [id]);

  const salvarPedidoCliente = async () => {
    if (!pedido) return;
    setBusy(true);
    setErr(null);
    setMsg(null);
    try {
      const res = await api.patch<{ data: Pedido }>(`/pedidos/${pedido.id}/pedido-cliente`, {
        pedido_cliente: pedidoClienteEdit.trim() || null,
      });
      setPedido(res.data);
      setPedidoClienteEdit(res.data.pedido_cliente ?? '');
      setMsg(
        res.data.pedido_cliente
          ? 'Pedido / OC do cliente gravado — entra nos Dados adicionais da NF-e.'
          : 'Pedido / OC do cliente removido.',
      );
    } catch (e) {
      setErr(e instanceof Error ? e.message : 'Falha ao gravar pedido do cliente.');
    } finally {
      setBusy(false);
    }
  };

  const salvarDesconto = async () => {
    if (!pedido) return;
    const motivo = motivoDesconto.trim();
    if (motivo.length < 3) {
      setErr('Informe o motivo do desconto (mínimo 3 caracteres).');
      return;
    }
    setBusy(true);
    setErr(null);
    setMsg(null);
    try {
      const res = await api.patch<{ data: Pedido }>(`/pedidos/${pedido.id}/desconto`, {
        valor_desconto: Math.max(0, descontoEdit),
        motivo,
      });
      setPedido(res.data);
      setDescontoEdit(descontoDoPedido(res.data));
      setMotivoDesconto('');
      setMsg('Desconto do documento atualizado — reflete no faturamento e na NF.');
      if (res.data.status === 'PRODUZIDO') {
        try {
          const prev = await api.get<{ data: FaturamentoPreview }>(
            `/pedidos/${res.data.id}/faturamento-preview`,
          );
          setPreview(prev.data);
        } catch {
          /* preview opcional */
        }
      }
    } catch (e) {
      setErr(e instanceof Error ? e.message : 'Falha ao gravar desconto.');
    } finally {
      setBusy(false);
    }
  };

  const abrirOrdem = async (itemId: number, necessidade: string) => {
    if (!pedido) return;
    setBusy(true);
    setErr(null);
    try {
      const path =
        necessidade === 'SERVICO'
          ? `/pedidos/${pedido.id}/abrir-os`
          : `/pedidos/${pedido.id}/abrir-op`;
      const res = await api.post<{ data: { id: number; codigo: string } }>(path, {
        pedido_item_id: itemId,
      });
      const returnState = buildReturnState(
        `/pedidos/${pedido.id}`,
        `Voltar ao pedido ${pedido.codigo}`,
      );
      if (necessidade === 'SERVICO') {
        navigate(`/ordens-servico/${res.data.id}`, { state: returnState });
      } else {
        navigate(`/ordens-producao/${res.data.id}`, { state: returnState });
      }
    } catch (e) {
      setErr(e instanceof Error ? e.message : 'Não foi possível abrir a ordem.');
    } finally {
      setBusy(false);
    }
  };

  const faturar = async () => {
    if (!pedido) return;
    if (preview?.transporte?.exige_transportador && !transportador) {
      setErr('Entrega por terceiros exige transportador cadastrado na NF-e.');
      return;
    }
    if (
      preview?.pode_escolher_nfe_qtde_modo &&
      nfeQtdeModo === 'ROLO' &&
      !preview.embalagem
    ) {
      setErr('Para emitir por rolo, confirme a embalagem PA (bobinas) na OP.');
      return;
    }
    setBusy(true);
    setErr(null);
    setMsg(null);
    try {
      const payload: {
        mod_frete?: string;
        transportador_id?: number | null;
        nfe_qtde_modo?: string;
      } = {};
      if (preview?.pode_escolher_nfe_qtde_modo) {
        // Modalidade confirmada no ato — emissão automática usa este valor.
        payload.nfe_qtde_modo = nfeQtdeModo;
      }
      if (preview?.transporte) {
        payload.mod_frete = modFrete;
        payload.transportador_id = preview.transporte.exige_transportador
          ? (transportador?.id ?? null)
          : null;
      }
      const res = await api.post<{ data: { codigo: string; valor_a_cobrar: string } }>(
        `/pedidos/${pedido.id}/faturar`,
        payload,
      );
      setMsg(
        `Faturamento ${res.data.codigo} confirmado. Saldo a cobrar: ${formatCurrency(res.data.valor_a_cobrar)}.`,
      );
      await load();
    } catch (e) {
      setErr(e instanceof Error ? e.message : 'Não foi possível faturar.');
    } finally {
      setBusy(false);
    }
  };

  const estornar = async () => {
    const fat = preview?.faturamento;
    if (!pedido || !fat) return;
    setBusy(true);
    setErr(null);
    setMsg(null);
    try {
      await api.post(`/faturamentos/${fat.id}/estornar`, { motivo: motivoEstorno.trim() });
      setMsg(
        `Faturamento ${fat.codigo} estornado. Cobranças canceladas. O pedido voltou para a fila de faturamento.`,
      );
      setEstornarAberto(false);
      setMotivoEstorno('');
      await load();
    } catch (e) {
      setErr(e instanceof Error ? e.message : 'Não foi possível estornar o faturamento.');
    } finally {
      setBusy(false);
    }
  };

  const readeq = (pedido?.snapshot as { readequacao?: Record<string, unknown> } | null)?.readequacao;
  const clienteId = pedido?.parceiro
    ? identidadeParteComercial(pedido.parceiro, pedido.parceiro.razao_social ?? '—')
    : null;
  const clienteMeta = pedido?.parceiro
    ? metaLinhasParteComercial(pedido.parceiro, { showCodigo: true })
    : [];
  const clienteEndereco = formatEnderecoParceiro(pedido?.parceiro ?? null);
  const freteTexto = pedido ? freteTextoDoPedido(pedido) : null;
  const condicao = pedido ? condicaoPagamentoDoPedido(pedido) : null;
  const forma = pedido ? formaPagamentoDoPedido(pedido) : null;
  const condicaoTexto =
    condicao || forma ? [condicao, forma].filter(Boolean).join(' · ') : null;
  const somaItens = (pedido?.itens ?? []).reduce(
    (acc, it) => acc + (Number(it.valor_total) || 0),
    0,
  );
  const podeEditarPedidoCliente = Boolean(
    pedido?.pode_editar_pedido_cliente &&
      (hasPermission('orcamento.escrever') || hasPermission('faturamento.escrever')),
  );
  const podeEditarDesconto = Boolean(
    pedido?.pode_editar_desconto &&
      (hasPermission('orcamento.escrever') || hasPermission('faturamento.escrever')),
  );
  const descontoGravado = pedido ? descontoDoPedido(pedido) : 0;
  const pedidoClienteGravado = pedido?.pedido_cliente?.trim() ?? '';
  const pedidoClienteDirty =
    podeEditarPedidoCliente &&
    (pedidoClienteEdit.trim() || '') !== pedidoClienteGravado;
  const descontoDirty =
    podeEditarDesconto && Math.abs(descontoEdit - descontoGravado) > 0.00001;
  const fechamentoPedido = descontoAplicadoNoTotal(
    podeEditarDesconto ? descontoEdit : descontoGravado,
    somaItens,
  );
  const descontoAplicado = fechamentoPedido.desconto;
  const totalPedido = fechamentoPedido.total;

  return (
    <div className="ped-detail-page">
      <PageHeader
        title={pedido?.codigo ?? 'Pedido'}
        description={
          pedido
            ? [
                clienteId?.display ?? pedido.parceiro?.razao_social ?? '—',
                pedido.orcamento?.codigo ?? null,
              ]
                .filter(Boolean)
                .join(' · ')
            : loading
              ? 'Carregando…'
              : 'Pedido não encontrado.'
        }
        actions={
          <div className="btn-row">
            <VoltarLink fallback="/pedidos" />
            {pedido ? (
              <>
                <a
                  href={`/pedidos/${pedido.id}/ficha`}
                  className="btn btn-secondary"
                  onClick={(e) => onAbrirFichaClick(e, `/pedidos/${pedido.id}/ficha`)}
                >
                  Ficha do pedido
                </a>
                <a
                  href={`/pedidos/${pedido.id}/ficha-planilha`}
                  className="btn btn-secondary"
                  onClick={(e) =>
                    onAbrirFichaClick(e, `/pedidos/${pedido.id}/ficha-planilha`)
                  }
                >
                  Ficha planilha
                </a>
              </>
            ) : null}
            {pedido?.orcamento?.id ? (
              <Link to={`/orcamentos/${pedido.orcamento.id}`} className="btn btn-secondary">
                {pedido.orcamento.codigo}
              </Link>
            ) : null}
          </div>
        }
      />

      {msg && <div className="alert alert-success">{msg}</div>}
      {err && <div className="alert alert-error">{err}</div>}

      {loading || !pedido ? (
        loading ? (
          <div className="loading">Carregando…</div>
        ) : (
          <div className="empty-state">Pedido não encontrado.</div>
        )
      ) : (
        <>
          <div className="card orc-detail-resumo ped-detail-resumo" style={{ marginBottom: '1rem' }}>
            <div className="card-body">
              <div className="orc-detail-resumo-head">
                <div className="orc-detail-parceiro">
                  <span>Cliente</span>
                  <strong className="orc-detail-parceiro-nome">
                    {pedido.parceiro?.id ? (
                      <Link to={`/parceiros/${pedido.parceiro.id}`} className="ped-detail-parceiro-link">
                        {clienteId?.display ?? '—'}
                      </Link>
                    ) : (
                      (clienteId?.display ?? '—')
                    )}
                  </strong>
                  {clienteMeta.length > 0 ? (
                    <span className="orc-detail-parceiro-entrega ped-detail-parceiro-meta">
                      {clienteMeta.join(' · ')}
                    </span>
                  ) : null}
                  {clienteEndereco ? (
                    <span className="orc-detail-parceiro-entrega ped-detail-parceiro-meta">
                      {clienteEndereco}
                    </span>
                  ) : null}
                  {freteTexto ? (
                    <span className="orc-detail-parceiro-entrega">{freteTexto}</span>
                  ) : null}
                </div>
                <div className="orc-detail-status">
                  <span className="orc-detail-status-label">Status</span>
                  <StatusPill status={pedStatusLabel(pedido.status)} />
                </div>
              </div>

              <div className="orc-detail-meta">
                {pedido.vendedor ? (
                  <div>
                    <span>Vendedor</span>
                    <strong>
                      {pedido.vendedor.codigo} — {pedido.vendedor.razao_social}
                    </strong>
                  </div>
                ) : null}
                <div>
                  <span>Prazo</span>
                  <strong>
                    {pedido.prazo_entrega_dias != null ? prazoEntregaCompleto(pedido) : '—'}
                  </strong>
                </div>
                <div>
                  <span>Tolerância</span>
                  <strong>±{pedido.tolerancia_qtd_pct}%</strong>
                </div>
                {condicaoTexto ? (
                  <div>
                    <span>Condição / forma</span>
                    <strong>{condicaoTexto}</strong>
                  </div>
                ) : null}
                <div className={podeEditarPedidoCliente ? 'ped-meta-edit ped-meta-edit--oc' : undefined}>
                  <span className="form-group__label-row">
                    Pedido / OC do cliente
                    {podeEditarPedidoCliente ? (
                      <FormHelp label="Sobre pedido / OC do cliente">
                        <p>
                          Referência externa do comprador — entra nos Dados adicionais da NF-e.
                        </p>
                      </FormHelp>
                    ) : null}
                  </span>
                  {podeEditarPedidoCliente ? (
                    <div className="ped-meta-edit-controls">
                      <input
                        id="ped-pedido-cliente"
                        className="input"
                        value={pedidoClienteEdit}
                        onChange={(e) => setPedidoClienteEdit(e.target.value)}
                        maxLength={60}
                        placeholder="Nº da OC / PO"
                        disabled={busy}
                        autoComplete="off"
                        aria-label="Pedido / OC do cliente"
                      />
                      <button
                        type="button"
                        className="btn-icon"
                        disabled={busy || !pedidoClienteDirty}
                        onClick={() => void salvarPedidoCliente()}
                        title="Gravar referência do comprador (PO / OC)"
                        aria-label="Salvar pedido / OC do cliente"
                      >
                        <IconCheck />
                      </button>
                    </div>
                  ) : (
                    <strong>{pedidoClienteGravado || '—'}</strong>
                  )}
                </div>
                {pedido.orcamento?.codigo ? (
                  <div>
                    <span>Orçamento</span>
                    <strong>
                      {pedido.orcamento.id ? (
                        <Link to={`/orcamentos/${pedido.orcamento.id}`}>{pedido.orcamento.codigo}</Link>
                      ) : (
                        pedido.orcamento.codigo
                      )}
                    </strong>
                  </div>
                ) : null}
                {pedido.orcamento?.origem_orcamento?.codigo ? (
                  <div>
                    <span>Origem comercial</span>
                    <strong>
                      <Link to={`/orcamentos/${pedido.orcamento.origem_orcamento.id}`}>
                        {pedido.orcamento.origem_orcamento.codigo}
                      </Link>
                    </strong>
                  </div>
                ) : null}
                <div className={podeEditarDesconto ? 'ped-meta-edit ped-meta-edit--desconto' : undefined}>
                  <span className="form-group__label-row">
                    Desconto do documento
                    {podeEditarDesconto ? (
                      <FormHelp label="Sobre o desconto do documento">
                        <p>
                          Fecha o líquido do pedido e o faturamento. Não altera preço travado das
                          etiquetas. Indisponível após faturar (use estorno).
                        </p>
                      </FormHelp>
                    ) : null}
                  </span>
                  {podeEditarDesconto ? (
                    <div className="ped-meta-edit-controls">
                      <NumericInput
                        id="ped-desconto"
                        className="input"
                        min={0}
                        step="0.01"
                        value={descontoEdit}
                        onCommit={(v) => setDescontoEdit(v === '' ? 0 : Math.max(0, v))}
                        disabled={busy}
                        aria-label="Desconto do documento em reais"
                      />
                      <button
                        type="button"
                        className="btn-icon"
                        disabled={busy || !descontoDirty || motivoDesconto.trim().length < 3}
                        onClick={() => void salvarDesconto()}
                        title="Gravar desconto do documento"
                        aria-label="Salvar desconto do documento"
                      >
                        <IconCheck />
                      </button>
                    </div>
                  ) : (
                    <strong>{formatCurrency(descontoAplicado)}</strong>
                  )}
                </div>
                <div className="ped-detail-total">
                  <span className="form-group__label-row">
                    {PED_TOTAL_LABEL}{' '}
                    <span className="ped-detail-total-nota">{PED_TOTAL_BASE_NOTA}</span>
                    <FormHelp label="Sobre o total do pedido">
                      <p>{PED_TOTAL_PROPOSTA_HINT}</p>
                    </FormHelp>
                  </span>
                  <strong>{formatCurrency(totalPedido)}</strong>
                </div>
                {readeq ? (
                  <div>
                    <span>Readequação</span>
                    <strong>
                      {formatDecimalBr(Number(readeq.qtde_pedida), 0)} →{' '}
                      {formatDecimalBr(
                        Number(readeq.qtde_boa ?? readeq.qtde_executada ?? 0),
                        0,
                      )}
                      {readeq.qtde_refugo != null
                        ? ` · refugo ${formatDecimalBr(Number(readeq.qtde_refugo), 0)}`
                        : ''}
                    </strong>
                  </div>
                ) : null}
              </div>

              {podeEditarDesconto && descontoDirty ? (
                <div className="ped-meta-edit-motivo">
                  <label htmlFor="ped-desconto-motivo" className="sr-only">
                    Motivo do ajuste de desconto
                  </label>
                  <input
                    id="ped-desconto-motivo"
                    className="input"
                    value={motivoDesconto}
                    onChange={(e) => setMotivoDesconto(e.target.value)}
                    maxLength={255}
                    placeholder="Motivo do ajuste (obrigatório para gravar)"
                    disabled={busy}
                    autoComplete="off"
                  />
                </div>
              ) : null}

              {pedido.observacao ? (
                <p className="orc-lock-note">
                  <strong>Observação:</strong> {pedido.observacao}
                </p>
              ) : (
                <p className="orc-lock-note">
                  Pedido travado na liberação — quantidade, preços e condições comerciais abaixo.
                </p>
              )}
            </div>
          </div>

          {readeq && Array.isArray(readeq.modelos) && readeq.modelos.length > 0 ? (
            <div className="card" style={{ marginBottom: '1rem' }}>
              <div className="card-body">
                <div className="form-section">
                  <h3>Produzido por modelo</h3>
                  <p className="muted" style={{ marginTop: 0 }}>
                    Quantidade boa que atualiza o faturável do pedido
                    {readeq.op_codigo ? ` · ${String(readeq.op_codigo)}` : ''}.
                  </p>
                </div>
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
                      {(
                        readeq.modelos as Array<{
                          ordem?: number;
                          nome?: string;
                          qtde_planejada?: string | number;
                          qtde_boa?: string | number;
                          qtde_refugo?: string | number;
                        }>
                      ).map((ln, i) => (
                        <tr key={`${ln.ordem ?? i}-${ln.nome ?? i}`}>
                          <td>{ln.nome ?? `Modelo ${i + 1}`}</td>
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
              </div>
            </div>
          ) : null}

          <PedidoItensContrato
            pedido={pedido}
            busy={busy}
            canWriteProducao={hasPermission('producao.escrever')}
            onAbrirOrdem={(itemId, necessidade) => void abrirOrdem(itemId, necessidade)}
          />

          <PedidoCaixasPanel
            pedido={pedido}
            canWrite={hasPermission('producao.escrever') || hasPermission('estoque.escrever')}
            onChanged={() => void load()}
          />

          {pedido.caixas_envio_packing && pedido.etiquetas_envio?.origem === 'REVENDA' ? (
            <div className="card" style={{ marginBottom: '1rem' }}>
              <div className="card-body">
                <div className="form-section">
                  <h3>Etiquetas das caixas</h3>
                  <p className="muted" style={{ marginTop: 0 }}>
                    A revenda já tem caixa confirmada. A etiqueta declara o conteúdo de cada
                    volume. Com mais de uma caixa, a última leva o restante; o ajuste vale até a NF.
                    {pedido.etiquetas_envio.resumo ? ` ${pedido.etiquetas_envio.resumo}.` : ''}
                  </p>
                </div>
                <PedidoCaixasConteudoEditor
                  pedidoId={pedido.id}
                  packing={pedido.caixas_envio_packing}
                  canWrite={hasPermission('producao.escrever') || hasPermission('estoque.escrever')}
                  onChanged={() => void load()}
                />
              </div>
            </div>
          ) : null}

          {preview ? (
            <div className="card" style={{ marginBottom: '1rem' }}>
              <div className="card-body">
                <div className="form-section">
                  <h3>Faturamento e cobrança</h3>
                </div>
                {preview.ja_faturado && preview.faturamento ? (
                  <>
                    <div className="detail-meta">
                      <div>
                        <span>Documento</span>
                        <strong>
                          <Link
                            to={hrefFaturamento(preview.faturamento.id)}
                            state={buildReturnState(
                              `/pedidos/${pedido.id}`,
                              `Voltar ao pedido ${pedido.codigo}`,
                            )}
                          >
                            {preview.faturamento.codigo}
                          </Link>
                        </strong>
                      </div>
                      <div>
                        <span>Bruto</span>
                        <strong>{formatCurrency(preview.faturamento.valor_bruto)}</strong>
                      </div>
                      {preview.faturamento.valor_desconto &&
                      Number(preview.faturamento.valor_desconto) > 0 ? (
                        <div>
                          <span>Desconto</span>
                          <strong>{formatCurrency(preview.faturamento.valor_desconto)}</strong>
                        </div>
                      ) : null}
                      <div>
                        <span>Sinal apropriado</span>
                        <strong>{formatCurrency(preview.faturamento.valor_adiantamento)}</strong>
                      </div>
                      <div>
                        <span>Saldo cobrado</span>
                        <strong>{formatCurrency(preview.faturamento.valor_a_cobrar)}</strong>
                      </div>
                      <div>
                        <span>Notas</span>
                        <strong>
                          <StatusPill status={nfStatusLabel(preview.faturamento.nf_status, preview.faturamento.nf_simulada)} />
                        </strong>
                      </div>
                    </div>
                    {preview.faturamento.documentos_fiscais &&
                    preview.faturamento.documentos_fiscais.length > 0 ? (
                      <div className="nf-previa-list" style={{ marginTop: '1rem' }}>
                        {preview.faturamento.documentos_fiscais.map((d) => (
                          <DocumentoFiscalPreviaCard
                            key={d.id}
                            doc={d}
                            faturamentoId={preview.faturamento!.id}
                          />
                        ))}
                      </div>
                    ) : null}
                    {hasPermission('faturamento.escrever') && preview.pode_estornar ? (
                      <div style={{ marginTop: '1rem' }}>
                        <p className="form-hint">
                          {preview.faturamento.nf_simulada
                            ? 'Autorização de teste não trava o estorno. Estornar cancela as cobranças e devolve o pedido à fila — o sinal já recebido permanece.'
                            : 'A nota ainda não foi autorizada. Estornar cancela as cobranças deste faturamento e devolve o pedido à fila — o sinal já recebido permanece. O documento FAT fica no histórico.'}
                        </p>
                        {!estornarAberto ? (
                          <button
                            type="button"
                            className="btn btn-secondary"
                            disabled={busy}
                            onClick={() => setEstornarAberto(true)}
                          >
                            Estornar faturamento e cobranças
                          </button>
                        ) : (
                          <div>
                            <div className="form-group" style={{ maxWidth: 480 }}>
                              <label>Motivo</label>
                              <input
                                value={motivoEstorno}
                                onChange={(e) => setMotivoEstorno(e.target.value)}
                                placeholder="Ex.: condição de pagamento incorreta; cliente errado"
                                autoFocus
                              />
                            </div>
                            <div className="btn-row" style={{ marginTop: '0.75rem' }}>
                              <button
                                type="button"
                                className="btn btn-danger"
                                disabled={busy || motivoEstorno.trim().length < 3}
                                onClick={() => void estornar()}
                              >
                                Confirmar estorno
                              </button>
                              <button
                                type="button"
                                className="btn btn-secondary"
                                disabled={busy}
                                onClick={() => {
                                  setEstornarAberto(false);
                                  setMotivoEstorno('');
                                }}
                              >
                                Desistir
                              </button>
                            </div>
                          </div>
                        )}
                      </div>
                    ) : null}
                  </>
                ) : (
                  <>
                    <div className="detail-meta">
                      {(preview.itens?.length ?? 0) > 1 ? (
                        <div>
                          <span>Itens</span>
                          <strong>
                            {preview.itens!.map((linha) => (
                              <span key={linha.pedido_item_id} style={{ display: 'block' }}>
                                {formatDecimalBr(linha.qtde, 0)} {linha.unidade} · {linha.descricao} ·{' '}
                                {formatCurrency(linha.valor)}
                              </span>
                            ))}
                          </strong>
                        </div>
                      ) : (
                        <div>
                          <span>Quantidade × unitário</span>
                          <strong>
                            {formatDecimalBr(preview.qtde_faturavel, 0)} ×{' '}
                            {formatUnitPrice(preview.preco_unitario)}
                          </strong>
                        </div>
                      )}
                      <div>
                        <span>{(preview.itens?.length ?? 0) > 1 ? 'Itens' : 'Etiquetas'}</span>
                        <strong>{formatCurrency(preview.valor_itens)}</strong>
                      </div>
                      {preview.valor_matriz && Number(preview.valor_matriz) > 0 ? (
                        <div>
                          <span>Matriz / clichê</span>
                          <strong>{formatCurrency(preview.valor_matriz)}</strong>
                        </div>
                      ) : null}
                      {preview.valor_faca && Number(preview.valor_faca) > 0 ? (
                        <div>
                          <span>Ferramental</span>
                          <strong>{formatCurrency(preview.valor_faca)}</strong>
                        </div>
                      ) : null}
                      <div>
                        <span>Bruto</span>
                        <strong>{formatCurrency(preview.valor_bruto)}</strong>
                      </div>
                      {preview.valor_desconto && Number(preview.valor_desconto) > 0 ? (
                        <div>
                          <span>Desconto do documento</span>
                          <strong>{formatCurrency(preview.valor_desconto)}</strong>
                        </div>
                      ) : null}
                      <div>
                        <span>Sinal já recebido</span>
                        <strong>
                          {preview.adiantamento
                            ? `${formatCurrency(preview.valor_adiantamento)} · ${preview.adiantamento.codigo}`
                            : 'Nenhum'}
                        </strong>
                      </div>
                      <div>
                        <span>Saldo a cobrar</span>
                        <strong>{formatCurrency(preview.valor_a_cobrar)}</strong>
                      </div>
                      <div>
                        <span>Condição</span>
                        <strong>
                          {preview.condicao_pagamento}
                          {preview.forma_pagamento ? ` · ${preview.forma_pagamento}` : ''}
                        </strong>
                      </div>
                      {pedido.pedido_cliente?.trim() ? (
                        <div>
                          <span>Pedido / OC do cliente</span>
                          <strong>{pedido.pedido_cliente}</strong>
                        </div>
                      ) : null}
                    </div>
                    {preview.parcelas && preview.parcelas.length > 0 ? (
                      <div className="table-wrap" style={{ marginTop: '1rem' }}>
                        <table className="data-table">
                          <thead>
                            <tr>
                              <th>Parcela</th>
                              <th>Vencimento</th>
                              <th>Valor</th>
                            </tr>
                          </thead>
                          <tbody>
                            {preview.parcelas.map((p) => (
                              <tr key={p.parcela}>
                                <td>
                                  {p.parcela} · {p.rotulo}
                                </td>
                                <td>{formatDate(p.vencimento)}</td>
                                <td>{formatCurrency(p.valor)}</td>
                              </tr>
                            ))}
                          </tbody>
                        </table>
                      </div>
                    ) : (
                      <p className="muted">Nenhum título novo — o sinal cobre o valor faturável.</p>
                    )}
                    {preview.avisos?.map((a) => {
                      const embAviso =
                        !preview.embalagem &&
                        (a.includes('embalagem') || a.includes('Embalar') || a.includes('ROLO'));
                      return (
                        <p
                          key={a}
                          className="form-hint"
                          style={embAviso ? { fontWeight: 600 } : undefined}
                        >
                          {a}
                        </p>
                      );
                    })}
                    {preview.pode_escolher_nfe_qtde_modo && !preview.ja_faturado ? (
                      <div className="form-section" style={{ marginTop: '1rem' }}>
                        <div
                          className="form-group__label-row"
                          style={{ marginBottom: '0.5rem' }}
                        >
                          <h4 style={{ margin: 0 }}>Quantidade na NF-e</h4>
                          <FormHelp label="Sobre quantidade na NF-e">
                            <p>
                              Item da nota em rolo (RL) ou etiqueta (UN). Cobrança, estoque e a
                              grade comercial do faturamento continuam em etiquetas. Volumes de
                              entrega (caixas) não mudam com esta escolha.
                            </p>
                          </FormHelp>
                        </div>
                        <div className="form-row" style={{ marginBottom: '0.75rem' }}>
                          <label className="form-label" htmlFor="fat-nfe-qtde-modo">
                            Modalidade
                          </label>
                          <select
                            id="fat-nfe-qtde-modo"
                            className="input"
                            value={nfeQtdeModo}
                            onChange={(e) => setNfeQtdeModo(e.target.value)}
                            disabled={busy}
                          >
                            {(preview.nfe_qtde_modo_opcoes ?? []).map((o) => (
                              <option
                                key={o.value}
                                value={o.value}
                                disabled={Boolean(o.exige_embalagem) && !preview.embalagem}
                              >
                                {o.label ?? o.value}
                                {o.exige_embalagem ? ' — exige embalagem' : ''}
                              </option>
                            ))}
                          </select>
                        </div>
                        {preview.embalagem ? (
                          <p className="form-hint" style={{ marginBottom: 0 }}>
                            Embalagem: {preview.embalagem.resumo}.{' '}
                            {pedido.caixas_pedido?.misto
                              ? 'Volumes na NF = caixas já confirmadas no pedido.'
                              : 'Volumes na NF = caixas já confirmadas.'}
                          </p>
                        ) : (
                          <p className="form-hint" style={{ marginBottom: 0 }}>
                            Sem embalagem: só etiqueta (UN). Embalar na OP para liberar ROLO.
                          </p>
                        )}
                      </div>
                    ) : null}
                    {preview.transporte && !preview.ja_faturado ? (
                      <div className="form-section" style={{ marginTop: '1rem' }}>
                        <h4 style={{ marginBottom: '0.5rem' }}>Transporte na NF-e</h4>
                        <p className="muted" style={{ marginTop: 0 }}>
                          {preview.transporte.aviso}
                        </p>
                        {preview.transporte.exige_transportador ? (
                          <>
                            <div className="form-row" style={{ marginBottom: '0.75rem' }}>
                              <label className="form-label" htmlFor="fat-mod-frete">
                                Modalidade
                              </label>
                              <select
                                id="fat-mod-frete"
                                className="input"
                                value={modFrete}
                                onChange={(e) => setModFrete(e.target.value)}
                                disabled={busy}
                              >
                                <option value={MOD_FRETE_CIF}>CIF (emitente)</option>
                                <option value={MOD_FRETE_FOB}>FOB (destinatário)</option>
                              </select>
                            </div>
                            <ParceiroCombobox
                              label="Transportadora"
                              papel="transportadora"
                              value={transportador}
                              onChange={setTransportador}
                              disabled={busy}
                              placeholder="Buscar transportadora…"
                              emptyMessage="Nenhuma transportadora. Cadastre o parceiro com papel transportadora."
                            />
                          </>
                        ) : (
                          <p className="form-hint" style={{ marginBottom: 0 }}>
                            Frete na nota: {preview.transporte.mod_frete_label ?? '—'}
                          </p>
                        )}
                        {(() => {
                          const peso = textoPesoNfe(preview.volumes);
                          return peso ? (
                            <p className="form-hint" style={{ marginBottom: 0 }}>
                              Peso na NF-e: {peso}
                            </p>
                          ) : null;
                        })()}
                      </div>
                    ) : null}
                    {preview.fiscal ? (
                      <div style={{ marginTop: '1rem' }}>
                        <p className="form-hint" style={{ marginTop: 0 }}>
                          {preview.fiscal.documentos.map((d) => d.rotulo).join(' e ') || 'Documento fiscal'}
                          {preview.fiscal.precisa_nfse && !preview.fiscal.precisa_nfe
                            ? ' — NFS-e na SEFIN Nacional com o certificado A1 da empresa.'
                            : preview.fiscal.emissao_automatica
                            ? preview.fiscal.emissor_teste?.ativo
                              ? ' — autorização de teste (sem SEFAZ, sem valor fiscal). Em homolog/produção usa o certificado A1.'
                              : preview.fiscal.sefaz?.apto
                                ? ' — certificado A1 apto; a NF-e será enviada à SEFAZ ao confirmar.'
                                : ' — emissão automática quando o A1 estiver apto na nuvem.'
                            : preview.fiscal.sefaz
                              ? ` — ${
                                  preview.fiscal.sefaz.a1_apto
                                    ? 'aguardando ambiente SEFAZ'
                                    : 'cadastre o certificado A1 da empresa (Empresas → A1)'
                                }`
                              : ' — aguardando prontidão fiscal da empresa.'}
                        </p>
                        <FiscalPendenciasBlock
                          pendencias={preview.fiscal.pendencias}
                          avisos={preview.fiscal.avisos}
                          apto={preview.fiscal.apto_emissao}
                          titlePendencias="Pendências fiscais para emitir"
                        />
                      </div>
                    ) : null}
                    {preview.bloqueios?.map((b) => (
                      <p key={b} className="form-error">
                        {b}
                      </p>
                    ))}
                    {hasPermission('faturamento.escrever') && preview.apto ? (
                      <div className="btn-row" style={{ marginTop: '1rem' }}>
                        <button
                          type="button"
                          className="btn btn-primary"
                          disabled={busy}
                          onClick={() => void faturar()}
                        >
                          Faturar e gerar cobranças
                          {preview.fiscal?.precisa_nfse && !preview.fiscal?.precisa_nfe
                            ? ' e emitir NFS-e na SEFIN'
                            : preview.fiscal?.emissor_teste?.ativo
                              ? ' e autorizar nota de teste'
                              : preview.fiscal?.emissao_automatica
                                ? ' e emitir nota'
                                : ''}
                        </button>
                      </div>
                    ) : null}
                  </>
                )}
              </div>
            </div>
          ) : null}

          {['FATURADO', 'EM_ENTREGA', 'ENTREGUE', 'ENCERRADO'].includes(pedido.status) ? (
            <ExpedicaoPedidoPanel
              pedidoId={pedido.id}
              pedidoCodigo={pedido.codigo}
              pedidoStatus={pedido.status}
              onChanged={() => void load()}
            />
          ) : null}

          <ComissaoPedidoPanel pedidoId={pedido.id} pedidoStatus={pedido.status} />
        </>
      )}
    </div>
  );
}

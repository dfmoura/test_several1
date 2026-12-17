import { Link } from 'react-router-dom';
import { ModelosComposicaoTable } from './ModelosComposicaoTable';
import { modeloArteCaptionFromMedida } from './ModeloArteOverlay';
import { IconAsset } from './NavIcons';
import { SaidaEtiquetaBadge } from './SaidaEtiquetaBadge';
import { StatusPill } from './StatusPill';
import type { Pedido, PedidoItem } from '../lib/api';
import { formatCurrency, formatDecimalBr, formatUnitPrice } from '../lib/format';
import { textoCoresInformadas } from '../lib/orcamentoForm';
import { descricaoFromPedidoSpec } from '../lib/orcamentoPropostaItens';
import { valorRoloDoItem } from '../lib/pedidoFichaContrato';
import { PED_ITENS_SOMA_LABEL, PED_ITENS_SOMA_NOTA } from '../lib/pedidoTotaisUi';
import {
  faixaIndexDoItem,
  matrizQuantidadesDoItem,
  modelosDoSnap,
  qtdeFaixaDoItem,
  specOperacional,
} from '../lib/producaoFicha';
import { buildReturnState } from '../lib/navReturn';
import { necessidadeContratoLabel, pedItemStatusLabel } from '../lib/producaoUi';
import { saidaEtiquetaLabel } from '../lib/saidaEtiqueta';

type Props = {
  pedido: Pedido;
  busy?: boolean;
  canWriteProducao?: boolean;
  onAbrirOrdem?: (itemId: number, necessidade: string) => void;
};

function tituloDoItem(item: PedidoItem, spec: Record<string, unknown>): string {
  const desc = descricaoFromPedidoSpec(spec);
  if (item.necessidade === 'REVENDA') {
    const sku = (desc.produto_codigo ?? '').trim();
    const nome = (desc.produto_descricao ?? item.descricao ?? '').trim();
    if (sku && nome && !nome.includes(sku)) return `${sku} · ${nome}`;
    return nome || sku || item.descricao || 'Revenda';
  }
  if (item.necessidade === 'SERVICO') {
    return (desc.descricao_servico || item.descricao || 'Serviço').trim();
  }
  const parts = [desc.medida, desc.papel, desc.acabamento].filter(
    (p): p is string => Boolean(p && String(p).trim()),
  );
  return parts.length > 0 ? parts.join(' · ') : item.descricao || 'Etiqueta';
}

function specResumoEtiqueta(spec: Record<string, unknown>): string[] {
  const desc = descricaoFromPedidoSpec(spec);
  const bits: string[] = [];
  if (desc.tubete) bits.push(`Tubete ${desc.tubete}`);
  const coresTxt = textoCoresInformadas(desc.cores);
  if (coresTxt != null) bits.push(`${coresTxt} cor(es)`);
  if (desc.etiq_por_rolo != null) {
    bits.push(`${Number(desc.etiq_por_rolo).toLocaleString('pt-BR')} etiq/rolo`);
  }
  return bits;
}

export function PedidoItensContrato({
  pedido,
  busy = false,
  canWriteProducao = false,
  onAbrirOrdem,
}: Props) {
  const podeAgir = canWriteProducao && ['LIBERADO', 'EM_PRODUCAO'].includes(pedido.status);
  const totalPedido = (pedido.itens ?? []).reduce(
    (acc, it) => acc + (Number(it.valor_total) || 0),
    0,
  );

  return (
    <div className="card ped-detail-itens">
      <div className="card-body">
        <div className="form-section">
          <h3>Itens do pedido</h3>
          <p className="muted" style={{ marginTop: 0 }}>
            Continuação do orçamento aprovado — cada posição com a faixa contratada e os
            modelos respectivos. Revenda segue para o estoque separar, sem ordem.
          </p>
        </div>

        {pedido.itens.length === 0 ? (
          <p className="muted" style={{ marginBottom: 0 }}>
            Nenhum item neste pedido.
          </p>
        ) : (
          <div className="table-wrap">
            <table className="data-table ped-itens-tabela">
              <thead>
                <tr>
                  <th className="num">#</th>
                  <th>Item</th>
                  <th>Tipo</th>
                  <th className="num">Faixa</th>
                  <th className="num">Quantidade</th>
                  <th className="num">Unitário</th>
                  <th className="num">Valor rolo</th>
                  <th className="num">Total</th>
                  <th>Situação</th>
                  <th className="acoes" />
                </tr>
              </thead>
              {pedido.itens.map((item) => (
                <PedidoItemGrupo
                  key={item.id}
                  pedido={pedido}
                  item={item}
                  busy={busy}
                  podeAgir={podeAgir}
                  onAbrirOrdem={onAbrirOrdem}
                />
              ))}
              <tfoot>
                <tr>
                  <td colSpan={7} className="num">
                    {PED_ITENS_SOMA_LABEL}{' '}
                    <span className="ped-itens-soma-nota">{PED_ITENS_SOMA_NOTA}</span>
                  </td>
                  <td className="num">
                    <strong>{formatCurrency(totalPedido)}</strong>
                  </td>
                  <td colSpan={2} />
                </tr>
              </tfoot>
            </table>
          </div>
        )}
      </div>
    </div>
  );
}

function PedidoItemGrupo({
  pedido,
  item,
  busy,
  podeAgir,
  onAbrirOrdem,
}: {
  pedido: Pedido;
  item: PedidoItem;
  busy: boolean;
  podeAgir: boolean;
  onAbrirOrdem?: (itemId: number, necessidade: string) => void;
}) {
  const spec = specOperacional(pedido, item);
  const isEtiqueta = item.necessidade === 'PRODUCAO';
  const isRevenda = item.necessidade === 'REVENDA';
  const modelos = isEtiqueta ? modelosDoSnap(spec) : [];
  const faixaIdx = faixaIndexDoItem(pedido, item);
  const qtdeFaixa = qtdeFaixaDoItem(pedido, item);
  const matriz = matrizQuantidadesDoItem(item);
  const titulo = tituloDoItem(item, spec);
  const resumo = isEtiqueta ? specResumoEtiqueta(spec) : [];
  const desc = descricaoFromPedidoSpec(spec);
  const saida = isEtiqueta ? String(spec.saida_etiqueta ?? desc.saida_etiqueta ?? '') : '';
  const valorRolo = valorRoloDoItem(pedido, item);
  const opAtiva = pedido.ordens_producao?.find(
    (o) =>
      o.status !== 'CANCELADA' &&
      (o.pedido_item_id == null || o.pedido_item_id === item.id),
  );
  const osAtiva = pedido.ordens_servico?.find(
    (o) =>
      o.status !== 'CANCELADA' &&
      (o.pedido_item_id == null || o.pedido_item_id === item.id),
  );

  return (
    <tbody className="ped-itens-grupo">
      <tr className="ped-itens-mae">
        <td className="num ped-itens-pos">{String(item.ordem).padStart(2, '0')}</td>
        <td>
          <div className="ped-itens-lead">
            <strong>{titulo}</strong>
            {resumo.length > 0 ? (
              <span className="ped-itens-resumo">{resumo.join(' · ')}</span>
            ) : null}
            {isEtiqueta && item.produto_pa ? (
              <span className="ped-itens-resumo muted">
                Família fiscal: {item.produto_pa.codigo}
                {item.produto_pa.descricao_fiscal
                  ? ` · ${item.produto_pa.descricao_fiscal}`
                  : ''}
                {item.produto_pa.ncm ? ` · NCM ${item.produto_pa.ncm}` : ''}
              </span>
            ) : null}
            {saida && saidaEtiquetaLabel(saida) ? (
              <span className="ped-itens-saida">
                <SaidaEtiquetaBadge code={saida} variant="dense" previewable />
              </span>
            ) : null}
          </div>
        </td>
        <td>{necessidadeContratoLabel(item.necessidade)}</td>
        <td className="num">
          {isEtiqueta ? `#${faixaIdx + 1}` : '—'}
        </td>
        <td className="num">
          <div>{formatDecimalBr(Number(item.qtde_pedida), 0)} {item.unidade}</div>
          {item.status === 'PRODUZIDO' && item.qtde_faturavel != null ? (
            <div className="muted" style={{ fontSize: '0.85em' }}>
              faturável {formatDecimalBr(Number(item.qtde_faturavel), 0)}
            </div>
          ) : null}
        </td>
        <td className="num">
          {item.preco_unitario != null ? formatUnitPrice(item.preco_unitario) : '—'}
        </td>
        <td className="num">
          {valorRolo != null ? formatCurrency(valorRolo) : '—'}
        </td>
        <td className="num">
          {item.valor_total != null ? formatCurrency(item.valor_total) : '—'}
        </td>
        <td>
          <StatusPill status={pedItemStatusLabel(item.status)} />
        </td>
        <td>
          <div className="table-actions table-actions--wrap">
            {isRevenda && (item.status === 'PENDENTE' || item.status === 'PRODUZIDO') ? (
              <Link
                to={`/estoque/separacoes/${item.id}`}
                className={item.status === 'PENDENTE' ? 'btn btn-primary' : 'btn btn-secondary'}
              >
                {item.status === 'PENDENTE' ? 'Separar no estoque' : 'Caixa e separação'}
              </Link>
            ) : null}
            {item.necessidade === 'PRODUCAO' && opAtiva ? (
              <Link
                to={`/ordens-producao/${opAtiva.id}`}
                state={buildReturnState(
                  `/pedidos/${pedido.id}`,
                  `Voltar ao pedido ${pedido.codigo}`,
                )}
                className="btn btn-secondary"
              >
                {opAtiva.codigo}
              </Link>
            ) : null}
            {item.necessidade === 'SERVICO' && osAtiva ? (
              <Link
                to={`/ordens-servico/${osAtiva.id}`}
                state={buildReturnState(
                  `/pedidos/${pedido.id}`,
                  `Voltar ao pedido ${pedido.codigo}`,
                )}
                className="btn btn-secondary"
              >
                {osAtiva.codigo}
              </Link>
            ) : null}
            {podeAgir &&
            item.status === 'PENDENTE' &&
            !isRevenda &&
            onAbrirOrdem ? (
              <button
                type="button"
                className="btn-icon"
                disabled={busy}
                onClick={() => onAbrirOrdem(item.id, item.necessidade)}
                title={
                  item.necessidade === 'SERVICO'
                    ? 'Abrir ordem de serviço'
                    : 'Abrir ordem de produção'
                }
                aria-label={
                  item.necessidade === 'SERVICO'
                    ? `Abrir ordem de serviço do item ${item.ordem}`
                    : `Abrir ordem de produção do item ${item.ordem}`
                }
              >
                <IconAsset />
              </button>
            ) : null}
          </div>
        </td>
      </tr>
      {modelos.length > 0 ? (
        <tr className="ped-itens-modelos">
          <td colSpan={10}>
            <ModelosComposicaoTable
              variant="data"
              className="ped-itens-modelos-table"
              title="Modelos desta posição"
              hint="Quantidade da faixa aprovada em cada arte, com preview, cores e valor cotado."
              showTintas
              showValorArte
              showArtePreview
              arteCaption={modeloArteCaptionFromMedida(desc.medida)}
              arteSaida={saida || null}
              modelos={modelos}
              faixas={[
                {
                  key: faixaIdx,
                  quantidade: qtdeFaixa,
                  highlighted: true,
                },
              ]}
              quantidadesPorFaixa={matriz}
            />
          </td>
        </tr>
      ) : null}
    </tbody>
  );
}

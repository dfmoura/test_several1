import { RegistroMetaStrip } from './RegistroMetaStrip';
import { TriggerAttribution } from './TriggerAttribution';
import {
  identidadeParteComercial,
  metaLinhasParteComercial,
} from './OrcPubParteComercial';
import { FichaKv, FichaSection } from './ProducaoFichaBlocks';
import type { Pedido, PedidoItem } from '../lib/api';
import { BRAND } from '../lib/brand';
import { formatCurrency, formatDecimalBr, formatUnitPrice } from '../lib/format';
import { formatoLabel } from './FacaShapeIcon';
import { descontoAplicadoNoTotal } from '../lib/orcamentoForm';
import { descricaoFromPedidoSpec } from '../lib/orcamentoPropostaItens';
import {
  descontoDoPedido,
  formatEnderecoParceiro,
  freteFechamentoDoPedido,
  freteTextoDoPedido,
} from '../lib/pedidoConfirmacao';
import { linhagemLabel, linhagemRefCliente } from '../lib/orcamentoLinhagem';
import { prazoEntregaCompleto } from '../lib/prazoEntrega';
import { pedStatusLabel } from '../lib/producaoUi';
import {
  linhaSimplesDoItem,
  linhasEtiquetaDoItem,
  valorMatrizCobradoDoItem,
  comissaoInclusaDoItem,
  particionarItensPedido,
  somaValores,
} from '../lib/pedidoFichaContrato';
import {
  PED_OP_CONTRATO_HINT,
  PED_TOTAL_BASE_NOTA,
  PED_TOTAL_LABEL,
} from '../lib/pedidoTotaisUi';
import {
  asPedidoSnap,
  dash,
  formatDateTimeBr,
  pedChipClass,
  qtdeFaixaDoItem,
  specOperacional,
} from '../lib/producaoFicha';
import { isSaidaEtiqueta, saidaEtiquetaLabelCurto } from '../lib/saidaEtiqueta';
import { modeloArteCaptionFromMedida, ModeloArteTrigger } from './ModeloArteOverlay';
import { ModeloTintasTags } from './ModeloTintasTags';
import { SaidaEtiquetaBadge } from './SaidaEtiquetaBadge';
import { tipoServicoLabel } from '../lib/operacoesSaida';

/**
 * Ficha do pedido — contrato interno A4 retrato.
 * Etiquetas: spec em formulário (rótulo sobre o valor) + tabela por modelo.
 * Revenda e serviços em blocos próprios.
 * Valores travados. Sem custo/gordura. Sem readequação.
 * Ficha da OP e ficha-cliente não usam este recorte.
 */
export type PedidoFichaSheetProps = {
  pedido: Pedido;
  empresaNome: string;
  emitidoPor: string;
  emitidoEm: Date;
};



function dashCell(value: string | null | undefined): string {
  const s = (value ?? '').trim();
  return s && s !== '—' ? s : '—';
}

function visualEtiqueta(
  pedido: Pedido,
  item: PedidoItem,
): { saida: string | null; saidaCodigo: string | null; faca: string | null } {
  const spec = specOperacional(pedido, item);
  const desc = descricaoFromPedidoSpec(spec);
  const saidaCodigoRaw = String(spec.saida_etiqueta ?? desc.saida_etiqueta ?? '');
  const saidaCodigo = isSaidaEtiqueta(saidaCodigoRaw) ? saidaCodigoRaw : null;
  const saida = saidaEtiquetaLabelCurto(saidaCodigo);
  const formato = spec.formato_faca != null ? String(spec.formato_faca) : '';
  const faca = formato
    ? `${formatoLabel(formato)}${spec.faca_nova ? ' · nova' : ''}`
    : null;
  return { saida: saida || null, saidaCodigo, faca };
}

function fmtQtdInt(value: number | null | undefined): string {
  if (value == null || !Number.isFinite(value)) return '—';
  return formatDecimalBr(value, 0);
}

function fmtMetros(value: number | null | undefined): string {
  if (value == null || !Number.isFinite(value) || value <= 0) return '—';
  return formatDecimalBr(value, 2);
}

function fmtColunas(value: number | null | undefined): string {
  if (value == null || !Number.isFinite(value) || value < 1) return '—';
  return formatDecimalBr(Math.round(value), 0);
}

function fmtZ(value: number | null | undefined): string {
  if (value == null || !Number.isFinite(value) || value <= 0) return '—';
  const scale = Math.abs(value - Math.round(value)) < 1e-6 ? 0 : 1;
  return formatDecimalBr(value, scale, { stripTrailingZeros: true });
}

function fmtCm(value: number | null | undefined, digits = 2): string {
  if (value == null || !Number.isFinite(value) || value <= 0) return '—';
  return `${formatDecimalBr(value, digits)} cm`;
}

function fmtRolos(value: number | null | undefined): string {
  if (value == null || !Number.isFinite(value)) return '—';
  const scale = Math.abs(value - Math.round(value)) < 1e-6 ? 0 : 2;
  return formatDecimalBr(value, scale, { stripTrailingZeros: true });
}

function EtqDetalheCols() {
  return (
    <colgroup>
      <col className="ped-ficha-etq-c-modelo" />
      <col className="ped-ficha-etq-c-tintas" />
      <col className="ped-ficha-etq-c-val" />
      <col className="ped-ficha-etq-c-val" />
      <col className="ped-ficha-etq-c-val" />
      <col className="ped-ficha-etq-c-er" />
      <col className="ped-ficha-etq-c-ml" />
      <col className="ped-ficha-etq-c-rolos" />
      <col className="ped-ficha-etq-c-etiq" />
      <col className="ped-ficha-etq-c-sub" />
    </colgroup>
  );
}

function EtqDetalheColsProducao() {
  return (
    <colgroup>
      <col className="ped-ficha-etq-c-modelo" />
      <col className="ped-ficha-etq-c-tintas" />
      <col className="ped-ficha-etq-c-er" />
      <col className="ped-ficha-etq-c-ml" />
      <col className="ped-ficha-etq-c-rolos" />
      <col className="ped-ficha-etq-c-etiq" />
    </colgroup>
  );
}

function PedidoTabelaEtiquetas({
  pedido,
  itens,
  rodape,
  producao = false,
}: {
  pedido: Pedido;
  itens: PedidoItem[];
  rodape: string;
  /** Lista da ordem: o mesmo formulário, sem preço, total ou desconto. */
  producao?: boolean;
}) {
  const grupos = itens.map((item) => {
    const matriz = valorMatrizCobradoDoItem(pedido, item);
    return {
      item,
      linhas: linhasEtiquetaDoItem(pedido, item, visualEtiqueta(pedido, item)),
      matriz,
    };
  });
  const modelos = grupos.flatMap((g) => g.linhas);
  const somaRolos = modelos.reduce((acc, ln) => acc + (ln.rolos ?? 0), 0);
  const temRolos = modelos.some((ln) => ln.rolos != null);
  const somaEtiquetas = modelos.reduce((acc, ln) => acc + (ln.etiquetas ?? 0), 0);
  const somaEtiqPorRolo = grupos.reduce((acc, g) => acc + (g.linhas[0]?.etiqPorRolo ?? 0), 0);
  const temEtiqPorRolo = grupos.some((g) => g.linhas[0]?.etiqPorRolo != null);
  const somaArte = modelos.reduce((acc, ln) => acc + (ln.valorArte > 0 ? ln.valorArte : 0), 0);
  const somaMatriz = grupos.reduce((acc, g) => acc + g.matriz, 0);
  const total = somaValores(itens);

  return (
    <div className="ped-ficha-etq">
      {grupos.map(({ item, linhas, matriz }) => {
        const spec = linhas[0];
        if (!spec) return null;
        return (
          <div key={item.id} className="ped-ficha-contrato-grupo ped-ficha-etq-item">
            <div className="ped-ficha-etq-form">
              <div className="ped-ficha-etq-form-index">
                {String(spec.ordem).padStart(2, '0')}
              </div>
              <div className="ped-ficha-etq-form-row ped-ficha-etq-form-row--faca">
                <FichaKv label="Qtd" value={<span className="ped-ficha-etq-num">{fmtQtdInt(qtdeFaixaDoItem(pedido, item))}</span>} />
                <FichaKv label="Medida" value={dashCell(spec.medida)} />
                <FichaKv label="Nº faca" value={<span className="ped-ficha-etq-num">{dashCell(spec.nFaca)}</span>} />
                <FichaKv label="Faca" value={dashCell(spec.faca)} />
                <FichaKv label="Largura" value={<span className="ped-ficha-etq-num">{fmtCm(spec.larguraCm)}</span>} />
                <FichaKv label="Puxada" value={<span className="ped-ficha-etq-num">{fmtCm(spec.puxadaCm, 4)}</span>} />
                <FichaKv label="Colunas" value={<span className="ped-ficha-etq-num">{fmtColunas(spec.colunas)}</span>} />
                <FichaKv label="Z" value={<span className="ped-ficha-etq-num">{fmtZ(spec.z)}</span>} />
              </div>
              <div className="ped-ficha-etq-form-row ped-ficha-etq-form-row--proc">
                <FichaKv label="Material" value={dashCell(spec.material)} />
                <FichaKv label="Acab." value={dashCell(spec.acabamento)} />
                <FichaKv label="Tub." value={dashCell(spec.tubete)} />
                <FichaKv label="Cores" value={dashCell(spec.cores)} />
                <FichaKv
                  label="Matriz"
                  value={
                    producao
                      ? matriz > 0
                        ? 'Sim'
                        : 'Não'
                      : matriz > 0
                        ? <span className="ped-ficha-etq-num">{formatCurrency(matriz)}</span>
                        : 'Não'
                  }
                />
                <FichaKv
                  label="Saída"
                  value={
                    spec.saidaCodigo && isSaidaEtiqueta(spec.saidaCodigo) ? (
                      <span className="ped-ficha-etq-saida">
                        <SaidaEtiquetaBadge
                          code={spec.saidaCodigo}
                          variant="dense"
                          previewable
                        />
                      </span>
                    ) : (
                      '—'
                    )
                  }
                />
                <FichaKv label="Máq." value={dashCell(spec.maquina)} />
              </div>
            </div>
            <table className="ficha-table ped-ficha-contrato-table ped-ficha-etq-detalhe">
              {producao ? <EtqDetalheColsProducao /> : <EtqDetalheCols />}
              <thead>
                <tr>
                  <th>Modelo</th>
                  <th>Cores arte</th>
                  {producao ? null : (
                    <>
                      <th className="ficha-td-num ped-ficha-th-val">Vlr. arte</th>
                      <th className="ficha-td-num ped-ficha-th-val">Unitário</th>
                      <th className="ficha-td-num ped-ficha-th-val">Valor rolo</th>
                    </>
                  )}
                  <th className="ficha-td-num ped-ficha-th-val">Etiq. por rolo</th>
                  <th className="ficha-td-num ped-ficha-th-val">m/rolo</th>
                  <th className="ficha-td-num ped-ficha-th-val">Rolos</th>
                  <th className="ficha-td-num ped-ficha-th-val">Etiquetas</th>
                  {producao ? null : <th className="ficha-td-num ped-ficha-th-val">Subtotal</th>}
                </tr>
              </thead>
              <tbody>
                {linhas.map((ln) => (
                  <tr key={ln.key}>
                    <td className="ped-ficha-col-modelo">
                      <span className="orc-modelo-nome-com-arte">
                        {ln.arteUrl ? (
                          <ModeloArteTrigger
                            nome={ln.modelo}
                            arteUrl={ln.arteUrl}
                            dense
                            caption={modeloArteCaptionFromMedida(spec.medida)}
                            saidaEtiqueta={spec.saidaCodigo}
                          />
                        ) : null}
                        <span>{ln.modelo}</span>
                      </span>
                    </td>
                    <td className="ped-ficha-col-tintas">
                      <ModeloTintasTags tintas={ln.tintas} empty="—" />
                    </td>
                    {producao ? null : (
                      <>
                        <td className="ficha-td-num">
                          {ln.valorArte > 0 ? formatCurrency(ln.valorArte) : '—'}
                        </td>
                        <td className="ficha-td-num">
                          {ln.unitario != null ? formatUnitPrice(ln.unitario) : '—'}
                        </td>
                        <td className="ficha-td-num">
                          {ln.valorRolo != null ? formatCurrency(ln.valorRolo) : '—'}
                        </td>
                      </>
                    )}
                    <td className="ficha-td-num">{fmtQtdInt(ln.etiqPorRolo)}</td>
                    <td className="ficha-td-num">{fmtMetros(ln.metrosPorRolo)}</td>
                    <td className="ficha-td-num">{fmtRolos(ln.rolos)}</td>
                    <td className="ficha-td-num">{fmtQtdInt(ln.etiquetas)}</td>
                    {producao ? null : (
                      <td className="ficha-td-num">{formatCurrency(ln.subtotal)}</td>
                    )}
                  </tr>
                ))}
              </tbody>
            </table>
          </div>
        );
      })}
      {producao ? null : (
      <table className="ficha-table ped-ficha-contrato-table ped-ficha-etq-detalhe ped-ficha-etq-totais">
        <EtqDetalheCols />
        <tbody>
          {somaMatriz > 0 ? (
            <tr className="ped-ficha-contrato-foot-matriz">
              <td colSpan={2} className="ficha-td-num">
                Total matriz
              </td>
              <td className="ficha-td-num">—</td>
              <td className="ficha-td-num">—</td>
              <td className="ficha-td-num">—</td>
              <td className="ficha-td-num">—</td>
              <td className="ficha-td-num">—</td>
              <td className="ficha-td-num">—</td>
              <td className="ficha-td-num">—</td>
              <td className="ficha-td-num">
                <strong>{formatCurrency(somaMatriz)}</strong>
              </td>
            </tr>
          ) : null}
          <tr>
            <td colSpan={2} className="ficha-td-num">
              {rodape}
            </td>
            <td className="ficha-td-num">
              {somaArte > 0 ? formatCurrency(somaArte) : '—'}
            </td>
            <td className="ficha-td-num">—</td>
            <td className="ficha-td-num">—</td>
            <td className="ficha-td-num">{temEtiqPorRolo ? fmtQtdInt(somaEtiqPorRolo) : '—'}</td>
            <td className="ficha-td-num">—</td>
            <td className="ficha-td-num">{temRolos ? fmtRolos(somaRolos) : '—'}</td>
            <td className="ficha-td-num">{fmtQtdInt(somaEtiquetas)}</td>
            <td className="ficha-td-num">
              <strong>{formatCurrency(total)}</strong>
            </td>
          </tr>
        </tbody>
      </table>
      )}
    </div>
  );
}

function PedidoTabelaSimples({
  itens,
  pedido,
  sku,
  descricaoLabel,
  valorLabel,
  rodape,
}: {
  itens: PedidoItem[];
  pedido: Pedido;
  sku: boolean;
  descricaoLabel: string;
  valorLabel: string;
  rodape: string;
}) {
  const total = somaValores(itens);
  return (
    <table className="ficha-table ped-ficha-contrato-table ped-ficha-contrato-table--simples">
      <thead>
        <tr>
          <th className="ped-ficha-col-n">#</th>
          {sku ? <th>SKU</th> : <th>Serviço</th>}
          <th>{descricaoLabel}</th>
          <th className="ficha-td-num">Qtd</th>
          <th className="ficha-td-num">Unitário</th>
          <th className="ficha-td-num">{valorLabel}</th>
        </tr>
      </thead>
      <tbody>
        {itens.map((item) => {
          const ln = linhaSimplesDoItem(pedido, item);
          const spec = specOperacional(pedido, item);
          const desc = descricaoFromPedidoSpec(spec);
          const servico = !sku ? tipoServicoLabel(desc.tipo_servico) || 'Serviço' : null;
          return (
            <tr key={item.id} className="ped-ficha-contrato-grupo">
              <td className="ped-ficha-col-n">{String(ln.ordem).padStart(2, '0')}</td>
              {sku ? <td>{dashCell(ln.sku)}</td> : <td>{dashCell(servico)}</td>}
              <td>{dashCell(ln.descricao)}</td>
              <td className="ficha-td-num">
                {formatDecimalBr(ln.qtde, 0)} {ln.unidade}
              </td>
              <td className="ficha-td-num">
                {ln.unitario != null ? formatUnitPrice(ln.unitario) : '—'}
              </td>
              <td className="ficha-td-num">{formatCurrency(ln.total)}</td>
            </tr>
          );
        })}
      </tbody>
      <tfoot>
        <tr>
          <td colSpan={5} className="ficha-td-num">
            {rodape}
          </td>
          <td className="ficha-td-num">
            <strong>{formatCurrency(total)}</strong>
          </td>
        </tr>
      </tfoot>
    </table>
  );
}

function PedidoFechamento({ pedido }: { pedido: Pedido }) {
  const grupos = particionarItensPedido(pedido.itens ?? []);
  const totalEtiquetas = somaValores(grupos.etiquetas);
  const totalRevenda = somaValores(grupos.revendas);
  const vendaMista = grupos.etiquetas.length > 0 && grupos.revendas.length > 0;
  const mostraComissao = grupos.etiquetas.length > 0 || grupos.servicos.length > 0;
  const comissao = [...grupos.etiquetas, ...grupos.servicos].reduce(
    (acc, item) => acc + comissaoInclusaDoItem(pedido, item),
    0,
  );
  const frete = freteFechamentoDoPedido(pedido);
  const somaItens = somaValores(pedido.itens ?? []);
  const fechamento = descontoAplicadoNoTotal(descontoDoPedido(pedido), somaItens);
  const desconto = fechamento.desconto;
  const totalPedido = fechamento.total;

  return (
    <div className="ped-ficha-fechamento">
      {vendaMista ? (
        <p>
          <span>Subtotal da venda</span>
          <strong>{formatCurrency(totalEtiquetas + totalRevenda)}</strong>
        </p>
      ) : null}
      <p>
        <span>
          Frete <span className="ped-ficha-fechamento-nota">{frete.nota}</span>
        </span>
        <strong>{frete.valorTexto}</strong>
      </p>
      {mostraComissao ? (
        <p>
          <span>
            Comissão <span className="ped-ficha-fechamento-nota">já inclusa</span>
          </span>
          <strong>{formatCurrency(comissao)}</strong>
        </p>
      ) : null}
      <p>
        <span>
          Desconto{' '}
          <span className="ped-ficha-fechamento-nota">
            {desconto > 0 ? 'no documento' : 'não aplicado'}
          </span>
        </span>
        <strong>{formatCurrency(desconto)}</strong>
      </p>
      <p className="ped-ficha-total-pedido">
        <span>
          {PED_TOTAL_LABEL}{' '}
          <span className="ped-ficha-fechamento-nota">{PED_TOTAL_BASE_NOTA}</span>
        </span>
        <strong>{formatCurrency(totalPedido)}</strong>
      </p>
    </div>
  );
}

function PedidoItensTabelaContrato({ pedido }: { pedido: Pedido }) {
  const grupos = particionarItensPedido(pedido.itens ?? []);

  return (
    <div className="ped-ficha-contrato-blocos">
      {grupos.etiquetas.length > 0 ? (
        <FichaSection title="Etiqueta sob medida">
          <PedidoTabelaEtiquetas
            pedido={pedido}
            itens={grupos.etiquetas}
            rodape="Total etiquetas"
          />
        </FichaSection>
      ) : null}
      {grupos.revendas.length > 0 ? (
        <FichaSection title="Produto de revenda">
          <PedidoTabelaSimples
            pedido={pedido}
            itens={grupos.revendas}
            sku
            descricaoLabel="Descrição"
            valorLabel="Subtotal"
            rodape="Total revenda"
          />
        </FichaSection>
      ) : null}
      {grupos.servicos.length > 0 ? (
        <FichaSection title="Prestação de serviço">
          <PedidoTabelaSimples
            pedido={pedido}
            itens={grupos.servicos}
            sku={false}
            descricaoLabel="Descrição"
            valorLabel="Total"
            rodape="Total serviços"
          />
        </FichaSection>
      ) : null}
      <PedidoFechamento pedido={pedido} />
    </div>
  );
}

/**
 * Recorte da ficha do pedido para a ordem e para a separação:
 * formulário do item + modelos (ou a linha de revenda) com os valores travados.
 */
export function PedidoItemFichaCabecalho({
  pedido,
  item,
  ecoContrato = true,
}: {
  pedido: Pedido;
  item: PedidoItem;
  /** Nota discreta: preço exibido é do PED, não o total da proposta ORC. */
  ecoContrato?: boolean;
}) {
  const eco = ecoContrato ? (
    <p className="form-hint op-pedido-contrato-hint">{PED_OP_CONTRATO_HINT}</p>
  ) : null;

  if (item.necessidade === 'REVENDA') {
    return (
      <div className="op-pedido-cabecalho ficha-sheet-ped">
        <PedidoTabelaSimples
          pedido={pedido}
          itens={[item]}
          sku
          descricaoLabel="Descrição"
          valorLabel="Subtotal"
          rodape="Total"
        />
        {eco}
      </div>
    );
  }
  if (item.necessidade === 'SERVICO') {
    return (
      <div className="op-pedido-cabecalho ficha-sheet-ped">
        <PedidoTabelaSimples
          pedido={pedido}
          itens={[item]}
          sku={false}
          descricaoLabel="Descrição"
          valorLabel="Total"
          rodape="Total"
        />
        {eco}
      </div>
    );
  }
  return (
    <div className="op-pedido-cabecalho ficha-sheet-ped">
      <PedidoTabelaEtiquetas pedido={pedido} itens={[item]} rodape="Total" />
      {eco}
    </div>
  );
}

/**
 * Lista impressa da ordem: o formulário do item do pedido, sem preço.
 */
export function PedidoItemFichaProducao({
  pedido,
  item,
}: {
  pedido: Pedido;
  item: PedidoItem;
}) {
  return (
    <div className="ficha-sheet-ped ficha-op-pedido-form">
      <PedidoTabelaEtiquetas pedido={pedido} itens={[item]} rodape="" producao />
    </div>
  );
}

export function PedidoFichaSheet({
  pedido: p,
  empresaNome,
  emitidoPor,
  emitidoEm,
}: PedidoFichaSheetProps) {
  const snap = asPedidoSnap(p.snapshot);
  const cliente = identidadeParteComercial(
    p.parceiro,
    p.parceiro?.razao_social ?? '—',
  );
  const clienteCodigo = (p.parceiro?.codigo ?? '').trim();
  const clienteLead = clienteCodigo
    ? `${clienteCodigo} — ${cliente.display}`
    : cliente.display;
  const clienteMeta = [
    ...metaLinhasParteComercial(p.parceiro, { showCodigo: false, showDocumento: false }),
    formatEnderecoParceiro(p.parceiro) ?? '',
  ]
    .map((s) => s.trim())
    .filter(Boolean)
    .join(' · ');
  const entregaOps = freteTextoDoPedido(p);
  const orcCodigo = p.orcamento?.codigo ?? dash(snap.orcamento_codigo);
  const linhagemChip = linhagemLabel(p.orcamento?.linhagem ?? snap.orcamento_linhagem);
  const origemRefChip = linhagemRefCliente(
    p.orcamento?.origem_orcamento?.codigo ?? snap.orcamento_origem_codigo ?? undefined,
  );

  return (
    <article
      className="ficha-sheet ped-ficha ficha-sheet-ped"
      aria-label={`Ficha do pedido ${p.codigo}`}
    >
      <header className="ficha-masthead">
        <div className="ficha-masthead-brand">
          <img src={BRAND.licensee.logo} alt={BRAND.licensee.logoAlt} className="ficha-logo" />
          <div>
            <strong className="ficha-org">{empresaNome}</strong>
            <span className="ficha-doc-label">Ficha do pedido · contrato interno</span>
          </div>
        </div>
        <div className="ficha-masthead-id">
          <span className="ficha-doc-code">{p.codigo}</span>
          <span className="ficha-doc-when">{formatDateTimeBr(emitidoEm)}</span>
        </div>
      </header>

      <div className="ficha-title-block">
        <div className="ficha-title-main">
          <h2 className="ficha-razao">Pedido</h2>
        </div>
        <div className="ficha-title-meta">
          <span className={`ficha-chip ${pedChipClass(p.status)}`.trim()}>
            {pedStatusLabel(p.status)}
          </span>
          {linhagemChip ? (
            <span className="ficha-chip ficha-chip-muted">{linhagemChip}</span>
          ) : null}
          {origemRefChip ? (
            <span className="ficha-chip ficha-chip-muted">{origemRefChip}</span>
          ) : null}
          {p.prazo_entrega_dias != null ? (
            <span className="ficha-chip ficha-chip-muted">{prazoEntregaCompleto(p)}</span>
          ) : null}
          <span className="ficha-chip ficha-chip-muted">±{p.tolerancia_qtd_pct}%</span>
        </div>
      </div>

      <section className="ficha-party">
        <h3>Cliente</h3>
        <p className="ficha-party-lead">{clienteLead}</p>
        <p className="ficha-party-meta">{clienteMeta || '—'}</p>
      </section>

      <div className="ficha-kv-strip">
        <FichaKv
          label="Orçamento"
          value={
            snap.orcamento_versao != null
              ? `${orcCodigo} · v${snap.orcamento_versao}`
              : orcCodigo
          }
        />
        <FichaKv
          label="Vendedor"
          value={
            p.vendedor ? `${p.vendedor.codigo} — ${p.vendedor.razao_social}` : '—'
          }
        />
        {p.pedido_cliente ? (
          <FichaKv label="Ped. / OC cliente" value={p.pedido_cliente} />
        ) : null}
        {entregaOps ? <FichaKv label="Entrega" value={entregaOps} /> : null}
      </div>

      {p.itens.length === 0 ? (
        <FichaSection title="Itens">
          <p className="ficha-empty">Nenhum item neste pedido.</p>
        </FichaSection>
      ) : (
        <PedidoItensTabelaContrato pedido={p} />
      )}

      <RegistroMetaStrip registro={p} className="ficha-autoria" />

      <footer className="ficha-footer">
        <span>Uso interno · {p.codigo} · emitido por {emitidoPor}</span>
        <TriggerAttribution
          variant="print"
          className="ficha-powered"
          logoClassName="ficha-trigger"
        />
      </footer>
    </article>
  );
}

import { useCallback, useEffect, useState } from 'react';
import { Link } from 'react-router-dom';
import { api, type CaixasEnvioPacking, type Pedido } from '../lib/api';
import { InsumoSkuCombobox, type InsumoSkuOpcao } from './InsumoSkuCombobox';
import {
  PedidoCaixasConteudoEditor,
  type CaixasConteudoPayload,
} from './PedidoCaixasConteudoEditor';

type Props = {
  pedido: Pedido;
  canWrite: boolean;
  onChanged: () => void;
};

/**
 * Caixas do envio no pedido misto — ADR_ORC_ITEM_REVENDA emenda 2026-12-22.
 * Só aparece quando o PED tem etiqueta e revenda. Não baixa estoque.
 */
export function PedidoCaixasPanel({ pedido, canWrite, onChanged }: Props) {
  const cx = pedido.caixas_pedido;
  const [caixaSku, setCaixaSku] = useState<InsumoSkuOpcao | null>(null);
  const [caixas, setCaixas] = useState('');
  const [busy, setBusy] = useState(false);
  const [err, setErr] = useState<string | null>(null);
  const [msg, setMsg] = useState<string | null>(null);
  const [sugestao, setSugestao] = useState<CaixasEnvioPacking | null>(null);
  const [rascunho, setRascunho] = useState<CaixasConteudoPayload>([]);
  const [rascunhoPronto, setRascunhoPronto] = useState(false);

  useEffect(() => {
    if (!cx?.caixa_produto_id) {
      return;
    }
    setCaixaSku({
      id: cx.caixa_produto_id,
      codigo: cx.caixa_produto_codigo ?? '',
      descricao: cx.caixa_produto_descricao ?? '',
      unidade: 'UN',
      saldo: '',
      grupo: 'EMB-CX',
      tarifa: null,
    });
    setCaixas(cx.qtde_caixas ? String(cx.qtde_caixas) : '');
  }, [cx?.caixa_produto_id, cx?.qtde_caixas, cx?.caixa_produto_codigo, cx?.caixa_produto_descricao]);

  const nCaixas = Number.parseInt(caixas, 10);
  const trocaCaixa = Boolean(
    cx?.confirmada &&
      (nCaixas !== (cx.qtde_caixas ?? 0) || (caixaSku?.id ?? 0) !== (cx.caixa_produto_id ?? 0)),
  );
  const precisaPacking = Boolean(
    cx?.misto &&
      cx.pode_confirmar &&
      Number.isInteger(nCaixas) &&
      nCaixas > 1 &&
      (!cx.confirmada || trocaCaixa),
  );

  useEffect(() => {
    if (!precisaPacking) {
      setSugestao(null);
      setRascunho([]);
      setRascunhoPronto(false);
      return;
    }
    let vivo = true;
    void api
      .get<{ data: CaixasEnvioPacking }>(
        `/pedidos/${pedido.id}/caixas/sugestao?qtde_caixas=${nCaixas}`,
      )
      .then((res) => {
        if (vivo) setSugestao(res.data);
      })
      .catch((e) => {
        if (vivo) {
          setSugestao(null);
          setErr(e instanceof Error ? e.message : 'Não foi possível sugerir o conteúdo das caixas.');
        }
      });
    return () => {
      vivo = false;
    };
  }, [precisaPacking, pedido.id, nCaixas]);

  const onRascunhoChange = useCallback((payload: CaixasConteudoPayload, pronto: boolean) => {
    setRascunho(payload);
    setRascunhoPronto(pronto);
  }, []);

  if (!cx?.misto) {
    return null;
  }

  const pronto = Boolean(
    caixaSku &&
      caixaSku.id > 0 &&
      Number.isInteger(nCaixas) &&
      nCaixas >= 1 &&
      (!precisaPacking || Boolean(sugestao && rascunhoPronto)),
  );

  const confirmar = async () => {
    if (!pronto || !caixaSku) return;
    setBusy(true);
    setErr(null);
    setMsg(null);
    try {
      await api.post(`/pedidos/${pedido.id}/caixas`, {
        caixa_produto_id: caixaSku.id,
        qtde_caixas: nCaixas,
        ...(precisaPacking ? { caixas: rascunho } : {}),
      });
      setMsg('Caixas do pedido confirmadas. A etiqueta declara o conteúdo de cada volume.');
      onChanged();
    } catch (e) {
      setErr(e instanceof Error ? e.message : 'Não foi possível confirmar as caixas.');
    } finally {
      setBusy(false);
    }
  };

  const packingGravado = pedido.caixas_envio_packing;

  return (
    <div className="card" style={{ marginBottom: '1rem' }}>
      <div className="card-body">
        <div className="form-section">
          <h3>Caixas do pedido</h3>
          <p className="muted" style={{ marginTop: 0 }}>
            Este pedido junta etiqueta sob medida e revenda. Os rolos ficam na ordem de produção.
            A revenda se pega no estoque. As caixas do envio se confirmam aqui, uma vez, cobrindo o
            pedido inteiro. A nota usa essa quantidade. Uma caixa leva o pedido inteiro. Com mais
            de uma, confira o que vai em cada volume no mesmo gesto. A caixa sai quando a NF-e fica
            oficial, pelo custo médio.
          </p>
        </div>

        {err ? (
          <p className="form-error" role="alert">
            {err}
          </p>
        ) : null}
        {msg ? <p className="alert-success">{msg}</p> : null}

        {cx.confirmada ? (
          <>
            <p style={{ marginTop: 0 }}>
              <strong>
                {cx.caixa_produto_codigo}
                {cx.qtde_caixas
                  ? ` · ${cx.qtde_caixas} ${cx.qtde_caixas === 1 ? 'caixa' : 'caixas'}`
                  : ''}
              </strong>
            </p>
            {packingGravado ? (
              <PedidoCaixasConteudoEditor
                pedidoId={pedido.id}
                packing={packingGravado}
                canWrite={canWrite}
                onChanged={onChanged}
              />
            ) : null}
          </>
        ) : null}

        {cx.faltas.length > 0 ? (
          <ul className="form-hint" style={{ marginTop: 0, paddingLeft: '1.1rem' }}>
            {cx.faltas.map((f) => (
              <li key={f}>{f}</li>
            ))}
          </ul>
        ) : null}

        {canWrite && (cx.pode_confirmar || cx.confirmada) && cx.faltas.length === 0 ? (
          <div>
            <div
              style={{
                display: 'flex',
                gap: '0.75rem',
                flexWrap: 'wrap',
                alignItems: 'flex-end',
              }}
            >
              <div className="form-group" style={{ minWidth: 280, flex: '1 1 280px' }}>
                <InsumoSkuCombobox
                  slot="caixa"
                  label="Caixa *"
                  disabled={busy || !cx.pode_confirmar}
                  hint="Caixa do estoque (EMB-CX) com saldo."
                  value={caixaSku}
                  onChange={setCaixaSku}
                />
              </div>
              <div className="form-group">
                <label htmlFor="ped-caixas">Caixas do envio</label>
                <input
                  id="ped-caixas"
                  inputMode="numeric"
                  value={caixas}
                  disabled={busy || !cx.pode_confirmar}
                  onChange={(e) => setCaixas(e.target.value.replace(/[^\d]/g, ''))}
                />
              </div>
            </div>
            {cx.pode_confirmar && precisaPacking && sugestao ? (
              <PedidoCaixasConteudoEditor
                pedidoId={pedido.id}
                packing={sugestao}
                canWrite={canWrite}
                onChanged={() => undefined}
                rascunho
                onRascunhoChange={onRascunhoChange}
              />
            ) : null}
            {cx.pode_confirmar ? (
              <div className="btn-row">
                <button
                  type="button"
                  className="btn btn-primary"
                  disabled={busy || !pronto}
                  onClick={() => void confirmar()}
                >
                  {cx.confirmada ? 'Substituir caixas do pedido' : 'Confirmar caixas do pedido'}
                </button>
              </div>
            ) : (
              <p className="muted">A NF-e oficial já travou as caixas deste pedido.</p>
            )}
          </div>
        ) : null}

        {!cx.pode_confirmar && cx.faltas.length > 0 ? (
          <p className="muted" style={{ marginBottom: 0 }}>
            Quando a etiqueta estiver embalada e a revenda separada, volte aqui para fechar as
            caixas.{' '}
            <Link to="/estoque/separacoes">A separar</Link>
          </p>
        ) : null}
      </div>
    </div>
  );
}

import { useEffect, useMemo, useState } from 'react';
import { Link } from 'react-router-dom';
import { api, type CaixasEnvioPacking } from '../lib/api';
import { formatDecimalBr } from '../lib/format';
import { NumericInput } from './NumericInput';

type Props = {
  pedidoId: number;
  packing: CaixasEnvioPacking;
  canWrite: boolean;
  onChanged: () => void;
  /** A separar: mostra só as caixas desta linha de revenda. */
  pedidoItemId?: number | null;
};

function qtdeEscala(raw: string | number | null | undefined): number {
  const n = Number(String(raw ?? '0').replace(',', '.'));
  if (!Number.isFinite(n)) return 0;
  return Math.round(n * 10000);
}

function qtdeDeEscala(n: number): number {
  return n / 10000;
}

function qtdeCanon(n: number): string {
  return (qtdeEscala(n) / 10000).toFixed(4).replace(/\.?0+$/, '') || '0';
}

/**
 * Conferência do que vai em cada caixa de envio.
 * A sugestão vem preenchida; a face imprime só o que foi confirmado.
 */
export function PedidoCaixasConteudoEditor({
  pedidoId,
  packing,
  canWrite,
  onChanged,
  pedidoItemId = null,
}: Props) {
  const [qtdeRev, setQtdeRev] = useState<Record<string, number>>({});
  const [roloCaixa, setRoloCaixa] = useState<Record<string, number>>({});
  const [busy, setBusy] = useState(false);
  const [err, setErr] = useState<string | null>(null);
  const [msg, setMsg] = useState<string | null>(null);

  useEffect(() => {
    const qtdes: Record<string, number> = {};
    const rolos: Record<string, number> = {};
    for (const cx of packing.caixas) {
      if (packing.misto) {
        for (const ln of packing.revenda) {
          const gravado = cx.revenda.find((r) => r.pedido_item_id === ln.pedido_item_id);
          qtdes[`${cx.sequencia}:${ln.pedido_item_id}`] = qtdeDeEscala(qtdeEscala(gravado?.qtde));
        }
        for (const chave of cx.bobina_chaves) {
          rolos[chave] = cx.sequencia;
        }
      } else {
        qtdes[String(cx.sequencia)] = qtdeDeEscala(qtdeEscala(cx.qtde));
      }
    }
    if (packing.misto) {
      packing.bobinas.forEach((b, i) => {
        if (!rolos[b.chave]) {
          rolos[b.chave] = packing.caixas[i % packing.caixas.length]?.sequencia ?? 1;
        }
      });
    }
    setQtdeRev(qtdes);
    setRoloCaixa(rolos);
    setErr(null);
    setMsg(null);
  }, [packing]);

  const caixasVisiveis = useMemo(() => {
    if (!pedidoItemId) return packing.caixas;
    return packing.caixas.filter((cx) => cx.pedido_item_id === pedidoItemId);
  }, [packing.caixas, pedidoItemId]);

  const faltas = useMemo(() => {
    const msgs: string[] = [];
    if (packing.misto) {
      for (const b of packing.bobinas) {
        if (!roloCaixa[b.chave]) {
          msgs.push(`Falta pôr o rolo ${b.codigo || b.modelo_nome} numa caixa.`);
        }
      }
      for (const ln of packing.revenda) {
        const soma = packing.caixas.reduce(
          (acc, cx) => acc + qtdeEscala(qtdeRev[`${cx.sequencia}:${ln.pedido_item_id}`] ?? 0),
          0,
        );
        const pedido = qtdeEscala(ln.qtde_pedida);
        if (soma !== pedido) {
          msgs.push(
            `${ln.nome}: as caixas somam ${formatDecimalBr(qtdeDeEscala(soma), 4, { stripTrailingZeros: true })} ${ln.unidade}; o pedido é ${formatDecimalBr(qtdeDeEscala(pedido), 4, { stripTrailingZeros: true })} ${ln.unidade}.`,
          );
        }
      }
      for (const cx of packing.caixas) {
        const temRolo = packing.bobinas.some((b) => roloCaixa[b.chave] === cx.sequencia);
        const temRev = packing.revenda.some(
          (ln) => (qtdeRev[`${cx.sequencia}:${ln.pedido_item_id}`] ?? 0) > 0,
        );
        if (!temRolo && !temRev) {
          msgs.push(`${cx.codigo} está vazia.`);
        }
      }
    } else {
      const porItem = new Map<number, { pedido: number; soma: number; unidade: string; nome: string }>();
      for (const ln of packing.revenda) {
        porItem.set(ln.pedido_item_id, {
          pedido: qtdeEscala(ln.qtde_pedida),
          soma: 0,
          unidade: ln.unidade,
          nome: ln.nome,
        });
      }
      for (const cx of packing.caixas) {
        const itemId = cx.pedido_item_id ?? 0;
        const q = qtdeEscala(qtdeRev[String(cx.sequencia)] ?? 0);
        if (q <= 0) {
          msgs.push(`${cx.codigo} precisa de quantidade.`);
        }
        const row = porItem.get(itemId);
        if (row) row.soma += q;
      }
      for (const row of porItem.values()) {
        if (row.soma !== row.pedido) {
          msgs.push(
            `${row.nome}: as caixas somam ${formatDecimalBr(qtdeDeEscala(row.soma), 4, { stripTrailingZeros: true })} ${row.unidade}; a linha é ${formatDecimalBr(qtdeDeEscala(row.pedido), 4, { stripTrailingZeros: true })} ${row.unidade}.`,
          );
        }
      }
    }
    return msgs;
  }, [packing, qtdeRev, roloCaixa]);

  const pronto = faltas.length === 0;

  const salvar = async () => {
    if (!canWrite || !packing.pode_editar) return;
    setBusy(true);
    setErr(null);
    setMsg(null);
    try {
      const caixas = packing.caixas.map((cx) => {
        if (packing.misto) {
          return {
            sequencia: cx.sequencia,
            bobina_chaves: packing.bobinas
              .filter((b) => roloCaixa[b.chave] === cx.sequencia)
              .map((b) => b.chave),
            revenda: packing.revenda.map((ln) => ({
              pedido_item_id: ln.pedido_item_id,
              qtde: qtdeCanon(qtdeRev[`${cx.sequencia}:${ln.pedido_item_id}`] ?? 0),
            })),
          };
        }
        return {
          sequencia: cx.sequencia,
          qtde: qtdeCanon(qtdeRev[String(cx.sequencia)] ?? 0),
        };
      });
      await api.post(`/pedidos/${pedidoId}/caixas/conteudo`, { caixas });
      setMsg('Conteúdo das caixas confirmado. A etiqueta declara o que vai em cada volume.');
      onChanged();
    } catch (e) {
      setErr(e instanceof Error ? e.message : 'Não foi possível gravar o conteúdo das caixas.');
    } finally {
      setBusy(false);
    }
  };

  return (
    <div style={{ marginTop: '1rem' }}>
      <div className="form-section">
        <h3>Conteúdo das caixas</h3>
        <p className="muted" style={{ marginTop: 0 }}>
          {packing.confirmado
            ? 'Cada etiqueta declara o que vai naquela caixa. Você pode ajustar até a NF-e oficial.'
            : 'A sugestão já está preenchida. Confira o que vai em cada caixa e confirme — a etiqueta só sai depois disso.'}
        </p>
      </div>

      {err ? (
        <p className="form-error" role="alert">
          {err}
        </p>
      ) : null}
      {msg ? <p className="alert-success">{msg}</p> : null}

      {packing.misto
        ? packing.bobinas.map((b) => (
            <div
              key={b.chave}
              className="form-group"
              style={{ display: 'flex', gap: '0.75rem', alignItems: 'center', flexWrap: 'wrap' }}
            >
              <label htmlFor={`rolo-${b.chave}`} style={{ minWidth: 180, margin: 0 }}>
                {b.codigo || `Rolo ${b.sequencia}`} · {b.modelo_nome}
              </label>
              <select
                id={`rolo-${b.chave}`}
                value={roloCaixa[b.chave] ?? ''}
                disabled={busy || !canWrite || !packing.pode_editar}
                onChange={(e) =>
                  setRoloCaixa((prev) => ({ ...prev, [b.chave]: Number(e.target.value) }))
                }
              >
                {packing.caixas.map((cx) => (
                  <option key={cx.sequencia} value={cx.sequencia}>
                    {cx.codigo}
                  </option>
                ))}
              </select>
            </div>
          ))
        : null}

      {caixasVisiveis.map((cx) => (
        <div key={cx.id} className="card" style={{ marginBottom: '0.75rem' }}>
          <div className="card-body">
            <strong>{cx.codigo}</strong>
            {packing.misto ? (
              <div style={{ marginTop: '0.5rem' }}>
                {packing.revenda.map((ln) => (
                  <div className="form-group" key={`${cx.sequencia}-${ln.pedido_item_id}`}>
                    <label htmlFor={`rev-${cx.sequencia}-${ln.pedido_item_id}`}>
                      {ln.codigo ? `${ln.codigo} · ` : ''}
                      {ln.nome} ({ln.unidade})
                    </label>
                    <NumericInput
                      id={`rev-${cx.sequencia}-${ln.pedido_item_id}`}
                      value={qtdeRev[`${cx.sequencia}:${ln.pedido_item_id}`] ?? 0}
                      disabled={busy || !canWrite || !packing.pode_editar}
                      emptyCommit={0}
                      onCommit={(v) =>
                        setQtdeRev((prev) => ({
                          ...prev,
                          [`${cx.sequencia}:${ln.pedido_item_id}`]: v === '' ? 0 : v,
                        }))
                      }
                    />
                  </div>
                ))}
              </div>
            ) : (
              <div className="form-group" style={{ marginTop: '0.5rem', maxWidth: 180 }}>
                <label htmlFor={`qtde-${cx.sequencia}`}>
                  Quantidade ({cx.unidade || 'UN'})
                </label>
                <NumericInput
                  id={`qtde-${cx.sequencia}`}
                  value={qtdeRev[String(cx.sequencia)] ?? 0}
                  disabled={busy || !canWrite || !packing.pode_editar}
                  emptyCommit={0}
                  onCommit={(v) =>
                    setQtdeRev((prev) => ({
                      ...prev,
                      [String(cx.sequencia)]: v === '' ? 0 : v,
                    }))
                  }
                />
              </div>
            )}
          </div>
        </div>
      ))}

      {faltas.length > 0 ? (
        <ul className="form-hint" style={{ marginTop: 0, paddingLeft: '1.1rem' }}>
          {faltas.map((f) => (
            <li key={f}>{f}</li>
          ))}
        </ul>
      ) : null}

      {canWrite && packing.pode_editar ? (
        <div className="btn-row">
          <button
            type="button"
            className="btn btn-primary"
            disabled={busy || !pronto}
            onClick={() => void salvar()}
          >
            {packing.confirmado ? 'Atualizar conteúdo das caixas' : 'Confirmar conteúdo das caixas'}
          </button>
          {packing.confirmado ? (
            <Link
              to={`/pedidos/${pedidoId}/embalagem/etiquetas`}
              className="btn btn-secondary"
            >
              Imprimir etiquetas das caixas
            </Link>
          ) : null}
        </div>
      ) : packing.confirmado ? (
        <div className="btn-row">
          <Link
            to={`/pedidos/${pedidoId}/embalagem/etiquetas`}
            className="btn btn-secondary"
          >
            Imprimir etiquetas das caixas
          </Link>
        </div>
      ) : (
        <p className="muted">Quem confirma o conteúdo é quem escreve no estoque ou na produção.</p>
      )}
    </div>
  );
}
